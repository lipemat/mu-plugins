<?php
//phpcs:disable WordPress.WP.AlternativeFunctions,WordPress.PHP.DevelopmentFunctions.error_log_var_export
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * Keeps values in PHP files which OPcache serves from memory, with the
 * results Memcached would give.
 *
 * Only one request at a time changes a key. Reads take no lock.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 1.1.0
 *
 * @phpstan-import-type ITEM from MemcachedStandIn
 * @phpstan-import-type NEW_ITEM from MemcachedStandIn
 */
final class Opcache_Store implements Store {
	use MemcachedStandIn {
		add as private add_item;
		decrement as private decrement_item;
		delete as private delete_item;
		get as private get_item;
		get_multiple as private get_items;
		increment as private increment_item;
		replace as private replace_item;
		set as private set_item;
	}

	/**
	 * Cache entries are executable PHP, so the file names are distinct
	 * enough to flush without touching the directory's own files.
	 */
	private const string CACHE_SUFFIX = '.cache.php';

	private const string TEMP_SUFFIX = '.tmp.php';

	private const string LOCK_SUFFIX = '.lock';

	/**
	 * Files shared by every key, so locks never pile up on disk.
	 */
	private const int LOCKS = 64;

	/**
	 * Most characters of a key shown in its file name, leaving room for the hash.
	 */
	private const int READABLE_LENGTH = 100;

	/**
	 * Locks held by this store, by their number.
	 *
	 * @var array<int, \SplFileObject>
	 */
	private array $locks = [];


	/**
	 * Create the cache directory.
	 *
	 * @param string                 $directory - Directory holding the files.
	 * @param Memcached_Requirements $rules     - Rules of the server this store stands in for.
	 *
	 * @throws \RuntimeException When the directory cannot be created.
	 */
	public function __construct(
		private readonly string $directory,
		Memcached_Requirements $rules
	) {
		$this->rules = $rules;

		if ( ! \is_dir( $directory ) && ! \mkdir( $directory, 0755, true ) && ! \is_dir( $directory ) ) {
			throw new \RuntimeException( esc_html( \sprintf( 'Directory "%s" was not created', $directory ) ) );
		}
		$this->protect_directory();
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
			return $this->add_item( $key, $value, $group, $expire );
		} );
	}


	public function decrement( string $key, int $offset, string $group ): int|false {
		return $this->with_lock( $key, function() use ( $key, $offset, $group ): int|false {
			return $this->decrement_item( $key, $offset, $group );
		} );
	}


	public function delete( string $key, string $group ): bool {
		return $this->with_lock( $key, function() use ( $key, $group ): bool {
			return $this->delete_item( $key, $group );
		} );
	}


	public function get( string $key, string $group, ?bool &$found = null ): mixed {
		$value = $this->get_item( $key, $group, $is_found );
		$found = true === $is_found;
		if ( ! $found ) {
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
		$values = $this->get_items( $keys, $group );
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
			return $this->increment_item( $key, $offset, $group );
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
			return $this->replace_item( $key, $value, $group, $expire );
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
			return $this->set_item( $key, $value, $group, $expire );
		} );
	}


	public function get_bucket( string $group ): string {
		return Object_Cache_Base::DEFAULT_GROUP;
	}


	/**
	 * Remove every value, and any file an interrupted write left behind.
	 *
	 * The lock files, and the directory's `.htaccess` and `index.php` stay in place.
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
			foreach ( [ self::CACHE_SUFFIX, self::TEMP_SUFFIX ] as $suffix ) {
				$files = \glob( $this->directory . '/*' . $suffix );
				if ( \is_array( $files ) ) {
					\array_walk( $files, $this->delete_file( ... ) );
				}
			}
			return true;
		} finally {
			\array_walk( $acquired, $this->release( ... ) );
		}
	}


	/**
	 * Whether the file of an item outlived it.
	 *
	 * @param string $key   - Built cache key.
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return bool
	 */
	private function has_expired( string $key, string $group ): bool {
		$item = $this->find( $key, $group );
		return \is_array( $item ) && $this->rules->is_expired( $item['expires_at'] );
	}


	/**
	 * Delete an item which expired, unless another request is changing it.
	 *
	 * @param string $key   - Built cache key.
	 * @param string $group - Where the cache contents are grouped.
	 */
	private function delete_expired( string $key, string $group ): void {
		if ( ! $this->has_expired( $key, $group ) ) {
			return;
		}
		$this->with_lock( $key, function() use ( $key, $group ): bool {
			// Another request may have replaced the item by now.
			return $this->has_expired( $key, $group ) && $this->delete_item( $key, $group );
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
			// Drop a replaced file cached by a slow reader, unforced because dropping a current one wastes memory.
			\opcache_invalidate( $this->file_path( $key ) );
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
	 * Get an item, whether or not it expired.
	 *
	 * @param string $key   - Built cache key.
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @phpstan-return ITEM|null
	 */
	private function find( string $key, string $group ): ?array {
		$file = $this->file_path( $key );
		if ( ! \file_exists( $file ) ) {
			return null;
		}
		/** @phpstan-var ITEM|int|false $item */
		$item = include $file;
		// Files written before 2.0.0 return nothing.
		return \is_array( $item ) ? $item : null;
	}


	/**
	 * Write an item to its file.
	 *
	 * Arrays stay native because OPcache serves them faster than they unserialize.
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
	private function save( string $key, array $item, mixed $value, string $group ): bool {
		if ( \is_array( $value ) && $this->is_native( $value ) ) {
			$item['payload'] = $value;
		}
		$contents = '<?php return ' . \var_export( $item, true ) . ';';

		// Write to a temporary file first, so no request includes half a value.
		$temp = $this->temp_path( $key );
		if ( \strlen( $contents ) !== \file_put_contents( $temp, $contents, LOCK_EX ) ) {
			$this->delete_file( $temp );
			return false;
		}

		$file = $this->file_path( $key );
		$previous = $this->move_aside( $key );
		$is_saved = \rename( $temp, $file );
		\opcache_invalidate( $file, true );
		if ( \is_string( $previous ) ) {
			$this->delete_file( $previous );
		}
		$this->delete_file( $temp );
		return $is_saved;
	}


	private function remove( string $key, string $group ): void {
		$previous = $this->move_aside( $key );
		if ( \is_string( $previous ) ) {
			$this->delete_file( $previous );
		}
		$this->delete_file( $this->file_path( $key ) );
	}


	/**
	 * Free the file name of an item on Windows, where a file being read
	 * cannot be replaced, and keeps its name after it is deleted.
	 *
	 * Until a new file takes the name, reads miss.
	 *
	 * @param string $key - Built cache key.
	 *
	 * @return string|null Path the file is at now, or `null` when nothing moved.
	 */
	private function move_aside( string $key ): ?string {
		if ( 'Windows' !== PHP_OS_FAMILY ) {
			return null;
		}
		$file = $this->file_path( $key );
		$moved = $this->temp_path( $key );
		if ( \file_exists( $file ) && \rename( $file, $moved ) ) {
			return $moved;
		}
		return null;
	}


	/**
	 * Whether an array holds no object or shared reference, which only serializing keeps.
	 *
	 * A reference found once, as `foreach` leaves behind, is a plain value.
	 *
	 * @param array<mixed>        $value      - Array to check.
	 * @param array<string, true> $references - Ids of the references found so far.
	 *
	 * @throws \ReflectionException
	 * @return bool
	 */
	private function is_native( array $value, array &$references = [] ): bool {
		foreach ( $value as $key => $item ) {
			$reference = \ReflectionReference::fromArrayElement( $value, $key );
			if ( $reference instanceof \ReflectionReference ) {
				if ( isset( $references[ $reference->getId() ] ) ) {
					return false;
				}
				$references[ $reference->getId() ] = true;
			}
			$is_native = \is_array( $item ) ? $this->is_native( $item, $references ) : null === $item || \is_scalar( $item );
			if ( ! $is_native ) {
				return false;
			}
		}
		return true;
	}


	/**
	 * Delete a file, along with the copy OPcache holds.
	 *
	 * @param string $file - Path of the file.
	 */
	private function delete_file( string $file ): void {
		\opcache_invalidate( $file, true );
		if ( \file_exists( $file ) ) {
			\unlink( $file );
		}
	}


	/**
	 * Get fully qualified file path.
	 *
	 * The `.php` extension keeps a direct HTTP request from returning the
	 * cached value as text where the directory is reachable. Executing the
	 * file emits nothing because it only returns a value.
	 *
	 * The key is there to be read by a person. The hash tells apart keys
	 * which differ by symbols, letter case, or past the shortened part.
	 *
	 * @param string $key - Built cache key.
	 *
	 * @return string
	 */
	private function file_path( string $key ): string {
		$readable = \substr( (string) \preg_replace( '/[^A-Za-z0-9_-]/', '--', $key ), 0, self::READABLE_LENGTH );
		return $this->directory . '/' . $readable . '--' . \sha1( $key ) . self::CACHE_SUFFIX;
	}


	/**
	 * Get a path no other write uses.
	 *
	 * @param string $key - Built cache key.
	 *
	 * @return string
	 */
	private function temp_path( string $key ): string {
		return $this->directory . '/' . \crc32( $key ) . '-' . \uniqid( '', true ) . self::TEMP_SUFFIX;
	}


	/**
	 * Keep the cache directory from being served over HTTP.
	 *
	 * Entries hold whatever the site caches, which includes user objects and
	 * transients holding credentials. The directory sits inside the document
	 * root by default, so it needs both a deny rule and an index.
	 *
	 * @notice Only Apache honors the `.htaccess`. Point `WP_CACHE_DIR` outside
	 *        the document root on any other server.
	 */
	private function protect_directory(): void {
		$htaccess = $this->directory . '/.htaccess';
		if ( ! \file_exists( $htaccess ) ) {
			\file_put_contents( $htaccess, "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n", LOCK_EX );
		}

		$index = $this->directory . '/index.php';
		if ( ! \file_exists( $index ) ) {
			\file_put_contents( $index, "<?php\n// Silence is golden.\n", LOCK_EX );
		}
	}


	/**
	 * @param string $directory - Directory holding the values and the lock files.
	 *
	 * @return self
	 */
	public static function factory( string $directory ): self {
		return new self( $directory, Memcached_Requirements::factory() );
	}
}
