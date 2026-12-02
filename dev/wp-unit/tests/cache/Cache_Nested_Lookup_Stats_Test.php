<?php
declare( strict_types=1 );

use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Nested `last_flushed` lookups counted in the object cache stats, for every handler.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Nested_Lookup_Stats_Test extends \Object_Cache_TestCase {
	private const string GROUP = 'unit-tests';


	public function test_key_counts_nested_last_flushed_lookup(): void {
		$before = $this->nested_lookups();

		$this->object_cache->key( 'item', self::GROUP );

		$this->assertSame( $before + 1, $this->nested_lookups() );
	}


	public function test_key_of_flush_key_skips_nested_lookup_count(): void {
		$before = $this->nested_lookups();

		$this->object_cache->key( 'last_flushed', self::GROUP );

		$this->assertSame( $before, $this->nested_lookups() );
	}


	public function test_key_without_wp_debug_skips_nested_lookup_count(): void {
		// The same call counts with `WP_DEBUG` on; see `test_key_counts_nested_last_flushed_lookup`.
		PrivateAccess::in()->set_private_property( $this->object_cache, 'wp_debug', false );

		$this->object_cache->key( 'item', self::GROUP );

		$this->assertSame( 0, $this->nested_lookups() );
	}


	private function nested_lookups(): int {
		return $this->object_cache->get_stats()['operation_counts']['nested_last_flushed'];
	}
}
