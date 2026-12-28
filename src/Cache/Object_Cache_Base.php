<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * Shared implementation for every object cache handler.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 3.1.1
 */

/**
 * @phpstan-import-type STAT from Stats
 * @phpstan-import-type REPORT from Stats as STATS_REPORT
 */
abstract class Object_Cache_Base {
	public const DEFAULT_GROUP = 'default';

	/**
	 * Key used to store the last time a group was flushed.
	 */
	protected const string FLUSH_KEY = Groups::FLUSH_KEY;

	/**
	 * Whitespace not allowed in cache keys: the ASCII set `\s` matches.
	 */
	private const string WHITESPACE = " \t\n\v\f\r";

	/**
	 * Percent-encoding for whitespace, valid in file names and Memcached keys.
	 *
	 * Encoding `%` too keeps an id of `a%20b` apart from `a b`.
	 */
	private const array ENCODED = [
		'%'  => '%25',
		' '  => '%20',
		"\t" => '%09',
		"\n" => '%0A',
		"\v" => '%0B',
		"\f" => '%0C',
		"\r" => '%0D',
	];

	/**
	 * Default expiration when `0` is passed as items not
	 * needed for 7 or more days may free up memory for
	 * more frequent items.
	 */
	public int $default_expiration = DAY_IN_SECONDS * 7;

	/**
	 * Values read from the persistent cache, for Query Monitor.
	 */
	public int $cache_hits {
		get => $this->statistics->hits;
	}

	/**
	 * Values missing from the persistent cache, for Query Monitor.
	 */
	public int $cache_misses {
		get => $this->statistics->misses;
	}

	/**
	 * Count of how many times each operation was called, for Query Monitor.
	 *
	 * @phpstan-var array<STAT, int>
	 */
	public array $stats {
		get => $this->statistics->counts;
	}

	public string $global_prefix;

	/**
	 * Holds the cached data.
	 *
	 * @var array<string, mixed>
	 */
	public array $cache = [];

	/**
	 * Groups shared across all sites in a multisite installation.
	 *
	 * @var array<array-key, true>
	 */
	protected(set) array $global_groups = [];

	/**
	 * Groups which do not have a persistent cache.
	 *
	 * @var array<array-key, true>
	 */
	protected(set) array $no_cache_groups = [];

	/**
	 * Operation stats, recorded while `WP_DEBUG` is on.
	 */
	protected(set) Stats $statistics;

	/**
	 * Runtime cache keys holding a miss rather than a stored `false`.
	 *
	 * @var array<string, true>
	 */
	protected array $missing = [];

	/**
	 * `last_flushed` values by prefix.
	 *
	 * @var array<array-key, Groups>
	 */
	protected array $groups = [];

	/**
	 * This only differs if running a multi-site installations.
	 *
	 * @var string|int The sites current blog ID.
	 */
	protected string|int $blog_prefix;

	/**
	 * `WP_CACHE_KEY_SALT` without whitespace.
	 */
	private string $key_salt;


	/**
	 * Reset the class properties.
	 */
	public function __construct() {
		global $blog_id, $table_prefix;
		$this->global_prefix = ( is_multisite() || ( \defined( 'CUSTOM_USER_TABLE' ) && \defined( 'CUSTOM_USER_META_TABLE' ) ) ) ? 'global' : $table_prefix;
		$this->blog_prefix = is_multisite() ? $blog_id : $table_prefix;
		$this->key_salt = $this->strip_whitespace( WP_CACHE_KEY_SALT );
		$this->statistics = Stats::factory( \defined( 'WP_DEBUG' ) && WP_DEBUG );
	}


	abstract protected function get_cache_type(): string;


	abstract protected function convert_expire_time( int $seconds ): int;


	/**
	 * Read a persistent group's `last_flushed` value straight from the backend.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return string|false The stored value, or `false` when missing.
	 */
	abstract public function fetch_group_last_flushed( string $group ): string|false;


	/**
	 * Sets the data contents into the cache.
	 *
	 * @param int|string $id     - What to call the contents in the cache.
	 * @param mixed      $data   - The contents to store in the cache.
	 * @param string     $group  - Where to group the cache contents.
	 * @param int        $expire - When to expire the cache contents in seconds.
	 *
	 * @return bool
	 */
	abstract public function set( int|string $id, mixed $data, string $group = self::DEFAULT_GROUP, int $expire = 0 ): bool;


	/**
	 * Sets the list of global groups.
	 *
	 * @param string|string[] $groups List of groups that are global.
	 */
	final public function add_global_groups( string|array $groups ): void {
		$this->global_groups += \array_fill_keys( (array) $groups, true );
	}


	/**
	 * Adds a group or set of groups to list of non-persistent groups.
	 *
	 * @param string|string[] $groups A group, or an array of groups to add
	 */
	final public function add_non_persistent_groups( string|array $groups ): void {
		$this->no_cache_groups += \array_fill_keys( (array) $groups, true );
	}


	/**
	 * Remove a group or set of groups to list of non-persistent groups.
	 *
	 * @param string|string[] $groups A group, or an array of groups to remove
	 */
	final public function remove_non_persistent_groups( string|array $groups ): void {
		$this->no_cache_groups = \array_diff_key( $this->no_cache_groups, \array_flip( (array) $groups ) );
	}


	/**
	 * Whether a group only lasts for the current request.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return bool
	 */
	final public function is_non_persistent_group( string $group ): bool {
		return isset( $this->no_cache_groups[ $this->normalize_group( $group ) ] );
	}


	/**
	 * Gets a value specifically from the internal, run-time cache, not external.
	 *
	 * @param int|string|float $key   - What the contents in the cache are called.
	 * @param string           $group - Where the cache contents are grouped.
	 *
	 * @return bool|mixed Value on success, false on failure.
	 */
	final public function get_from_runtime_cache( int|string|float $key, string $group = self::DEFAULT_GROUP ): mixed {
		$key = $this->key( $key, $group );

		return $this->cache[ $key ] ?? false;
	}


	/**
	 * Works out a cache id based on a given id and group
	 *
	 * @param int|string|float $id    - What the contents in the cache are called.
	 * @param string           $group The group
	 *
	 * @return string Returns the calculated cache id
	 */
	final public function key( int|string|float $id, string $group = self::DEFAULT_GROUP ): string {
		$group = $this->normalize_group( $group );
		$name = "{$group}:{$id}";
		if ( \is_string( \strpbrk( $name, self::WHITESPACE . '%' ) ) ) {
			$name = \strtr( $name, self::ENCODED );
		}

		$prefix = $this->get_prefix( $group );
		// Don't flush the `last_changed` group.
		if ( static::FLUSH_KEY === $id ) {
			return "{$name}:{$prefix}:{$this->key_salt}";
		}

		return "{$name}:{$prefix}:{$this->get_groups( $prefix )->get_last_flushed( $group )}:{$this->key_salt}";
	}


	/**
	 * Flush all the key in a specified group.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return bool
	 */
	final public function flush_group( string $group = 'default' ): bool {
		$group = $this->normalize_group( $group );

		return $this->get_groups( $this->get_prefix( $group ) )->flush( $group );
	}


	/**
	 * Empty the runtime cache without touching the persistent cache.
	 *
	 * @return bool
	 */
	final public function flush_runtime(): bool {
		$this->cache = [];
		$this->missing = [];
		$this->groups = [];
		$this->statistics->reset();
		return true;
	}


	/**
	 * Store a value in the runtime cache.
	 *
	 * @param string $key   - Built cache key.
	 * @param mixed  $value - Value to store.
	 */
	final protected function store_runtime( string $key, mixed $value ): void {
		$this->cache[ $key ] = $value;
		unset( $this->missing[ $key ] );
	}


	/**
	 * Store a persistent cache miss in the runtime cache.
	 *
	 * @param string $key - Built cache key.
	 */
	final protected function store_runtime_miss( string $key ): void {
		$this->cache[ $key ] = false;
		$this->missing[ $key ] = true;
	}


	/**
	 * Prefix keeping blog specific groups apart.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return string|int
	 */
	final public function get_prefix( string $group ): string|int {
		$group = $this->normalize_group( $group );
		if ( isset( $this->global_groups[ $group ] ) ) {
			return $this->global_prefix;
		}
		return $this->blog_prefix;
	}


	/**
	 * Groups flushing support for this prefix.
	 *
	 * @param string|int $prefix - Prefix shared by the groups.
	 *
	 * @return Groups
	 */
	private function get_groups( string|int $prefix ): Groups {
		$this->groups[ $prefix ] ??= Groups::factory( $this, $prefix );
		return $this->groups[ $prefix ];
	}


	/**
	 * The empty group is the default group.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return string
	 */
	private function normalize_group( string $group ): string {
		return '' === $group ? self::DEFAULT_GROUP : $group;
	}


	/**
	 * Remove every whitespace character from a generated part of a cache key.
	 *
	 * @param string $value - Part of a cache key.
	 *
	 * @return string
	 */
	final public function strip_whitespace( string $value ): string {
		return \str_replace( \str_split( self::WHITESPACE ), '', $value );
	}


	/**
	 * Switch the internal blog id.
	 *
	 * This changes the blog id used to create keys in blog specific groups.
	 *
	 * @param int|string $blog_id Blog id.
	 */
	final public function switch_to_blog( int|string $blog_id ): void {
		global $table_prefix;
		$blog_id = (int) $blog_id;
		$this->blog_prefix = ( is_multisite() ? $blog_id : $table_prefix );
	}


	/**
	 * Get full stats containing all operations.
	 *
	 * Used by Query Monitor within the debugging plugin.
	 *
	 * @phpstan-return STATS_REPORT
	 */
	final public function get_stats(): array {
		return $this->statistics->get_report();
	}


	/**
	 * Singleton. Return instance of WP_Object_Cache.
	 *
	 * @return \WP_Object_Cache
	 */
	final public static function instance(): \WP_Object_Cache {
		global $wp_object_cache;

		if ( null === $wp_object_cache ) {
			$wp_object_cache = new \WP_Object_Cache();
		}

		return $wp_object_cache;
	}
}
