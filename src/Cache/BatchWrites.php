<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * Writes of many keys, made of one write per key.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 1.0.0
 *
 * @phpstan-require-implements Store
 */
trait BatchWrites {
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
}
