<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * Where the shared handler keeps values beyond the current request.
 *
 * Keys arrive fully built. Expirations follow Memcached's rules: `0` never
 * expires and anything over 30 days is a Unix timestamp.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 3.0.0
 */
interface Store {
	/**
	 * Store a value only when the key is missing.
	 *
	 * @param string $key    - Built cache key.
	 * @param mixed  $value  - Value to store.
	 * @param string $group  - Where the cache contents are grouped.
	 * @param int    $expire - When the value expires.
	 *
	 * @return bool
	 */
	public function add( string $key, mixed $value, string $group, int $expire = 0 ): bool;


	/**
	 * Lower a stored number, stopping at `0`.
	 *
	 * @param string $key    - Built cache key.
	 * @param int    $offset - Amount to subtract.
	 * @param string $group  - Where the cache contents are grouped.
	 *
	 * @return int|false The new value, or `false` on failure.
	 */
	public function decrement( string $key, int $offset, string $group ): int|false;


	/**
	 * @param string $key   - Built cache key.
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return bool
	 */
	public function delete( string $key, string $group ): bool;


	/**
	 * @param string[] $keys  - Built cache keys.
	 * @param string   $group - Where the cache contents are grouped.
	 *
	 * @return array<string, bool> Whether each key was deleted.
	 */
	public function delete_multiple( array $keys, string $group ): array;


	/**
	 * @param string    $key   - Built cache key.
	 * @param string    $group - Where the cache contents are grouped.
	 * @param null|bool $found - Set to whether the key is stored, telling a stored `false` from a miss.
	 *
	 * @param-out bool  $found
	 *
	 * @return mixed The stored value, or `false` when missing.
	 */
	public function get( string $key, string $group, ?bool &$found = null ): mixed;


	/**
	 * Read several keys in one round trip.
	 *
	 * @param string[] $keys  - Built cache keys.
	 * @param string   $group - Where the cache contents are grouped.
	 *
	 * @return array<string, mixed>|false Value by key, without the missing keys.
	 *                                    `false` when the store could not be read.
	 */
	public function get_multiple( array $keys, string $group ): array|false;


	/**
	 * Raise a stored number.
	 *
	 * @param string $key    - Built cache key.
	 * @param int    $offset - Amount to add.
	 * @param string $group  - Where the cache contents are grouped.
	 *
	 * @return int|false The new value, or `false` on failure.
	 */
	public function increment( string $key, int $offset, string $group ): int|false;


	/**
	 * Store a value only when the key exists.
	 *
	 * @param string $key    - Built cache key.
	 * @param mixed  $value  - Value to store.
	 * @param string $group  - Where the cache contents are grouped.
	 * @param int    $expire - When the value expires.
	 *
	 * @return bool
	 */
	public function replace( string $key, mixed $value, string $group, int $expire = 0 ): bool;


	/**
	 * @param string $key    - Built cache key.
	 * @param mixed  $value  - Value to store.
	 * @param string $group  - Where the cache contents are grouped.
	 * @param int    $expire - When the value expires.
	 *
	 * @return bool
	 */
	public function set( string $key, mixed $value, string $group, int $expire = 0 ): bool;


	/**
	 * Store several values in one round trip.
	 *
	 * @param array<string, mixed> $values - Value by built cache key.
	 * @param string               $group  - Where the cache contents are grouped.
	 * @param int                  $expire - When the values expire.
	 *
	 * @return bool
	 */
	public function set_multiple( array $values, string $group, int $expire = 0 ): bool;


	/**
	 * Name shared by the groups which one round trip can read together.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return string
	 */
	public function get_bucket( string $group ): string;


	/**
	 * Change the keys of a group, and free what its old keys hold where possible.
	 *
	 * @param string           $group           - Where the cache contents are grouped.
	 * @param \Closure(): bool $groups_flush_cb - Flush using `Groups` class.
	 *
	 * @return bool Whether the keys changed.
	 */
	public function flush_group( string $group, \Closure $groups_flush_cb ): bool;


	/**
	 * Remove every value from every bucket.
	 *
	 * @return bool
	 */
	public function flush(): bool;


	/**
	 * Close any connections.
	 *
	 * @return bool
	 */
	public function close(): bool;
}
