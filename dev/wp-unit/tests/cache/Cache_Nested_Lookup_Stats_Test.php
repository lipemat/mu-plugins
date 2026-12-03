<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\Groups;
use Lipe\Mu\Cache\Stats;
use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * `last_flushed` lookups through the public `get()` counted in the object cache stats, for every handler.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Nested_Lookup_Stats_Test extends \Object_Cache_TestCase {
	private const string GROUP       = 'unit-tests';
	private const string OTHER_GROUP = 'unit-tests-other';
	private const string FLUSH_KEY   = Groups::FLUSH_KEY;


	public function test_key_skips_nested_last_flushed_lookup(): void {
		$this->object_cache->key( 'first', self::GROUP );
		$this->object_cache->key( 'second', self::GROUP );
		$this->object_cache->key( 'item', self::OTHER_GROUP );

		$this->assertSame( 0, $this->nested_lookups() );
	}


	public function test_key_of_flush_key_skips_nested_lookup_count(): void {
		$this->object_cache->key( self::FLUSH_KEY, self::GROUP );

		$this->assertSame( 0, $this->nested_lookups() );
	}


	public function test_get_of_flush_key_counts_nested_lookup(): void {
		$this->object_cache->get( self::FLUSH_KEY, self::GROUP );

		$this->assertSame( 1, $this->nested_lookups() );
	}


	public function test_get_of_other_key_skips_nested_lookup_count(): void {
		$this->object_cache->get( 'item', self::GROUP );

		$this->assertSame( 0, $this->nested_lookups() );
	}


	public function test_get_of_flush_key_without_wp_debug_skips_nested_lookup_count(): void {
		// The same call counts with `WP_DEBUG` on; see `test_get_of_flush_key_counts_nested_lookup`.
		PrivateAccess::in()->set_private_property( $this->object_cache, 'statistics', Stats::factory( false ) );

		$this->object_cache->get( self::FLUSH_KEY, self::GROUP );

		$this->assertSame( 0, $this->nested_lookups() );
	}


	private function nested_lookups(): int {
		return $this->object_cache->get_stats()['operation_counts']['nested_last_flushed'];
	}
}
