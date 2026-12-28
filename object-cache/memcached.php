<?php
declare( strict_types=1 );

/*
Plugin Name: Memcached
Description: MemcacheD backend for the WP Object Cache.
Version: 10.0.0
Author: Mat Lipe

As of version 6, this requires MemcacheD to be available and
does not support Memcache.
*/

use Lipe\Mu\Cache\GroupsBatchLastFlushed;
use Lipe\Mu\Cache\Memcached_Store;
use Lipe\Mu\Cache\Object_Cache_Base;
use Lipe\Mu\Cache\ObjectCache;
use Lipe\Mu\Cache\StoreOperations;

// Stop direct access
if ( ! \defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! \defined( 'WP_OBJECT_CACHE_COMPRESS' ) ) {
	\define( 'WP_OBJECT_CACHE_COMPRESS', false );
}

final class WP_Object_Cache extends Object_Cache_Base implements ObjectCache, GroupsBatchLastFlushed {
	use StoreOperations;

	public const string DEFAULT_GROUP = 'default';


	public function __construct() {
		global $memcached_servers;

		$this->store = Memcached_Store::factory( $memcached_servers ?? [ '127.0.0.1:11211' ], WP_OBJECT_CACHE_COMPRESS );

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
		return 'Memcached';
	}
}
