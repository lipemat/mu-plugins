<?php
declare( strict_types=1 );

use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Memcached round trips counted in the object cache stats.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Round_Trip_Stats_Memcached_Test extends \Object_Cache_TestCase {
	private const string GROUP         = 'unit-tests';
	private const string RUNTIME_GROUP = 'unit-tests-runtime';


	public function set_up(): void {
		parent::set_up();
		if ( \method_exists( $this->object_cache, 'is_opcache_enabled' ) ) {
			$this->markTestSkipped( 'Memcached handler only.' );
		}
	}


	public function test_first_get_in_group_counts_last_flushed_round_trips(): void {
		$this->object_cache->get( 'absent', self::GROUP );

		$this->assertSame( 2, $this->counter( 'backend_get' ), 'The `last_flushed` fetch and the item fetch.' );
		$this->assertSame( 1, $this->counter( 'backend_set' ), 'The new `last_flushed` value is stored.' );
	}


	public function test_get_counts_backend_get(): void {
		$this->warm_group();
		$before = $this->counter( 'backend_get' );

		$this->object_cache->get( 'absent', self::GROUP );

		$this->assertSame( $before + 1, $this->counter( 'backend_get' ) );
	}


	public function test_get_runtime_hit_skips_backend_get_count(): void {
		$this->object_cache->set( 'stored', 'value', self::GROUP );
		$before = $this->counter( 'backend_get' );

		$this->object_cache->get( 'stored', self::GROUP );

		$this->assertSame( $before, $this->counter( 'backend_get' ) );
	}


	public function test_get_multiple_counts_one_backend_get_multi(): void {
		$this->warm_group();
		$before = $this->counter( 'backend_get_multi' );

		$this->object_cache->get_multiple( [ 'first', 'second' ], self::GROUP );

		$this->assertSame( $before + 1, $this->counter( 'backend_get_multi' ) );
	}


	public function test_get_multiple_runtime_hits_skip_backend_get_multi_count(): void {
		$this->object_cache->set_multiple( [ 'first' => 1, 'second' => 2 ], self::GROUP );
		$before = $this->counter( 'backend_get_multi' );

		$this->object_cache->get_multiple( [ 'first', 'second' ], self::GROUP );

		$this->assertSame( $before, $this->counter( 'backend_get_multi' ) );
	}


	public function test_set_counts_backend_set(): void {
		$this->warm_group();
		$before = $this->counter( 'backend_set' );

		$this->object_cache->set( 'stored', 'value', self::GROUP );

		$this->assertSame( $before + 1, $this->counter( 'backend_set' ) );
	}


	public function test_non_persistent_set_skips_backend_set_count(): void {
		$this->object_cache->add_non_persistent_groups( self::RUNTIME_GROUP );
		$this->object_cache->get( 'warm', self::RUNTIME_GROUP );
		$before = $this->counter( 'backend_set' );

		$this->object_cache->set( 'stored', 'value', self::RUNTIME_GROUP );

		$this->assertSame( $before, $this->counter( 'backend_set' ) );
	}


	/**
	 * @param \Closure( \WP_Object_Cache ): void $operation
	 */
	#[DataProvider( 'providerOperations' )]
	public function test_backend_counters_without_wp_debug_stay_zero( \Closure $operation, string $message ): void {
		// Each operation counts with `WP_DEBUG` on; see the `test_*_counts_*` tests.
		PrivateAccess::in()->set_private_property( $this->object_cache, 'wp_debug', false );

		$operation( $this->object_cache );

		$counts = $this->object_cache->get_stats()['operation_counts'];
		$this->assertSame(
			[ 'backend_get' => 0, 'backend_get_multi' => 0, 'backend_set' => 0 ],
			[ 'backend_get' => $counts['backend_get'], 'backend_get_multi' => $counts['backend_get_multi'], 'backend_set' => $counts['backend_set'] ],
			$message
		);
	}


	/**
	 * Load the group's `last_flushed` into the runtime cache.
	 */
	private function warm_group(): void {
		$this->object_cache->get( 'warm', self::GROUP );
	}


	private function counter( string $name ): int {
		return $this->object_cache->get_stats()['operation_counts'][ $name ];
	}


	/**
	 * @return array<string, array{
	 *     operation: \Closure( \WP_Object_Cache ): void,
	 *     message: string,
	 * }>
	 */
	public static function providerOperations(): array {
		return [
			'get'          => [
				'operation' => function( \WP_Object_Cache $cache ): void {
					$cache->get( 'absent', self::GROUP );
				},
				'message'   => '`get()` round trips stay uncounted.',
			],
			'get multiple' => [
				'operation' => function( \WP_Object_Cache $cache ): void {
					$cache->get_multiple( [ 'first', 'second' ], self::GROUP );
				},
				'message'   => '`get_multiple()` round trips stay uncounted.',
			],
			'set'          => [
				'operation' => function( \WP_Object_Cache $cache ): void {
					$cache->set( 'stored', 'value', self::GROUP );
				},
				'message'   => '`set()` round trips stay uncounted.',
			],
		];
	}
}
