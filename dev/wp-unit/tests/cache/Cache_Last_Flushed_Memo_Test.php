<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\Groups;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Per-request memo of each group's `last_flushed` value, for every handler.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Last_Flushed_Memo_Test extends \Object_Cache_TestCase {
	private const string GROUP         = 'unit-tests';
	private const string RUNTIME_GROUP = 'unit-tests-runtime';
	private const string OTHER_GROUP   = 'unit-tests-other';
	private const string FLUSH_KEY     = Groups::FLUSH_KEY;


	public function test_key_keeps_last_flushed_changed_by_other_request(): void {
		$before = $this->object_cache->key( 'item', self::GROUP );
		self::other_request()->flush_group( self::GROUP );

		$after = $this->object_cache->key( 'item', self::GROUP );

		$this->assertSame( $before, $after );
	}


	public function test_flush_group_changes_later_keys_immediately(): void {
		$before = $this->object_cache->key( 'item', self::GROUP );

		$this->object_cache->flush_group( self::GROUP );

		$after = $this->object_cache->key( 'item', self::GROUP );
		$this->assertNotSame( $before, $after, 'The flushed group gets a new key.' );
		$this->assertSame( self::other_request()->key( 'item', self::GROUP ), $after, 'The new key matches the stored `last_flushed`.' );
	}


	public function test_flush_group_of_empty_group_changes_default_keys(): void {
		$before = $this->object_cache->key( 'item', \WP_Object_Cache::DEFAULT_GROUP );

		$this->object_cache->flush_group( '' );

		$this->assertNotSame( $before, $this->object_cache->key( 'item', \WP_Object_Cache::DEFAULT_GROUP ) );
	}


	public function test_flush_group_keeps_other_group_keys(): void {
		$before = $this->object_cache->key( 'item', self::OTHER_GROUP );

		$this->object_cache->flush_group( self::GROUP );

		$this->assertSame( $before, $this->object_cache->key( 'item', self::OTHER_GROUP ) );
	}


	public function test_flush_group_keeps_other_blog_keys(): void {
		$before = $this->object_cache->key( 'item', self::GROUP );
		$this->object_cache->switch_to_blog( 7 );

		$this->object_cache->flush_group( self::GROUP );

		$this->object_cache->switch_to_blog( get_current_blog_id() );
		$this->assertSame( $before, $this->object_cache->key( 'item', self::GROUP ) );
	}


	public function test_flush_runtime_reads_last_flushed_again(): void {
		$before = $this->object_cache->key( 'item', self::GROUP );
		$other = self::other_request();
		$other->flush_group( self::GROUP );

		$this->object_cache->flush_runtime();

		$after = $this->object_cache->key( 'item', self::GROUP );
		$this->assertNotSame( $before, $after, 'The memo was cleared.' );
		$this->assertSame( $other->key( 'item', self::GROUP ), $after, 'The stored `last_flushed` is read again.' );
	}


	public function test_flush_changes_later_keys(): void {
		$before = $this->object_cache->key( 'item', self::GROUP );

		$this->object_cache->flush();

		$after = $this->object_cache->key( 'item', self::GROUP );
		$this->assertNotSame( $before, $after, 'The memo was cleared.' );
		$this->assertSame( self::other_request()->key( 'item', self::GROUP ), $after, 'The new `last_flushed` is stored.' );
	}


	public function test_key_of_non_persistent_group_stores_nothing(): void {
		$this->object_cache->add_non_persistent_groups( self::RUNTIME_GROUP );

		$this->object_cache->key( 'item', self::RUNTIME_GROUP );

		self::other_request()->get( self::FLUSH_KEY, self::RUNTIME_GROUP, false, $found );
		$this->assertFalse( $found );
	}


	public function test_key_of_non_persistent_group_is_stable_within_request(): void {
		$this->object_cache->add_non_persistent_groups( self::RUNTIME_GROUP );
		$before = $this->object_cache->key( 'item', self::RUNTIME_GROUP );

		$after = $this->object_cache->key( 'item', self::RUNTIME_GROUP );

		$this->assertSame( $before, $after );
	}


	public function test_key_of_non_persistent_group_uses_last_flushed_set_in_request(): void {
		$this->object_cache->add_non_persistent_groups( self::RUNTIME_GROUP );
		$this->object_cache->set( self::FLUSH_KEY, '0.51700000000', self::RUNTIME_GROUP );

		$key = $this->object_cache->key( 'item', self::RUNTIME_GROUP );

		$this->assertSame( 'unit-tests-runtime:item:' . get_current_blog_id() . ':0.51700000000:' . WP_CACHE_KEY_SALT, $key );
	}


	public function test_flush_group_of_non_persistent_group_changes_later_keys(): void {
		$this->object_cache->add_non_persistent_groups( self::RUNTIME_GROUP );
		$before = $this->object_cache->key( 'item', self::RUNTIME_GROUP );

		$this->object_cache->flush_group( self::RUNTIME_GROUP );

		$this->assertNotSame( $before, $this->object_cache->key( 'item', self::RUNTIME_GROUP ) );
	}


	public function test_flush_runtime_changes_non_persistent_keys(): void {
		$this->object_cache->add_non_persistent_groups( self::RUNTIME_GROUP );
		$before = $this->object_cache->key( 'item', self::RUNTIME_GROUP );

		$this->object_cache->flush_runtime();

		$this->assertNotSame( $before, $this->object_cache->key( 'item', self::RUNTIME_GROUP ) );
	}


	public function test_flush_group_stores_last_flushed_without_whitespace(): void {
		$this->object_cache->flush_group( self::GROUP );

		$stored = self::other_request()->get( self::FLUSH_KEY, self::GROUP );

		self::assertIsString( $stored );
		self::assertDoesNotMatchRegularExpression( '/\s/', $stored );
	}


	public function test_first_use_stores_last_flushed_without_whitespace(): void {
		$this->object_cache->key( 'item', self::GROUP );

		$stored = self::other_request()->get( self::FLUSH_KEY, self::GROUP );

		self::assertIsString( $stored );
		self::assertDoesNotMatchRegularExpression( '/\s/', $stored );
	}


	/**
	 * Handler sharing the backend but not the memo.
	 */
	private static function other_request(): \WP_Object_Cache {
		return new \WP_Object_Cache();
	}
}
