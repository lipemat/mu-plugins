<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\BatchWrites;
use Lipe\Mu\Cache\Locked_Store;
use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;

/**
 * What the locks of the OPcache handler leave on disk.
 *
 * `Locked_Store_Concurrency_Test` covers several requests at once.
 */
#[CoversClass( Locked_Store::class )]
#[CoversTrait( BatchWrites::class )]
final class Locked_Store_Test extends \WP_UnitTestCase {
	private const string GROUP = 'unit-tests';
	private const string KEY   = 'unit-tests:locked-store';

	/**
	 * Kept out of `WP_CACHE_DIR`, which holds the site's own cache.
	 */
	private string $directory;

	private Locked_Store $store;


	protected function setUp(): void {
		parent::setUp();
		$this->directory = get_temp_dir() . \uniqid( 'unit-tests-locked-', true );
		$this->store = Locked_Store::factory( $this->directory );
	}


	protected function tearDown(): void {
		$files = \array_diff( (array) \scandir( $this->directory ), [ '.', '..' ] );
		foreach ( $files as $file ) {
			\unlink( "{$this->directory}/{$file}" );
		}
		\rmdir( $this->directory );
		parent::tearDown();
	}


	public function test_lock_files_are_limited(): void {
		$limit = PrivateAccess::in()->get_private_property( Locked_Store::class, 'LOCKS' );
		$keys = \array_map( function( int $id ): string {
			return self::KEY . "-{$id}";
		}, \range( 1, 200 ) );

		$this->store->set_multiple( \array_fill_keys( $keys, 'value' ), self::GROUP );

		$this->assertLessThanOrEqual( $limit, \count( $this->get_files( 'lock' ) ), 'Keys share the lock files.' );
		$this->assertGreaterThan( $limit / 2, \count( $this->get_files( 'lock' ) ), 'Keys spread over the lock files.' );
	}


	public function test_flush_keeps_lock_files(): void {
		$this->store->set( self::KEY, 'value', self::GROUP );
		$locks = $this->get_files( 'lock' );
		$this->assertCount( 1, $locks, 'A write leaves its lock file.' );
		$this->assertCount( 1, $this->get_files( 'cache.php' ), 'The value is on disk before the flush.' );

		$this->store->flush();

		$this->assertSame( [], $this->get_files( 'cache.php' ), 'The value is gone.' );
		$this->assertContains( $locks[0], $this->get_files( 'lock' ), 'The lock file is still there.' );
		$this->assertTrue( $this->store->add( self::KEY, 'new', self::GROUP ), 'The key can still be locked.' );
	}


	public function test_expired_value_is_deleted_once_read(): void {
		$this->store->set( self::KEY, 'value', self::GROUP, - 1 );
		$this->assertCount( 1, $this->get_files( 'cache.php' ), 'The expired value is on disk before the read.' );

		$this->store->get( self::KEY, self::GROUP );

		$this->assertSame( [], $this->get_files( 'cache.php' ), 'Reading the expired value removes it.' );
	}


	public function test_reading_several_only_deletes_expired(): void {
		$this->store->set( 'current', 'value', self::GROUP );
		$current = $this->get_files( 'cache.php' );
		$this->store->set_multiple( [ 'first' => 1, 'second' => 2 ], self::GROUP, - 1 );
		$this->assertCount( 3, $this->get_files( 'cache.php' ), 'Every value is on disk before the read.' );

		$values = $this->store->get_multiple( [ 'first', 'current', 'second', 'missing' ], self::GROUP );

		$this->assertSame( [ 'current' => 'value' ], $values, 'Only the current value is found.' );
		$this->assertSame( $current, $this->get_files( 'cache.php' ), 'Only the current value is kept.' );
	}


	/**
	 * @return string[]
	 */
	private function get_files( string $extension ): array {
		return (array) \glob( "{$this->directory}/*.{$extension}" );
	}
}
