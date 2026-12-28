<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\Locked_Store;
use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A cache file miss kept in the opcache runtime cache.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Get_Miss_Opcache_Test extends \Object_Cache_TestCase {
	private const string GROUP = 'unit-tests';


	protected function setUp(): void {
		parent::setUp();
		if ( 'Opcache' !== PrivateAccess::in()->call_private_method( $this->object_cache, 'get_cache_type' ) ) {
			$this->markTestSkipped( 'Covered by the run on the OPcache handler.' );
		}
	}


	public function test_get_repeated_miss_skips_cache_file(): void {
		$this->object_cache->get( 'absent', self::GROUP );
		$misses = $this->object_cache->stats['miss'];

		$this->object_cache->get( 'absent', self::GROUP );

		$this->assertSame( $misses, $this->object_cache->stats['miss'] );
	}


	public function test_get_repeated_expired_reports_not_found(): void {
		self::store_late_in_file( $this->object_cache, 'value', \time() - 1 );
		$this->object_cache->get( 'late', self::GROUP );

		$this->object_cache->get( 'late', self::GROUP, false, $found );

		$this->assertFalse( $found );
	}


	public function test_get_expired_counts_one_miss(): void {
		self::store_late_in_file( $this->object_cache, 'value', \time() - 1 );

		$this->object_cache->get( 'late', self::GROUP );

		$this->assertSame( 0, $this->object_cache->cache_hits, 'An expired entry is not a hit.' );
		$this->assertSame( 1, $this->object_cache->cache_misses );
	}


	public function test_get_expired_deletes_cache_file(): void {
		self::store_late_in_file( $this->object_cache, 'value', \time() - 1 );
		$store = PrivateAccess::in()->get_private_property( PrivateAccess::in()->get_private_property( $this->object_cache, 'store' ), 'store' );
		$file = PrivateAccess::in()->call_private_method( $store, 'file_path', [ $this->get_cache_key( 'late', self::GROUP ) ] );
		self::assertFileExists( $file, 'The expired entry is on disk before the read.' );

		$this->object_cache->get( 'late', self::GROUP );

		self::assertFileDoesNotExist( $file, 'Reading the expired entry removes it.' );
	}


	public function test_get_false_stored_elsewhere_after_miss_reports_found(): void {
		$this->object_cache->get( 'late', self::GROUP );
		self::store_late_in_file( $this->object_cache, false, \time() + HOUR_IN_SECONDS );
		unset( $this->object_cache->cache[ $this->get_cache_key( 'late', self::GROUP ) ] );
		$this->object_cache->get( 'late', self::GROUP );

		$this->object_cache->get( 'late', self::GROUP, false, $found );

		$this->assertTrue( $found );
	}


	public function test_get_replaced_false_after_miss_reports_found(): void {
		$this->object_cache->get( 'late', self::GROUP );
		self::store_late_in_file( $this->object_cache, true, \time() + HOUR_IN_SECONDS );
		$this->object_cache->replace( 'late', false, self::GROUP );

		$value = $this->object_cache->get( 'late', self::GROUP, false, $found );

		$this->assertFalse( $value, 'The replaced `false` is returned.' );
		$this->assertTrue( $found, 'The replaced `false` is a hit, not a miss.' );
	}


	/**
	 * Write `late` straight to its cache file, bypassing this request's runtime cache.
	 */
	private static function store_late_in_file( \WP_Object_Cache $cache, string|bool $value, int $expires ): void {
		$store = PrivateAccess::in()->get_private_property( $cache, 'store' );
		self::assertInstanceOf( Locked_Store::class, $store );
		$store->set( $cache->key( 'late', self::GROUP ), $value, self::GROUP, $expires );
	}
}
