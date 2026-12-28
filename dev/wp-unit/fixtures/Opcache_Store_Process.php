<?php
declare( strict_types=1 );

/**
 * A separate PHP process running one action of `opcache-store-worker.php`.
 */
final class Opcache_Store_Process {
	/**
	 * Seconds before a process is considered stuck.
	 */
	private const int TIMEOUT = 30;

	/**
	 * @var resource
	 */
	private $process;

	/**
	 * @var array<int, resource>
	 */
	private array $pipes;


	/**
	 * Start the process, and wait until it is ready for `release()`.
	 *
	 * @param string   $directory - Directory of the store.
	 * @param string   $action    - Action to run.
	 * @param string   $key       - Key to use.
	 * @param int      $rounds    - How often the repeating actions run.
	 * @param string[] $ini       - Settings passed to PHP.
	 */
	public function __construct( string $directory, string $action, string $key, int $rounds, array $ini ) {
		// Both processes must find a group in the same directory.
		$prefix = (string) \WP_Object_Cache::instance()->get_prefix( \WP_Object_Cache::DEFAULT_GROUP );
		$command = [ PHP_BINARY, ...$ini, __DIR__ . '/opcache-store-worker.php', $directory, $action, $key, (string) $rounds, $prefix, WP_CACHE_KEY_SALT ];
		$process = \proc_open( $command, [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'pipe', 'w' ] ], $pipes );
		if ( ! \is_resource( $process ) ) {
			throw new \RuntimeException( 'Unable to start a process.' );
		}
		$this->process = $process;
		$this->pipes = $pipes;
	}


	public function wait_until_ready(): void {
		if ( "ready\n" !== \fgets( $this->pipes[1] ) ) {
			throw new \RuntimeException( (string) \stream_get_contents( $this->pipes[2] ) );
		}
	}


	/**
	 * Let the process act.
	 *
	 * @param float $start - Unix timestamp to act at.
	 */
	public function release( float $start = 0 ): void {
		\fwrite( $this->pipes[0], "{$start}\n" );
	}


	public function is_running(): bool {
		return \proc_get_status( $this->process )['running'];
	}


	/**
	 * Get the result of the process.
	 *
	 * @throws \JsonException
	 * @return array<mixed>|bool|int|string
	 */
	public function finish(): array|bool|int|string {
		$deadline = \microtime( true ) + self::TIMEOUT;
		while ( $this->is_running() && \microtime( true ) < $deadline ) {
			\usleep( 1_000 );
		}
		if ( $this->is_running() ) {
			\proc_terminate( $this->process );
			throw new \RuntimeException( 'The process is stuck.' );
		}
		$output = (string) \stream_get_contents( $this->pipes[1] );
		$errors = (string) \stream_get_contents( $this->pipes[2] );
		\array_map( \fclose( ... ), $this->pipes );
		\proc_close( $this->process );
		if ( '' !== $errors || ! \json_validate( $output ) ) {
			throw new \RuntimeException( $output . $errors );
		}
		return \json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
	}


	/**
	 * @param string   $directory - Directory of the store.
	 * @param string   $action    - Action to run.
	 * @param string   $key       - Key to use.
	 * @param int      $rounds    - How often the repeating actions run.
	 * @param string[] $ini       - Settings passed to PHP.
	 *
	 * @return self
	 */
	public static function factory( string $directory, string $action, string $key, int $rounds = 1, array $ini = [] ): self {
		return new self( $directory, $action, $key, $rounds, $ini );
	}
}
