<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * Lets one request at a time change a key of an `Opcache_Store`, as a
 * Memcached server does.
 *
 * Reads take no lock.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 1.0.0
 */
final class Locked_Store implements Store {
	use BatchWrites;

	/**
	 * Files shared by every key, so locks never pile up on disk.
	 */
	private const int LOCKS = 64;

	private const string LOCK_SUFFIX = '.lock';

	/**
	 * Locks held by this store, by their number.
	 *
	 * @var array<int, \SplFileObject>
	 */
	private array $locks = [];


	/**
	 * @param Opcache_Store $store     - Store holding the values.
	 * @param string        $directory - Existing directory to keep the lock files in.
	 */
	public function __construct(
		private readonly Opcache_Store $store,
		private readonly string $directory
	) {
	}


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
		return $this->with_lock( $key, function() use ( $key, $value, $group, $expire ): bool {
			return $this->store->add( $key, $value, $group, $expire );
		} );
	}


	public function decrement( string $key, int $offset, string $group ): int|false {
		return $this->with_lock( $key, function() use ( $key, $offset, $group ): int|false {
			return $this->store->decrement( $key, $offset, $group );
		} );
	}


	public function delete( string $key, string $group ): bool {
		return $this->with_lock( $key, function() use ( $key, $group ): bool {
			return $this->store->delete( $key, $group );
		} );
	}


	public function get( string $key, string $group, ?bool &$found = null ): mixed {
		$value = $this->store->get( $key, $group, $found );
		if ( false === $found ) {
			$this->delete_expired( $key, $group );
		}
		return $value;
	}


	/**
	 * @param string[] $keys  - Built cache keys.
	 * @param string   $group - Where the cache contents are grouped.
	 *
	 * @return array<string, mixed>|false `false` when every key is refused.
	 */
	public function get_multiple( array $keys, string $group ): array|false {
		$values = $this->store->get_multiple( $keys, $group );
		if ( \is_array( $values ) ) {
			foreach ( $keys as $key ) {
				if ( ! \array_key_exists( $key, $values ) ) {
					$this->delete_expired( $key, $group );
				}
			}
		}
		return $values;
	}


	public function increment( string $key, int $offset, string $group ): int|false {
		return $this->with_lock( $key, function() use ( $key, $offset, $group ): int|false {
			return $this->store->increment( $key, $offset, $group );
		} );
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
		return $this->with_lock( $key, function() use ( $key, $value, $group, $expire ): bool {
			return $this->store->replace( $key, $value, $group, $expire );
		} );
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
		return $this->with_lock( $key, function() use ( $key, $value, $group, $expire ): bool {
			return $this->store->set( $key, $value, $group, $expire );
		} );
	}


	public function get_bucket( string $group ): string {
		return $this->store->get_bucket( $group );
	}


	/**
	 * Remove every value, leaving the lock files in place.
	 *
	 * Takes every lock, so no write is halfway done. During a write, it goes on
	 * without the locks other requests hold.
	 *
	 * @return bool
	 */
	public function flush(): bool {
		$wait = [] === $this->locks;
		$free = \array_diff( \range( 0, self::LOCKS - 1 ), \array_keys( $this->locks ) );
		$acquired = \array_filter( $free, function( int $number ) use ( $wait ): bool {
			return $this->acquire( $number, $wait );
		} );
		try {
			return $this->store->flush();
		} finally {
			\array_walk( $acquired, $this->release( ... ) );
		}
	}


	public function close(): bool {
		return $this->store->close();
	}


	/**
	 * Delete an item which expired, unless another request is changing it.
	 *
	 * @param string $key   - Built cache key.
	 * @param string $group - Where the cache contents are grouped.
	 */
	private function delete_expired( string $key, string $group ): void {
		if ( ! $this->store->has_expired( $key, $group ) ) {
			return;
		}
		$this->with_lock( $key, function() use ( $key, $group ): bool {
			// Another request may have replaced the item by now.
			return $this->store->has_expired( $key, $group ) && $this->store->delete( $key, $group );
		}, false );
	}


	/**
	 * Change a key while no other request can.
	 *
	 * The system releases the lock of a request which ends early.
	 *
	 * @template T
	 *
	 * @param string        $key   - Built cache key.
	 * @param \Closure(): T $write - Reads and changes the item.
	 * @param bool          $wait  - Wait for another request to finish, instead of giving up.
	 *
	 * @return T|false `false` when the key could not be locked.
	 */
	private function with_lock( string $key, \Closure $write, bool $wait = true ): mixed {
		$number = \crc32( $key ) % self::LOCKS;
		// A value using the cache while it is serialized would wait for itself.
		$is_held = isset( $this->locks[ $number ] );
		// Two requests each holding a lock could wait for each other forever.
		if ( ! $is_held && ! $this->acquire( $number, $wait && [] === $this->locks ) ) {
			return false;
		}
		try {
			// A slow reader may have cached the file after it was replaced.
			$this->store->forget_outdated( $key );
			return $write();
		} finally {
			if ( ! $is_held ) {
				$this->release( $number );
			}
		}
	}


	/**
	 * Take one of the locks.
	 *
	 * @param int  $number - Which of the locks to take.
	 * @param bool $wait   - Wait for another request to release it.
	 *
	 * @return bool
	 */
	private function acquire( int $number, bool $wait ): bool {
		$file = new \SplFileInfo( $this->directory . '/' . $number . self::LOCK_SUFFIX );
		// Network drives only lock writable files, but another system user may own this one.
		$mode = $file->isFile() && ! $file->isWritable() ? 'rb' : 'cb';
		try {
			$lock = $file->openFile( $mode );
		} catch ( \RuntimeException ) {
			return false;
		}
		$operation = $wait ? LOCK_EX : LOCK_EX | LOCK_NB;
		if ( ! $lock->flock( $operation ) ) {
			return false;
		}
		$this->locks[ $number ] = $lock;
		return true;
	}


	private function release( int $number ): void {
		$this->locks[ $number ]->flock( LOCK_UN );
		unset( $this->locks[ $number ] );
	}


	/**
	 * @param string $directory - Directory holding the values and the lock files.
	 *
	 * @return self
	 */
	public static function factory( string $directory ): self {
		return new self( Opcache_Store::factory( $directory ), $directory );
	}
}
