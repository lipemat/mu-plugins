<?php
declare( strict_types=1 );
/*
Plugin Name: WordPress Opcache Cache Plugin
Description: Opcache Object Cache plugin for WordPress.
Version: 8.0.0
Author: Mat Lipe
*/

/**
 * @notice   You must set opcache to validate timestamps otherwise
 *         you'll have to manually clear the cache any time you update a
 *         setting or post or whatever.
 *
 * @example  `opcache.validate_timestamps=1`
 * @example  `opcache.revalidate_freq=0`- No delay
 * @example  `opcache.revalidate_freq=60` - Up to a 60-second delay before seeing changes
 *
 */

use Lipe\Mu\Cache\GroupsBatchLastFlushed;
use Lipe\Mu\Cache\Object_Cache_Base;
use Lipe\Mu\Cache\ObjectCache;
use Lipe\Mu\Cache\Opcache_Store;

// Stop direct access
if ( ! \defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! \defined( 'WP_CACHE_DIR' ) ) {
	\define( 'WP_CACHE_DIR', WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'cache' );
}

final class WP_Object_Cache extends Object_Cache_Base implements ObjectCache, GroupsBatchLastFlushed {
	public const string DEFAULT_GROUP = 'default';


	public function __construct() {
		$this->store = Opcache_Store::factory( WP_CACHE_DIR );

		parent::__construct();
	}


	/**
	 * __clone not allowed
	 */
	private function __clone() {
	}


	/**
	 * Use for stat reports.
	 *
	 * @return string
	 */
	protected function get_cache_type(): string {
		return 'Opcache';
	}
}
