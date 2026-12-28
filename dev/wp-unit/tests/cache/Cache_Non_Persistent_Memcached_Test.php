<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\Memcached_Store;
use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Non-persistent groups return what a persistent group would, without contacting the store.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Non_Persistent_Memcached_Test extends \Object_Cache_TestCase {
	private const string GROUP         = 'unit-tests';
	private const string RUNTIME_GROUP = 'unit-tests-runtime';


	protected function setUp(): void {
		parent::setUp();
		if ( \method_exists( $this->object_cache, 'is_opcache_enabled' ) ) {
			$this->markTestSkipped( 'The OPcache handler has no store.' );
		}
	}


	public function test_add_existing_key_keeps_value(): void {
		$cache = self::cache_without_servers();
		$cache->set( 'item', 'first', self::RUNTIME_GROUP );

		$result = $cache->add( 'item', 'second', self::RUNTIME_GROUP );

		$this->assertFalse( $result, 'The key is taken.' );
		$this->assertSame( 'first', $cache->get( 'item', self::RUNTIME_GROUP ), 'The existing value stays.' );
	}


	public function test_add_missing_key_stores_value(): void {
		$cache = self::cache_without_servers();
		$cache->get( 'item', self::RUNTIME_GROUP );

		$result = $cache->add( 'item', 'first', self::RUNTIME_GROUP );

		$this->assertTrue( $result, 'A recorded miss leaves the key free.' );
		$this->assertSame( 'first', $cache->get( 'item', self::RUNTIME_GROUP ), 'The value is kept for the request.' );
	}


	public function test_delete_missing_key_returns_false(): void {
		$cache = self::cache_without_servers();
		$cache->get( 'absent', self::RUNTIME_GROUP );

		$result = $cache->delete( 'absent', self::RUNTIME_GROUP );

		$this->assertFalse( $result );
	}


	public function test_delete_existing_key_removes_value(): void {
		$cache = self::cache_without_servers();
		$cache->set( 'item', 'value', self::RUNTIME_GROUP );

		$result = $cache->delete( 'item', self::RUNTIME_GROUP );
		$cache->get( 'item', self::RUNTIME_GROUP, false, $found );

		$this->assertTrue( $result, 'The key existed.' );
		$this->assertFalse( $found, 'The value is gone.' );
	}


	public function test_incr_raises_runtime_value(): void {
		$cache = self::cache_without_servers();
		$cache->set( 'count', 5, self::RUNTIME_GROUP );

		$result = $cache->incr( 'count', 2, self::RUNTIME_GROUP );

		$this->assertSame( 7, $result, 'The raised value is returned.' );
		$this->assertSame( 7, $cache->get( 'count', self::RUNTIME_GROUP ), 'The raised value is kept for the request.' );
	}


	public function test_incr_beyond_largest_integer_stops_at_it(): void {
		$cache = self::cache_without_servers();
		$cache->set( 'count', PHP_INT_MAX, self::RUNTIME_GROUP );

		$result = $cache->incr( 'count', 1, self::RUNTIME_GROUP );

		$this->assertSame( PHP_INT_MAX, $result );
	}


	public function test_decr_lowers_runtime_value(): void {
		$cache = self::cache_without_servers();
		$cache->set( 'count', 5, self::RUNTIME_GROUP );

		$result = $cache->decr( 'count', 2, self::RUNTIME_GROUP );

		$this->assertSame( 3, $result, 'The lowered value is returned.' );
		$this->assertSame( 3, $cache->get( 'count', self::RUNTIME_GROUP ), 'The lowered value is kept for the request.' );
	}


	/**
	 * @param \Closure( \WP_Object_Cache ): (int|false) $count
	 */
	#[DataProvider( 'providerNegativeOffsets' )]
	public function test_negative_offset_changes_nothing( \Closure $count, string $message ): void {
		$cache = self::cache_without_servers();
		$cache->set( 'count', 5, self::RUNTIME_GROUP );

		$result = $count( $cache );

		$this->assertFalse( $result, $message );
		$this->assertSame( 5, $cache->get( 'count', self::RUNTIME_GROUP ), $message );
	}


	public function test_replace_existing_key(): void {
		$cache = self::cache_without_servers();
		$cache->set( 'item', 'first', self::RUNTIME_GROUP );

		$result = $cache->replace( 'item', 'second', self::RUNTIME_GROUP );

		$this->assertTrue( $result, 'The key exists.' );
		$this->assertSame( 'second', $cache->get( 'item', self::RUNTIME_GROUP ), 'The value is replaced.' );
	}


	public function test_replace_missing_key_stores_nothing(): void {
		$cache = self::cache_without_servers();

		$result = $cache->replace( 'absent', 'value', self::RUNTIME_GROUP );
		$cache->get( 'absent', self::RUNTIME_GROUP, false, $found );

		$this->assertFalse( $result, 'There is nothing to replace.' );
		$this->assertFalse( $found, 'The key stays missing.' );
	}


	public function test_set_multiple_returns_true_per_key(): void {
		$cache = self::cache_without_servers();

		$result = $cache->set_multiple( [ 'one' => 1, 'two' => 2 ], self::RUNTIME_GROUP );

		$this->assertSame( [ 'one' => true, 'two' => true ], $result, 'Every key is stored.' );
		$this->assertSame( 2, $cache->get( 'two', self::RUNTIME_GROUP ), 'The value is kept for the request.' );
	}


	public function test_delete_multiple_returns_true_per_existing_key(): void {
		$cache = self::cache_without_servers();
		$cache->set( 'stored', 'value', self::RUNTIME_GROUP );

		$result = $cache->delete_multiple( [ 'absent', 'stored' ], self::RUNTIME_GROUP );
		$cache->get( 'stored', self::RUNTIME_GROUP, false, $found );

		$this->assertSame( [ 'absent' => false, 'stored' => true ], $result, 'Only one key existed.' );
		$this->assertFalse( $found, 'The value is gone.' );
	}


	public function test_get_multiple_forced_returns_runtime_value(): void {
		$cache = self::cache_without_servers();
		$cache->set( 'stored', 'value', self::RUNTIME_GROUP );

		$result = $cache->get_multiple( [ 'absent', 'stored' ], self::RUNTIME_GROUP, true );

		$this->assertSame( [ 'absent' => false, 'stored' => 'value' ], $result, 'The runtime cache is the only place to read.' );
		$this->assertSame( 'value', $cache->get( 'stored', self::RUNTIME_GROUP ), 'The value survives the read.' );
	}


	public function test_get_multiple_keeps_stored_null(): void {
		$cache = self::cache_without_servers();
		$cache->set( 'nothing', null, self::RUNTIME_GROUP );

		$values = $cache->get_multiple( [ 'absent', 'nothing' ], self::RUNTIME_GROUP );
		$cache->get( 'nothing', self::RUNTIME_GROUP, false, $found );

		$this->assertSame( [ 'absent' => false, 'nothing' => null ], $values, 'Only the missing key reads as `false`.' );
		$this->assertTrue( $found, 'The key is still stored.' );
	}


	public function test_empty_group_follows_default_group(): void {
		$cache = self::cache_without_servers();
		$cache->add_non_persistent_groups( 'default' );
		$cache->set( 'item', 'value', '' );

		$value = $cache->get( 'item' );

		$this->assertSame( 'value', $value );
	}


	public function test_flush_group_removes_values(): void {
		$cache = self::cache_without_servers();
		$cache->set( 'item', 'value', self::RUNTIME_GROUP );
		$before = $cache->get( 'item', self::RUNTIME_GROUP );

		$result = $cache->flush_group( self::RUNTIME_GROUP );
		$cache->get( 'item', self::RUNTIME_GROUP, false, $found );

		$this->assertSame( 'value', $before, 'The value is stored before the flush.' );
		$this->assertTrue( $result, 'The group is flushed for this request.' );
		$this->assertFalse( $found, 'The value is gone.' );
	}


	/**
	 * @param \Closure( \WP_Object_Cache, string ): (array|bool) $calls
	 */
	#[DataProvider( 'providerCalls' )]
	public function test_results_match_persistent_group( \Closure $calls, string $message ): void {
		$this->object_cache->add_non_persistent_groups( self::RUNTIME_GROUP );

		$persistent = $calls( $this->object_cache, self::GROUP );
		$runtime = $calls( $this->object_cache, self::RUNTIME_GROUP );

		$this->assertSame( $persistent, $runtime, $message );
	}


	/**
	 * Cache whose store has no server, so any contact with it throws.
	 */
	private static function cache_without_servers(): \WP_Object_Cache {
		$cache = new \WP_Object_Cache();
		PrivateAccess::in()->set_private_property( $cache, 'store', Memcached_Store::factory( [], false ) );
		$cache->add_non_persistent_groups( self::RUNTIME_GROUP );
		return $cache;
	}


	/**
	 * @return array{0: mixed, 1: bool}
	 */
	private static function read( \WP_Object_Cache $cache, string $group, bool $force = false ): array {
		$value = $cache->get( 'item', $group, $force, $found );
		return [ $value, $found ];
	}


	/**
	 * @param array<int>|bool|float|int|string|null $value
	 *
	 * @return array{0: int|false, 1: int|false, 2: array{0: mixed, 1: bool}}
	 */
	private static function count_from( \WP_Object_Cache $cache, string $group, array|bool|float|int|string|null $value ): array {
		$cache->set( 'item', $value, $group );
		return [ $cache->incr( 'item', 2, $group ), $cache->decr( 'item', 3, $group ), self::read( $cache, $group ) ];
	}


	/**
	 * @return array<string, array{
	 *     count: \Closure( \WP_Object_Cache ): (int|false),
	 *     message: string,
	 * }>
	 */
	public static function providerNegativeOffsets(): array {
		return [
			'incr' => [
				'count'   => function( \WP_Object_Cache $cache ): int|false {
					return $cache->incr( 'count', - 1, self::RUNTIME_GROUP );
				},
				'message' => '`incr()` refuses a negative offset, as Memcached does.',
			],
			'decr' => [
				'count'   => function( \WP_Object_Cache $cache ): int|false {
					return $cache->decr( 'count', - 1, self::RUNTIME_GROUP );
				},
				'message' => '`decr()` refuses a negative offset, as Memcached does.',
			],
		];
	}


	/**
	 * @return array<string, array{
	 *     calls: \Closure( \WP_Object_Cache, string ): (array|bool),
	 *     message: string,
	 * }>
	 */
	public static function providerCalls(): array {
		return [
			'add over false'            => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					$cache->set( 'item', false, $group );
					return [ $cache->add( 'item', 'new', $group ), self::read( $cache, $group ) ];
				},
				'message' => 'A stored `false` is an existing key.',
			],
			'add over null'             => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					$cache->set( 'item', null, $group );
					return [ $cache->add( 'item', 'new', $group ), self::read( $cache, $group ) ];
				},
				'message' => 'A stored `null` is an existing key.',
			],
			'add after delete'          => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					$cache->set( 'item', 'old', $group );
					$cache->delete( 'item', $group );
					return [ $cache->add( 'item', 'new', $group ), self::read( $cache, $group ) ];
				},
				'message' => 'A deleted key can be added.',
			],
			'get null'                  => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					$cache->set( 'item', null, $group );
					return [ self::read( $cache, $group ), self::read( $cache, $group, true ) ];
				},
				'message' => 'A stored `null` is found.',
			],
			'delete false'              => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					$cache->set( 'item', false, $group );
					return [ $cache->delete( 'item', $group ), $cache->delete( 'item', $group ) ];
				},
				'message' => 'Only the first delete has something to remove.',
			],
			'delete null'               => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): bool {
					$cache->set( 'item', null, $group );
					return $cache->delete( 'item', $group );
				},
				'message' => 'A stored `null` can be deleted.',
			],
			'replace false'             => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					$cache->set( 'item', false, $group );
					return [ $cache->replace( 'item', 'new', $group ), self::read( $cache, $group ) ];
				},
				'message' => 'A stored `false` can be replaced.',
			],
			'replace after miss'        => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					self::read( $cache, $group );
					return [ $cache->replace( 'item', 'new', $group ), self::read( $cache, $group ) ];
				},
				'message' => 'A recorded miss cannot be replaced.',
			],
			'delete_multiple'           => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					$cache->set_multiple( [ 'item' => false, 'number' => 1 ], $group );
					return $cache->delete_multiple( [ 'number', 'absent', 'item', 'number' ], $group );
				},
				'message' => 'Each key reports whether it existed.',
			],
			'get_multiple'              => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					$cache->set_multiple( [ 'item' => 'value', 5 => false, 'none' => null ], $group );
					return $cache->get_multiple( [ 5, 'absent', 'none', 'item' ], $group );
				},
				'message' => 'Values keep the order requested.',
			],
			'get_multiple force'        => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					$cache->set_multiple( [ 'item' => 'value', 5 => false, 'none' => null ], $group );
					return $cache->get_multiple( [ 5, 'absent', 'none', 'item' ], $group, true );
				},
				'message' => 'Forcing reads the same values.',
			],
			'delete_multiple spaced id' => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					$cache->set_multiple( [ 'item' => 'value', 'it em' => 'spaced' ], $group );
					return [ $cache->delete_multiple( [ 'it em', "it\tem" ], $group ), self::read( $cache, $group ) ];
				},
				'message' => 'Ids differing only by whitespace are deleted separately.',
			],
			'get_multiple spaced id'    => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					$cache->set_multiple( [ 'item' => 'value', 'it em' => 'spaced' ], $group );
					return $cache->get_multiple( [ 'it em', "it\tem", 'item' ], $group );
				},
				'message' => 'Ids differing only by whitespace are read separately.',
			],
			'set_multiple'              => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return [ $cache->set_multiple( [ 'item' => 'value', 5 => false ], $group ), self::read( $cache, $group ) ];
				},
				'message' => 'Each key reports being stored.',
			],
			'get after get_multiple'    => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					$cache->set( 'item', null, $group );
					$cache->get_multiple( [ 'item' ], $group, true );
					return self::read( $cache, $group );
				},
				'message' => 'A stored `null` survives a batched read.',
			],
			'set_multiple empty'        => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return $cache->set_multiple( [], $group );
				},
				'message' => 'Nothing to store has no results.',
			],
			'incr missing'              => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return [ $cache->incr( 'item', 4, $group ), self::read( $cache, $group ) ];
				},
				'message' => 'A missing key counts from `0`.',
			],
			'decr missing'              => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return [ $cache->decr( 'item', 4, $group ), self::read( $cache, $group ) ];
				},
				'message' => 'A missing key cannot be decremented.',
			],
			'decr below zero'           => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					$cache->set( 'item', 2, $group );
					return [ $cache->decr( 'item', 5, $group ), self::read( $cache, $group ) ];
				},
				'message' => 'A count stops at `0`.',
			],
			'count integer'             => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, 10 );
				},
				'message' => 'An integer can be counted.',
			],
			'count numeric string'      => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, '10' );
				},
				'message' => 'A numeric string can be counted.',
			],
			'count leading zeros'       => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, '007' );
				},
				'message' => 'Leading zeros are ignored.',
			],
			'count number before words' => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, ' 5 apples' );
				},
				'message' => 'Memcached reads the number ending at the first space.',
			],
			'count number inside word'  => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, '5apples' );
				},
				'message' => 'A word is not a number.',
			],
			'count negative'            => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, - 5 );
				},
				'message' => 'A negative number cannot be counted.',
			],
			'count whole float'         => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, 5.0 );
				},
				'message' => 'A float without a fraction can be counted.',
			],
			'count fraction'            => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, 5.5 );
				},
				'message' => 'A fraction cannot be counted.',
			],
			'count float as exponent'   => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, 1e6 );
				},
				'message' => 'Six trailing zeros are stored as an exponent.',
			],
			'count negative zero'       => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, '-0' );
				},
				'message' => 'Negative zero is still zero.',
			],
			'count before null byte'    => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, "7\0" );
				},
				'message' => 'A null byte ends the number.',
			],
			'count true'                => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, true );
				},
				'message' => 'Memcached stores `true` as `1`.',
			],
			'count false'               => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, false );
				},
				'message' => 'A stored `false` cannot be counted.',
			],
			'count null'                => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, null );
				},
				'message' => 'A stored `null` cannot be counted.',
			],
			'count array'               => [
				'calls'   => function( \WP_Object_Cache $cache, string $group ): array {
					return self::count_from( $cache, $group, [ 5 ] );
				},
				'message' => 'An array cannot be counted.',
			],
		];
	}
}
