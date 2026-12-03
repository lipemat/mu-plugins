<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * A handler which reads many groups' `last_flushed` values in one backend round trip.
 *
 * @version 1.0.0
 */
interface GroupsBatchLastFlushed {
	/**
	 * Read several groups' `last_flushed` values from the backend in one batch.
	 *
	 * Groups left out of the result fall back to a single read.
	 *
	 * @param string[] $groups - Persistent groups sharing the current prefix.
	 *
	 * @return array<array-key, string|false> Value by group, `false` when missing.
	 */
	public function fetch_group_last_flushed_multiple( array $groups ): array;
}
