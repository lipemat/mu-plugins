<?php
declare( strict_types=1 );

/**
 * One of several processes using a locked store at once.
 *
 * Prints `ready`, waits for a Unix timestamp to start at, then prints a JSON result.
 * A result over 4KB never arrives, because the pipe is only read afterward.
 *
 * Usage: php locked-store-worker.php <directory> <action> <key> <rounds>
 *
 * @see Locked_Store_Process
 */

use Lipe\Mu\Cache\Locked_Store;
use Lipe\Mu\Cache\Opcache_Store;

const GROUP = 'unit-tests';

// The store only loads inside WordPress.
\define( 'ABSPATH', __DIR__ );

foreach ( [ 'ObjectCache', 'Store', 'Memcached_Rules', 'BatchWrites', 'MemcachedStandIn', 'Object_Cache_Base', 'Opcache_Store', 'Locked_Store' ] as $file ) {
	require_once \dirname( __DIR__, 3 ) . "/src/Cache/{$file}.php";
}

// Any warning is a failed write, except when a file is deleted while it is read, which is a miss.
\set_error_handler( function( int $severity, string $message, string $file, int $line ): bool {
	if ( \str_starts_with( $message, 'include(' ) ) {
		return true;
	}
	throw new \ErrorException( $message, 0, $severity, $file, $line );
} );

[ , $directory, $action, $key, $rounds ] = $argv;
$store = Locked_Store::factory( $directory );
$range = \range( 1, (int) $rounds );

if ( 'exit' === $action ) {
	\register_shutdown_function( function() use ( $store, $key ): void {
		echo \json_encode( $store->add( $key, 'shutdown', GROUP ), JSON_THROW_ON_ERROR );
	} );
}

$files = [];
if ( \str_starts_with( $action, 'cached-' ) ) {
	$files = (array) \glob( $directory . '/*' . new \ReflectionClassConstant( Opcache_Store::class, 'CACHE_SUFFIX' )->getValue() );
	\array_map( \opcache_compile_file( ... ), $files );
}

// A different key which shares its lock with the key.
$neighbor = \array_find( \range( 1, 10_000 ), function( int $id ) use ( $key ): bool {
	$locks = new \ReflectionClassConstant( Locked_Store::class, 'LOCKS' )->getValue();
	return \crc32( (string) $id ) % $locks === \crc32( $key ) % $locks;
} );
$get_wasted = function(): int {
	return \opcache_get_status( false )['memory_usage']['wasted_memory'];
};

echo "ready\n";
$start = (float) \fgets( STDIN );
$wasted = 'cached-add' === $action ? $get_wasted() : 0;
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
	'get-many'         => \array_count_values( \array_map( function() use ( $store, $key ): string {
		$value = $store->get( $key, GROUP, $found );
		if ( ! $found ) {
			return 'missing';
		}
		return \is_array( $value ) && 2_000 === \count( $value ) && 1 === \count( \array_unique( $value ) ) ? 'whole' : 'partial';
	}, $range ) ),
	'exit'             => new \ReflectionMethod( $store, 'with_lock' )->invoke( $store, $key, function(): never {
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
	'cached-incr-nest' => new \ReflectionMethod( $store, 'with_lock' )->invoke( $store, (string) $neighbor, function() use ( $store, $key ): int|false {
		return $store->increment( $key, 1, GROUP );
	} ),
	'cached-incr',
	'incr'             => $store->increment( $key, 1, GROUP ),
	'decr'             => $store->decrement( $key, 1, GROUP ),
};

echo \json_encode( $result, JSON_THROW_ON_ERROR );
