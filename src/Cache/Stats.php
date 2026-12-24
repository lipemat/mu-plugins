<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * Operation counts, sizes and timings of the object cache, kept while `WP_DEBUG` is on.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 1.0.1
 *
 * @phpstan-type STAT self::STAT_*|COUNTER
 * @phpstan-type COUNTER self::COUNTER_*
 * @phpstan-type OPERATION array{
 *     group: string,
 *     key: string,
 *     size: float,
 *     time: float,
 *     result: STAT,
 *     backtrace?: string,
 *     count: positive-int
 * }
 * @phpstan-type REPORT array{
 *     totals: array{
 *          query_time: float,
 *          size: float,
 *     },
 *     operation_counts: array<STAT, int>,
 *     operations: array<STAT, array<string, OPERATION>>,
 *     groups: string[],
 *     slow-ops: array<STAT, array<string, OPERATION>>,
 *     slow-ops-groups: string[],
 * }
 */
final class Stats {
	public const string STAT_ADD          = 'add';
	public const string STAT_DECR         = 'decr';
	public const string STAT_DELETE       = 'delete';
	public const string STAT_DELETE_MULTI = 'delete_multi';
	/**
	 * Found in the persistent cache.
	 */
	public const string STAT_EXTERNAL  = 'external';
	public const string STAT_GET       = 'get';
	public const string STAT_GET_MULTI = 'get_multi';
	public const string STAT_INCR      = 'incr';
	public const string STAT_MISS      = 'miss';
	public const string STAT_REPLACE   = 'replace';
	public const string STAT_SET       = 'set';
	public const string STAT_SET_MULTI = 'set_multi';
	public const string STAT_SLOW_OPS  = 'slow-ops';

	/**
	 * Round trips to the backend.
	 */
	public const string COUNTER_GET       = 'backend_get';
	public const string COUNTER_GET_MULTI = 'backend_get_multi';
	public const string COUNTER_SET       = 'backend_set';
	/**
	 * `last_flushed` reads through the public `get()`.
	 */
	public const string COUNTER_NESTED_LAST_FLUSHED = 'nested_last_flushed';

	/**
	 * Seconds after which an operation is logged as slow.
	 */
	private const float SLOW_SECONDS = 0.005;

	/**
	 * Count of how many times each operation was called.
	 *
	 * @phpstan-var array<STAT, int>
	 */
	private(set) array $counts = [];

	/**
	 * Values read from the persistent cache.
	 */
	private(set) int $hits = 0;

	/**
	 * Values missing from the persistent cache.
	 */
	private(set) int $misses = 0;

	/**
	 * Information on every called operation, by group.
	 *
	 * @phpstan-var array<string, array<array{0: STAT, 1: string, 2: float, 3: float, 4: string, 5?: string}>>
	 */
	private array $operations = [];

	/**
	 * Total size of all data added and retrieved from the cache.
	 */
	private float $size_total = 0;

	/**
	 * Total time spent on all cache operations.
	 */
	private float $time_total = 0;

	/**
	 * Microtime the timer was started.
	 */
	private float $time_start = 0;


	/**
	 * @param bool $enabled - Whether anything is recorded.
	 */
	public function __construct(
		private readonly bool $enabled
	) {
		$this->reset();
	}


	/**
	 * Record an operation.
	 *
	 * @phpstan-param STAT $action
	 *
	 * @param string       $action  - Operation performed.
	 * @param string       $group   - Where the cache contents are grouped.
	 * @param int|string   $id      - Key or keys the operation used.
	 * @param float        $elapsed - Seconds the operation took.
	 * @param mixed        $sizable - Data whose size is recorded.
	 */
	public function record( string $action, string $group, int|string $id, float $elapsed = 0, mixed $sizable = '' ): void {
		if ( ! $this->enabled || Groups::FLUSH_KEY === $id ) {
			return;
		}
		$this->counts[ $action ] ??= 0;
		++ $this->counts[ $action ];

		if ( self::STAT_MISS === $action ) {
			++ $this->misses;
		}
		if ( self::STAT_EXTERNAL === $action ) {
			++ $this->hits;
		}

		$size = $this->get_data_size( $sizable );
		$this->size_total += $size;

		if ( $elapsed > self::SLOW_SECONDS ) {
			++ $this->counts[ self::STAT_SLOW_OPS ];
			$backtrace = '';
			if ( \function_exists( 'wp_debug_backtrace_summary' ) ) {
				$backtrace = wp_debug_backtrace_summary();
			}
			$this->operations[ self::STAT_SLOW_OPS ][] = [ $action, (string) $id, $size, $elapsed, $group, $backtrace ];
		}

		$this->operations[ $group ][] = [ $action, (string) $id, $size, $elapsed, $group ];
	}


	/**
	 * Increment a counter.
	 *
	 * The `external` stat tracks per key access but calls like get_multi()
	 * may access multiple keys in a single round-trip. The backend counters track
	 * the number of round-trips to the backend.
	 *
	 * @phpstan-param COUNTER $counter
	 *
	 * @param string          $counter - Counter to increment.
	 */
	public function increment( string $counter ): void {
		if ( $this->enabled ) {
			++ $this->counts[ $counter ];
		}
	}


	/**
	 * Start timing an operation.
	 */
	public function timer_start(): void {
		if ( $this->enabled ) {
			$this->time_start = \microtime( true );
		}
	}


	/**
	 * Seconds elapsed since the timer was started.
	 *
	 * @return float
	 */
	public function timer_stop(): float {
		if ( ! $this->enabled ) {
			return 0;
		}
		$total = \microtime( true ) - $this->time_start;
		$this->time_total += $total;
		return $total;
	}


	/**
	 * Clear everything recorded, keeping every count's key.
	 */
	public function reset(): void {
		$this->operations = [];
		$this->hits = 0;
		$this->misses = 0;
		$this->size_total = 0;
		$this->time_total = 0;
		$this->counts = [
			self::STAT_ADD                    => 0,
			self::COUNTER_GET                 => 0,
			self::COUNTER_GET_MULTI           => 0,
			self::COUNTER_SET                 => 0,
			self::STAT_DECR                   => 0,
			self::STAT_DELETE                 => 0,
			self::STAT_DELETE_MULTI           => 0,
			self::STAT_EXTERNAL               => 0,
			self::STAT_GET                    => 0,
			self::STAT_GET_MULTI              => 0,
			self::STAT_INCR                   => 0,
			self::STAT_MISS                   => 0,
			self::COUNTER_NESTED_LAST_FLUSHED => 0,
			self::STAT_REPLACE                => 0,
			self::STAT_SET                    => 0,
			self::STAT_SET_MULTI              => 0,
			self::STAT_SLOW_OPS               => 0,
		];
	}


	/**
	 * Everything recorded, grouped by operation.
	 *
	 * @phpstan-return REPORT
	 */
	public function get_report(): array {
		$operations = [];
		$groups = [];
		$slow_operations = [];
		$slow_groups = [];

		foreach ( $this->operations as $group => $ops ) {
			foreach ( $ops as $data ) {
				[ $action, $key, $size, $time ] = $data;

				$values = [
					'group'  => $data[4],
					'key'    => $key,
					'size'   => $size,
					'time'   => $time,
					'result' => $action,
					'count'  => 1,
				];

				if ( self::STAT_SLOW_OPS === $group ) {
					$values['backtrace'] = $data[5] ?? '';
					$this->add_to_report( $slow_operations, "{$key}.{$group}", $values );
					$slow_groups[ $data[4] ] = $data[4];
				} else {
					$this->add_to_report( $operations, "{$key}.{$group}", $values );
					$groups[ $data[4] ] = $data[4];
				}
			}
		}

		return [
			'totals'           => [
				'query_time' => $this->time_total,
				'size'       => $this->size_total,
			],
			'operation_counts' => $this->counts,
			'operations'       => $operations,
			'groups'           => \array_values( $groups ),
			'slow-ops'         => $slow_operations,
			'slow-ops-groups'  => \array_values( $slow_groups ),
		];
	}


	/**
	 * Add an operation to a report, totaling repeats of the same key.
	 *
	 * @phpstan-param array<STAT, array<string, OPERATION>> $report
	 * @phpstan-param OPERATION                             $operation
	 *
	 * @param array                                         $report    - Report to add to.
	 * @param string                                        $stat_key  - Key and group of the operation.
	 * @param array                                         $operation - Operation to add.
	 */
	private function add_to_report( array &$report, string $stat_key, array $operation ): void {
		$action = $operation['result'];
		if ( isset( $report[ $action ][ $stat_key ] ) ) {
			++ $report[ $action ][ $stat_key ]['count'];
			$report[ $action ][ $stat_key ]['size'] += $operation['size'];
			$report[ $action ][ $stat_key ]['time'] += $operation['time'];
		} else {
			$report[ $action ][ $stat_key ] = $operation;
		}
	}


	/**
	 * Size of the data, in bytes.
	 *
	 * @param mixed $data - Data to measure.
	 *
	 * @return int
	 */
	private function get_data_size( mixed $data ): int {
		if ( \is_scalar( $data ) ) {
			return \strlen( (string) $data );
		}
		return \strlen( \serialize( $data ) );
	}


	/**
	 * @param bool $enabled - Whether anything is recorded.
	 *
	 * @return self
	 */
	public static function factory( bool $enabled ): self {
		return new self( $enabled );
	}
}
