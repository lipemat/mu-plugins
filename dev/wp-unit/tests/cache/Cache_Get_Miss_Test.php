<?php
declare( strict_types=1 );

use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A persistent cache miss kept in the runtime cache, for every handler.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Get_Miss_Test extends \Object_Cache_TestCase {
	private const string GROUP         = 'unit-tests';
	private const string RUNTIME_GROUP = 'unit-tests-runtime';


	public function test_get_repeated_miss_reports_not_found(): void {
		$this->object_cache->get( 'absent', self::GROUP );

		$this->object_cache->get( 'absent', self::GROUP, false, $found );

		$this->assertFalse( $found );
	}


	public function test_get_repeated_miss_returns_false(): void {
		$this->object_cache->get( 'absent', self::GROUP );

		$value = $this->object_cache->get( 'absent', self::GROUP );

		$this->assertFalse( $value );
	}


	public function test_get_repeated_non_persistent_miss_reports_not_found(): void {
		$this->object_cache->add_non_persistent_groups( self::RUNTIME_GROUP );
		$this->object_cache->get( 'absent', self::RUNTIME_GROUP );

		$this->object_cache->get( 'absent', self::RUNTIME_GROUP, false, $found );

		$this->assertFalse( $found );
	}


	public function test_get_non_persistent_false_added_after_miss_reports_found(): void {
		$this->object_cache->add_non_persistent_groups( self::RUNTIME_GROUP );
		$this->object_cache->get( 'late', self::RUNTIME_GROUP );
		$this->object_cache->add( 'late', false, self::RUNTIME_GROUP );

		$this->object_cache->get( 'late', self::RUNTIME_GROUP, false, $found );

		$this->assertTrue( $found );
	}


	public function test_get_after_get_multiple_miss_reports_not_found(): void {
		$this->object_cache->get_multiple( [ 'absent' ], self::GROUP );

		$this->object_cache->get( 'absent', self::GROUP, false, $found );

		$this->assertFalse( $found );
	}


	public function test_get_after_get_multiple_non_persistent_miss_reports_not_found(): void {
		$this->object_cache->add_non_persistent_groups( self::RUNTIME_GROUP );
		$this->object_cache->get_multiple( [ 'absent' ], self::RUNTIME_GROUP );

		$this->object_cache->get( 'absent', self::RUNTIME_GROUP, false, $found );

		$this->assertFalse( $found );
	}


	public function test_get_repeated_stored_false_reports_found(): void {
		$this->object_cache->set( 'stored-false', false, self::GROUP );
		wp_cache_flush_runtime();
		$this->object_cache->get( 'stored-false', self::GROUP );

		$value = $this->object_cache->get( 'stored-false', self::GROUP, false, $found );

		$this->assertFalse( $value, 'A stored `false` is returned as is.' );
		$this->assertTrue( $found, 'A stored `false` is a hit, not a miss.' );
	}


	public function test_get_after_get_multiple_stored_false_reports_found(): void {
		$this->object_cache->set( 'stored-false', false, self::GROUP );
		wp_cache_flush_runtime();
		$this->object_cache->get_multiple( [ 'stored-false' ], self::GROUP );

		$this->object_cache->get( 'stored-false', self::GROUP, false, $found );

		$this->assertTrue( $found );
	}


	public function test_get_after_delete_reports_not_found(): void {
		$this->object_cache->set( 'removed', 'value', self::GROUP );
		$this->object_cache->get( 'removed', self::GROUP, false, $stored );
		$this->object_cache->delete( 'removed', self::GROUP );
		$this->object_cache->get( 'removed', self::GROUP );

		$this->object_cache->get( 'removed', self::GROUP, false, $found );

		$this->assertTrue( $stored, 'The key is found before the delete.' );
		$this->assertFalse( $found, 'The key is missing after the delete.' );
	}


	public function test_flush_runtime_clears_misses(): void {
		$this->object_cache->get( 'absent', self::GROUP );
		$before = PrivateAccess::in()->get_private_property( $this->object_cache, 'missing' );

		wp_cache_flush_runtime();

		$this->assertNotSame( [], $before, 'The miss is recorded before the flush.' );
		$this->assertSame( [], PrivateAccess::in()->get_private_property( $this->object_cache, 'missing' ), 'The flush drops recorded misses.' );
	}


	public function test_flush_clears_misses(): void {
		$this->object_cache->get( 'absent', self::GROUP );
		$before = PrivateAccess::in()->get_private_property( $this->object_cache, 'missing' );

		$this->object_cache->flush();

		$this->assertNotSame( [], $before, 'The miss is recorded before the flush.' );
		$this->assertSame( [], PrivateAccess::in()->get_private_property( $this->object_cache, 'missing' ), 'The flush drops recorded misses.' );
	}


	/**
	 * @param \Closure( \WP_Object_Cache ): void $write
	 */
	#[DataProvider( 'providerWritesAfterMiss' )]
	public function test_get_written_after_miss_reports_found( \Closure $write, int|bool $expected, string $message ): void {
		$this->object_cache->get( 'late', self::GROUP );
		$write( $this->object_cache );

		$value = $this->object_cache->get( 'late', self::GROUP, false, $found );

		$this->assertSame( $expected, $value, $message );
		$this->assertTrue( $found, $message );
	}


	/**
	 * @return array<string, array{
	 *     write: \Closure( \WP_Object_Cache ): void,
	 *     expected: int|bool,
	 *     message: string,
	 * }>
	 */
	public static function providerWritesAfterMiss(): array {
		return [
			'set false'          => [
				'write'    => function( \WP_Object_Cache $cache ): void {
					$cache->set( 'late', false, self::GROUP );
				},
				'expected' => false,
				'message'  => '`set()` of `false` replaces the miss.',
			],
			'add false'          => [
				'write'    => function( \WP_Object_Cache $cache ): void {
					$cache->add( 'late', false, self::GROUP );
				},
				'expected' => false,
				'message'  => '`add()` of `false` replaces the miss.',
			],
			'set_multiple false' => [
				'write'    => function( \WP_Object_Cache $cache ): void {
					$cache->set_multiple( [ 'late' => false ], self::GROUP );
				},
				'expected' => false,
				'message'  => '`set_multiple()` of `false` replaces the miss.',
			],
			'incr'               => [
				'write'    => function( \WP_Object_Cache $cache ): void {
					$cache->incr( 'late', 1, self::GROUP );
				},
				'expected' => 1,
				'message'  => '`incr()` replaces the miss.',
			],
			'set true'           => [
				'write'    => function( \WP_Object_Cache $cache ): void {
					$cache->set( 'late', true, self::GROUP );
				},
				'expected' => true,
				'message'  => '`set()` of a value replaces the miss.',
			],
		];
	}
}
