<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * Every cache operation of a handler which keeps its values in a `Store`.
 *
 * A trait because `object-cache/opcache.php` extends `Object_Cache_Base`
 * with its own operations instead of a `Store`. Will be folded into Object_Cache_Base
 * once opcache.php is converted to use a `Store`.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 2.1.0
 *
 * @phpstan-require-extends Object_Cache_Base
 */
trait StoreOperations {
	/**
	 * Holds the values kept beyond the current request.
	 */
	protected Store $store;


	/**
	 * Stores treat expiration times over 30 days as Unix Time. Because of this, if
	 * a user tries to set cache with an expiration to over 30 days, we need to convert it.
	 *
	 * @param int $seconds - Time to expire in seconds.
	 *
	 * @return int
	 */
	protected function convert_expire_time( int $seconds ): int {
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
		if ( $this->is_non_persistent_group( $group ) ) {
			return \array_key_exists( $key, $this->cache );
		}
		return ! $force && isset( $this->cache[ $key ] );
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
		$rules = Memcached_Rules::factory();
		return \is_scalar( $value ) ? $rules->get_count( $rules->get_payload( $value ) ) : null;
	}


	/**
	 * Read a persistent group's `last_flushed` value straight from the store.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return string|false The stored value, or `false` when missing.
	 */
	public function fetch_group_last_flushed( string $group ): string|false {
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
	public function fetch_group_last_flushed_multiple( array $groups ): array {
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
	public function add( int|string $id, mixed $data, string $group = self::DEFAULT_GROUP, int $expire = 0 ): bool {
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
	 * If a value does not exist in the cache we can't increment
	 * it, so we add it first. Stores do nothing when add is
	 * called on an existing key.
	 *
	 * @param int|string $id     - What the contents in the cache are called.
	 * @param int        $offset - Count to increment.
	 * @param string     $group  - Where the cache contents are grouped.
	 *
	 * @return int|false The new value, or `false` when the stored value is not a number.
	 */
	public function incr( int|string $id, int $offset = 1, string $group = self::DEFAULT_GROUP ): int|false {
		$key = $this->key( $id, $group );
		if ( $this->is_non_persistent_group( $group ) ) {
			return $this->incr_runtime( $key, $offset );
		}

		$this->statistics->timer_start();
		$this->store->add( $key, 0, $group );
		$value = $this->store->increment( $key, $offset, $group );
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
	public function decr( int|string $id, int $offset = 1, string $group = self::DEFAULT_GROUP ): int|false {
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
			$count = Memcached_Rules::factory()->increment( $count, $offset );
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
			$count = Memcached_Rules::factory()->decrement( $count, $offset );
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
	public function delete( int|string $id, string $group = self::DEFAULT_GROUP ): bool {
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
	public function flush(): bool {
		$this->flush_runtime();
		return $this->store->flush();
	}


	/**
	 * Close the store's connections.
	 */
	public function close(): bool {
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
	public function get( int|string $id, string $group = self::DEFAULT_GROUP, bool $force = false, ?bool &$found = null ): mixed {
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
	public function delete_multiple( array $keys, string $group = self::DEFAULT_GROUP ): array {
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
	public function get_multiple( array $keys, string $group = self::DEFAULT_GROUP, bool $force = false ): array {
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
	public function set_multiple( array $data, string $group = self::DEFAULT_GROUP, int $expire = 0 ): array {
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
	public function replace( int|string $id, mixed $data, string $group = self::DEFAULT_GROUP, int $expire = 0 ): bool {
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
	public function set( int|string $id, mixed $data, string $group = self::DEFAULT_GROUP, int $expire = 0 ): bool {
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
}
