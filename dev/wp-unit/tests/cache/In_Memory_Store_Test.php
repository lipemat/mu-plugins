<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\In_Memory_Store;
use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Lifetime of the values kept in the PHP process.
 *
 * `Store_Parity_Test` covers what each call returns.
 */
#[CoversClass( In_Memory_Store::class )]
final class In_Memory_Store_Test extends \WP_UnitTestCase {
	private const string GROUP = 'unit-tests';
	private const string KEY   = 'unit-tests:in-memory-store';


	protected function tearDown(): void {
		In_Memory_Store::reset();
		parent::tearDown();
	}


	public function test_value_survives_new_store(): void {
		In_Memory_Store::factory()->set( self::KEY, 'value', self::GROUP );

		$value = In_Memory_Store::factory()->get( self::KEY, self::GROUP );

		$this->assertSame( 'value', $value );
	}


	public function test_flush_removes_values(): void {
		$store = In_Memory_Store::factory();
		$store->set( self::KEY, 'value', self::GROUP );
		$before = $store->get( self::KEY, self::GROUP );

		$result = $store->flush();
		$store->get( self::KEY, self::GROUP, $found );

		$this->assertSame( 'value', $before, 'The value is stored before the flush.' );
		$this->assertTrue( $result, 'The flush succeeds.' );
		$this->assertFalse( $found, 'The value is gone.' );
	}


	public function test_reset_removes_values_of_every_store(): void {
		$store = In_Memory_Store::factory();
		$store->set( self::KEY, 'value', self::GROUP );
		$before = $store->get( self::KEY, self::GROUP );

		In_Memory_Store::reset();
		$store->get( self::KEY, self::GROUP, $found );

		$this->assertSame( 'value', $before, 'The value is stored before the reset.' );
		$this->assertFalse( $found, 'The value is gone.' );
	}


	public function test_integers_beyond_32_bits_keep_their_value(): void {
		$store = In_Memory_Store::factory();
		$store->set( self::KEY, PHP_INT_MAX, self::GROUP );

		$value = $store->get( self::KEY, self::GROUP );
		$raised = $store->increment( self::KEY, 1, self::GROUP );

		$this->assertSame( PHP_INT_MAX, $value, 'The full value is stored.' );
		$this->assertSame( PHP_INT_MAX, $raised, 'Counting stops at the largest integer.' );
	}


	/**
	 * Memcached garbles these, so the parity test never sends them.
	 */
	#[DataProvider( 'providerMalformedKeys' )]
	public function test_malformed_key_is_refused( string $key, string $message ): void {
		$store = In_Memory_Store::factory();

		$result = $store->set( $key, 'value', self::GROUP );
		$store->get( $key, self::GROUP, $found );

		$this->assertFalse( $result, "Writing: {$message}" );
		$this->assertFalse( $found, "Reading: {$message}" );
	}


	public function test_handler_is_only_used_when_selected(): void {
		$selected = \defined( 'OBJECT_CACHE_HANDLER' ) ? \basename( OBJECT_CACHE_HANDLER ) : '';

		$type = PrivateAccess::in()->call_private_method( \WP_Object_Cache::instance(), 'get_cache_type' );

		$this->assertSame( 'in-memory.php' === $selected, 'In-memory' === $type );
	}


	/**
	 * @return array<string, array{key: string, message: string}>
	 */
	public static function providerMalformedKeys(): array {
		return [
			'empty'             => [
				'key'     => '',
				'message' => 'A key needs at least one byte.',
			],
			'space'             => [
				'key'     => 'a b',
				'message' => 'A space ends the key on the server.',
			],
			'null byte'         => [
				'key'     => "a\0b",
				'message' => 'A null byte ends the command.',
			],
			'control character' => [
				'key'     => "a\x01b",
				'message' => 'Control characters are refused.',
			],
			'delete character'  => [
				'key'     => "a\x7Fb",
				'message' => 'Control characters are refused.',
			],
			'trailing newline'  => [
				'key'     => "ab\n",
				'message' => 'A newline ends the command, wherever it is.',
			],
		];
	}
}
