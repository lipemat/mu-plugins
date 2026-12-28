<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\Memcached_Store;
use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Server configuration and per group buckets of the Memcached store.
 *
 * Runs with the Memcached handler, so the other handlers never open a connection.
 */
#[CoversClass( Memcached_Store::class )]
#[RequiresPhpExtension( 'memcached' )]
final class Memcached_Store_Test extends \WP_UnitTestCase {
	private const string SERVER         = '127.0.0.1:11211';
	private const string REFUSED_SERVER = '127.0.0.1:1';
	private const string GROUP          = 'unit-tests';
	private const string BUCKET_GROUP   = 'unit-tests-bucket';
	private const string KEY            = 'unit-tests:memcached-store';


	public static function setUpBeforeClass(): void {
		// Skipping skips `tearDownAfterClass()`, which every started class needs.
		if ( 'Memcached' !== PrivateAccess::in()->call_private_method( \WP_Object_Cache::instance(), 'get_cache_type' ) ) {
			self::markTestSkipped( 'Covered by the run on the Memcached handler.' );
		}
		parent::setUpBeforeClass();
	}

	protected function tearDown(): void {
		Memcached_Store::factory( [ self::SERVER ], false )->delete( self::KEY, self::GROUP );
		parent::tearDown();
	}


	/**
	 * @param array<array-key, mixed>                $servers
	 * @param array<array{host: string, port: int}>  $expected
	 */
	#[DataProvider( 'providerServers' )]
	public function test_connects_configured_servers( array $servers, string $bucket, array $expected, string $message ): void {
		$store = Memcached_Store::factory( $servers, false );

		$connected = \array_map( function( array $server ): array {
			return [ 'host' => $server['host'], 'port' => $server['port'] ];
		}, self::get_connections( $store )[ $bucket ]->getServerList() );

		$this->assertSame( $expected, $connected, $message );
	}


	public function test_group_bucket_uses_own_server(): void {
		$store = Memcached_Store::factory( [
			'default'          => self::SERVER,
			self::BUCKET_GROUP => self::REFUSED_SERVER,
		], false );

		$default = $store->set( self::KEY, 'value', self::GROUP );
		$bucketed = $store->set( self::KEY, 'value', self::BUCKET_GROUP );

		$this->assertTrue( $default, 'Other groups use the default server.' );
		$this->assertFalse( $bucketed, 'The group uses its own server.' );
	}


	public function test_get_bucket_falls_back_to_default(): void {
		$store = Memcached_Store::factory( [
			'default'          => self::SERVER,
			self::BUCKET_GROUP => self::SERVER,
		], false );

		$configured = $store->get_bucket( self::BUCKET_GROUP );
		$fallback = $store->get_bucket( self::GROUP );

		$this->assertSame( self::BUCKET_GROUP, $configured, 'A group with its own servers.' );
		$this->assertSame( 'default', $fallback, 'A group without its own servers.' );
	}


	#[DataProvider( 'providerCompression' )]
	public function test_compression_follows_configuration( bool|int|string|null $compress, bool $expected, string $message ): void {
		$store = Memcached_Store::factory( [ self::SERVER ], $compress );

		$option = self::get_connections( $store )['default']->getOption( \Memcached::OPT_COMPRESSION );

		$this->assertSame( $expected, (bool) $option, $message );
	}


	public function test_get_stored_false_is_found(): void {
		$store = Memcached_Store::factory( [ self::SERVER ], false );
		$store->set( self::KEY, false, self::GROUP );

		$value = $store->get( self::KEY, self::GROUP, $found );

		$this->assertFalse( $value, 'The stored value.' );
		$this->assertTrue( $found, 'A stored `false` is not a miss.' );
	}


	public function test_get_missing_is_not_found(): void {
		$store = Memcached_Store::factory( [ self::SERVER ], false );

		$value = $store->get( self::KEY, self::GROUP, $found );

		$this->assertFalse( $value, 'A miss has no value.' );
		$this->assertFalse( $found, 'A miss is not a stored `false`.' );
	}


	public function test_get_multiple_omits_missing_keys(): void {
		$store = Memcached_Store::factory( [ self::SERVER ], false );
		$store->set( self::KEY, null, self::GROUP );

		$values = $store->get_multiple( [ self::KEY . '-missing', self::KEY ], self::GROUP );

		$this->assertSame( [ self::KEY => null ], $values, 'Only the stored `null` is returned.' );
	}


	public function test_get_multiple_unreachable_server_returns_false(): void {
		$store = Memcached_Store::factory( [ self::REFUSED_SERVER ], false );

		$values = $store->get_multiple( [ self::KEY ], self::GROUP );

		$this->assertFalse( $values );
	}


	/**
	 * @return array<array-key, \Memcached>
	 */
	private static function get_connections( Memcached_Store $store ): array {
		return PrivateAccess::in()->get_private_property( $store, 'mc' );
	}


	/**
	 * @return array<string, array{
	 *     servers: array<array-key, mixed>,
	 *     bucket: string,
	 *     expected: array<array{host: string, port: int}>,
	 *     message: string,
	 * }>
	 */
	public static function providerServers(): array {
		return [
			'host and port'       => [
				'servers'  => [ '10.0.0.1:11211' ],
				'bucket'   => 'default',
				'expected' => [ [ 'host' => '10.0.0.1', 'port' => 11211 ] ],
				'message'  => 'A plain list is shared by every group.',
			],
			'several servers'     => [
				'servers'  => [ '10.0.0.1:11211', '10.0.0.2:11212' ],
				'bucket'   => 'default',
				'expected' => [ [ 'host' => '10.0.0.1', 'port' => 11211 ], [ 'host' => '10.0.0.2', 'port' => 11212 ] ],
				'message'  => 'Every listed server joins the bucket.',
			],
			'ipv6 string'         => [
				'servers'  => [ '[::1]:11211' ],
				'bucket'   => 'default',
				'expected' => [ [ 'host' => '::1', 'port' => 11211 ] ],
				'message'  => 'Brackets are removed from an IPv6 address.',
			],
			'ipv6 port by host'   => [
				'servers'  => [ [ '::1' => '11211' ] ],
				'bucket'   => 'default',
				'expected' => [ [ 'host' => '::1', 'port' => 11211 ] ],
				'message'  => 'A server may map its host to its port.',
			],
			'group server string' => [
				'servers'  => [ 'default' => '10.0.0.1:11211', 'custom' => '10.0.0.2:11212' ],
				'bucket'   => 'custom',
				'expected' => [ [ 'host' => '10.0.0.2', 'port' => 11212 ] ],
				'message'  => 'A group may name one server.',
			],
			'group server list'   => [
				'servers'  => [ 'default' => '10.0.0.1:11211', 'custom' => [ '10.0.0.2:11212', '[::1]:11213' ] ],
				'bucket'   => 'custom',
				'expected' => [ [ 'host' => '10.0.0.2', 'port' => 11212 ], [ 'host' => '::1', 'port' => 11213 ] ],
				'message'  => 'A group may name several servers.',
			],
		];
	}


	/**
	 * @return array<string, array{compress: bool|int|string|null, expected: bool, message: string}>
	 */
	public static function providerCompression(): array {
		return [
			'true'        => [
				'compress' => true,
				'expected' => true,
				'message'  => 'Compression turns on.',
			],
			'false'       => [
				'compress' => false,
				'expected' => false,
				'message'  => 'Compression overrides the extension default.',
			],
			'integer on'  => [
				'compress' => 1,
				'expected' => true,
				'message'  => 'A constant defined as `1` turns compression on.',
			],
			'integer off' => [
				'compress' => 0,
				'expected' => false,
				'message'  => 'A constant defined as `0` turns compression off.',
			],
			'string on'   => [
				'compress' => '1',
				'expected' => true,
				'message'  => 'A constant read from the environment turns compression on.',
			],
			'null'        => [
				'compress' => null,
				'expected' => false,
				'message'  => 'A constant without a value turns compression off.',
			],
		];
	}
}
