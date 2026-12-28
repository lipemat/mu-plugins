<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\Stats;
use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Store round trips counted in the object cache stats.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Round_Trip_Stats_Memcached_Test extends \Object_Cache_TestCase {
	private const string GROUP         = 'unit-tests';
	private const string RUNTIME_GROUP = 'unit-tests-runtime';
	private const string OTHER_GROUP   = 'unit-tests-other';


	public function set_up(): void {
		parent::set_up();
		if ( \method_exists( $this->object_cache, 'is_opcache_enabled' ) ) {
			$this->markTestSkipped( 'The OPcache handler has no store.' );
		}
	}


	public function test_first_get_in_group_counts_last_flushed_round_trips(): void {
		$this->object_cache->get( 'absent', self::GROUP );

		$this->assertSame( 2, $this->counter( 'backend_get' ), 'The `last_flushed` fetch and the item fetch.' );
		$this->assertSame( 1, $this->counter( 'backend_set' ), 'The new `last_flushed` value is stored.' );
	}


	public function test_key_repeated_in_group_reads_last_flushed_once(): void {
		$this->object_cache->key( 'first', self::GROUP );
		$this->object_cache->key( 'second', self::GROUP );
		$this->object_cache->key( 'first', self::GROUP );

		$this->assertSame( 1, $this->counter( 'backend_get' ) );
	}


	public function test_key_per_group_reads_last_flushed_once_each(): void {
		$this->object_cache->key( 'item', self::GROUP );
		$this->object_cache->key( 'item', self::OTHER_GROUP );
		$this->object_cache->key( 'other', self::GROUP );

		$this->assertSame( 2, $this->counter( 'backend_get' ) );
	}


	public function test_key_per_blog_reads_last_flushed_once_each(): void {
		$this->object_cache->key( 'item', self::GROUP );
		$this->object_cache->switch_to_blog( 7 );
		$this->object_cache->key( 'item', self::GROUP );

		$this->object_cache->switch_to_blog( get_current_blog_id() );
		$this->object_cache->key( 'item', self::GROUP );

		$this->assertSame( 2, $this->counter( 'backend_get' ) );
	}


	public function test_key_after_flush_runtime_reads_last_flushed_again(): void {
		$this->object_cache->key( 'item', self::GROUP );
		$this->object_cache->flush_runtime();

		$this->object_cache->key( 'item', self::GROUP );

		$this->assertSame( 1, $this->counter( 'backend_get' ), '`flush_runtime()` resets the stats too, so only the second read counts.' );
	}


	public function test_key_after_flush_group_skips_backend_get(): void {
		$this->object_cache->key( 'item', self::GROUP );

		$this->object_cache->flush_group( self::GROUP );
		$this->object_cache->key( 'item', self::GROUP );

		$this->assertSame( 1, $this->counter( 'backend_get' ), 'Only the first read; the new value comes from the runtime cache.' );
	}


	public function test_key_of_non_persistent_group_skips_backend(): void {
		$this->object_cache->add_non_persistent_groups( self::RUNTIME_GROUP );

		$this->object_cache->key( 'item', self::RUNTIME_GROUP );

		$this->assertSame( 0, $this->counter( 'backend_get' ), 'Nothing is read.' );
		$this->assertSame( 0, $this->counter( 'backend_set' ), 'Nothing is written.' );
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
		PrivateAccess::in()->set_private_property( $this->object_cache, 'statistics', Stats::factory( false ) );

		$operation( $this->object_cache );

		$counts = $this->object_cache->get_stats()['operation_counts'];
		$this->assertSame(
			[ 'backend_get' => 0, 'backend_get_multi' => 0, 'backend_set' => 0 ],
			[ 'backend_get' => $counts['backend_get'], 'backend_get_multi' => $counts['backend_get_multi'], 'backend_set' => $counts['backend_set'] ],
			$message
		);
	}


	/**
	 * Load the group's `last_flushed` for this request.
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
