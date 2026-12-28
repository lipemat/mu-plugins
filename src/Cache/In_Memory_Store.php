<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * Keeps values in the PHP process, with the results Memcached would give.
 *
 * Values outlive the store which wrote them, until `flush()` or `reset()`.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 1.2.0
 *
 * @phpstan-import-type NEW_ITEM from MemcachedStandIn
 */
final class In_Memory_Store implements Store {
	use MemcachedStandIn;

	/**
	 * Values by built cache key, shared by every instance.
	 *
	 * @phpstan-var array<array-key, NEW_ITEM>
	 */
	private static array $items = [];


	/**
	 * @param Memcached_Requirements $rules - Rules of the server this store stands in for.
	 */
	public function __construct( Memcached_Requirements $rules ) {
		$this->rules = $rules;
	}


	public function get_bucket( string $group ): string {
		return Object_Cache_Base::DEFAULT_GROUP;
	}


	/**
	 * The values under the old keys are gone when the process ends.
	 *
	 * @param string           $group           - Where the cache contents are grouped.
	 * @param \Closure(): bool $groups_flush_cb - Store a new `last_flushed` value.
	 *
	 * @return bool
	 */
	public function flush_group( string $group, \Closure $groups_flush_cb ): bool {
		return $groups_flush_cb();
	}


	public function flush(): bool {
		self::reset();
		return true;
	}


	/**
	 * Get an item, whether or not it expired.
	 *
	 * @param string $key   - Built cache key.
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @phpstan-return NEW_ITEM|null
	 */
	private function find( string $key, string $group ): ?array {
		return self::$items[ $key ] ?? null;
	}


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
	private function save( string $key, array $item, mixed $value, string $group ): bool {
		self::$items[ $key ] = $item;
		return true;
	}


	private function remove( string $key, string $group ): void {
		unset( self::$items[ $key ] );
	}


	/**
	 * Remove every value.
	 */
	public static function reset(): void {
		self::$items = [];
	}


	/**
	 * @return self
	 */
	public static function factory(): self {
		return new self( Memcached_Requirements::factory() );
	}
}
