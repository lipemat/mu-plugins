<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\Opcache_Store;
use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the OPcache store leaves on disk.
 *
 * `Store_Parity_Test` covers what each call returns, and
 * `Opcache_Store_Concurrency_Test` covers several requests at once.
 */
#[CoversClass( Opcache_Store::class )]
final class Opcache_Store_Test extends \WP_UnitTestCase {
	private const string GROUP = 'unit-tests';
	private const string KEY   = 'unit-tests:opcache-store';

	/**
	 * Kept out of `WP_CACHE_DIR`, which holds the site's own cache.
	 */
	private string $directory;


	protected function setUp(): void {
		parent::setUp();
		$this->directory = get_temp_dir() . \uniqid( 'unit-tests-opcache-', true );
	}


	protected function tearDown(): void {
		$files = \array_diff( (array) \scandir( $this->directory ), [ '.', '..' ] );
		foreach ( $files as $file ) {
			\unlink( "{$this->directory}/{$file}" );
		}
		\rmdir( $this->directory );
		parent::tearDown();
	}


	public function test_value_survives_new_store(): void {
		Opcache_Store::factory( $this->directory )->set( self::KEY, 'value', self::GROUP );

		$value = Opcache_Store::factory( $this->directory )->get( self::KEY, self::GROUP );

		$this->assertSame( 'value', $value );
	}


	public function test_array_without_objects_is_native(): void {
		$value = [ 'one' => 1, 'nested' => [ 'two' => null, 'three' => 3.5 ], 'serialized' => 'a:1:{i:0;O:8:"stdClass":0:{}}' ];

		$payload = $this->store_and_include( $value );

		$this->assertSame( $value, $payload );
	}


	public function test_array_left_with_reference_is_native(): void {
		$value = [ [ 'id' => 1 ], [ 'id' => 2 ] ];
		$last = &$value[1];
		$last['id'] = 3;

		$payload = $this->store_and_include( $value );

		$this->assertSame( [ [ 'id' => 1 ], [ 'id' => 3 ] ], $payload, 'A `foreach` by reference leaves one behind.' );
	}


	public function test_array_sharing_reference_is_serialized(): void {
		$shared = 'shared';
		$value = [ 'one' => &$shared, 'nested' => [ 'two' => &$shared ] ];

		$payload = $this->store_and_include( $value );

		$this->assertSame( \serialize( $value ), $payload );
	}


	/**
	 * @param \Closure(): (object|array<mixed>) $get_value
	 */
	#[DataProvider( 'providerNativeObjects' )]
	public function test_object_is_native( \Closure $get_value, string $message ): void {
		$value = $get_value();

		$payload = $this->store_and_find( $value );

		$this->assertSame( \serialize( $value ), \serialize( $payload ), $message );
	}


	/**
	 * @param \Closure(): (object|array<mixed>) $get_value
	 */
	#[DataProvider( 'providerSerializedObjects' )]
	public function test_object_is_serialized( \Closure $get_value, string $message ): void {
		$value = $get_value();

		$payload = $this->store_and_find( $value );

		$this->assertSame( \serialize( $value ), $payload, $message );
	}


	public function test_changing_native_object_leaves_stored_value(): void {
		$store = Opcache_Store::factory( $this->directory );
		$store->set( self::KEY, new \WP_Post( (object) [ 'post_title' => 'stored', 'extra' => (object) [ 'id' => 1 ] ] ), self::GROUP );
		$first = $store->get( self::KEY, self::GROUP );
		$first->post_title = 'changed';
		$first->extra->id = 2;

		$second = $store->get( self::KEY, self::GROUP );

		$this->assertSame( 'stored', $second->post_title, 'The object is not shared between reads.' );
		$this->assertSame( 1, $second->extra->id, 'Nor is an object it holds.' );
	}


	/**
	 * @param array<mixed>|object|string|float|null $value
	 */
	#[DataProvider( 'providerValues' )]
	public function test_file_only_holds_literals( array|object|string|float|null $value, string $message ): void {
		$store = Opcache_Store::factory( $this->directory );
		$store->set( self::KEY, $value, self::GROUP );

		$code = self::get_code( (string) \file_get_contents( self::get_path( $store ) ) );

		$this->assertSame( [], $code, $message );
	}


	public function test_reading_replaced_file_format_misses(): void {
		$store = Opcache_Store::factory( $this->directory );
		\file_put_contents( self::get_path( $store ), '<?php $exp = 9999999999; $data = 1;' );

		$store->get( self::KEY, self::GROUP, $found );
		$added = $store->add( self::KEY, 'new', self::GROUP );

		$this->assertFalse( $found, 'A file this version did not write is not a value.' );
		$this->assertTrue( $added, 'The key is free.' );
	}


	public function test_flush_only_leaves_directory_protection(): void {
		$store = Opcache_Store::factory( $this->directory );
		$store->set( self::KEY, 'value', self::GROUP );
		\file_put_contents( "{$this->directory}/abandoned.tmp.php", '<?php' );
		\file_put_contents( "{$this->directory}/default--1--old.cache.php", '<?php $exp = 1; $data = 1;' );
		$this->assertCount( 5, $this->get_files(), 'Each file is there before the flush.' );

		$result = $store->flush();

		$this->assertTrue( $result, 'The flush succeeds.' );
		$this->assertSame( [ '.htaccess', 'index.php' ], $this->get_files(), 'Only the protection is left.' );
	}


	public function test_writes_leave_no_temporary_files(): void {
		$store = Opcache_Store::factory( $this->directory );

		$store->set( self::KEY, 5, self::GROUP );
		$store->increment( self::KEY, 1, self::GROUP );
		$store->replace( self::KEY, 'new', self::GROUP );

		$this->assertSame( [ '.htaccess', 'index.php', \basename( self::get_path( $store ) ) ], $this->get_files() );
	}


	public function test_lock_files_are_limited(): void {
		$store = Opcache_Store::factory( $this->directory );
		$limit = PrivateAccess::in()->get_private_property( Opcache_Store::class, 'LOCKS' );
		$keys = \array_map( function( int $id ): string {
			return self::KEY . "-{$id}";
		}, \range( 1, 200 ) );

		$store->set_multiple( \array_fill_keys( $keys, 'value' ), self::GROUP );

		$this->assertLessThanOrEqual( $limit, \count( $this->get_lock_files() ), 'Keys share the lock files.' );
		$this->assertGreaterThan( $limit / 2, \count( $this->get_lock_files() ), 'Keys spread over the lock files.' );
	}


	public function test_flush_keeps_lock_files(): void {
		$store = Opcache_Store::factory( $this->directory );
		$store->set( self::KEY, 'value', self::GROUP );
		$locks = $this->get_lock_files();
		$this->assertCount( 1, $locks, 'A write leaves its lock file.' );
		$this->assertCount( 1, $this->get_values(), 'The value is on disk before the flush.' );

		$store->flush();

		$this->assertSame( [], $this->get_values(), 'The value is gone.' );
		$this->assertContains( $locks[0], $this->get_lock_files(), 'The lock file is still there.' );
		$this->assertTrue( $store->add( self::KEY, 'new', self::GROUP ), 'The key can still be locked.' );
	}


	public function test_expired_value_is_deleted_once_read(): void {
		$store = Opcache_Store::factory( $this->directory );
		$store->set( self::KEY, 'value', self::GROUP, - 1 );
		$this->assertCount( 1, $this->get_values(), 'The expired value is on disk before the read.' );

		$store->get( self::KEY, self::GROUP );

		$this->assertSame( [], $this->get_values(), 'Reading the expired value removes it.' );
	}


	public function test_reading_several_only_deletes_expired(): void {
		$store = Opcache_Store::factory( $this->directory );
		$store->set( 'current', 'value', self::GROUP );
		$current = $this->get_values();
		$store->set_multiple( [ 'first' => 1, 'second' => 2 ], self::GROUP, - 1 );
		$this->assertCount( 3, $this->get_values(), 'Every value is on disk before the read.' );

		$values = $store->get_multiple( [ 'first', 'current', 'second', 'missing' ], self::GROUP );

		$this->assertSame( [ 'current' => 'value' ], $values, 'Only the current value is found.' );
		$this->assertSame( $current, $this->get_values(), 'Only the current value is kept.' );
	}


	public function test_integers_beyond_32_bits_keep_their_value(): void {
		$store = Opcache_Store::factory( $this->directory );
		$store->set_multiple( [ 'large' => PHP_INT_MAX, 'small' => PHP_INT_MIN, 'nested' => [ PHP_INT_MAX, PHP_INT_MIN ] ], self::GROUP );

		$values = $store->get_multiple( [ 'large', 'small', 'nested' ], self::GROUP );

		$this->assertSame( [ 'large' => PHP_INT_MAX, 'small' => PHP_INT_MIN, 'nested' => [ PHP_INT_MAX, PHP_INT_MIN ] ], $values );
	}


	/**
	 * Store a value, then read its payload as PHP sees it.
	 *
	 * @param array<mixed> $value
	 *
	 * @return array<mixed>|string
	 */
	private function store_and_include( array $value ): array|string {
		$store = Opcache_Store::factory( $this->directory );
		$store->set( self::KEY, $value, self::GROUP );
		return ( include self::get_path( $store ) )['payload'];
	}


	/**
	 * Store a value, then get its payload as the store reads it from disk.
	 *
	 * @param object|array<mixed> $value
	 *
	 * @return object|array<mixed>|string
	 */
	private function store_and_find( object|array $value ): object|array|string {
		$store = Opcache_Store::factory( $this->directory );
		$store->set( self::KEY, $value, self::GROUP );
		return PrivateAccess::in()->call_private_method( $store, 'find', [ self::KEY, self::GROUP ] )['payload'];
	}


	/**
	 * Get the names of every file except the locks.
	 *
	 * @return string[]
	 */
	private function get_files(): array {
		$locks = \array_map( \basename( ... ), $this->get_lock_files() );
		return \array_values( \array_diff( (array) \scandir( $this->directory ), [ '.', '..' ], $locks ) );
	}


	/**
	 * @return string[]
	 */
	private function get_lock_files(): array {
		return (array) \glob( "{$this->directory}/*.lock" );
	}


	/**
	 * @return string[]
	 */
	private function get_values(): array {
		return (array) \glob( "{$this->directory}/*.cache.php" );
	}


	private static function get_path( Opcache_Store $store ): string {
		return (string) PrivateAccess::in()->call_private_method( $store, 'file_path', [ self::KEY ] );
	}


	/**
	 * Get every part of a file which is not a plain value.
	 *
	 * @return string[]
	 */
	private static function get_code( string $contents ): array {
		$literals = [ T_OPEN_TAG, T_WHITESPACE, T_RETURN, T_ARRAY, T_DOUBLE_ARROW, T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER ];
		$code = \array_filter( \PhpToken::tokenize( $contents ), function( \PhpToken $token ) use ( $literals ): bool {
			return ! $token->is( $literals ) && ! $token->is( [ '(', ')', ',', ';', '-', '.', 'NULL', 'true', 'false', 'INF', 'NAN' ] );
		} );
		return \array_values( \array_map( \strval( ... ), $code ) );
	}


	/**
	 * @return array<string, array{get_value: \Closure(): (object|array<mixed>), message: string}>
	 */
	public static function providerNativeObjects(): array {
		return [
			'database row'            => [
				'get_value' => fn(): object => (object) [ 'ID' => '1', 'post_title' => "it's", 5 => null, '' => 1.5 ],
				'message'   => 'Every property keeps its name and type.',
			],
			'nested rows'             => [
				'get_value' => fn(): array => [ 'rows' => [ (object) [ 'id' => 1 ], (object) [ 'child' => (object) [ 'id' => 2 ] ] ] ],
				'message'   => 'Rows are native at any depth.',
			],
			'post'                    => [
				'get_value' => fn(): \WP_Post => new \WP_Post( (object) [ 'ID' => 7, 'post_title' => 'Post', 'ancestors' => [ 1 ] ] ),
				'message'   => 'A post keeps the properties added to it.',
			],
			'posts'                   => [
				'get_value' => fn(): array => [ new \WP_Post( (object) [ 'ID' => 1 ] ), new \WP_Post( (object) [ 'ID' => 2 ] ) ],
				'message'   => 'Posts in an array are native.',
			],
			'site'                    => [
				'get_value' => function(): \WP_Site {
					$site = new \WP_Site( (object) [ 'blog_id' => '3', 'domain' => 'example.test' ] );
					$site->blogname = 'Site';
					return $site;
				},
				'message'   => 'A site keeps the details added to it.',
			],
			'user'                    => [
				'get_value' => fn(): \WP_User => self::factory()->user->create_and_get( [ 'role' => 'editor' ] ),
				'message'   => 'A user keeps its data, capabilities, and private site id.',
			],
			'text looking like class' => [
				'get_value' => fn(): \WP_Post => new \WP_Post( (object) [ 'post_content' => "\\WP_Post::__set_state(array( '\\WP_User::__set_state( \\\\WP_Site::__set_state(" ] ),
				'message'   => 'Only code is changed, never text.',
			],
		];
	}


	/**
	 * @return array<string, array{get_value: \Closure(): (object|array<mixed>), message: string}>
	 */
	public static function providerSerializedObjects(): array {
		return [
			'other class'             => [
				'get_value' => fn(): array => [ 'row' => (object) [ 'list' => new \ArrayObject( [ 1 ] ) ] ],
				'message'   => 'Only known classes can be rebuilt.',
			],
			'enum'                    => [
				'get_value' => fn(): object => (object) [ 'mode' => \RoundingMode::HalfEven ],
				'message'   => 'Only known classes can be rebuilt.',
			],
			'object found twice'      => [
				'get_value' => function(): array {
					$row = (object) [ 'id' => 1 ];
					return [ $row, 'nested' => [ $row ] ];
				},
				'message'   => 'Native PHP would make it two objects.',
			],
			'object holding itself'   => [
				'get_value' => function(): object {
					$row = new \stdClass();
					$row->self = $row;
					return $row;
				},
				'message'   => 'Native PHP cannot hold it.',
			],
			'properties sharing text' => [
				'get_value' => function(): object {
					$text = 'shared';
					$row = new \stdClass();
					$row->one = &$text;
					$row->two = &$text;
					return $row;
				},
				'message'   => 'Native PHP would separate them.',
			],
			'post missing a property' => [
				'get_value' => function(): \WP_Post {
					$post = new \WP_Post( (object) [ 'ID' => 7 ] );
					unset( $post->post_title );
					return $post;
				},
				'message'   => 'Rebuilding the post would bring the default back.',
			],
		];
	}


	/**
	 * @return array<string, array{value: array<mixed>|object|string|float|null, message: string}>
	 */
	public static function providerValues(): array {
		return [
			'null'             => [
				'value'   => null,
				'message' => 'Nothing to run.',
			],
			'code in a string' => [
				'value'   => "\\'; exit; // ?> <?php exit;\0\$x{\$x}`dir`",
				'message' => 'The string never ends early.',
			],
			'code in an array' => [
				'value'   => [ "'; exit; //" => "\\'; exit; // ?>", "\0" => [ '${exit}' => true ] ],
				'message' => 'Neither keys nor values end early.',
			],
			'array of numbers' => [
				'value'   => [ 1, - 1, 1.5, INF, NAN, PHP_INT_MIN ],
				'message' => 'Numbers are plain values.',
			],
			'object'           => [
				'value'   => new \DateTimeImmutable( '2020-01-01 UTC' ),
				'message' => 'A class is never named outside of a string.',
			],
			'nested object'    => [
				'value'   => [ 'nested' => [ new \ArrayObject( [ "'; exit; //" ] ) ] ],
				'message' => 'A class is never named outside of a string.',
			],
			'enum'             => [
				'value'   => [ \RoundingMode::HalfEven ],
				'message' => 'A case is never named outside of a string.',
			],
		];
	}
}
