<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

/**
 * Memoized `last_flushed` values of the groups sharing one cache prefix.
 *
 * Loaded manually by `object-cache/base.php` because the drop-in runs
 * before the Composer autoloader is registered.
 *
 * @version 1.0.1
 */
final class Groups {
	/**
	 * Key used to store the last time a group was flushed.
	 *
	 * @notice NOT the same as the `last_changed` value used in WordPress core!
	 */
	public const string FLUSH_KEY = 'group_last_flushed';

	/**
	 * Core blog groups whose `last_flushed` is preloaded, from profiling a warm home page.
	 */
	private const array PRELOAD_BLOG_GROUPS = [
		'category_relationships',
		'default',
		'options',
		'post-queries',
		'post_format_relationships',
		'post_meta',
		'post_tag_relationships',
		'posts',
		'term-queries',
		'terms',
		'transient',
	];

	/**
	 * `last_flushed` value for this request, by group.
	 *
	 * @var array<array-key, string>
	 */
	private array $last_flushed = [];

	/**
	 * Groups a preload found no stored value for.
	 *
	 * @var array<array-key, true>
	 */
	private array $preload_misses = [];

	/**
	 * Whether the known groups were read, which waits for the first persistent group.
	 */
	private bool $is_preloaded = false;


	/**
	 * @param Object_Cache_Base $cache  - Cache the groups are stored in.
	 * @param string|int        $prefix - Prefix shared by the groups.
	 */
	public function __construct(
		private readonly Object_Cache_Base $cache,
		private readonly string|int $prefix
	) {
	}


	/**
	 * Get a group's memoized `last_flushed` value, reading it on first use.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return string
	 */
	public function get_last_flushed( string $group ): string {
		if ( isset( $this->last_flushed[ $group ] ) ) {
			return $this->last_flushed[ $group ];
		}
		$last_flushed = $this->cache->get_from_runtime_cache( self::FLUSH_KEY, $group );
		if ( ! \is_string( $last_flushed ) && $this->is_persistent_group( $group ) ) {
			$last_flushed = $this->fetch( $group );
		}
		if ( \is_string( $last_flushed ) ) {
			$this->last_flushed[ $group ] = $last_flushed;
		} else {
			$this->last_flushed[ $group ] = $this->generate();
			$this->cache->set( self::FLUSH_KEY, $this->last_flushed[ $group ], $group );
		}
		return $this->last_flushed[ $group ];
	}


	/**
	 * Store a new `last_flushed` value, so every existing key in the group misses.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return bool
	 */
	public function flush( string $group ): bool {
		$value = $this->generate();
		$this->last_flushed[ $group ] = $value;
		return $this->cache->set( self::FLUSH_KEY, $value, $group );
	}


	/**
	 * Read a persistent group's stored `last_flushed` value.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return string|false The stored value, or `false` when missing.
	 */
	private function fetch( string $group ): string|false {
		if ( ! $this->is_preloaded ) {
			$this->is_preloaded = true;
			$this->preload();
		}
		if ( isset( $this->last_flushed[ $group ] ) ) {
			return $this->last_flushed[ $group ];
		}
		if ( isset( $this->preload_misses[ $group ] ) ) {
			return false;
		}
		return $this->cache->fetch_group_last_flushed( $group );
	}


	/**
	 * New `last_flushed` value, stored whitespace-free so reads use it as is.
	 *
	 * @return string
	 */
	private function generate(): string {
		return $this->cache->strip_whitespace( \microtime() );
	}


	/**
	 * Memoize every known persistent group's `last_flushed` in one batch.
	 */
	private function preload(): void {
		if ( ! $this->cache instanceof GroupsBatchLastFlushed ) {
			return;
		}
		$values = $this->cache->fetch_group_last_flushed_multiple( $this->get_preload_groups() );
		foreach ( $values as $group => $value ) {
			if ( \is_string( $value ) ) {
				$this->last_flushed[ $group ] ??= $value;
			} else {
				$this->preload_misses[ $group ] = true;
			}
		}
	}


	/**
	 * Known persistent groups using this prefix: the global groups and core blog groups.
	 *
	 * @return string[]
	 */
	private function get_preload_groups(): array {
		$groups = \array_map( \strval( ... ), \array_keys( $this->cache->global_groups ) );
		$groups = \array_unique( [ ...$groups, ...self::PRELOAD_BLOG_GROUPS ] );
		$groups = \array_filter( $groups, function( string $group ): bool {
			return $this->is_persistent_group( $group ) && $this->prefix === $this->cache->get_prefix( $group );
		} );
		return \array_values( $groups );
	}


	/**
	 * Whether a group is stored beyond the current request.
	 *
	 * @param string $group - Where the cache contents are grouped.
	 *
	 * @return bool
	 */
	private function is_persistent_group( string $group ): bool {
		return ! $this->cache->is_non_persistent_group( $group );
	}


	/**
	 * @param Object_Cache_Base $cache  - Cache the groups are stored in.
	 * @param string|int        $prefix - Prefix shared by the groups.
	 *
	 * @return self
	 */
	public static function factory( Object_Cache_Base $cache, string|int $prefix ): self {
		return new self( $cache, $prefix );
	}
}
