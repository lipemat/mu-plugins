<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * One batched read of every known `last_flushed` key per cache prefix.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Last_Flushed_Preload_Memcached_Test extends \Object_Cache_TestCase {
	private const string GLOBAL_GROUP       = 'unit-tests-global';
	private const string OTHER_GLOBAL_GROUP = 'unit-tests-global-other';
	private const string UNLISTED_GROUP     = 'unit-tests';
	private const string FLUSH_KEY          = 'last_flushed';
	private const string STORED_FLUSH       = '0.5 1700000000';
	private const string STRIPPED_FLUSH     = '0.51700000000';


	public function set_up(): void {
		parent::set_up();
		if ( \method_exists( $this->object_cache, 'is_opcache_enabled' ) ) {
			$this->markTestSkipped( 'Memcached handler only.' );
		}
	}


	public function test_blog_groups_share_one_get_multi(): void {
		$this->object_cache->key( 'item', 'posts' );
		$this->object_cache->key( 'item', 'options' );
		$this->object_cache->key( 'item', 'post_meta' );

		$this->assertSame( 1, $this->counter( 'backend_get_multi' ), 'One batched read for the blog prefix.' );
		$this->assertSame( 0, $this->counter( 'backend_get' ), 'No single reads.' );
	}


	public function test_global_groups_share_one_get_multi(): void {
		$this->object_cache->add_global_groups( [ self::GLOBAL_GROUP, self::OTHER_GLOBAL_GROUP ] );

		$this->object_cache->key( 'item', self::GLOBAL_GROUP );
		$this->object_cache->key( 'item', self::OTHER_GLOBAL_GROUP );

		$this->assertSame( 1, $this->counter( 'backend_get_multi' ), 'One batched read for the global prefix.' );
		$this->assertSame( 0, $this->counter( 'backend_get' ), 'No single reads.' );
	}


	public function test_blog_and_global_prefixes_each_get_one_get_multi(): void {
		$this->object_cache->add_global_groups( self::GLOBAL_GROUP );

		$this->object_cache->key( 'item', 'posts' );
		$this->object_cache->key( 'item', self::GLOBAL_GROUP );
		$this->object_cache->key( 'item', 'options' );

		$this->assertSame( 2, $this->counter( 'backend_get_multi' ) );
	}


	public function test_preloaded_blog_value_builds_key(): void {
		self::other_request()->set( self::FLUSH_KEY, self::STORED_FLUSH, 'posts' );

		$key = $this->object_cache->key( 'item', 'posts' );

		$this->assertSame( 'posts:item:' . get_current_blog_id() . ':' . self::STRIPPED_FLUSH . ':' . WP_CACHE_KEY_SALT, $key );
	}


	public function test_preloaded_global_value_builds_key(): void {
		$other = self::other_request();
		$other->add_global_groups( self::GLOBAL_GROUP );
		$other->set( self::FLUSH_KEY, self::STORED_FLUSH, self::GLOBAL_GROUP );
		$this->object_cache->add_global_groups( self::GLOBAL_GROUP );

		$key = $this->object_cache->key( 'item', self::GLOBAL_GROUP );

		$this->assertSame( self::GLOBAL_GROUP . ':item:global:' . self::STRIPPED_FLUSH . ':' . WP_CACHE_KEY_SALT, $key );
	}


	public function test_switch_to_new_blog_preloads_its_prefix(): void {
		$this->object_cache->key( 'item', 'posts' );

		$this->object_cache->switch_to_blog( 7 );
		$this->object_cache->key( 'item', 'posts' );
		$this->object_cache->key( 'item', 'options' );

		$this->assertSame( 2, $this->counter( 'backend_get_multi' ), 'One batched read per blog.' );
		$this->assertSame( 0, $this->counter( 'backend_get' ), 'No single reads.' );
	}


	public function test_switch_back_to_preloaded_blog_skips_preload(): void {
		$this->object_cache->key( 'item', 'posts' );
		$this->object_cache->switch_to_blog( 7 );
		$this->object_cache->key( 'item', 'posts' );

		$this->object_cache->switch_to_blog( get_current_blog_id() );
		$this->object_cache->key( 'item', 'options' );

		$this->assertSame( 2, $this->counter( 'backend_get_multi' ) );
	}


	public function test_unlisted_group_falls_back_to_one_get(): void {
		$this->object_cache->key( 'item', self::UNLISTED_GROUP );
		$this->object_cache->key( 'other', self::UNLISTED_GROUP );

		$this->assertSame( 1, $this->counter( 'backend_get' ) );
	}


	public function test_unlisted_group_uses_stored_value(): void {
		self::other_request()->set( self::FLUSH_KEY, self::STORED_FLUSH, self::UNLISTED_GROUP );

		$key = $this->object_cache->key( 'item', self::UNLISTED_GROUP );

		$this->assertSame( self::UNLISTED_GROUP . ':item:' . get_current_blog_id() . ':' . self::STRIPPED_FLUSH . ':' . WP_CACHE_KEY_SALT, $key );
	}


	public function test_non_persistent_listed_group_ignores_stored_value(): void {
		self::other_request()->set( self::FLUSH_KEY, self::STORED_FLUSH, 'posts' );
		$this->object_cache->add_non_persistent_groups( 'posts' );

		$key = $this->object_cache->key( 'item', 'posts' );

		$this->assertStringNotContainsString( self::STRIPPED_FLUSH, $key );
	}


	public function test_non_persistent_global_group_ignores_stored_value(): void {
		$other = self::other_request();
		$other->add_global_groups( self::GLOBAL_GROUP );
		$other->set( self::FLUSH_KEY, self::STORED_FLUSH, self::GLOBAL_GROUP );
		$this->object_cache->add_global_groups( self::GLOBAL_GROUP );
		$this->object_cache->add_non_persistent_groups( self::GLOBAL_GROUP );

		$key = $this->object_cache->key( 'item', self::GLOBAL_GROUP );

		$this->assertStringNotContainsString( self::STRIPPED_FLUSH, $key );
	}


	public function test_only_non_persistent_groups_skip_get_multi(): void {
		$this->object_cache->add_global_groups( self::GLOBAL_GROUP );
		$this->object_cache->add_non_persistent_groups( self::GLOBAL_GROUP );

		$this->object_cache->key( 'item', self::GLOBAL_GROUP );

		$this->assertSame( 0, $this->counter( 'backend_get_multi' ) );
	}


	public function test_preload_miss_writes_only_used_group(): void {
		$this->object_cache->key( 'item', 'options' );

		$this->assertSame( 1, $this->counter( 'backend_set' ), 'Only `options` is written.' );
		$this->assertFalse( self::stored_flush( 'posts' ), 'The unused group stays absent.' );
	}


	public function test_first_use_after_preload_miss_writes_last_flushed(): void {
		$key = $this->object_cache->key( 'item', 'options' );

		$this->assertSame( 'options:item:' . get_current_blog_id() . ':' . self::stored_flush( 'options' ) . ':' . WP_CACHE_KEY_SALT, $key );
	}


	public function test_first_use_after_preload_miss_skips_single_get(): void {
		$this->object_cache->key( 'item', 'options' );

		$this->assertSame( 0, $this->counter( 'backend_get' ) );
	}


	public function test_flush_runtime_preloads_again(): void {
		$this->object_cache->key( 'item', 'posts' );
		$this->object_cache->flush_runtime();

		$this->object_cache->key( 'item', 'posts' );

		$this->assertSame( 1, $this->counter( 'backend_get_multi' ), '`flush_runtime()` resets the stats too, so only the second preload counts.' );
	}


	public function test_flush_runtime_reads_value_stored_since_preload(): void {
		$this->object_cache->key( 'item', 'posts' );
		self::other_request()->set( self::FLUSH_KEY, self::STORED_FLUSH, 'posts' );
		$this->object_cache->flush_runtime();

		$key = $this->object_cache->key( 'item', 'posts' );

		$this->assertSame( 'posts:item:' . get_current_blog_id() . ':' . self::STRIPPED_FLUSH . ':' . WP_CACHE_KEY_SALT, $key );
	}


	public function test_flush_group_after_preload_miss_changes_key(): void {
		$before = $this->object_cache->key( 'item', 'options' );

		$this->object_cache->flush_group( 'posts' );
		$this->object_cache->flush_group( 'options' );
		$after = $this->object_cache->key( 'item', 'options' );
		$posts_key = $this->object_cache->key( 'item', 'posts' );

		$this->assertNotSame( $before, $after, 'The used group gets a new key.' );
		$this->assertSame( 'posts:item:' . get_current_blog_id() . ':' . self::stored_flush( 'posts' ) . ':' . WP_CACHE_KEY_SALT, $posts_key, 'The unused group takes its new stored value.' );
	}


	public function test_flush_group_after_preload_miss_reads_stored_value_without_runtime_cache(): void {
		$this->object_cache->key( 'item', 'options' );
		$this->object_cache->flush_group( 'posts' );
		$this->object_cache->cache = [];
		$stored = self::stored_flush( 'posts' );

		$key = $this->object_cache->key( 'item', 'posts' );

		$this->assertSame( 'posts:item:' . get_current_blog_id() . ':' . $stored . ':' . WP_CACHE_KEY_SALT, $key );
	}


	private function counter( string $name ): int {
		return $this->object_cache->get_stats()['operation_counts'][ $name ];
	}


	/**
	 * Whitespace-free `last_flushed` value in the backend, as another request reads it.
	 */
	private static function stored_flush( string $group ): string|false {
		$value = self::other_request()->get( self::FLUSH_KEY, $group );
		return \is_string( $value ) ? \str_replace( ' ', '', $value ) : false;
	}


	/**
	 * Handler sharing the backend but not the memo.
	 */
	private static function other_request(): \WP_Object_Cache {
		return new \WP_Object_Cache();
	}
}
