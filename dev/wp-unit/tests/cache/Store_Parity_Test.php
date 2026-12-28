<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\In_Memory_Store;
use Lipe\Mu\Cache\Memcached_Requirements;
use Lipe\Mu\Cache\Memcached_Store;
use Lipe\Mu\Cache\Opcache_Store;
use Lipe\Mu\Cache\Store;
use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;

/**
 * Every store returns what a real Memcached server returns for the same calls.
 *
 * Never flush here: the server is shared with local sites.
 *
 * Extends PHPUnit's own case because `WP_UnitTestCase` flushes before each test.
 *
 * @phpstan-type KEYS array{
 *     first: string,
 *     second: string,
 *     third: string,
 *     unicode: string,
 *     longest: string,
 *     "too-long": string
 * }
 */
#[CoversClass( In_Memory_Store::class )]
#[CoversClass( Memcached_Requirements::class )]
#[CoversClass( Opcache_Store::class )]
final class Store_Parity_Test extends TestCase {
	private const string GROUP = 'unit-tests-parity';

	/**
	 * Largest payload of a 250 byte key: `1048576 - 250 - 59`.
	 */
	private const int LARGEST_STRING = 1_048_267;

	/**
	 * Largest serialized payload of a 250 byte key: `1048576 - 250 - 63`.
	 */
	private const int LARGEST_SERIALIZED = 1_048_263;

	private Memcached_Store $memcached;

	/**
	 * Kept out of `WP_CACHE_DIR`, which holds the site's own cache.
	 */
	private string $directory;

	private Opcache_Store $opcache;

	/**
	 * @phpstan-var KEYS
	 */
	private array $keys;


	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		if ( 'Memcached' !== PrivateAccess::in()->call_private_method( \WP_Object_Cache::instance(), 'get_cache_type' ) ) {
			self::markTestSkipped( 'Covered by the run on the Memcached handler.' );
		}
	}


	protected function setUp(): void {
		parent::setUp();
		$this->memcached = Memcached_Store::factory( $GLOBALS['memcached_servers'] ?? [ '127.0.0.1:11211' ], false );
		$this->keys = self::get_unique_keys();
		$this->directory = \sys_get_temp_dir() . '/' . \uniqid( 'unit-tests-parity-', true );
		$this->opcache = Opcache_Store::factory( $this->directory, \WP_Object_Cache::instance() );
		$is_reachable = $this->memcached->set( $this->keys['first'], 'reachable', self::GROUP, 60 );
		$this->assertTrue( $is_reachable, 'Parity is unproven without a Memcached server.' );
		$this->memcached->delete( $this->keys['first'], self::GROUP );
	}


	protected function tearDown(): void {
		$this->memcached->delete_multiple( \array_values( $this->keys ), self::GROUP );
		$this->memcached->close();
		In_Memory_Store::reset();
		$this->opcache->flush();
		\array_map( \unlink( ... ), [ $this->directory . '/.htaccess', $this->directory . '/index.php', ...(array) \glob( $this->directory . '/*.lock' ) ] );
		\array_map( \rmdir( ... ), [ ...(array) \glob( $this->directory . '/*.group' ), $this->directory ] );
		parent::tearDown();
	}


	/**
	 * @phpstan-param \Closure( Store, KEYS ): mixed $calls
	 */
	#[DataProvider( 'providerStoredTypes' )]
	#[DataProvider( 'providerWrites' )]
	#[DataProvider( 'providerReadsAndDeletes' )]
	#[DataProvider( 'providerExpirations' )]
	#[DataProvider( 'providerCounters' )]
	#[DataProvider( 'providerLimits' )]
	#[DataProvider( 'providerUnserializable' )]
	public function test_results_match_memcached( \Closure $calls, string $message ): void {
		$expected = self::record( $calls, $this->memcached, $this->keys );

		$from_memory = self::record( $calls, In_Memory_Store::factory(), $this->keys );
		$from_opcache = self::record( $calls, $this->opcache, $this->keys );

		$this->assertSame( $expected, $from_memory, "In-memory: {$message}" );
		$this->assertSame( $expected, $from_opcache, "OPcache: {$message}" );
	}


	/**
	 * The server's clock cannot be injected, so every timed call shares one wait.
	 */
	public function test_results_after_expiring_match_memcached(): void {
		$in_memory = In_Memory_Store::factory();
		self::store_expiring( $this->memcached, $this->keys );
		self::store_expiring( $in_memory, $this->keys );
		self::store_expiring( $this->opcache, $this->keys );
		$before = self::record( self::read_all( ... ), $this->memcached, $this->keys );
		\usleep( 2_200_000 );

		$expected = self::record( self::use_expired( ... ), $this->memcached, $this->keys );
		$from_memory = self::record( self::use_expired( ... ), $in_memory, $this->keys );
		$from_opcache = self::record( self::use_expired( ... ), $this->opcache, $this->keys );

		$this->assertStringContainsString( 'i:6;', $before, 'The incremented value is stored before it expires.' );
		$this->assertSame( $expected, $from_memory, 'In-memory: counting keeps the expiration, and an expired key is missing for every call.' );
		$this->assertSame( $expected, $from_opcache, 'OPcache: counting keeps the expiration, and an expired key is missing for every call.' );
	}


	/**
	 * Memcached returns `2147483647` for `PHP_INT_MAX` on Windows.
	 */
	#[RequiresOperatingSystemFamily( 'Linux' )]
	public function test_integers_beyond_32_bits_match_memcached(): void {
		$calls = function( Store $store, array $keys ): array {
			return [
				$store->set( $keys['first'], PHP_INT_MAX, self::GROUP, 60 ),
				$store->set( $keys['second'], PHP_INT_MIN, self::GROUP, 60 ),
				self::read( $store, $keys['first'] ),
				self::read( $store, $keys['second'] ),
			];
		};

		$expected = self::record( $calls, $this->memcached, $this->keys );
		$from_memory = self::record( $calls, In_Memory_Store::factory(), $this->keys );
		$from_opcache = self::record( $calls, $this->opcache, $this->keys );

		$this->assertSame( $expected, $from_memory, 'In-memory keeps the full value.' );
		$this->assertSame( $expected, $from_opcache, 'OPcache keeps the full value.' );
	}


	/**
	 * Serialize everything the calls did, so types and object classes are compared too.
	 *
	 * @phpstan-param \Closure( Store, KEYS ): mixed $calls
	 * @phpstan-param KEYS                           $keys
	 */
	private static function record( \Closure $calls, Store $store, array $keys ): string {
		$warnings = 0;
		\set_error_handler( function() use ( &$warnings ): bool {
			++ $warnings;
			return true;
		} );
		try {
			$result = $calls( $store, $keys );
		} finally {
			\restore_error_handler();
		}
		return \serialize( [ 'result' => $result, 'warnings' => $warnings ] );
	}


	/**
	 * @return array{0: mixed, 1: bool}
	 */
	private static function read( Store $store, string $key ): array {
		$value = $store->get( $key, self::GROUP, $found );
		return [ $value, $found ];
	}


	/**
	 * @phpstan-param KEYS $keys
	 *
	 * @return array<string, mixed>|false
	 */
	private static function read_all( Store $store, array $keys ): array|false {
		return $store->get_multiple( \array_values( $keys ), self::GROUP );
	}


	/**
	 * Get what a call threw, since both stores must fail alike.
	 */
	private static function get_thrown( \Closure $call ): string {
		try {
			$call();
		} catch ( \Throwable $thrown ) {
			return $thrown::class . ': ' . $thrown->getMessage();
		}
		return 'nothing';
	}


	/**
	 * @phpstan-param KEYS $keys
	 */
	private static function store_expiring( Store $store, array $keys ): void {
		$store->set( $keys['first'], 5, self::GROUP, 1 );
		$store->increment( $keys['first'], 1, self::GROUP );
		$store->set( $keys['second'], 5, self::GROUP, 1 );
		$store->decrement( $keys['second'], 1, self::GROUP );
		$store->set( $keys['third'], 'expiring', self::GROUP, 1 );
		$store->add( $keys['unicode'], 'expiring', self::GROUP, 1 );
		$store->set( $keys['longest'], 'expiring', self::GROUP, 60 );
	}


	/**
	 * @phpstan-param KEYS $keys
	 *
	 * @return array<mixed>
	 */
	private static function use_expired( Store $store, array $keys ): array {
		return [
			self::read_all( $store, $keys ),
			self::read( $store, $keys['first'] ),
			$store->increment( $keys['first'], 1, self::GROUP ),
			$store->decrement( $keys['second'], 1, self::GROUP ),
			$store->replace( $keys['second'], 'new', self::GROUP, 60 ),
			$store->delete( $keys['third'], self::GROUP ),
			$store->add( $keys['unicode'], 'new', self::GROUP, 60 ),
			self::read_all( $store, $keys ),
		];
	}


	/**
	 * @phpstan-return KEYS
	 */
	private static function get_unique_keys(): array {
		$prefix = self::GROUP . ':' . \uniqid( '', true ) . ':';
		return [
			'first'    => $prefix . 'first',
			'second'   => $prefix . 'second',
			'third'    => $prefix . 'third',
			'unicode'  => $prefix . 'é€😀',
			'longest'  => \str_pad( $prefix, 250, 'k' ),
			'too-long' => \str_pad( $prefix, 251, 'k' ),
		];
	}


	/**
	 * Array whose serialized length is exactly `$bytes`.
	 *
	 * @return array{0: string}
	 */
	private static function get_array_of_size( int $bytes ): array {
		$wrapper = \strlen( \serialize( [ \str_repeat( 'a', 1_000_000 ) ] ) ) - 1_000_000;
		return [ \str_repeat( 'a', $bytes - $wrapper ) ];
	}


	/**
	 * Use one key with every call.
	 *
	 * @return array<mixed>
	 */
	private static function use_key( Store $store, string $key ): array {
		return [
			$store->add( $key, 5, self::GROUP, 60 ),
			self::read( $store, $key ),
			$store->increment( $key, 1, self::GROUP ),
			$store->decrement( $key, 2, self::GROUP ),
			$store->replace( $key, 'replaced', self::GROUP, 60 ),
			$store->get_multiple( [ $key ], self::GROUP ),
			$store->delete( $key, self::GROUP ),
			$store->set( $key, 'set', self::GROUP, 60 ),
			$store->delete_multiple( [ $key ], self::GROUP ),
			$store->set_multiple( [ $key => 'multiple' ], self::GROUP, 60 ),
			self::read( $store, $key ),
		];
	}


	/**
	 * Write a large value over missing and existing keys, keeping the results small.
	 *
	 * @param array{0: string}|string $value
	 *
	 * @return array<mixed>
	 */
	private static function store_large( Store $store, string $key, array|string $value ): array {
		$results = [];
		foreach ( [ 'add', 'replace', 'set' ] as $method ) {
			$store->delete( $key, self::GROUP );
			$results[] = $store->{$method}( $key, $value, self::GROUP, 60 );
			$results[] = \md5( \serialize( self::read( $store, $key ) ) );
			$store->set( $key, 'old', self::GROUP, 60 );
			$results[] = $store->{$method}( $key, $value, self::GROUP, 60 );
			$results[] = \md5( \serialize( self::read( $store, $key ) ) );
		}
		return $results;
	}


	/**
	 * @return array<string, array{calls: \Closure, message: string}>
	 */
	public static function providerStoredTypes(): array {
		$nested = new \stdClass();
		$nested->child = new \stdClass();
		$nested->child->name = 'nested';

		$shared = 'shared';
		$references = [ &$shared, 'again' => &$shared ];
		$recursive = [ 'name' => 'recursive' ];
		$recursive['self'] = &$recursive;

		$types = [
			'null'                     => null,
			'true'                     => true,
			'false'                    => false,
			'zero'                     => 0,
			'integer'                  => 5,
			'negative one'             => - 1,
			'largest 32 bit integer'   => 2_147_483_647,
			'smallest 32 bit integer'  => - 2_147_483_648,
			'fraction'                 => 1.1,
			'whole float'              => 2.0,
			'long fraction'            => 0.1 + 0.2,
			'large float'              => 1e25,
			'small float'              => 1.5e-10,
			'negative zero'            => - 0.0,
			'infinity'                 => INF,
			'negative infinity'        => - INF,
			'not a number'             => NAN,
			'empty string'             => '',
			'word'                     => 'brodeur',
			'zero string'              => '0',
			'leading zeros'            => '007',
			'unicode string'           => 'é€😀',
			'binary string'            => "a\0b\r\nEND\r\n\xff\$x",
			'serialized string'        => 'a:1:{i:0;i:1;}',
			'empty array'              => [],
			'nested array'             => [ 1, 'two' => [ 'three' => null, 'four' => 4.0 ], 5 => false ],
			'array of floats'          => [ 1.1, 2.0, 0.1 + 0.2, 1e25, - 0.0, INF, - INF, NAN ],
			'array of code'            => [ "'; exit; //" => "\\'; exit; //", '<?php' => '?> <?php exit;', '$x' => "{\$x}\0\r\n" ],
			'references'               => $references,
			'recursive array'          => $recursive,
			'empty object'             => new \stdClass(),
			'nested object'            => $nested,
			'one object twice'         => [ $nested, $nested ],
			'array of objects'         => [ 'a' => (object) [ 'id' => 1 ], 'b' => new \ArrayObject( [ 1, 2 ] ) ],
			'database row'             => (object) [ 'ID' => '1', 'post_title' => "it's", 5 => null, '' => 1.5 ],
			'post'                     => new \WP_Post( (object) [ 'ID' => 7, 'ancestors' => [ 1 ] ] ),
			'array of posts'           => [ new \WP_Post( (object) [ 'ID' => 1 ] ), new \WP_Post( (object) [ 'ID' => 2 ] ) ],
			'site'                     => new \WP_Site( (object) [ 'blog_id' => '3', 'blogname' => 'Site' ] ),
			'user'                     => new \WP_User(),
			'object with private data' => new \ArrayIterator( [ 'a' => 1 ] ),
			'date'                     => new \DateTimeImmutable( '2020-01-01 UTC' ),
			'enum'                     => \RoundingMode::HalfEven,
		];

		return \array_map( function( mixed $value ): array {
			return [
				'calls'   => function( Store $store, array $keys ) use ( $value ): array {
					return [
						$store->set( $keys['first'], $value, self::GROUP, 60 ),
						self::read( $store, $keys['first'] ),
						$store->set_multiple( [ $keys['second'] => $value ], self::GROUP, 60 ),
						$store->get_multiple( [ $keys['second'], $keys['third'] ], self::GROUP ),
						$store->add( $keys['first'], 'taken', self::GROUP, 60 ),
						$store->replace( $keys['first'], $value, self::GROUP, 60 ),
						self::read( $store, $keys['first'] ),
						$store->delete( $keys['first'], self::GROUP ),
					];
				},
				'message' => 'The value comes back with its type.',
			];
		}, $types );
	}


	/**
	 * @return array<string, array{calls: \Closure, message: string}>
	 */
	public static function providerWrites(): array {
		return [
			'add missing'                 => [
				'calls'   => function( Store $store, array $keys ): array {
					return [ $store->add( $keys['first'], 'new', self::GROUP, 60 ), self::read( $store, $keys['first'] ) ];
				},
				'message' => '`add()` stores a missing key.',
			],
			'add existing'                => [
				'calls'   => function( Store $store, array $keys ): array {
					$store->set( $keys['first'], 'old', self::GROUP, 60 );
					return [ $store->add( $keys['first'], 'new', self::GROUP, 60 ), self::read( $store, $keys['first'] ) ];
				},
				'message' => '`add()` leaves an existing key.',
			],
			'add after delete'            => [
				'calls'   => function( Store $store, array $keys ): array {
					$store->set( $keys['first'], 'old', self::GROUP, 60 );
					$store->delete( $keys['first'], self::GROUP );
					return [ $store->add( $keys['first'], 'new', self::GROUP, 60 ), self::read( $store, $keys['first'] ) ];
				},
				'message' => '`add()` stores a deleted key.',
			],
			'replace missing'             => [
				'calls'   => function( Store $store, array $keys ): array {
					return [ $store->replace( $keys['first'], 'new', self::GROUP, 60 ), self::read( $store, $keys['first'] ) ];
				},
				'message' => '`replace()` leaves a missing key.',
			],
			'replace existing'            => [
				'calls'   => function( Store $store, array $keys ): array {
					$store->set( $keys['first'], 'old', self::GROUP, 60 );
					return [ $store->replace( $keys['first'], 5, self::GROUP, 60 ), self::read( $store, $keys['first'] ) ];
				},
				'message' => '`replace()` changes an existing key.',
			],
			'set existing'                => [
				'calls'   => function( Store $store, array $keys ): array {
					$store->set( $keys['first'], [ 'old' ], self::GROUP, 60 );
					return [ $store->set( $keys['first'], 'new', self::GROUP, 60 ), self::read( $store, $keys['first'] ) ];
				},
				'message' => '`set()` changes an existing key.',
			],
			'set multiple'                => [
				'calls'   => function( Store $store, array $keys ): array {
					$store->set( $keys['second'], 'old', self::GROUP, 60 );
					return [
						$store->set_multiple( [ $keys['first'] => 1, $keys['second'] => null, $keys['unicode'] => 'three' ], self::GROUP, 60 ),
						self::read_all( $store, $keys ),
					];
				},
				'message' => '`set_multiple()` stores each value.',
			],
			'set multiple nothing'        => [
				'calls'   => function( Store $store ): bool {
					return $store->set_multiple( [], self::GROUP, 60 );
				},
				'message' => '`set_multiple()` of nothing.',
			],
			'object changed after set'    => [
				'calls'   => function( Store $store, array $keys ): array {
					$object = (object) [ 'child' => (object) [ 'name' => 'stored' ] ];
					$store->set( $keys['first'], $object, self::GROUP, 60 );
					$object->child->name = 'changed';
					return self::read( $store, $keys['first'] );
				},
				'message' => 'The stored copy keeps its value.',
			],
			'object changed after a read' => [
				'calls'   => function( Store $store, array $keys ): array {
					$store->set( $keys['first'], [ (object) [ 'name' => 'stored' ] ], self::GROUP, 60 );
					$store->get( $keys['first'], self::GROUP )[0]->name = 'changed';
					$store->get_multiple( [ $keys['first'] ], self::GROUP )[ $keys['first'] ][0]->name = 'changed';
					return self::read( $store, $keys['first'] );
				},
				'message' => 'The stored copy keeps its value.',
			],
			'bucket'                      => [
				'calls'   => function( Store $store ): string {
					return $store->get_bucket( self::GROUP );
				},
				'message' => 'Without servers per group there is one bucket.',
			],
			'close'                       => [
				'calls'   => function( Store $store, array $keys ): array {
					$store->set( $keys['first'], 'stored', self::GROUP, 60 );
					return [ $store->close(), self::read( $store, $keys['first'] ) ];
				},
				'message' => 'Values survive closing the store.',
			],
		];
	}


	/**
	 * @return array<string, array{calls: \Closure, message: string}>
	 */
	public static function providerReadsAndDeletes(): array {
		return [
			'get missing'             => [
				'calls'   => function( Store $store, array $keys ): array {
					return self::read( $store, $keys['first'] );
				},
				'message' => 'A miss is `false` and not found.',
			],
			'get multiple in order'   => [
				'calls'   => function( Store $store, array $keys ): array|false {
					$store->set_multiple( [ $keys['first'] => 1, $keys['second'] => false, $keys['third'] => null ], self::GROUP, 60 );
					return $store->get_multiple( [ $keys['third'], $keys['unicode'], $keys['first'], $keys['second'] ], self::GROUP );
				},
				'message' => 'Values follow the requested order, without the missing key.',
			],
			'get multiple missing'    => [
				'calls'   => function( Store $store, array $keys ): array|false {
					return $store->get_multiple( [ $keys['first'], $keys['second'] ], self::GROUP );
				},
				'message' => 'Every key is left out.',
			],
			'get multiple nothing'    => [
				'calls'   => function( Store $store ): array|false {
					return $store->get_multiple( [], self::GROUP );
				},
				'message' => '`get_multiple()` of nothing.',
			],
			'delete existing'         => [
				'calls'   => function( Store $store, array $keys ): array {
					$store->set( $keys['first'], false, self::GROUP, 60 );
					return [ $store->delete( $keys['first'], self::GROUP ), self::read( $store, $keys['first'] ) ];
				},
				'message' => '`delete()` reports a stored `false` as deleted.',
			],
			'delete missing'          => [
				'calls'   => function( Store $store, array $keys ): bool {
					return $store->delete( $keys['first'], self::GROUP );
				},
				'message' => '`delete()` reports a missing key.',
			],
			'delete multiple'         => [
				'calls'   => function( Store $store, array $keys ): array {
					$store->set( $keys['second'], null, self::GROUP, 60 );
					return [
						\array_values( $store->delete_multiple( [ $keys['first'], $keys['second'], $keys['unicode'] ], self::GROUP ) ),
						self::read( $store, $keys['second'] ),
					];
				},
				'message' => '`delete_multiple()` reports each key.',
			],
			'delete multiple nothing' => [
				'calls'   => function( Store $store ): array {
					return $store->delete_multiple( [], self::GROUP );
				},
				'message' => '`delete_multiple()` of nothing.',
			],
		];
	}


	/**
	 * @return array<string, array{calls: \Closure, message: string}>
	 */
	public static function providerExpirations(): array {
		$expirations = [
			'never'                   => fn(): int => 0,
			'one minute'              => fn(): int => 60,
			'exactly 30 days'         => fn(): int => 2_592_000,
			'over 30 days in seconds' => fn(): int => 2_592_001,
			'timestamp ahead'         => fn(): int => \time() + 100,
			'timestamp over 30 days'  => fn(): int => \time() + 2_592_001,
			'timestamp passed'        => fn(): int => \time() - 100,
			'negative'                => fn(): int => - 1,
			'negative beyond 30 days' => fn(): int => - 2_592_001,
		];

		$cases = [];
		foreach ( [ 'add', 'replace', 'increment', 'decrement', 'delete' ] as $method ) {
			$cases["{$method} expired and unread"] = [
				'calls'   => function( Store $store, array $keys ) use ( $method ): array {
					$store->set( $keys['first'], 5, self::GROUP, - 1 );
					$result = match ( $method ) {
						'add', 'replace' => $store->{$method}( $keys['first'], 'new', self::GROUP, 60 ),
						'delete'         => $store->delete( $keys['first'], self::GROUP ),
						default          => $store->{$method}( $keys['first'], 1, self::GROUP ),
					};
					return [ $result, self::read( $store, $keys['first'] ) ];
				},
				'message' => 'An expired key is missing before anything reads it.',
			];
		}

		return $cases + \array_map( function( \Closure $expire ): array {
				return [
					'calls'   => function( Store $store, array $keys ) use ( $expire ): array {
						$store->set( $keys['third'], 'old', self::GROUP, 60 );
						return [
							$store->set( $keys['first'], 'set', self::GROUP, $expire() ),
							$store->add( $keys['second'], 'added', self::GROUP, $expire() ),
							$store->replace( $keys['third'], 'replaced', self::GROUP, $expire() ),
							$store->set_multiple( [ $keys['unicode'] => 'multiple' ], self::GROUP, $expire() ),
							self::read( $store, $keys['first'] ),
							self::read_all( $store, $keys ),
							$store->add( $keys['first'], 'again', self::GROUP, 60 ),
							$store->replace( $keys['second'], 'again', self::GROUP, 60 ),
							$store->delete( $keys['third'], self::GROUP ),
							$store->increment( $keys['unicode'], 1, self::GROUP ),
						];
					},
					'message' => 'An expired key is missing for every call.',
				];
			}, $expirations );
	}


	/**
	 * @return array<string, array{calls: \Closure, message: string}>
	 */
	public static function providerCounters(): array {
		$values = [
			'integer'                 => 5,
			'zero'                    => 0,
			'integer losing a digit'  => 10,
			'integer gaining a digit' => 9,
			'negative integer'        => - 5,
			'numeric string'          => '5',
			'string losing a digit'   => '10',
			'string gaining a digit'  => '99',
			'leading zeros'           => '007',
			'leading space'           => ' 7',
			'leading tab'             => "\t7",
			'plus sign'               => '+7',
			'trailing space'          => '7 ',
			'trailing null byte'      => "7\0",
			'number before words'     => '7 apples',
			'number on a line'        => "7\n8",
			'number inside a word'    => '7a',
			'negative string'         => '-7',
			'negative zero string'    => '-0',
			'fraction string'         => '1.5',
			'exponent string'         => '1e3',
			'hexadecimal string'      => '0x1A',
			'word'                    => 'brodeur',
			'empty string'            => '',
			'only a space'            => ' ',
			'whole float'             => 10.0,
			'fraction'                => 1.5,
			'float below one'         => 0.5,
			'five trailing zeros'     => 1e5,
			'six trailing zeros'      => 1e6,
			'mixed trailing zeros'    => 1_234_000_000.0,
			'large float'             => 1_234_567_890.0,
			'negative zero'           => - 0.0,
			'exponent float'          => 1e25,
			'string beyond 64 bits'   => '99999999999999999999',
			'infinity'                => INF,
			'not a number'            => NAN,
			'true'                    => true,
			'false'                   => false,
			'null'                    => null,
			'array'                   => [ 1 ],
			'object'                  => (object) [ 'count' => 1 ],
		];

		$cases = [];
		foreach ( $values as $name => $value ) {
			$cases["count {$name}"] = [
				'calls'   => function( Store $store, array $keys ) use ( $value ): array {
					$store->set_multiple( \array_fill_keys( [ $keys['first'], $keys['second'], $keys['third'], $keys['unicode'] ], $value ), self::GROUP, 60 );
					return [
						$store->increment( $keys['first'], 1, self::GROUP ),
						$store->decrement( $keys['second'], 1, self::GROUP ),
						$store->increment( $keys['third'], 13, self::GROUP ),
						$store->decrement( $keys['unicode'], 13, self::GROUP ),
						self::read_all( $store, $keys ),
						// Counting again reads the padded value.
						$store->increment( $keys['second'], 1, self::GROUP ),
						self::read( $store, $keys['second'] ),
					];
				},
				'message' => 'Only unsigned digits count, and the value keeps its type and length.',
			];
		}

		$cases['missing key'] = [
			'calls'   => function( Store $store, array $keys ): array {
				return [
					$store->increment( $keys['first'], 1, self::GROUP ),
					$store->decrement( $keys['first'], 1, self::GROUP ),
					self::read( $store, $keys['first'] ),
				];
			},
			'message' => 'Counting never creates a key.',
		];
		$cases['offset of zero'] = [
			'calls'   => function( Store $store, array $keys ): array {
				$store->set( $keys['first'], '007', self::GROUP, 60 );
				return [
					$store->increment( $keys['first'], 0, self::GROUP ),
					$store->decrement( $keys['first'], 0, self::GROUP ),
					self::read( $store, $keys['first'] ),
				];
			},
			'message' => 'An offset of zero still counts.',
		];
		$cases['negative offset'] = [
			'calls'   => function( Store $store, array $keys ): array {
				$store->set( $keys['first'], 5, self::GROUP, 60 );
				return [
					$store->increment( $keys['first'], - 1, self::GROUP ),
					$store->decrement( $keys['first'], - 1, self::GROUP ),
					$store->increment( $keys['second'], - 1, self::GROUP ),
					$store->increment( $keys['too-long'], - 1, self::GROUP ),
					self::read( $store, $keys['first'] ),
				];
			},
			'message' => 'A negative offset warns and changes nothing.',
		];
		return $cases;
	}


	/**
	 * @return array<string, array{calls: \Closure, message: string}>
	 */
	public static function providerLimits(): array {
		$cases = [
			'longest key'                  => [
				'calls'   => function( Store $store, array $keys ): array {
					return self::use_key( $store, $keys['longest'] );
				},
				'message' => 'A 250 byte key works.',
			],
			'key too long'                 => [
				'calls'   => function( Store $store, array $keys ): array {
					return self::use_key( $store, $keys['too-long'] );
				},
				'message' => 'Every call refuses a 251 byte key.',
			],
			'key too long among others'    => [
				'calls'   => function( Store $store, array $keys ): array {
					return [
						$store->set_multiple( [ $keys['first'] => 1, $keys['too-long'] => 2, $keys['second'] => 3 ], self::GROUP, 60 ),
						self::read_all( $store, $keys ),
						$store->delete_multiple( [ $keys['first'], $keys['too-long'], $keys['third'] ], self::GROUP ),
					];
				},
				'message' => 'The long key is skipped.',
			],
			'key too long comes last'      => [
				'calls'   => function( Store $store, array $keys ): array {
					return [
						$store->set_multiple( [ $keys['first'] => 1, $keys['too-long'] => 2 ], self::GROUP, 60 ),
						self::read_all( $store, $keys ),
					];
				},
				'message' => '`set_multiple()` reports its last key.',
			],
			'value too large among others' => [
				'calls'   => function( Store $store, array $keys ): array {
					$store->set( $keys['longest'], 'old', self::GROUP, 60 );
					$huge = \str_repeat( 'a', self::LARGEST_STRING + 1 );
					return [
						$store->set_multiple( [ $keys['first'] => 1, $keys['longest'] => $huge, $keys['second'] => 3 ], self::GROUP, 60 ),
						self::read_all( $store, $keys ),
					];
				},
				'message' => 'The large value is skipped and its key removed.',
			],
			'value too large comes last'   => [
				'calls'   => function( Store $store, array $keys ): array {
					$huge = \str_repeat( 'a', self::LARGEST_STRING + 1 );
					return [
						$store->set_multiple( [ $keys['first'] => 1, $keys['longest'] => $huge ], self::GROUP, 60 ),
						self::read_all( $store, $keys ),
					];
				},
				'message' => '`set_multiple()` reports its last value.',
			],
		];

		$values = [
			'largest string'             => fn(): string => \str_repeat( 'a', self::LARGEST_STRING ),
			'string too large'           => fn(): string => \str_repeat( 'a', self::LARGEST_STRING + 1 ),
			'largest serialized value'   => fn(): array => self::get_array_of_size( self::LARGEST_SERIALIZED ),
			'serialized value too large' => fn(): array => self::get_array_of_size( self::LARGEST_SERIALIZED + 1 ),
		];
		foreach ( $values as $name => $get_value ) {
			$cases[ $name ] = [
				'calls'   => function( Store $store, array $keys ) use ( $get_value ): array {
					return self::store_large( $store, $keys['longest'], $get_value() );
				},
				'message' => 'The limit counts the key, and `set()` over it removes the previous value.',
			];
		}
		return $cases;
	}


	/**
	 * @return array<string, array{calls: \Closure, message: string}>
	 */
	public static function providerUnserializable(): array {
		$values = [
			'closure'         => fn(): \Closure => fn(): int => 1,
			'nested closure'  => fn(): array => [ 'callback' => fn(): int => 1 ],
			'anonymous class' => fn(): object => new class() {
			},
		];

		return \array_map( function( \Closure $get_value ): array {
			return [
				'calls'   => function( Store $store, array $keys ) use ( $get_value ): array {
					$store->set( $keys['first'], 'old', self::GROUP, 60 );
					$results = [];
					foreach ( [ 'set', 'add', 'replace' ] as $method ) {
						foreach ( [ 'first', 'second', 'too-long' ] as $name ) {
							$results[] = self::get_thrown( function() use ( $store, $method, $keys, $name, $get_value ): void {
								$store->{$method}( $keys[ $name ], $get_value(), self::GROUP, 60 );
							} );
						}
					}
					$results[] = self::get_thrown( function() use ( $store, $keys, $get_value ): void {
						$store->set_multiple( [ $keys['third'] => 1, $keys['second'] => $get_value(), $keys['unicode'] => 3 ], self::GROUP, 60 );
					} );
					$results[] = self::read_all( $store, $keys );
					return $results;
				},
				'message' => 'The same error is thrown, and every other value is kept.',
			];
		}, $values );
	}
}
