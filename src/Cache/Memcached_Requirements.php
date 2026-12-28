<?php
//phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * The limits, expirations and counters of a Memcached server.
 *
 * Never uses `\Memcached`, which may not be installed.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 1.0.0
 *
 * @phpstan-type TYPE self::TYPE_*
 */
final class Memcached_Requirements {
	public const string TYPE_BOOL       = 'bool';
	public const string TYPE_FLOAT      = 'float';
	public const string TYPE_INT        = 'int';
	public const string TYPE_SERIALIZED = 'serialized';
	public const string TYPE_STRING     = 'string';

	/**
	 * Largest item in bytes, including its key and header.
	 */
	private const int MAX_ITEM = 1_048_576;

	private const int MAX_KEY = 250;

	/**
	 * Largest number the server counts, as 64 unsigned bits.
	 */
	private const string MAX_COUNT = '18446744073709551615';

	/**
	 * Bytes the server adds to every item.
	 */
	private const int HEADER = 59;

	/**
	 * Bytes the server adds to an item which is not a plain string.
	 */
	private const int FLAGS = 4;

	/**
	 * Longest expiration in seconds. Anything larger is a Unix timestamp.
	 */
	private const int MAX_RELATIVE = 30 * 86_400;


	/**
	 * Whether a key can be used at all.
	 *
	 * @param string $key - Built cache key.
	 *
	 * @return bool
	 */
	public function is_valid_key( string $key ): bool {
		return \strlen( $key ) <= self::MAX_KEY && 1 === \preg_match( '/^[^\x00-\x20\x7F]+$/D', $key );
	}


	/**
	 * Whether a value is small enough to store.
	 *
	 * @phpstan-param TYPE $type
	 *
	 * @param string       $key     - Built cache key.
	 * @param string       $payload - Result of `get_payload()`.
	 * @param string       $type    - Result of `get_type()`.
	 *
	 * @return bool
	 */
	public function is_within_limit( string $key, string $payload, string $type ): bool {
		$overhead = self::TYPE_STRING === $type ? self::HEADER : self::HEADER + self::FLAGS;
		return \strlen( $key ) + \strlen( $payload ) + $overhead <= self::MAX_ITEM;
	}


	/**
	 * Get the Unix timestamp a value expires at.
	 *
	 * @param int $expire - Expiration passed to the store.
	 *
	 * @return int `0` when the value never expires.
	 */
	public function get_expires_at( int $expire ): int {
		if ( 0 === $expire || $expire > self::MAX_RELATIVE ) {
			return $expire;
		}
		return \time() + $expire;
	}


	/**
	 * @param int $expires_at - Result of `get_expires_at()`.
	 *
	 * @return bool
	 */
	public function is_expired( int $expires_at ): bool {
		return 0 !== $expires_at && $expires_at <= \time();
	}


	/**
	 * Whether a counter may change by an offset, warning as the PHP extension does.
	 *
	 * @param int $offset - Amount to add or subtract.
	 *
	 * @throws \WP_Exception
	 * @return bool
	 */
	public function is_valid_offset( int $offset ): bool {
		if ( $offset >= 0 ) {
			return true;
		}
		wp_trigger_error( __METHOD__, 'Object cache offset cannot be a negative value.', E_USER_WARNING );
		return false;
	}


	/**
	 * Get the text a value is stored as.
	 *
	 * @param mixed $value - Value to store.
	 *
	 * @return string
	 */
	public function get_payload( mixed $value ): string {
		return match ( true ) {
			\is_float( $value )  => $this->get_float_payload( $value ),
			\is_scalar( $value ) => (string) $value,
			default              => \serialize( $value ),
		};
	}


	/**
	 * Get how a value's payload is read back.
	 *
	 * @param mixed $value - Value to store.
	 *
	 * @phpstan-return TYPE
	 */
	public function get_type( mixed $value ): string {
		return match ( true ) {
			\is_string( $value ) => self::TYPE_STRING,
			\is_int( $value )    => self::TYPE_INT,
			\is_float( $value )  => self::TYPE_FLOAT,
			\is_bool( $value )   => self::TYPE_BOOL,
			default              => self::TYPE_SERIALIZED,
		};
	}


	/**
	 * Read a payload back as the stored value.
	 *
	 * @phpstan-param TYPE $type
	 *
	 * @param string       $payload - Result of `get_payload()` or `get_counted_payload()`.
	 * @param string       $type    - Result of `get_type()`.
	 *
	 * @return mixed
	 */
	public function get_value( string $payload, string $type ): mixed {
		return match ( $type ) {
			self::TYPE_STRING     => $payload,
			self::TYPE_INT        => (int) $payload,
			self::TYPE_FLOAT      => \str_starts_with( $payload, 'd:' ) ? \unserialize( $payload, [ 'allowed_classes' => false ] ) : (float) $payload,
			self::TYPE_BOOL       => \str_starts_with( $payload, '1' ),
			self::TYPE_SERIALIZED => \unserialize( $payload, [ 'allowed_classes' => true ] ),
		};
	}


	/**
	 * Read a payload as the number the server would count from.
	 *
	 * The server counts unsigned digits, up to the first space or null byte.
	 *
	 * @param string $payload - Result of `get_payload()` or `get_counted_payload()`.
	 *
	 * @return int|null `null` when the payload cannot be counted.
	 */
	public function get_count( string $payload ): ?int {
		if ( 1 !== \preg_match( '/^\s*(?:\+|-(?=0+(?!\d)))?0*(\d+)(?![^\s\x00])/', $payload, $matches ) ) {
			return null;
		}
		$length = \strlen( self::MAX_COUNT );
		if ( \strlen( $matches[1] ) > $length || \strcmp( \str_pad( $matches[1], $length, '0', STR_PAD_LEFT ), self::MAX_COUNT ) > 0 ) {
			return null;
		}
		return (int) $matches[1];
	}


	/**
	 * Raise a count, stopping at the largest integer.
	 *
	 * @param int $count  - Result of `get_count()`.
	 * @param int $offset - Amount to add.
	 *
	 * @return int
	 */
	public function increment( int $count, int $offset ): int {
		return $count > PHP_INT_MAX - $offset ? PHP_INT_MAX : $count + $offset;
	}


	/**
	 * Lower a count, stopping at `0`.
	 *
	 * @param int $count  - Result of `get_count()`.
	 * @param int $offset - Amount to subtract.
	 *
	 * @return int
	 */
	public function decrement( int $count, int $offset ): int {
		return $count > $offset ? $count - $offset : 0;
	}


	/**
	 * Get the payload stored after counting.
	 *
	 * The server pads a shorter number with spaces to the previous length.
	 *
	 * @param string $previous - Payload which was counted.
	 * @param int    $count    - New count.
	 *
	 * @return string
	 */
	public function get_counted_payload( string $previous, int $count ): string {
		return \str_pad( (string) $count, \strlen( $previous ) );
	}


	/**
	 * Get a float as countable digits only when the PHP extension sends it so.
	 *
	 * The extension writes 6 or more trailing zeros as an exponent, which the
	 * server cannot count.
	 *
	 * @param float $value - Value to store.
	 *
	 * @return string
	 */
	private function get_float_payload( float $value ): string {
		$serialized = \serialize( $value );
		// Drop the type and semicolon around the shortest form of the number.
		$digits = \substr( $serialized, 2, - 1 );
		if ( 1 === \preg_match( '/^(\d)\.(\d+)E\+(\d+)$/', $digits, $matches ) ) {
			$digits = $matches[1] . \str_pad( \rtrim( $matches[2], '0' ), (int) $matches[3], '0' );
		}
		if ( 1 === \preg_match( '/^-?\d+$/', $digits ) && ! \str_ends_with( $digits, '000000' ) ) {
			return $digits;
		}
		return $serialized;
	}


	/**
	 * @return self
	 */
	public static function factory(): self {
		return new self();
	}
}
