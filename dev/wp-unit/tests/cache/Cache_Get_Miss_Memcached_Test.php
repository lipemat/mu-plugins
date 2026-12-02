<?php
declare( strict_types=1 );

use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A backend miss kept in the Memcached runtime cache.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Get_Miss_Memcached_Test extends \Object_Cache_TestCase {
	private const string GROUP = 'unit-tests';


	public function set_up(): void {
		parent::set_up();
		if ( \method_exists( $this->object_cache, 'is_opcache_enabled' ) ) {
			$this->markTestSkipped( 'Memcached handler only.' );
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


	/**
	 * Write `late` straight to Memcached, bypassing this request's runtime cache.
	 */
	private static function store_late_in_backend( \WP_Object_Cache $cache, int|bool $value ): void {
		$mc = PrivateAccess::in()->call_private_method( $cache, 'get_mc', [ self::GROUP ] );
		self::assertInstanceOf( \Memcached::class, $mc );
		$mc->set( $cache->key( 'late', self::GROUP ), $value );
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
