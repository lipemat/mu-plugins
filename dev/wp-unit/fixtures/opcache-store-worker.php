<?php
declare( strict_types=1 );

/**
 * One of several processes using an OPcache store at once.
 *
 * Prints `ready`, waits for a Unix timestamp to start at, then prints a JSON result.
 * A result over 4KB never arrives, because the pipe is only read afterward.
 *
 * Usage: php opcache-store-worker.php <directory> <action> <key> <rounds> <prefix> <salt>
 *
 * @see Opcache_Store_Process
 */

use Lipe\Mu\Cache\Groups;
use Lipe\Mu\Cache\Object_Cache_Base;
use Lipe\Mu\Cache\Opcache_Store;

const GROUP = 'unit-tests';

[ , $directory, $action, $key, $rounds, $table_prefix, $salt ] = $argv;

// What the cache needs from WordPress.
\define( 'ABSPATH', __DIR__ );
\define( 'DAY_IN_SECONDS', 86_400 );
\define( 'WP_CACHE_KEY_SALT', $salt );
function is_multisite(): bool {
	return false;
}

foreach ( [ 'ObjectCache', 'Groups', 'Stats', 'Store', 'Memcached_Requirements', 'MemcachedStandIn', 'Object_Cache_Base', 'Opcache_Store' ] as $file ) {
	require_once \dirname( __DIR__, 3 ) . "/src/Cache/{$file}.php";
}

// Any warning is a failed write, except when a file is deleted while it is read, which is a miss.
\set_error_handler( function( int $severity, string $message, string $file, int $line ): bool {
	if ( \str_starts_with( $message, 'include(' ) ) {
		return true;
	}
	throw new \ErrorException( $message, 0, $severity, $file, $line );
} );

// Only builds the keys which name the group directories.
$cache = new class() extends Object_Cache_Base {
	protected function get_cache_type(): string {
		return 'Opcache';
	}
};
$store = Opcache_Store::factory( $directory, $cache );
$range = \range( 1, (int) $rounds );

if ( 'exit' === $action ) {
	\register_shutdown_function( function() use ( $store, $key ): void {
		echo \json_encode( $store->add( $key, 'shutdown', GROUP ), JSON_THROW_ON_ERROR );
	} );
}

$files = [];
if ( \str_starts_with( $action, 'cached-' ) ) {
	$files = (array) \glob( $directory . '/*/*' . new \ReflectionClassConstant( Opcache_Store::class, 'CACHE_SUFFIX' )->getValue() );
	\array_map( \opcache_compile_file( ... ), $files );
}

// A different key which shares its lock with the key.
$get_path = function( string $id ) use ( $store ): string {
	return new \ReflectionMethod( $store, 'file_path' )->invoke( $store, $id, GROUP );
};
$neighbor = \array_find( \range( 1, 10_000 ), function( int $id ) use ( $get_path, $key ): bool {
	$locks = new \ReflectionClassConstant( Opcache_Store::class, 'LOCKS' )->getValue();
	return \crc32( \basename( $get_path( (string) $id ) ) ) % $locks === \crc32( \basename( $get_path( $key ) ) ) % $locks;
} );
$flush_group = function() use ( $store, $cache ): bool {
	return $store->flush_group( GROUP, function() use ( $store, $cache ): bool {
		return $store->set( $cache->key( Groups::FLUSH_KEY, GROUP ), \microtime(), GROUP );
	} );
};
$get_wasted = function(): int {
	return \opcache_get_status( false )['memory_usage']['wasted_memory'];
};

echo "ready\n";
$start = (float) \fgets( STDIN );
$wasted = \in_array( $action, [ 'cached-add', 'cached-flush' ], true ) ? $get_wasted() : 0;
while ( \microtime( true ) < $start ) {
	\usleep( 10 );
}

$result = match ( $action ) {
	'add-many'         => \array_values( \array_filter( $range, function( int $round ) use ( $store, $key ): bool {
		return $store->add( "{$key}-{$round}", \getmypid(), GROUP );
	} ) ),
	'add-many-expired' => \array_values( \array_filter( $range, function( int $round ) use ( $store, $key ): bool {
		$store->get( "{$key}-{$round}", GROUP );
		return $store->add( "{$key}-{$round}", \getmypid(), GROUP );
	} ) ),
	'incr-many'        => \array_map( function() use ( $store, $key ): int|false {
		return $store->increment( $key, 1, GROUP );
	}, $range ),
	'set-many'         => \array_map( function( int $round ) use ( $store, $key ): bool {
		return $store->set( $key, \array_fill( 0, 2_000, $round ), GROUP );
	}, $range ),
	'flush-many'       => \array_map( function() use ( $store ): bool {
		return $store->flush();
	}, $range ),
	'flush-group-many' => \array_map( $flush_group, $range ),
	'flush-other-many' => \array_map( function() use ( $store ): bool {
		$group = 'other-' . \getmypid();
		return $store->set( 'item', 1, $group ) && $store->flush_group( $group, fn(): bool => true );
	}, $range ),
	'get-many'         => \array_count_values( \array_map( function() use ( $store, $key ): string {
		$value = $store->get( $key, GROUP, $found );
		if ( ! $found ) {
			return 'missing';
		}
		return \is_array( $value ) && 2_000 === \count( $value ) && 1 === \count( \array_unique( $value ) ) ? 'whole' : 'partial';
	}, $range ) ),
	'exit'             => new \ReflectionMethod( $store, 'with_lock' )->invoke( $store, $get_path( $key ), function(): never {
		exit;
	} ),
	'cached-get',
	'get'              => $store->get( $key, GROUP ),
	'add'              => $store->add( $key, 1, GROUP ),
	'set'              => $store->set( $key, 1, GROUP ),
	'replace'          => $store->replace( $key, 1, GROUP ),
	'delete'           => $store->delete( $key, GROUP ),
	'cached-add'       => [
		'added'  => \array_filter( $range, function() use ( $store, $key ): bool {
			return $store->add( $key, 1, GROUP );
		} ),
		'cached' => [] !== $files && \array_all( $files, function( string $file ): bool {
			return \opcache_is_script_cached( $file );
		} ),
		'wasted' => $get_wasted() - $wasted,
	],
	'cached-flush'     => [
		'flushed' => $flush_group(),
		'cached'  => \array_intersect( \array_map( \realpath( ... ), $files ), \array_keys( \opcache_get_status()['scripts'] ) ),
		'wasted'  => $get_wasted() > $wasted,
	],
	'cached-incr-nest' => new \ReflectionMethod( $store, 'with_lock' )->invoke( $store, $get_path( (string) $neighbor ), function() use ( $store, $key ): int|false {
		return $store->increment( $key, 1, GROUP );
	} ),
	'cached-incr',
	'incr'             => $store->increment( $key, 1, GROUP ),
	'decr'             => $store->decrement( $key, 1, GROUP ),
};

echo \json_encode( $result, JSON_THROW_ON_ERROR );
