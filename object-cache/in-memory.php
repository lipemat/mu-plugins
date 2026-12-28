<?php
declare( strict_types=1 );

/*
Plugin Name: In-memory
Description: In-memory backend for the WP Object Cache, with the results Memcached would give.
Version: 1.0.0
Author: Mat Lipe

Intended for test suites. Only used when `OBJECT_CACHE_HANDLER` is `in-memory.php`.
*/

use Lipe\Mu\Cache\GroupsBatchLastFlushed;
use Lipe\Mu\Cache\In_Memory_Store;
use Lipe\Mu\Cache\Object_Cache_Base;
use Lipe\Mu\Cache\ObjectCache;
use Lipe\Mu\Cache\StoreOperations;

// Stop direct access
if ( ! \defined( 'ABSPATH' ) ) {
	exit;
}

final class WP_Object_Cache extends Object_Cache_Base implements ObjectCache, GroupsBatchLastFlushed {
	use StoreOperations;

	public const string DEFAULT_GROUP = 'default';


	public function __construct() {
		$this->store = In_Memory_Store::factory();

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
		return 'In-memory';
	}
}
