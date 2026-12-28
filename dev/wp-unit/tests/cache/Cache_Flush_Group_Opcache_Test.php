<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\Groups;
use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * What flushing a group leaves on disk.
 *
 * `Opcache_Store_Test` covers the store on its own.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Flush_Group_Opcache_Test extends \Object_Cache_TestCase {
	private const string GROUP        = 'unit-tests';
	private const string GLOBAL_GROUP = 'unit-tests-global';
	private const int    OTHER_BLOG   = 7;


	protected function setUp(): void {
		parent::setUp();
		if ( 'Opcache' !== PrivateAccess::in()->call_private_method( $this->object_cache, 'get_cache_type' ) ) {
			$this->markTestSkipped( 'Covered by the run on the OPcache handler.' );
		}
	}


	public function test_flush_group_deletes_files(): void {
		$file = $this->store_file( 'item', self::GROUP );

		$result = $this->object_cache->flush_group( self::GROUP );

		$this->assertTrue( $result, 'The flush succeeds.' );
		self::assertFileDoesNotExist( $file, 'The file does not stay on disk.' );
	}


	public function test_flush_group_keeps_other_blogs(): void {
		$file = $this->store_file( 'item', self::GROUP );
		$this->object_cache->switch_to_blog( self::OTHER_BLOG );
		$other = $this->store_file( 'item', self::GROUP );

		$this->object_cache->flush_group( self::GROUP );

		self::assertFileDoesNotExist( $other, 'The current blog is flushed.' );
		self::assertFileExists( $file, 'The other blog keeps its copy.' );
	}


	public function test_flush_group_deletes_global_group_of_any_blog(): void {
		$this->object_cache->add_global_groups( self::GLOBAL_GROUP );
		$file = $this->store_file( 'item', self::GLOBAL_GROUP );
		$this->object_cache->switch_to_blog( self::OTHER_BLOG );

		$this->object_cache->flush_group( self::GLOBAL_GROUP );

		self::assertFileDoesNotExist( $file, 'Every blog shares a global group.' );
	}


	public function test_flush_empty_group_deletes_default_group(): void {
		$file = $this->store_file( 'item', \WP_Object_Cache::DEFAULT_GROUP );
		$unnamed = $this->store_file( 'unnamed', '' );

		$this->object_cache->flush_group( '' );

		self::assertFileDoesNotExist( $file, 'The empty group is the default group.' );
		self::assertFileDoesNotExist( $unnamed, 'A value stored without a group is in the default group.' );
	}


	public function test_flush_group_keeps_later_keys_stable(): void {
		$this->store_file( 'item', self::GROUP );
		$this->object_cache->flush_group( self::GROUP );
		$key = $this->object_cache->key( 'item', self::GROUP );
		$this->object_cache->set( 'item', 'new', self::GROUP );

		$next_request = new \WP_Object_Cache();

		$this->assertSame( $key, $next_request->key( 'item', self::GROUP ), 'The new `last_flushed` value is stored.' );
		$this->assertSame( 'new', $next_request->get( 'item', self::GROUP ), 'Values stored after the flush are found.' );
	}


	public function test_flush_non_persistent_group_keeps_files(): void {
		$file = $this->store_file( 'item', self::GROUP );
		$last_flushed = new \WP_Object_Cache()->get( Groups::FLUSH_KEY, self::GROUP );
		$this->object_cache->add_non_persistent_groups( self::GROUP );

		$result = $this->object_cache->flush_group( self::GROUP );

		$this->assertTrue( $result, 'The flush succeeds.' );
		self::assertFileExists( $file, 'A group which only lasts for the request never changes files.' );
		$this->assertSame( $last_flushed, new \WP_Object_Cache()->get( Groups::FLUSH_KEY, self::GROUP ), 'Other requests keep their keys.' );
	}


	/**
	 * Store a value, and get the file it is in.
	 */
	private function store_file( string $id, string $group ): string {
		$this->object_cache->set( $id, 'value', $group );
		$store = PrivateAccess::in()->get_private_property( $this->object_cache, 'store' );
		$file = PrivateAccess::in()->call_private_method( $store, 'file_path', [ $this->object_cache->key( $id, $group ), $group ] );
		self::assertFileExists( $file, 'The value is on disk before the flush.' );
		return $file;
	}
}
