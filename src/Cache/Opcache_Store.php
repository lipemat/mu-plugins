<?php
//phpcs:disable WordPress.WP.AlternativeFunctions,WordPress.PHP.DevelopmentFunctions.error_log_var_export
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * Keeps values in PHP files which OPcache serves from memory, with the
 * results Memcached would give.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 1.0.0
 *
 * @phpstan-import-type ITEM from ServerOperations
 * @phpstan-import-type NEW_ITEM from ServerOperations
 */
final class Opcache_Store implements Store {
	use ServerOperations;

	/**
	 * Cache entries are executable PHP, so the file names are distinct
	 * enough to flush without touching the directory's own files.
	 */
	private const string CACHE_SUFFIX = '.cache.php';

	private const string TEMP_SUFFIX = '.tmp.php';

	/**
	 * Most characters of a key shown in its file name, leaving room for the hash.
	 */
	private const int READABLE_LENGTH = 100;


	/**
	 * Create the cache directory.
	 *
	 * @param string          $directory - Directory holding the files.
	 * @param Memcached_Rules $rules     - Rules of the server this store stands in for.
	 *
	 * @throws \RuntimeException When the directory cannot be created.
	 */
	public function __construct(
		private readonly string $directory,
		Memcached_Rules $rules
	) {
		$this->rules = $rules;

		if ( ! \is_dir( $directory ) && ! \mkdir( $directory, 0755, true ) && ! \is_dir( $directory ) ) {
			throw new \RuntimeException( esc_html( \sprintf( 'Directory "%s" was not created', $directory ) ) );
		}
		$this->protect_directory();
	}


	public function get_bucket( string $group ): string {
		return Object_Cache_Base::DEFAULT_GROUP;
	}


	/**
	 * Remove every value, and any file an interrupted write left behind.
	 *
	 * The directory's `.htaccess` and `index.php` stay in place.
	 *
	 * @return bool
	 */
	public function flush(): bool {
		foreach ( [ self::CACHE_SUFFIX, self::TEMP_SUFFIX ] as $suffix ) {
			$files = \glob( $this->directory . '/*' . $suffix );
			if ( \is_array( $files ) ) {
				\array_walk( $files, $this->delete_file( ... ) );
			}
		}
		return true;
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
		$temp = $this->directory . '/' . \crc32( $key ) . '-' . \uniqid( '', true ) . self::TEMP_SUFFIX;
		if ( \strlen( $contents ) !== \file_put_contents( $temp, $contents, LOCK_EX ) ) {
			$this->delete_file( $temp );
			return false;
		}

		$file = $this->file_path( $key );
		if ( \rename( $temp, $file ) ) {
			\opcache_invalidate( $file, true );
			return true;
		}
		$this->delete_file( $temp );
		return false;
	}


	private function remove( string $key, string $group ): void {
		$this->delete_file( $this->file_path( $key ) );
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
	 * @param string $directory - Directory holding the files.
	 *
	 * @return self
	 */
	public static function factory( string $directory ): self {
		return new self( $directory, Memcached_Rules::factory() );
	}
}
