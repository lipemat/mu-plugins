<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\Memcached_Store;
use Lipe\Mu\Cache\Store;
use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A store miss kept in the runtime cache.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Get_Miss_Memcached_Test extends \Object_Cache_TestCase {
	private const string GROUP = 'unit-tests';


	public function set_up(): void {
		parent::set_up();
		if ( \method_exists( $this->object_cache, 'is_opcache_enabled' ) ) {
			$this->markTestSkipped( 'The OPcache handler has no store.' );
		}
	}


	public function test_get_repeated_miss_skips_backend(): void {
		$this->object_cache->get( 'absent', self::GROUP );
		$external = $this->object_cache->stats['external'];

		$this->object_cache->get( 'absent', self::GROUP );

		$this->assertSame( $external, $this->object_cache->stats['external'] );
	}


	public function test_get_after_get_multiple_miss_skips_backend(): void {
		$this->object_cache->get_multiple( [ 'absent' ], self::GROUP );
		$external = $this->object_cache->stats['external'];

		$this->object_cache->get( 'absent', self::GROUP );

		$this->assertSame( $external, $this->object_cache->stats['external'] );
	}


	public function test_get_false_stored_elsewhere_after_miss_reports_found(): void {
		$this->object_cache->get( 'late', self::GROUP );
		self::store_late_in_backend( $this->object_cache, false );
		$this->drop_late_from_runtime_cache();
		$this->object_cache->get( 'late', self::GROUP );

		$this->object_cache->get( 'late', self::GROUP, false, $found );

		$this->assertTrue( $found );
	}


	public function test_get_multiple_false_stored_elsewhere_after_miss_reports_found(): void {
		$this->object_cache->get( 'late', self::GROUP );
		self::store_late_in_backend( $this->object_cache, false );
		$this->drop_late_from_runtime_cache();
		$this->object_cache->get_multiple( [ 'late' ], self::GROUP );

		$this->object_cache->get( 'late', self::GROUP, false, $found );

		$this->assertTrue( $found );
	}


	/**
	 * @param \Closure( \WP_Object_Cache ): void $write
	 */
	#[DataProvider( 'providerBackendWritesAfterMiss' )]
	public function test_get_written_after_miss_reports_found( \Closure $write, int|bool $expected, string $message ): void {
		$this->object_cache->get( 'late', self::GROUP );
		$write( $this->object_cache );

		$value = $this->object_cache->get( 'late', self::GROUP, false, $found );

		$this->assertSame( $expected, $value, $message );
		$this->assertTrue( $found, $message );
	}


	public function test_get_unreachable_server_reports_not_found(): void {
		$this->require_memcached_handler();
		$cache = self::unreachable_cache();

		$value = $cache->get( 'stored', self::GROUP, false, $found );

		$this->assertFalse( $value );
		$this->assertFalse( $found, 'A failed read must not pass for a stored `false`.' );
	}


	public function test_get_unreachable_server_counts_one_miss(): void {
		$this->require_memcached_handler();
		$cache = self::unreachable_cache();

		$cache->get( 'stored', self::GROUP );

		$this->assertSame( 0, $cache->cache_hits, 'A failed read is not a hit.' );
		$this->assertSame( 1, $cache->cache_misses );
	}


	public function test_get_multiple_unreachable_server_counts_each_miss(): void {
		$this->require_memcached_handler();
		$cache = self::unreachable_cache();

		$values = $cache->get_multiple( [ 'first', 'second' ], self::GROUP );

		$this->assertSame( [ 'first' => false, 'second' => false ], $values );
		$this->assertSame( 0, $cache->cache_hits, 'A failed read is not a hit.' );
		$this->assertSame( 2, $cache->cache_misses );
	}


	/**
	 * Skip unless Memcached is under test, so the other handlers never open a connection.
	 */
	private function require_memcached_handler(): void {
		if ( 'Memcached' !== PrivateAccess::in()->call_private_method( $this->object_cache, 'get_cache_type' ) ) {
			$this->markTestSkipped( 'Covered by the run on the Memcached handler.' );
		}
	}

	/**
	 * Cache whose only server refuses connections, leaving the global cache alone.
	 */
	private static function unreachable_cache(): \WP_Object_Cache {
		$server = new \Memcached();
		$server->setOption( \Memcached::OPT_CONNECT_TIMEOUT, 50 );
		$server->addServer( '127.0.0.1', 1 );
		$store = Memcached_Store::factory( [], false );
		PrivateAccess::in()->set_private_property( $store, 'mc', [ \WP_Object_Cache::DEFAULT_GROUP => $server ] );
		$cache = new \WP_Object_Cache();
		PrivateAccess::in()->set_private_property( $cache, 'store', $store );
		return $cache;
	}


	/**
	 * Write `late` straight to the store, bypassing this request's runtime cache.
	 */
	private static function store_late_in_backend( \WP_Object_Cache $cache, int|bool $value ): void {
		$store = PrivateAccess::in()->get_private_property( $cache, 'store' );
		self::assertInstanceOf( Store::class, $store );
		$store->set( $cache->key( 'late', self::GROUP ), $value, self::GROUP );
	}


	/**
	 * Remove `late` from the runtime cache only, as code clearing `$cache` directly does.
	 */
	private function drop_late_from_runtime_cache(): void {
		unset( $this->object_cache->cache[ $this->get_cache_key( 'late', self::GROUP ) ] );
	}


	/**
	 * @return array<string, array{
	 *     write: \Closure( \WP_Object_Cache ): void,
	 *     expected: int|bool,
	 *     message: string,
	 * }>
	 */
	public static function providerBackendWritesAfterMiss(): array {
		return [
			'replace false' => [
				'write'    => function( \WP_Object_Cache $cache ): void {
					self::store_late_in_backend( $cache, true );
					$cache->replace( 'late', false, self::GROUP );
				},
				'expected' => false,
				'message'  => '`replace()` of `false` replaces the miss.',
			],
			'decr'          => [
				'write'    => function( \WP_Object_Cache $cache ): void {
					self::store_late_in_backend( $cache, 3 );
					$cache->decr( 'late', 1, self::GROUP );
				},
				'expected' => 2,
				'message'  => '`decr()` replaces the miss.',
			],
		];
	}
}
