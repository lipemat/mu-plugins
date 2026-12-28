<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * Every call of a `Store` without a server, giving the results Memcached would.
 *
 * The store using this only decides where items are kept.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 1.0.0
 *
 * @phpstan-import-type TYPE from Memcached_Rules
 * @phpstan-type NEW_ITEM array{
 *     expires_at: int,
 *     payload: string,
 *     type: TYPE
 * }
 * @phpstan-type ITEM array{
 *     expires_at: int,
 *     payload: string|array<mixed>,
 *     type: TYPE
 * }
 *
 * @phpstan-require-implements Store
 */
trait ServerOperations {
	/**
	 * Rules of the server this store stands in for.
	 */
	private readonly Memcached_Rules $rules;


	/**
	 * Get an item, whether or not it expired.
	 *
	 * @param string $key   - Built cache key.
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @phpstan-return ITEM|null
	 */
	abstract private function find( string $key, string $group ): ?array;


	/**
	 * Keep an item, replacing any other.
	 *
	 * @phpstan-param NEW_ITEM $item
	 *
	 * @param string           $key   - Built cache key.
	 * @param array            $item  - Item to keep.
	 * @param mixed            $value - Value the item was created from.
	 * @param string           $group - Where the cache contents are grouped.
	 *
	 * @return bool
	 */
	abstract private function save( string $key, array $item, mixed $value, string $group ): bool;


	/**
	 * Remove an item, if there is one.
	 *
	 * @param string $key   - Built cache key.
	 * @param string $group - Where the cache contents are grouped.
	 */
	abstract private function remove( string $key, string $group ): void;


	/**
	 * @param string $key    - Built cache key.
	 * @param mixed  $value  - Value to store.
	 * @param string $group  - Where the cache contents are grouped.
	 * @param int    $expire - When the value expires.
	 *
	 * @throws \Exception When the value cannot be serialized.
	 * @return bool
	 */
	public function add( string $key, mixed $value, string $group, int $expire = 0 ): bool {
		if ( ! $this->rules->is_valid_key( $key ) ) {
			return false;
		}
		$item = $this->create_item( $value, $expire );
		if ( \is_array( $this->find_current( $key, $group ) ) || ! $this->is_within_limit( $key, $item ) ) {
			return false;
		}
		return $this->save( $key, $item, $value, $group );
	}


	public function decrement( string $key, int $offset, string $group ): int|false {
		return $this->count( $key, $offset, $group, $this->rules->decrement( ... ) );
	}


	public function delete( string $key, string $group ): bool {
		$was_stored = \is_array( $this->find_current( $key, $group ) );
		$this->remove( $key, $group );
		return $was_stored;
	}


	/**
	 * @param string[] $keys  - Built cache keys.
	 * @param string   $group - Where the cache contents are grouped.
	 *
	 * @return array<string, bool>
	 */
	public function delete_multiple( array $keys, string $group ): array {
		$deleted = [];
		foreach ( $keys as $key ) {
			$deleted[ $key ] = $this->delete( $key, $group );
		}
		return $deleted;
	}


	public function get( string $key, string $group, ?bool &$found = null ): mixed {
		$item = $this->find_current( $key, $group );
		$found = \is_array( $item );
		return \is_array( $item ) ? $this->read_item( $item ) : false;
	}


	/**
	 * @param string[] $keys  - Built cache keys.
	 * @param string   $group - Where the cache contents are grouped.
	 *
	 * @return array<string, mixed>|false `false` when every key is refused.
	 */
	public function get_multiple( array $keys, string $group ): array|false {
		$valid = \array_filter( $keys, $this->rules->is_valid_key( ... ) );
		if ( [] === $valid && [] !== $keys ) {
			return false;
		}

		$values = [];
		foreach ( $valid as $key ) {
			$item = $this->find_current( $key, $group );
			if ( \is_array( $item ) ) {
				$values[ $key ] = $this->read_item( $item );
			}
		}
		return $values;
	}


	public function increment( string $key, int $offset, string $group ): int|false {
		return $this->count( $key, $offset, $group, $this->rules->increment( ... ) );
	}


	/**
	 * @param string $key    - Built cache key.
	 * @param mixed  $value  - Value to store.
	 * @param string $group  - Where the cache contents are grouped.
	 * @param int    $expire - When the value expires.
	 *
	 * @return bool
	 */
	public function replace( string $key, mixed $value, string $group, int $expire = 0 ): bool {
		if ( ! $this->rules->is_valid_key( $key ) ) {
			return false;
		}
		$item = $this->create_item( $value, $expire );
		if ( \is_array( $this->find_current( $key, $group ) ) && $this->is_within_limit( $key, $item ) ) {
			return $this->save( $key, $item, $value, $group );
		}
		return false;
	}


	/**
	 * @param string $key    - Built cache key.
	 * @param mixed  $value  - Value to store.
	 * @param string $group  - Where the cache contents are grouped.
	 * @param int    $expire - When the value expires.
	 *
	 * @return bool
	 */
	public function set( string $key, mixed $value, string $group, int $expire = 0 ): bool {
		if ( ! $this->rules->is_valid_key( $key ) ) {
			return false;
		}
		$item = $this->create_item( $value, $expire );
		if ( $this->is_within_limit( $key, $item ) ) {
			return $this->save( $key, $item, $value, $group );
		}
		// The server drops the previous value too.
		$this->remove( $key, $group );
		return false;
	}


	/**
	 * Store every value which can be stored.
	 *
	 * @param array<string, mixed> $values - Value by built cache key.
	 * @param string               $group  - Where the cache contents are grouped.
	 * @param int                  $expire - When the values expire.
	 *
	 * @throws \Throwable When a value cannot be serialized, after storing the others.
	 * @return bool Whether the last value was stored, as `\Memcached::setMulti()` reports.
	 */
	public function set_multiple( array $values, string $group, int $expire = 0 ): bool {
		$result = true;
		$error = null;
		foreach ( $values as $key => $value ) {
			try {
				$result = $this->set( $key, $value, $group, $expire );
			} catch ( \Throwable $thrown ) {
				$error = $thrown;
			}
		}
		if ( $error instanceof \Throwable ) {
			throw $error;
		}
		return $result;
	}


	public function close(): bool {
		return true;
	}


	/**
	 * Get an item which has not expired.
	 *
	 * @param string $key   - Built cache key.
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @phpstan-return ITEM|null
	 */
	private function find_current( string $key, string $group ): ?array {
		$item = $this->find( $key, $group );
		if ( \is_array( $item ) && $this->rules->is_expired( $item['expires_at'] ) ) {
			$this->remove( $key, $group );
			return null;
		}
		return $item;
	}


	/**
	 * Change a stored number, keeping its expiration.
	 *
	 * @param string                    $key    - Built cache key.
	 * @param int                       $offset - Amount to change by.
	 * @param string                    $group  - Where the cache contents are grouped.
	 * @param \Closure( int, int ): int $change - Get the new count from the current count and the offset.
	 *
	 * @return int|false
	 */
	private function count( string $key, int $offset, string $group, \Closure $change ): int|false {
		if ( ! $this->rules->is_valid_key( $key ) || ! $this->rules->is_valid_offset( $offset ) ) {
			return false;
		}
		$item = $this->find_current( $key, $group );
		if ( ! \is_array( $item ) || ! \is_string( $item['payload'] ) ) {
			return false;
		}
		$count = $this->rules->get_count( $item['payload'] );
		if ( ! \is_int( $count ) ) {
			return false;
		}
		$count = $change( $count, $offset );
		$item['payload'] = $this->rules->get_counted_payload( $item['payload'], $count );
		return $this->save( $key, $item, $count, $group ) ? $count : false;
	}


	/**
	 * Keep a value as text, so stored objects are never shared.
	 *
	 * @param mixed $value  - Value to store.
	 * @param int   $expire - When the value expires.
	 *
	 * @phpstan-return NEW_ITEM
	 */
	private function create_item( mixed $value, int $expire ): array {
		return [
			'expires_at' => $this->rules->get_expires_at( $expire ),
			'payload'    => $this->rules->get_payload( $value ),
			'type'       => $this->rules->get_type( $value ),
		];
	}


	/**
	 * @phpstan-param ITEM $item
	 *
	 * @param array        $item - Stored item.
	 *
	 * @return mixed
	 */
	private function read_item( array $item ): mixed {
		return \is_string( $item['payload'] ) ? $this->rules->get_value( $item['payload'], $item['type'] ) : $item['payload'];
	}


	/**
	 * @phpstan-param NEW_ITEM $item
	 *
	 * @param string           $key  - Built cache key.
	 * @param array            $item - Item to store.
	 *
	 * @return bool
	 */
	private function is_within_limit( string $key, array $item ): bool {
		return $this->rules->is_within_limit( $key, $item['payload'], $item['type'] );
	}
}
