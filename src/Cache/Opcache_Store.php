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
 * Each group of a blog has a directory, with its `last_flushed` file beside it.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 2.0.0
 *
 * @phpstan-import-type ITEM from MemcachedStandIn
 * @phpstan-import-type NEW_ITEM from MemcachedStandIn
 * @phpstan-import-type TYPE from MemcachedStandIn
 *
 * @phpstan-type FILE_ITEM array{
 *     expires_at: int,
 *     hash?: string,
 *     payload: string|array<mixed>|object,
 *     type: TYPE
 * }
 */
final class Opcache_Store implements Store {
	use MemcachedStandIn {
		add as private add_item;
		decrement as private decrement_item;
		delete as private delete_item;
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
	 * Tells the directory of a group from any other in the cache directory.
	 */
	private const string GROUP_SUFFIX = '.group';

	/**
	 * Files shared by every key, so locks never pile up on disk. A flush takes them all, then deletes them.
	 */
	private const int LOCKS = 16;

	/**
	 * Most characters of a key shown in a name, so paths stay short enough for Windows.
	 */
	private const int READABLE_LENGTH = 40;

	/**
	 * Characters of a hash in a name. Two keys may share one, so each file holds the full hash.
	 */
	private const int HASH_LENGTH = 6;

	/**
	 * Classes `rebuild()` can restore. PHP restores `stdClass` on its own.
	 */
	private const array REBUILT_CLASSES = [
		\WP_Post::class,
		\WP_Site::class,
		\WP_User::class,
	];

	/**
	 * Start of an object in `var_export()` output, which doubles the backslash in text.
	 */
	private const string EXPORTED_OBJECT = '/(?<!\\\\)(\\\\\w+)::__set_state\(/';

	/**
	 * Locks held by this store, by their number.
	 *
	 * @var array<int, \SplFileObject>
	 */
	private array $locks = [];

	/**
	 * Closures creating an object from its properties, by class.
	 *
	 * @var array<class-string, \Closure( array<mixed> ): object>
	 */
	private array $builders = [];


	/**
	 * Create the cache directory.
	 *
	 * @param string                 $directory - Directory holding the files.
	 * @param Object_Cache_Base      $cache     - Current \WP_Object_Cache instance where the cache entries are stored.
	 * @param Memcached_Requirements $rules     - Rules of the server this store stands in for.
	 *
	 * @throws \RuntimeException When the directory cannot be created.
	 */
	public function __construct(
		private readonly string $directory,
		private readonly Object_Cache_Base $cache,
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
		return $this->with_lock( $this->file_path( $key, $group ), function() use ( $key, $value, $group, $expire ): bool {
			return $this->add_item( $key, $value, $group, $expire );
		} );
	}


	public function decrement( string $key, int $offset, string $group ): int|false {
		return $this->with_lock( $this->file_path( $key, $group ), function() use ( $key, $offset, $group ): int|false {
			return $this->decrement_item( $key, $offset, $group );
		} );
	}


	public function delete( string $key, string $group ): bool {
		return $this->with_lock( $this->file_path( $key, $group ), function() use ( $key, $group ): bool {
			return $this->delete_item( $key, $group );
		} );
	}


	public function increment( string $key, int $offset, string $group ): int|false {
		return $this->with_lock( $this->file_path( $key, $group ), function() use ( $key, $offset, $group ): int|false {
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
		return $this->with_lock( $this->file_path( $key, $group ), function() use ( $key, $value, $group, $expire ): bool {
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
		return $this->with_lock( $this->file_path( $key, $group ), function() use ( $key, $value, $group, $expire ): bool {
			return $this->set_item( $key, $value, $group, $expire );
		} );
	}


	public function get_bucket( string $group ): string {
		return Object_Cache_Base::DEFAULT_GROUP;
	}


	/**
	 * Create an object from its properties, for the files this store writes.
	 *
	 * Runs no constructor, because the one of `WP_User` loads its capabilities again.
	 *
	 * @param class-string $class_name - One of `REBUILT_CLASSES`.
	 * @param array<mixed> $properties - Value by property name.
	 *
	 * @throws \ReflectionException When the class is not loaded.
	 * @return object
	 */
	public function rebuild( string $class_name, array $properties ): object {
		$this->builders[ $class_name ] ??= $this->create_builder( $class_name );
		return $this->builders[ $class_name ]( $properties );
	}


	/**
	 * Change the keys of a group, then delete the files stored under the old ones.
	 *
	 * The directory goes too, unless it holds values stored since.
	 *
	 * @param string           $group           - Where the cache contents are grouped.
	 * @param \Closure(): bool $groups_flush_cb - Store a new `last_flushed` value.
	 *
	 * @return bool
	 */
	public function flush_group( string $group, \Closure $groups_flush_cb ): bool {
		// Found first, so nothing stored under the new keys is deleted.
		$directory = $this->group_path( $group );
		$files = $this->find_files( $directory, self::CACHE_SUFFIX );
		$was_flushed = $groups_flush_cb();
		foreach ( $files as $file ) {
			$this->with_lock( $file, function() use ( $file ): void {
				$this->delete_file( $file );
			} );
		}
		if ( $this->is_empty_directory( $directory ) ) {
			$this->with_every_lock( function() use ( $directory ): void {
				$this->delete_group_directory( $directory );
			} );
		}
		return $was_flushed;
	}


	/**
	 * Remove every value, and any file an interrupted write left behind.
	 *
	 * Only the directory's `.htaccess` and `index.php` stay in place.
	 *
	 * @return bool
	 */
	public function flush(): bool {
		$this->with_every_lock( function(): void {
			$files = [
				...$this->find_files( $this->directory . '/*' . self::GROUP_SUFFIX, self::CACHE_SUFFIX ),
				...$this->find_files( $this->directory, self::CACHE_SUFFIX ),
				...$this->find_files( $this->directory, self::TEMP_SUFFIX ),
			];
			\array_walk( $files, $this->delete_file( ... ) );
			$directories = $this->find_files( $this->directory, self::GROUP_SUFFIX );
			\array_walk( $directories, $this->delete_group_directory( ... ) );
		} );
		return true;
	}


	/**
	 * Get an item which has not expired, deleting one which has.
	 *
	 * @param string $key   - Built cache key.
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @phpstan-return ITEM|null
	 */
	private function find_current( string $key, string $group ): ?array {
		$item = $this->find( $key, $group );
		if ( \is_array( $item ) && $this->rules->is_expired( $item['expires_at'] ) ) {
			$this->delete_expired( $key, $group );
			return null;
		}
		return $item;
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
		$this->with_lock( $this->file_path( $key, $group ), function() use ( $key, $group ): void {
			// Another request may have replaced the item by now.
			if ( $this->has_expired( $key, $group ) ) {
				$this->remove( $key, $group );
			}
		}, false );
	}


	/**
	 * Change a file while no other request can.
	 *
	 * The system releases the lock of a request which ends early.
	 *
	 * @template T
	 *
	 * @param string        $file  - Path of the file.
	 * @param \Closure(): T $write - Reads and changes the item.
	 * @param bool          $wait  - Wait for another request to finish, instead of giving up.
	 *
	 * @return T|false `false` when the file could not be locked.
	 */
	private function with_lock( string $file, \Closure $write, bool $wait = true ): mixed {
		$number = \crc32( \basename( $file ) ) % self::LOCKS;
		// A value using the cache while it is serialized would wait for itself.
		$is_held = isset( $this->locks[ $number ] );
		// Two requests each holding a lock could wait for each other forever.
		if ( ! $is_held && ! $this->acquire( $number, $wait && [] === $this->locks ) ) {
			return false;
		}
		try {
			// Drop a replaced file cached by a slow reader, unforced because dropping a current one wastes memory.
			\opcache_invalidate( $file );
			return $write();
		} finally {
			if ( ! $is_held ) {
				$this->release( $number );
			}
		}
	}


	/**
	 * Run code while no other request is halfway through a write, then delete the lock files.
	 *
	 * During a write, it goes on without the locks other requests hold.
	 *
	 * @param \Closure(): void $write - Changes any file.
	 */
	private function with_every_lock( \Closure $write ): void {
		$wait = [] === $this->locks;
		$free = \array_diff( \range( 0, self::LOCKS - 1 ), \array_keys( $this->locks ) );
		$acquired = \array_filter( $free, function( int $number ) use ( $wait ): bool {
			return $this->acquire( $number, $wait );
		} );
		try {
			$write();
		} finally {
			\array_walk( $acquired, function( int $number ): void {
				// Deleted while it is held, so `acquire()` can tell.
				$this->delete_file( $this->lock_path( $number ) );
				$this->release( $number );
			} );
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
		$file = new \SplFileInfo( $this->lock_path( $number ) );
		$operation = $wait ? LOCK_EX : LOCK_EX | LOCK_NB;
		do {
			try {
				$lock = $file->openFile( 'cb' );
			} catch ( \RuntimeException ) {
				// Another system user may own the file. Network drives only lock writable ones, so this goes last.
				try {
					$lock = $file->openFile( 'rb' );
				} catch ( \RuntimeException ) {
					return false;
				}
			}
			if ( ! $lock->flock( $operation ) ) {
				return false;
			}
			// A file deleted while this waited locks nothing, because others use a new one.
		} while ( 0 === $lock->fstat()['nlink'] );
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
		$file = $this->file_path( $key, $group );
		if ( ! \file_exists( $file ) ) {
			return null;
		}
		/** @phpstan-var FILE_ITEM|int|false $item */
		$item = include $file;
		// Another key may have the same file name, and older versions wrote no hash.
		if ( \is_array( $item ) && isset( $item['hash'] ) && \sha1( $key ) === $item['hash'] ) {
			return $item;
		}
		return null;
	}


	/**
	 * Write an item to its file.
	 *
	 * Arrays and objects stay native because OPcache serves them faster than they unserialize.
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
		if ( ( \is_array( $value ) || \is_object( $value ) ) && $this->is_native( $value ) ) {
			$item['payload'] = $value;
		}
		$item['hash'] = \sha1( $key );
		$code = \preg_replace( self::EXPORTED_OBJECT, '$this->rebuild( $1::class, ', \var_export( $item, true ) );
		$contents = "<?php return {$code};";

		$file = $this->file_path( $key, $group );
		if ( ! $this->create_group_directory( \dirname( $file ) ) ) {
			return false;
		}
		// Write to a temporary file first, so no request includes half a value.
		$temp = $this->temp_path( $file );
		if ( \strlen( $contents ) !== \file_put_contents( $temp, $contents, LOCK_EX ) ) {
			$this->delete_file( $temp );
			return false;
		}

		$previous = $this->move_aside( $file );
		$is_saved = \rename( $temp, $file );
		\opcache_invalidate( $file, true );
		if ( \is_string( $previous ) ) {
			\unlink( $previous );
		}
		if ( ! $is_saved ) {
			$this->delete_file( $temp );
		}
		return $is_saved;
	}


	private function remove( string $key, string $group ): void {
		$this->delete_file( $this->file_path( $key, $group ) );
	}


	/**
	 * Free the name of a file on Windows, where an open file cannot be
	 * replaced, and keeps its name after it is deleted.
	 *
	 * Until a new file takes the name, reads miss.
	 *
	 * @param string $file - Path of the file.
	 *
	 * @return string|null Path the file is at now, or `null` when nothing moved.
	 */
	private function move_aside( string $file ): ?string {
		if ( 'Windows' !== PHP_OS_FAMILY ) {
			return null;
		}
		$moved = $this->temp_path( $file );
		if ( \file_exists( $file ) && \rename( $file, $moved ) ) {
			return $moved;
		}
		return null;
	}


	/**
	 * Whether PHP code can hold a value as it is.
	 *
	 * Only serializing keeps other classes, an object found twice, or a shared reference.
	 * A reference found once, as `foreach` leaves behind, is a plain value.
	 *
	 * @param array<mixed>|object     $value - Value to check.
	 * @param array<int|string, true> $found - Ids of the objects and references found so far.
	 *
	 * @throws \ReflectionException
	 * @return bool
	 */
	private function is_native( array|object $value, array &$found = [] ): bool {
		if ( \is_object( $value ) ) {
			$id = \spl_object_id( $value );
			if ( isset( $found[ $id ] ) || ! $this->is_native_object( $value ) ) {
				return false;
			}
			$found[ $id ] = true;
			$value = (array) $value;
		}
		foreach ( $value as $key => $item ) {
			$reference = \ReflectionReference::fromArrayElement( $value, $key );
			if ( $reference instanceof \ReflectionReference ) {
				if ( isset( $found[ $reference->getId() ] ) ) {
					return false;
				}
				$found[ $reference->getId() ] = true;
			}
			$is_native = \is_array( $item ) || \is_object( $item ) ? $this->is_native( $item, $found ) : null === $item || \is_scalar( $item );
			if ( ! $is_native ) {
				return false;
			}
		}
		return true;
	}


	/**
	 * Whether an object can be rebuilt, leaving aside what its properties hold.
	 *
	 * @param object $value - Object to check.
	 *
	 * @throws \ReflectionException
	 * @return bool
	 */
	private function is_native_object( object $value ): bool {
		if ( \stdClass::class === $value::class ) {
			return true;
		}
		// Rebuilding would bring back the default of an unset property.
		return \in_array( $value::class, self::REBUILT_CLASSES, true ) && [] === \array_diff_key( (array) $this->rebuild( $value::class, [] ), (array) $value );
	}


	/**
	 * @param class-string $class_name - One of `REBUILT_CLASSES`.
	 *
	 * @throws \ReflectionException When the class is not loaded.
	 * @return \Closure( array<mixed> ): object
	 */
	private function create_builder( string $class_name ): \Closure {
		$blank = new \ReflectionClass( $class_name )->newInstanceWithoutConstructor();
		$builder = function( array $properties ) use ( $blank ): object {
			return \clone( $blank, $properties );
		};
		// Private properties can only be set from inside the class.
		return \Closure::bind( $builder, null, $class_name );
	}


	/**
	 * Delete a file, along with the copy OPcache holds.
	 *
	 * @param string $file - Path of the file.
	 */
	private function delete_file( string $file ): void {
		\opcache_invalidate( $file, true );
		if ( \file_exists( $file ) ) {
			\unlink( $this->move_aside( $file ) ?? $file );
		}
	}


	/**
	 * Delete the directory of a group, unless it is in use.
	 *
	 * @param string $directory - Path of the directory.
	 */
	private function delete_group_directory( string $directory ): void {
		// A request holding any other lock may be about to write into it.
		if ( self::LOCKS === \count( $this->locks ) && $this->is_empty_directory( $directory ) ) {
			\rmdir( $directory );
		}
	}


	private function is_empty_directory( string $directory ): bool {
		return \is_dir( $directory ) && [] === \array_diff( (array) \scandir( $directory ), [ '.', '..' ] );
	}


	/**
	 * Get fully qualified file path.
	 *
	 * The `.php` extension keeps a direct HTTP request from returning the
	 * cached value as text where the directory is reachable. Executing the
	 * file emits nothing because it only returns a value.
	 *
	 * A `last_flushed` value stays out of its group's directory, because it is
	 * kept when the group is flushed, and read together with those of other groups.
	 *
	 * @param string $key   - Built cache key.
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return string
	 */
	private function file_path( string $key, string $group ): string {
		$is_flush_key = \str_contains( $key, ':' . Groups::FLUSH_KEY . ':' );
		$directory = $is_flush_key ? $this->directory : $this->group_path( $group );
		return $directory . '/' . $this->get_name( $key ) . self::CACHE_SUFFIX;
	}


	/**
	 * Get the directory holding the files of a group, for the current blog.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return string
	 */
	private function group_path( string $group ): string {
		$flush_key = $this->cache->key( Groups::FLUSH_KEY, $group );
		return $this->directory . '/' . $this->get_name( $flush_key ) . self::GROUP_SUFFIX;
	}


	/**
	 * Get a file system name for a key.
	 *
	 * The key is there to be read by a person. The hash tells apart most keys
	 * which differ by symbols, letter case, or past the shortened part.
	 *
	 * @param string $key - Built cache key.
	 *
	 * @return string
	 */
	private function get_name( string $key ): string {
		$readable = \substr( (string) \preg_replace( '/[^A-Za-z0-9_-]/', '--', $key ), 0, self::READABLE_LENGTH );
		// Base 36 tells the most apart in a few characters where letter case is ignored.
		$hash = \base_convert( \substr( \sha1( $key ), 0, 12 ), 16, 36 );
		return $readable . '--' . \substr( $hash, - self::HASH_LENGTH );
	}


	/**
	 * @param string $directory - Directory to look in, which may hold wildcards.
	 * @param string $suffix    - End of the file or directory names.
	 *
	 * @return string[]
	 */
	private function find_files( string $directory, string $suffix ): array {
		$files = \glob( $directory . '/*' . $suffix, GLOB_NOSORT );
		return \is_array( $files ) ? $files : [];
	}


	/**
	 * Create a directory with the permissions of the cache directory, which
	 * several system users may write to.
	 *
	 * @param string $directory - Directory to create, unless it exists.
	 *
	 * @return bool
	 */
	private function create_group_directory( string $directory ): bool {
		if ( \is_dir( $directory ) ) {
			return true;
		}
		// Another request may have created it first.
		if ( ! \mkdir( $directory ) && ! \is_dir( $directory ) ) {
			return false;
		}
		// The umask limits what `mkdir()` sets.
		\chmod( $directory, (int) \fileperms( $this->directory ) & 07777 );
		return true;
	}


	/**
	 * Get a path no other write uses.
	 *
	 * @param string $file - Path of the file it stands in for.
	 *
	 * @return string
	 */
	private function temp_path( string $file ): string {
		return $this->directory . '/' . \crc32( $file ) . '-' . \uniqid( '', true ) . self::TEMP_SUFFIX;
	}


	private function lock_path( int $number ): string {
		return $this->directory . '/' . $number . self::LOCK_SUFFIX;
	}


	/**
	 * Keep the cache directory from being served over HTTP.
	 *
	 * Entries hold whatever the site caches, which includes user objects and
	 * transients holding credentials. The directory sits inside the document
	 * root by default, so it needs both a deny rule and an index. The deny
	 * rule covers the group directories too.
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
	 * @param string            $directory - Directory holding the values and the lock files.
	 * @param Object_Cache_Base $cache     - Current \WP_Object_Cache instance where the cache entries are stored.
	 *
	 * @return self
	 */
	public static function factory( string $directory, Object_Cache_Base $cache ): self {
		return new self( $directory, $cache, Memcached_Requirements::factory() );
	}
}
