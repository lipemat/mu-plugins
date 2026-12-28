<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * Every cache operation, shared by the handlers which each pick a `Store`.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 4.1.0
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
	 * Spaces and control characters, which Memcached keys cannot hold.
	 *
	 * Matching `%` too keeps an id of `a%20b` apart from `a b`.
	 */
	private const string ENCODED = '/[\x00-\x20\x7F%]/';

	/**
	 * The characters `ENCODED` matches, which are faster to look for than to replace.
	 */
	private const string ENCODED_CHARACTERS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x20\x7F%";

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
	 * Holds the values kept beyond the current request.
	 */
	protected Store $store;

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


	/**
	 * Stores treat expiration times over 30 days as Unix Time. Because of this, if
	 * a user tries to set cache with an expiration to over 30 days, we need to convert it.
	 *
	 * @param int $seconds - Time to expire in seconds.
	 *
	 * @return int
	 */
	final protected function convert_expire_time( int $seconds ): int {
		$expire = ( 0 === $seconds ) ? $this->default_expiration : $seconds;
		if ( $expire > 30 * DAY_IN_SECONDS ) {
			$expire = \time() + $expire;
		}
		return $expire;
	}


	/**
	 * Whether the runtime cache holds a value, including a stored `false` or `null`.
	 *
	 * @param string $key - Built cache key.
	 *
	 * @return bool
	 */
	private function is_in_runtime( string $key ): bool {
		return \array_key_exists( $key, $this->cache ) && ! isset( $this->missing[ $key ] );
	}


	/**
	 * Whether the runtime cache answers a read, including with a recorded miss.
	 *
	 * @param string $key   - Built cache key.
	 * @param string $group - Where the cache contents are grouped.
	 * @param bool   $force - Force pulling from the store.
	 *
	 * @return bool
	 */
	private function is_read_from_runtime( string $key, string $group, bool $force ): bool {
		// Most reads end here, so the group is only checked when it matters.
		if ( ! $force && isset( $this->cache[ $key ] ) ) {
			return true;
		}
		return \array_key_exists( $key, $this->cache ) && $this->is_non_persistent_group( $group );
	}


	/**
	 * Read a runtime value as the number Memcached would count from.
	 *
	 * @param string $key - Built cache key.
	 *
	 * @return int|null `null` when the value cannot be counted.
	 */
	private function get_runtime_count( string $key ): ?int {
		$value = $this->cache[ $key ] ?? false;
		$rules = Memcached_Requirements::factory();
		return \is_scalar( $value ) ? $rules->get_count( $rules->get_payload( $value ) ) : null;
	}


	/**
	 * Read a persistent group's `last_flushed` value straight from the store.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return string|false The stored value, or `false` when missing.
	 */
	final public function fetch_group_last_flushed( string $group ): string|false {
		$key = $this->key( self::FLUSH_KEY, $group );
		$this->statistics->timer_start();
		$value = $this->store->get( $key, $group );
		$this->statistics->timer_stop();
		$this->statistics->increment( Stats::COUNTER_GET );

		return \is_string( $value ) ? $value : false;
	}


	/**
	 * Read several groups' `last_flushed` values with one round trip per bucket.
	 *
	 * @param string[] $groups - Persistent groups sharing the current prefix.
	 *
	 * @return array<array-key, string|false> Value by group, `false` when missing.
	 */
	final public function fetch_group_last_flushed_multiple( array $groups ): array {
		$buckets = [];
		foreach ( $groups as $group ) {
			$buckets[ $this->store->get_bucket( $group ) ][ $this->key( self::FLUSH_KEY, $group ) ] = $group;
		}

		$values = [];
		foreach ( $buckets as $groups_by_key ) {
			$this->statistics->timer_start();
			$results = $this->store->get_multiple( \array_keys( $groups_by_key ), \array_first( $groups_by_key ) );
			$this->statistics->timer_stop();
			$this->statistics->increment( Stats::COUNTER_GET_MULTI );
			if ( \is_array( $results ) ) {
				foreach ( $groups_by_key as $key => $group ) {
					$values[ $group ] = \is_string( $results[ $key ] ?? null ) ? $results[ $key ] : false;
				}
			}
		}
		return $values;
	}


	/**
	 * Adds data to the cache, if the cache id does not already exist.
	 *
	 * @param int|string $id     - What the contents in the cache are called.
	 * @param mixed      $data   The data to add to the cache store.
	 * @param string     $group  The group to add the cache to.
	 * @param int        $expire When the cache data should be expired.
	 *
	 * @return bool False if cache id and group already exist, true on success
	 */
	final public function add( int|string $id, mixed $data, string $group = self::DEFAULT_GROUP, int $expire = 0 ): bool {
		if ( wp_suspend_cache_addition() ) {
			return false;
		}
		$key = $this->key( $id, $group );

		if ( \is_object( $data ) ) {
			$data = clone $data;
		}

		if ( $this->is_non_persistent_group( $group ) ) {
			if ( $this->is_in_runtime( $key ) ) {
				return false;
			}
			$this->store_runtime( $key, $data );

			return true;
		}

		if ( isset( $this->cache[ $key ] ) && false !== $this->cache[ $key ] ) {
			return false;
		}

		$this->statistics->timer_start();
		$result = $this->store->add( $key, $data, $group, $this->convert_expire_time( $expire ) );
		$elapsed = $this->statistics->timer_stop();

		if ( true === $result ) {
			$this->statistics->record( Stats::STAT_ADD, $group, $id, $elapsed, $data );
			$this->store_runtime( $key, $data );
		}

		return $result;
	}


	/**
	 * Stores cannot increment a missing key, so it is added at 0 when
	 * incrementing fails. Adding does nothing to an existing key.
	 *
	 * @param int|string $id     - What the contents in the cache are called.
	 * @param int        $offset - Count to increment.
	 * @param string     $group  - Where the cache contents are grouped.
	 *
	 * @return int|false The new value, or `false` when the stored value is not a number.
	 */
	final public function incr( int|string $id, int $offset = 1, string $group = self::DEFAULT_GROUP ): int|false {
		$key = $this->key( $id, $group );
		if ( $this->is_non_persistent_group( $group ) ) {
			return $this->incr_runtime( $key, $offset );
		}

		$this->statistics->timer_start();
		$value = $this->store->increment( $key, $offset, $group );
		// A negative offset is always refused, so trying again would only repeat the warning.
		if ( false === $value && $this->store->add( $key, 0, $group ) ) {
			$value = $offset >= 0 ? $this->store->increment( $key, $offset, $group ) : false;
		}
		$this->statistics->record( Stats::STAT_INCR, $group, $id, $this->statistics->timer_stop() );
		if ( \is_int( $value ) ) {
			$this->store_runtime( $key, $value );
		}

		return $value;
	}


	/**
	 * The returned value will never be lower than 0.
	 *
	 * @param int|string $id     - What the contents in the cache are called.
	 * @param int        $offset - Count to decrement.
	 * @param string     $group  - Where the cache contents are grouped.
	 *
	 * @return int|false The new value, or `false` when the key is missing or not a number.
	 */
	final public function decr( int|string $id, int $offset = 1, string $group = self::DEFAULT_GROUP ): int|false {
		$key = $this->key( $id, $group );
		if ( $this->is_non_persistent_group( $group ) ) {
			return $this->decr_runtime( $key, $offset );
		}

		$this->statistics->timer_start();
		$value = $this->store->decrement( $key, $offset, $group );
		$this->statistics->record( Stats::STAT_DECR, $group, $id, $this->statistics->timer_stop() );
		if ( \is_int( $value ) ) {
			$this->store_runtime( $key, $value );
		}

		return $value;
	}


	/**
	 * Increment a value of a non-persistent group.
	 *
	 * @param string $key    - Built cache key.
	 * @param int    $offset - Count to increment.
	 *
	 * @return int|false
	 */
	private function incr_runtime( string $key, int $offset ): int|false {
		if ( ! $this->is_in_runtime( $key ) ) {
			$this->store_runtime( $key, 0 );
		}
		$count = $this->get_runtime_count( $key );
		if ( \is_int( $count ) && $offset >= 0 ) {
			$count = Memcached_Requirements::factory()->increment( $count, $offset );
			$this->store_runtime( $key, $count );

			return $count;
		}

		return false;
	}


	/**
	 * Decrement a value of a non-persistent group.
	 *
	 * @param string $key    - Built cache key.
	 * @param int    $offset - Count to decrement.
	 *
	 * @return int|false
	 */
	private function decr_runtime( string $key, int $offset ): int|false {
		$count = $this->get_runtime_count( $key );
		if ( \is_int( $count ) && $offset >= 0 ) {
			$count = Memcached_Requirements::factory()->decrement( $count, $offset );
			$this->store_runtime( $key, $count );

			return $count;
		}

		return false;
	}


	/**
	 * Remove the contents of the cache key in the group
	 *
	 * If the cache key does not exist in the group, then nothing will happen.
	 *
	 * @param int|string $id    - What the contents in the cache are called.
	 * @param string     $group - Where the cache contents are grouped.
	 *
	 * @return bool False if the contents weren't deleted and true on success.
	 */
	final public function delete( int|string $id, string $group = self::DEFAULT_GROUP ): bool {
		$key = $this->key( $id, $group );
		$was_in_runtime = $this->is_in_runtime( $key );
		unset( $this->cache[ $key ] );
		if ( $this->is_non_persistent_group( $group ) ) {
			return $was_in_runtime;
		}

		$this->statistics->timer_start();
		$result = $this->store->delete( $key, $group );
		$this->statistics->record( Stats::STAT_DELETE, $group, $id, $this->statistics->timer_stop() );

		return $result;
	}


	/**
	 * Flush the runtime cache and every bucket of the store.
	 *
	 * @return bool
	 */
	final public function flush(): bool {
		$this->flush_runtime();
		return $this->store->flush();
	}


	/**
	 * Close the store's connections.
	 */
	final public function close(): bool {
		return $this->store->close();
	}


	/**
	 * Retrieves the cache contents, if it exists
	 *
	 * The contents will be first attempted to be retrieved by searching by the
	 * id in the cache id. If the cache is hit (found) then the contents
	 * are returned.
	 *
	 * On failure, the number of cache misses will be incremented.
	 *
	 * @param-out bool   $found
	 *
	 * @param int|string $id    - What the contents in the cache are called.
	 * @param string     $group - Where the cache contents are grouped.
	 * @param bool       $force - Force pulling from the store instead of this class' `cache` property.
	 * @param null|bool  $found - Set to true/false if we have a cached value
	 *
	 * @return bool|mixed False on failure to retrieve contents, or the cache contents on found
	 */
	final public function get( int|string $id, string $group = self::DEFAULT_GROUP, bool $force = false, ?bool &$found = null ): mixed {
		if ( self::FLUSH_KEY === $id ) {
			$this->statistics->increment( Stats::COUNTER_NESTED_LAST_FLUSHED );
		}
		$key = $this->key( $id, $group );
		$value = false;
		$found = false;

		if ( $this->is_read_from_runtime( $key, $group, $force ) ) {
			if ( \is_object( $this->cache[ $key ] ) ) {
				$value = clone $this->cache[ $key ];
			} else {
				$value = $this->cache[ $key ];
			}
			$found = false !== $value || ! isset( $this->missing[ $key ] );
			$this->statistics->record( Stats::STAT_GET, $group, $id );
		} elseif ( $this->is_non_persistent_group( $group ) ) {
			$this->store_runtime_miss( $key );
		} else {
			$this->statistics->timer_start();
			$value = $this->store->get( $key, $group, $found );
			$elapsed = $this->statistics->timer_stop();
			$this->statistics->increment( Stats::COUNTER_GET );
			if ( $found ) {
				$this->store_runtime( $key, \is_object( $value ) ? clone $value : $value );
				$this->statistics->record( Stats::STAT_EXTERNAL, $group, $id, $elapsed, $value );
			} else {
				$this->store_runtime_miss( $key );
				$this->statistics->record( Stats::STAT_MISS, $group, $id, $elapsed );
			}
		}

		return $value;
	}


	/**
	 * Deletes multiple values from the cache in one call.
	 *
	 * @param array<int|string> $keys  Array of keys under which the cache contents are stored.
	 * @param string            $group Where the cache contents are grouped.
	 *
	 * @return array<int|string, bool>
	 */
	final public function delete_multiple( array $keys, string $group = self::DEFAULT_GROUP ): array {
		$keys = \array_unique( $keys );
		$return = [];
		$keys_to_delete = [];
		$is_runtime_only = $this->is_non_persistent_group( $group );
		foreach ( $keys as $id ) {
			$cache_key = $this->key( $id, $group );
			$return[ $cache_key ] = $is_runtime_only && $this->is_in_runtime( $cache_key );
			unset( $this->cache[ $cache_key ] );
			if ( $is_runtime_only ) {
				continue;
			}
			$keys_to_delete[ $cache_key ] = $id;
		}

		$elapsed = 0;
		if ( \count( $keys_to_delete ) > 0 ) {
			$this->statistics->timer_start();
			$results = $this->store->delete_multiple( \array_keys( $keys_to_delete ), $group );
			$elapsed = $this->statistics->timer_stop();
			$return = \array_merge( $return, $results );
			foreach ( \array_keys( $results ) as $key ) {
				if ( isset( $keys_to_delete[ $key ] ) ) {
					$this->statistics->record( Stats::STAT_DELETE, $group, $keys_to_delete[ $key ] );
				}
			}
		}

		$this->statistics->record( Stats::STAT_DELETE_MULTI, $group, \implode( ', ', $keys ), $elapsed );

		return \array_combine( $keys, \array_values( $return ) );
	}


	/**
	 * Retrieve multiple values at once.
	 * Faster than retrieving individual values.
	 *
	 * @param array<int|string> $keys  - Array of keys to retrieve.
	 * @param string            $group - Where the cache contents are grouped
	 *
	 * @param bool              $force - Force pulling from the external cache instead of the cache property.
	 *
	 * @return array<int|string, false|mixed> Value for each key if found, false if not.
	 */
	final public function get_multiple( array $keys, string $group = self::DEFAULT_GROUP, bool $force = false ): array {
		$keys = \array_unique( $keys );
		$return = [];
		$keys_to_get = [];
		foreach ( $keys as $id ) {
			$key = $this->key( $id, $group );
			if ( $this->is_read_from_runtime( $key, $group, $force ) ) {
				if ( \is_object( $this->cache[ $key ] ) ) {
					$return[ $key ] = clone $this->cache[ $key ];
				} else {
					$return[ $key ] = $this->cache[ $key ];
				}
				$this->statistics->record( Stats::STAT_GET, $group, $id );
				continue;
			}
			$return[ $key ] = false;
			if ( $this->is_non_persistent_group( $group ) ) {
				$this->store_runtime_miss( $key );
				continue;
			}
			$keys_to_get[ $key ] = $id;
		}

		if ( \count( $keys_to_get ) > 0 ) {
			$this->statistics->timer_start();
			$results = $this->store->get_multiple( \array_keys( $keys_to_get ), $group );
			$elapsed = $this->statistics->timer_stop();
			$this->statistics->increment( Stats::COUNTER_GET_MULTI );
			foreach ( $keys_to_get as $key => $id ) {
				if ( \is_array( $results ) && \array_key_exists( $key, $results ) ) {
					$this->statistics->record( Stats::STAT_EXTERNAL, $group, $id );
					$this->store_runtime( $key, \is_object( $results[ $key ] ) ? clone $results[ $key ] : $results[ $key ] );
					$return[ $key ] = $results[ $key ];
				} else {
					$this->statistics->record( Stats::STAT_MISS, $group, $id );
					$this->store_runtime_miss( $key );
				}
			}
			$fetched = \array_intersect_key( $return, $keys_to_get );
			$this->statistics->record( Stats::STAT_GET_MULTI, $group, \implode( ', ', $keys ), $elapsed, $fetched );
		} else {
			$this->statistics->record( Stats::STAT_GET_MULTI, $group, \implode( ', ', $keys ) );
		}

		return \array_combine( $keys, \array_values( $return ) );
	}


	/**
	 * Set multiple values at once.
	 * Faster than setting individual values.
	 *
	 * @param array<int|string, mixed> $data   - Array of keys to set.
	 * @param string                   $group  - Where the cache contents are grouped.
	 * @param int                      $expire - When to expire the cache contents in seconds.
	 *
	 * @return array<bool> - Array of keys and their status.
	 */
	final public function set_multiple( array $data, string $group = self::DEFAULT_GROUP, int $expire = 0 ): array {
		$sets = [];

		foreach ( $data as $id => $item ) {
			$key = $this->key( $id, $group );
			if ( \is_object( $item ) ) {
				$item = clone $item;
			}
			$this->store_runtime( $key, $item );
			if ( $this->is_non_persistent_group( $group ) ) {
				continue;
			}
			$sets[ $key ] = $item;
			$this->statistics->record( Stats::STAT_SET, $group, $id );
		}

		$result = $this->is_non_persistent_group( $group );
		if ( \count( $sets ) > 0 ) {
			$this->statistics->timer_start();
			$result = $this->store->set_multiple( $sets, $group, $this->convert_expire_time( $expire ) );
			$this->statistics->record( Stats::STAT_SET_MULTI, $group, \implode( ', ', \array_keys( $data ) ), $this->statistics->timer_stop(), $data );
		}
		return \array_fill_keys( \array_keys( $data ), $result );
	}


	/**
	 * Replace the contents in the cache, if contents already exist.
	 *
	 * @param int|string $id     - What to call the contents in the cache.
	 * @param mixed      $data   - The contents to store in the cache.
	 * @param string     $group  - Where to group the cache contents.
	 * @param int        $expire - When to expire the cache contents in seconds.
	 *
	 * @return bool False if not exists, true if contents were replaced.
	 */
	final public function replace( int|string $id, mixed $data, string $group = self::DEFAULT_GROUP, int $expire = 0 ): bool {
		$key = $this->key( $id, $group );

		if ( \is_object( $data ) ) {
			$data = clone $data;
		}

		if ( $this->is_non_persistent_group( $group ) ) {
			if ( ! $this->is_in_runtime( $key ) ) {
				return false;
			}
			$this->store_runtime( $key, $data );

			return true;
		}

		$this->statistics->timer_start();
		$result = $this->store->replace( $key, $data, $group, $this->convert_expire_time( $expire ) );
		$this->statistics->record( Stats::STAT_REPLACE, $group, $id, $this->statistics->timer_stop(), $data );
		if ( true === $result ) {
			$this->store_runtime( $key, $data );
		}

		return $result;
	}


	/**
	 * Sets the data contents into the cache
	 *
	 * @param int|string $id     What to call the contents in the cache
	 * @param mixed      $data   The contents to store in the cache
	 * @param string     $group  Where to group the cache contents
	 * @param int        $expire When to expire the cache contents in seconds.
	 *
	 * @return bool True if cache set successfully else false
	 */
	final public function set( int|string $id, mixed $data, string $group = self::DEFAULT_GROUP, int $expire = 0 ): bool {
		$key = $this->key( $id, $group );
		if ( \is_object( $data ) ) {
			$data = clone $data;
		}

		$this->store_runtime( $key, $data );

		if ( $this->is_non_persistent_group( $group ) ) {
			return true;
		}

		$this->statistics->timer_start();
		$result = $this->store->set( $key, $data, $group, $this->convert_expire_time( $expire ) );
		$elapsed = $this->statistics->timer_stop();
		$this->statistics->increment( Stats::COUNTER_SET );

		if ( true === $result ) {
			$this->statistics->record( Stats::STAT_SET, $group, $id, $elapsed, $data );
		}

		return $result;
	}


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
		if ( \is_string( \strpbrk( $name, self::ENCODED_CHARACTERS ) ) ) {
			$name = \preg_replace_callback( self::ENCODED, fn( array $matches ) => \rawurlencode( $matches[0] ), $name );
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
		$groups = $this->get_groups( $this->get_prefix( $group ) );
		$flush = fn() => $groups->flush( $group );
		if ( $this->is_non_persistent_group( $group ) ) {
			return $flush();
		}

		return $this->store->flush_group( $group, $flush );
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
