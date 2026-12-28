<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * Keeps values on one or more Memcached servers.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 2.1.0
 */
final class Memcached_Store implements Store {
	private const string DEFAULT_BUCKET = Object_Cache_Base::DEFAULT_GROUP;

	/**
	 * Memcached servers organized by cache groups.
	 *
	 * Different buckets may be used for different groups.
	 *
	 * @var array<array-key, \Memcached>
	 */
	private array $mc = [];


	/**
	 * Connect the Memcached servers.
	 *
	 * Optionally specify separate servers for particular cache groups
	 * as `$servers` array keys.
	 *
	 * @example `[
	 *              'default' => '127.0.0.1:11211',
	 *              'custom-cache-group' => '41.12.10.99:11211',
	 *          ]`
	 *
	 * Hostinger
	 * @example `[
	 *          '[::1]:11211'
	 *          [ '::1' => '11211']
	 * ]`
	 *
	 * @param array<array-key, mixed> $servers  - Servers shared by every group, or servers by group.
	 * @param bool|int|string|null    $compress - Whether large values are compressed.
	 */
	public function __construct( array $servers, bool|int|string|null $compress ) {
		// A single server for all groups.
		if ( \is_int( \array_key_first( $servers ) ) ) {
			$servers = [ self::DEFAULT_BUCKET => $servers ];
		}

		foreach ( $servers as $bucket => $bucket_servers ) {
			$this->mc[ $bucket ] = new \Memcached();
			$this->mc[ $bucket ]->setOption( \Memcached::OPT_COMPRESSION, $compress );
			$instances = [];
			foreach ( (array) $bucket_servers as $server ) {
				[ $node, $port ] = $this->parse_server( $server );
				$instances[] = [ $node, $port, 1 ];
			}
			$this->mc[ $bucket ]->addServers( $instances );
		}
	}


	public function add( string $key, mixed $value, string $group, int $expire = 0 ): bool {
		return $this->get_mc( $group )->add( $key, $value, $expire );
	}


	public function decrement( string $key, int $offset, string $group ): int|false {
		return $this->get_mc( $group )->decrement( $key, $offset );
	}


	public function delete( string $key, string $group ): bool {
		return $this->get_mc( $group )->delete( $key );
	}


	/**
	 * @param string[] $keys  - Built cache keys.
	 * @param string   $group - Where the cache contents are grouped.
	 *
	 * @return array<string, bool>
	 */
	public function delete_multiple( array $keys, string $group ): array {
		// A key which was not deleted holds an integer result code.
		return \array_map( function( bool|int $result ): bool {
			return true === $result;
		}, $this->get_mc( $group )->deleteMulti( $keys ) );
	}


	public function get( string $key, string $group, ?bool &$found = null ): mixed {
		$mc = $this->get_mc( $group );
		$value = $mc->get( $key );
		$found = false !== $value || \Memcached::RES_SUCCESS === $mc->getResultCode();
		return $value;
	}


	/**
	 * @param string[] $keys  - Built cache keys.
	 * @param string   $group - Where the cache contents are grouped.
	 *
	 * @return array<string, mixed>|false
	 */
	public function get_multiple( array $keys, string $group ): array|false {
		return $this->get_mc( $group )->getMulti( $keys );
	}


	public function increment( string $key, int $offset, string $group ): int|false {
		return $this->get_mc( $group )->increment( $key, $offset );
	}


	public function replace( string $key, mixed $value, string $group, int $expire = 0 ): bool {
		return $this->get_mc( $group )->replace( $key, $value, $expire );
	}


	public function set( string $key, mixed $value, string $group, int $expire = 0 ): bool {
		return $this->get_mc( $group )->set( $key, $value, $expire );
	}


	/**
	 * @param array<string, mixed> $values - Value by built cache key.
	 * @param string               $group  - Where the cache contents are grouped.
	 * @param int                  $expire - When the values expire.
	 *
	 * @return bool
	 */
	public function set_multiple( array $values, string $group, int $expire = 0 ): bool {
		return $this->get_mc( $group )->setMulti( $values, $expire );
	}


	public function get_bucket( string $group ): string {
		return isset( $this->mc[ $group ] ) ? $group : self::DEFAULT_BUCKET;
	}


	/**
	 * The server evicts the values under the old keys on its own.
	 *
	 * @param string           $group           - Where the cache contents are grouped.
	 * @param \Closure(): bool $groups_flush_cb - Store a new `last_flushed` value.
	 *
	 * @return bool
	 */
	public function flush_group( string $group, \Closure $groups_flush_cb ): bool {
		return $groups_flush_cb();
	}


	/**
	 * Flush all known Memcached buckets.
	 *
	 * @return bool
	 */
	public function flush(): bool {
		return \array_all( $this->mc, function( \Memcached $mc ): bool {
			return $mc->flush();
		} );
	}


	public function close(): bool {
		return \array_all( $this->mc, function( \Memcached $mc ): bool {
			return $mc->quit();
		} );
	}


	/**
	 * Parse a "host:port" server string into its host and port.
	 *
	 * IPv6 addresses must be wrapped in square brackets, e.g. '[::1]:11211'.
	 *
	 * @param string|array<string, string|int> $server - Server string, or port by host.
	 *
	 * @return array{0: string, 1: int}
	 */
	private function parse_server( string|array $server ): array {
		if ( \is_array( $server ) ) {
			return [ (string) \array_key_first( $server ), (int) \array_first( $server ) ];
		}

		if ( ! \str_starts_with( $server, '[' ) ) {
			[ $host, $port ] = \explode( ':', $server );
			return [ $host, (int) $port ];
		}

		$closing_bracket = (int) \strpos( $server, ']' );
		$host = \substr( $server, 1, $closing_bracket - 1 );
		$port_separator = (int) \strpos( $server, ':', $closing_bracket );
		$port = \substr( $server, $port_separator + 1 );

		return [ $host, (int) $port ];
	}


	/**
	 * Get the Memcached connection holding a group.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return \Memcached
	 */
	private function get_mc( string $group ): \Memcached {
		return $this->mc[ $this->get_bucket( $group ) ];
	}


	/**
	 * @param array<array-key, mixed> $servers  - Servers shared by every group, or servers by group.
	 * @param bool|int|string|null    $compress - Whether large values are compressed.
	 *
	 * @return self
	 */
	public static function factory( array $servers, bool|int|string|null $compress ): self {
		return new self( $servers, $compress );
	}
}
