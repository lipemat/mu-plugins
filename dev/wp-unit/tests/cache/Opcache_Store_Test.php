<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\Opcache_Store;
use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the OPcache store leaves on disk.
 *
 * `Store_Parity_Test` covers what each call returns.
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


	public function test_array_with_object_is_serialized(): void {
		$value = [ 'nested' => [ (object) [ 'name' => 'stored' ] ] ];

		$payload = $this->store_and_include( $value );

		$this->assertSame( \serialize( $value ), $payload );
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


	public function test_expired_value_is_left_on_disk(): void {
		$store = Opcache_Store::factory( $this->directory );
		$store->set( self::KEY, 'value', self::GROUP, - 1 );
		$this->assertFileExists( self::get_path( $store ), 'The expired value is on disk before the read.' );

		$store->get( self::KEY, self::GROUP, $found );

		$this->assertFalse( $found, 'The expired value is missing.' );
		$this->assertFileExists( self::get_path( $store ), 'Deleting it without a lock could delete a newer value.' );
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
	 * @return string[]
	 */
	private function get_files(): array {
		return \array_values( \array_diff( (array) \scandir( $this->directory ), [ '.', '..' ] ) );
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
