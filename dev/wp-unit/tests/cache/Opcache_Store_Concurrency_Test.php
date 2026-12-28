<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

use Lipe\WP_Unit\Utils\PrivateAccess;
use Opcache_Store_Process;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

require_once \dirname( __DIR__, 2 ) . '/fixtures/Opcache_Store_Process.php';

/**
 * Several requests using one cache directory at once.
 *
 * Only separate processes compete for a lock, so these tests start real ones.
 */
#[CoversClass( Opcache_Store::class )]
final class Opcache_Store_Concurrency_Test extends \WP_UnitTestCase {
	private const string GROUP     = 'unit-tests';
	private const string KEY       = 'unit-tests:opcache-concurrency';
	private const int    PROCESSES = 6;

	private string $directory;

	private Opcache_Store $store;


	protected function setUp(): void {
		parent::setUp();
		$this->directory = get_temp_dir() . \uniqid( 'unit-tests-opcache-', true );
		$this->store = Opcache_Store::factory( $this->directory, \WP_Object_Cache::instance() );
		if ( 'Opcache' !== PrivateAccess::in()->call_private_method( \WP_Object_Cache::instance(), 'get_cache_type' ) ) {
			$this->markTestSkipped( 'Covered by the run on the OPcache handler.' );
		}
	}


	protected function tearDown(): void {
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->directory, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		/** @var \SplFileInfo $file */
		foreach ( $files as $file ) {
			$file->isDir() ? \rmdir( $file->getPathname() ) : \unlink( $file->getPathname() );
		}
		unset( $files );
		\rmdir( $this->directory );
		parent::tearDown();
	}


	/**
	 * @param string[] $ini
	 */
	#[DataProvider( 'providerOpcache' )]
	public function test_add_has_one_winner( array $ini, string $message ): void {
		$winners = $this->run_together( \array_fill( 0, self::PROCESSES, 'add-many' ), 100, $ini );

		$rounds = \array_merge( ...$winners );
		\sort( $rounds );
		$this->assertSame( \range( 1, 100 ), $rounds, $message );
	}


	/**
	 * @param string[] $ini
	 */
	#[DataProvider( 'providerOpcache' )]
	public function test_add_on_expired_key_has_one_winner( array $ini, string $message ): void {
		$keys = \array_map( function( int $round ): string {
			return self::KEY . "-{$round}";
		}, \range( 1, 100 ) );
		$this->store->set_multiple( \array_fill_keys( $keys, 'expired' ), self::GROUP, - 1 );

		$winners = $this->run_together( \array_fill( 0, self::PROCESSES, 'add-many-expired' ), 100, $ini );

		$rounds = \array_merge( ...$winners );
		\sort( $rounds );
		$this->assertSame( \range( 1, 100 ), $rounds, $message );
	}


	/**
	 * @param string[] $ini
	 */
	#[DataProvider( 'providerOpcache' )]
	public function test_increment_counts_every_call( array $ini, string $message ): void {
		$this->store->set( self::KEY, 0, self::GROUP );

		$counts = $this->run_together( \array_fill( 0, self::PROCESSES, 'incr-many' ), 100, $ini );

		$counts = \array_merge( ...$counts );
		\sort( $counts );
		$this->assertSame( \range( 1, 600 ), $counts, "Each call gets its own count: {$message}" );
		$this->assertSame( 600, $this->store->get( self::KEY, self::GROUP ), "The total is exact: {$message}" );
	}


	/**
	 * @param string[] $ini
	 */
	#[DataProvider( 'providerOpcache' )]
	public function test_reads_during_writes_get_whole_values( array $ini, string $message ): void {
		$this->store->set( self::KEY, \array_fill( 0, 2_000, 0 ), self::GROUP );

		$results = $this->run_together( [ 'set-many', 'set-many', 'get-many', 'get-many', 'get-many' ], 200, $ini );

		$this->assertSame( [ true ], \array_values( \array_unique( \array_merge( $results[0], $results[1] ) ) ), "Every write succeeds: {$message}" );
		$reads = $results[2] + $results[3] + $results[4];
		$this->assertArrayHasKey( 'whole', $reads, "Reads get values: {$message}" );
		$this->assertArrayNotHasKey( 'partial', $reads, "No read gets part of a value: {$message}" );
	}


	/**
	 * @param string[] $ini
	 */
	#[DataProvider( 'providerOpcache' )]
	public function test_flush_never_breaks_add( array $ini, string $message ): void {
		$results = $this->run_together( [ 'flush-many', 'add-many' ], 100, $ini );

		$this->assertSame( \range( 1, 100 ), $results[1], "Every key is free: {$message}" );
	}


	/**
	 * Any warning fails the process, such as deleting a file another request deleted.
	 *
	 * @param string[] $ini
	 */
	#[DataProvider( 'providerOpcache' )]
	public function test_flush_group_never_breaks_writes( array $ini, string $message ): void {
		$results = $this->run_together( [ 'flush-group-many', 'flush-group-many', 'set-many', 'set-many', 'get-many' ], 100, $ini );

		$this->assertSame( [ true ], \array_values( \array_unique( \array_merge( ...\array_slice( $results, 0, 4 ) ) ) ), "Every flush and write succeeds: {$message}" );
		$this->assertArrayNotHasKey( 'partial', $results[4], "No read gets part of a value: {$message}" );
	}


	/**
	 * Every flush deletes the lock files, which other processes are waiting on.
	 *
	 * @param string[] $ini
	 */
	#[DataProvider( 'providerOpcache' )]
	public function test_deleting_lock_files_never_breaks_locks( array $ini, string $message ): void {
		$this->store->set( self::KEY, 0, self::GROUP );

		$results = $this->run_together( [ 'flush-other-many', 'flush-other-many', 'incr-many', 'incr-many', 'incr-many', 'incr-many' ], 200, $ini );

		$counts = \array_merge( ...\array_slice( $results, 2 ) );
		\sort( $counts );
		$this->assertSame( [ true ], \array_values( \array_unique( \array_merge( $results[0], $results[1] ) ) ), "Every flush succeeds: {$message}" );
		$this->assertSame( \range( 1, 800 ), $counts, "Each call gets its own count: {$message}" );
	}


	/**
	 * @throws \JsonException
	 */
	public function test_flush_group_drops_files_from_opcache(): void {
		$this->store->set_multiple( [ 'first' => 1, 'second' => 2 ], self::GROUP );
		$this->backdate_values();
		$process = Opcache_Store_Process::factory( $this->directory, 'cached-flush', self::KEY, 1, [ '-d', 'opcache.enable_cli=1', '-d', 'opcache.cache_id=' . \uniqid( 'unit-tests-', true ) ] );
		$process->wait_until_ready();

		$process->release();

		$this->assertSame( [ 'flushed' => true, 'cached' => [], 'wasted' => true ], $process->finish() );
	}


	/**
	 * @throws \JsonException
	 */
	public function test_increment_ignores_stale_opcache(): void {
		$this->store->set( self::KEY, 5, self::GROUP );

		$count = $this->run_with_stale_opcache( 'cached-incr', 50 );

		$this->assertSame( 51, $count );
	}


	/**
	 * @throws \JsonException
	 */
	public function test_increment_during_write_ignores_stale_opcache(): void {
		$this->store->set( self::KEY, 5, self::GROUP );

		$count = $this->run_with_stale_opcache( 'cached-incr-nest', 50 );

		$this->assertSame( 51, $count );
	}


	/**
	 * Wasted memory is only freed by dropping every compiled file of the site.
	 *
	 * @throws \JsonException
	 */
	public function test_refused_add_wastes_no_opcache_memory(): void {
		$this->store->set( self::KEY, \array_fill( 0, 2_000, 0 ), self::GROUP );
		$this->backdate_values();
		$ini = [ '-d', 'opcache.enable_cli=1', '-d', 'opcache.cache_id=' . \uniqid( 'unit-tests-', true ) ];
		$process = Opcache_Store_Process::factory( $this->directory, 'cached-add', self::KEY, 100, $ini );
		$process->wait_until_ready();

		$process->release();

		$this->assertSame( [ 'added' => [], 'cached' => true, 'wasted' => 0 ], $process->finish() );
	}


	/**
	 * @throws \JsonException
	 */
	public function test_reading_stale_expired_value_keeps_new_one(): void {
		$this->store->set( self::KEY, 'expired', self::GROUP, - 1 );

		$stale = $this->run_with_stale_opcache( 'cached-get', 'new' );

		$this->assertFalse( $stale, 'The other process still sees the expired value.' );
		$this->assertSame( 'new', $this->store->get( self::KEY, self::GROUP ), 'The new value is not deleted.' );
	}


	/**
	 * A write can only be seen waiting by giving it time to finish.
	 */
	public function test_every_write_waits_for_lock(): void {
		$this->store->set_multiple( \array_fill_keys( [ 'set', 'replace', 'delete', 'incr', 'decr' ], 5 ), self::GROUP );
		$locks = $this->hold_free_locks();
		$processes = \array_map( function( string $action ): Opcache_Store_Process {
			return Opcache_Store_Process::factory( $this->directory, $action, $action );
		}, [ 'set', 'add', 'replace', 'delete', 'incr', 'decr', 'flush-many' ] );
		self::release_together( $processes );
		\usleep( 300_000 );

		$waiting = \array_map( function( Opcache_Store_Process $process ): bool {
			return $process->is_running();
		}, $processes );
		self::release( $locks );
		$results = self::finish_all( $processes );

		$this->assertSame( \array_fill( 0, 7, true ), $waiting, 'No write finishes while its key is locked.' );
		$this->assertSame( [ true, true ], \array_slice( $results, 0, 2 ), 'The writes finish once the lock is released.' );
	}


	#[DataProvider( 'providerReads' )]
	public function test_reads_ignore_locks( int $expire, int|false $expected, string $message ): void {
		$this->store->set( 'stored', 5, self::GROUP, $expire );
		$locks = $this->hold_free_locks();

		$stored = $this->run_once( 'get', 'stored' );
		$missing = $this->run_once( 'get', 'missing' );

		self::release( $locks );
		$this->assertSame( $expected, $stored, $message );
		$this->assertFalse( $missing, 'A missing value does not wait.' );
	}


	public function test_lock_is_released_after_exit(): void {
		$added = $this->run_once( 'exit', self::KEY );
		$replaced = $this->run_once( 'replace', self::KEY );

		$this->assertTrue( $added, 'Shutdown functions of the same request do not wait for its own lock.' );
		$this->assertTrue( $replaced, 'The next request gets the lock.' );
	}


	public function test_lock_is_released_after_exception(): void {
		$fail = function(): never {
			throw new \DomainException( 'Failed during a write.' );
		};
		try {
			$this->write_during_lock( $fail );
			$this->fail( 'The exception is not swallowed.' );
		} catch ( \DomainException ) {
			$locks = $this->hold_free_locks();
		}

		self::release( $locks );
		$this->assertCount( self::get_lock_count(), $locks );
	}


	/**
	 * Waiting here would let two requests wait for each other forever.
	 */
	public function test_write_during_lock_gives_up_on_locked_key(): void {
		$added = $this->write_during_lock( function(): bool {
			$locks = $this->hold_free_locks();
			$added = $this->store->add( 'another-key', 1, self::GROUP );
			self::release( $locks );
			return $added;
		} );

		$this->assertFalse( $added, 'Another request holds the lock.' );
		$this->assertTrue( $this->store->add( 'another-key', 1, self::GROUP ), 'The key was free.' );
	}


	public function test_write_during_lock_of_same_key(): void {
		$added = $this->write_during_lock( function(): bool {
			return $this->store->add( self::KEY, 1, self::GROUP );
		} );

		$this->assertTrue( $added, 'The write does not wait for its own lock.' );
		$this->assertCount( self::get_lock_count(), $this->hold_free_locks(), 'No lock is left behind.' );
	}


	/**
	 * The other requests may be about to write into the directory.
	 */
	public function test_flush_during_lock_keeps_directory_others_use(): void {
		$this->store->set( 'another-key', 1, self::GROUP );

		$this->write_during_lock( function(): bool {
			$locks = $this->hold_free_locks();
			$flushed = $this->store->flush();
			self::release( $locks );
			return $flushed;
		} );

		$this->assertFalse( $this->store->get( 'another-key', self::GROUP ), 'The value is gone.' );
		$this->assertCount( 1, (array) \glob( "{$this->directory}/*.group" ), 'The directory stays.' );
		$this->assertCount( self::get_lock_count(), (array) \glob( "{$this->directory}/*.lock" ), 'So do the lock files others hold.' );
	}


	/**
	 * Lock what no store has locked, as other requests writing to every key would.
	 *
	 * @return \SplFileObject[]
	 */
	private function hold_free_locks(): array {
		$suffix = PrivateAccess::in()->get_private_property( Opcache_Store::class, 'LOCK_SUFFIX' );
		$locks = \array_map( function( int $number ) use ( $suffix ): \SplFileObject {
			return new \SplFileObject( "{$this->directory}/{$number}{$suffix}", 'cb' );
		}, \range( 0, self::get_lock_count() - 1 ) );
		return \array_filter( $locks, function( \SplFileObject $lock ): bool {
			return $lock->flock( LOCK_EX | LOCK_NB );
		} );
	}


	/**
	 * Let OPcache keep the values, which it only does once a file is two seconds old.
	 */
	private function backdate_values(): void {
		$suffix = PrivateAccess::in()->get_private_property( Opcache_Store::class, 'CACHE_SUFFIX' );
		$files = (array) \glob( "{$this->directory}/*/*{$suffix}" );
		\array_walk( $files, function( string $file ): void {
			\touch( $file, \time() - 10 );
		} );
	}


	/**
	 * Run code as a value would while it is serialized for a write.
	 *
	 * @param \Closure(): bool $write
	 */
	private function write_during_lock( \Closure $write ): bool {
		$file = PrivateAccess::in()->call_private_method( $this->store, 'file_path', [ self::KEY, self::GROUP ] );
		return PrivateAccess::in()->call_private_method( $this->store, 'with_lock', [ $file, $write ] );
	}


	/**
	 * Run one process per action, all starting at the same moment.
	 *
	 * @param string[] $actions - Actions of `opcache-store-worker.php`.
	 * @param int      $rounds  - How often each process repeats its action.
	 * @param string[] $ini     - Settings passed to PHP.
	 *
	 * @return array<int, array<mixed>>
	 */
	private function run_together( array $actions, int $rounds, array $ini ): array {
		$this->backdate_values();
		$processes = \array_map( function( string $action ) use ( $rounds, $ini ): Opcache_Store_Process {
			return Opcache_Store_Process::factory( $this->directory, $action, self::KEY, $rounds, $ini );
		}, $actions );
		self::release_together( $processes );
		return self::finish_all( $processes );
	}


	/**
	 * @throws \JsonException
	 * @return array<mixed>|bool|int|string
	 */
	private function run_once( string $action, string $key ): array|bool|int|string {
		$process = Opcache_Store_Process::factory( $this->directory, $action, $key );
		$process->wait_until_ready();
		$process->release();
		return $process->finish();
	}


	/**
	 * Run one process on a value replaced after its OPcache kept the old one.
	 *
	 * This process has no OPcache, so its write leaves the other's copy stale.
	 *
	 * @throws \JsonException
	 * @return array<mixed>|bool|int|string
	 */
	private function run_with_stale_opcache( string $action, int|string $value ): array|bool|int|string {
		$this->backdate_values();
		$ini = [ '-d', 'opcache.enable_cli=1', '-d', 'opcache.revalidate_freq=60' ];
		$process = Opcache_Store_Process::factory( $this->directory, $action, self::KEY, 1, $ini );
		$process->wait_until_ready();
		$this->store->set( self::KEY, $value, self::GROUP );
		$process->release();
		return $process->finish();
	}


	/**
	 * @param Opcache_Store_Process[] $processes
	 */
	private static function release_together( array $processes ): void {
		\array_walk( $processes, function( Opcache_Store_Process $process ): void {
			$process->wait_until_ready();
		} );
		$start = \microtime( true ) + 0.02;
		\array_walk( $processes, function( Opcache_Store_Process $process ) use ( $start ): void {
			$process->release( $start );
		} );
	}


	/**
	 * @param Opcache_Store_Process[] $processes
	 *
	 * @return array<int, array<mixed>|bool|int|string>
	 */
	private static function finish_all( array $processes ): array {
		return \array_map( function( Opcache_Store_Process $process ): array|bool|int|string {
			return $process->finish();
		}, $processes );
	}


	/**
	 * @param \SplFileObject[] $locks
	 */
	private static function release( array $locks ): void {
		\array_walk( $locks, function( \SplFileObject $lock ): void {
			$lock->flock( LOCK_UN );
		} );
	}


	private static function get_lock_count(): int {
		return PrivateAccess::in()->get_private_property( Opcache_Store::class, 'LOCKS' );
	}


	/**
	 * @return array<string, array{expire: int, expected: int|false, message: string}>
	 */
	public static function providerReads(): array {
		return [
			'stored'  => [
				'expire'   => 0,
				'expected' => 5,
				'message'  => 'A stored value is read while its key is locked.',
			],
			'expired' => [
				'expire'   => - 1,
				'expected' => false,
				'message'  => 'An expired value is left for later instead of waiting.',
			],
		];
	}


	/**
	 * Only Windows shares one OPcache between processes.
	 *
	 * @return array<string, array{ini: string[], message: string}>
	 */
	public static function providerOpcache(): array {
		return [
			'files'   => [
				'ini'     => [ '-d', 'opcache.enable_cli=0' ],
				'message' => 'Reading the files directly.',
			],
			'opcache' => [
				'ini'     => [ '-d', 'opcache.enable_cli=1' ],
				'message' => 'OPcache may hold a replaced file.',
			],
		];
	}
}
