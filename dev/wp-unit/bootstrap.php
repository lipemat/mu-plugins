<?php
declare( strict_types=1 );

use Lipe\WP_Unit\Utils\PrivateAccess;

$GLOBALS['wp_tests_options']['permalink_structure'] = '%postname%/';

require __DIR__ . '/helpers.php';
require __DIR__ . '/wp-tests-config.php';

// Prevent side effects from the current install's plugins.
require_once WP_UNIT_DIR . '/includes/functions.php';
tests_add_filter( 'option_active_plugins', '__return_empty_array', 99 );
tests_add_filter( 'site_option_active_sitewide_plugins', '__return_empty_array', 99 );

tests_add_filter( 'muplugins_loaded', function(): void {
	// vendor/lipemat/mu-plugins/dev/wp-unit -> vendor/autoload.php.
	if ( \is_readable( \dirname( __DIR__, 4 ) . '/autoload.php' ) ) {
		require_once \dirname( __DIR__, 4 ) . '/autoload.php';
	}

	require_once \dirname( __DIR__, 2 ) . '/load.php';
}, 1 );

// Load the WP-Unit environment.
require BOOTSTRAP;

// The last test leaves its files in the cache directory. Never flush Memcached here, which local sites share.
\register_shutdown_function( function(): void {
	if ( 'Opcache' === PrivateAccess::in()->call_private_method( \WP_Object_Cache::instance(), 'get_cache_type' ) ) {
		wp_cache_flush();
	}
} );
