<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Values come back as stored and missing keys report as missing.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Results_Memcached_Test extends \Object_Cache_TestCase {
	private const string GROUP = 'unit-tests';


	public function test_get_stored_negative_one(): void {
		$this->object_cache->set( 'negative', - 1, self::GROUP );
		$this->object_cache->flush_runtime();

		$value = $this->object_cache->get( 'negative', self::GROUP, false, $found );

		$this->assertSame( - 1, $value, 'The stored value is returned as is.' );
		$this->assertTrue( $found, 'The key is stored.' );
	}


	public function test_get_multiple_keeps_stored_null(): void {
		$this->object_cache->set( 'nothing', null, self::GROUP );

		$values = $this->object_cache->get_multiple( [ 'absent', 'nothing' ], self::GROUP );
		$this->object_cache->get( 'nothing', self::GROUP, false, $found );

		$this->assertSame( [ 'absent' => false, 'nothing' => null ], $values, 'Only the missing key reads as `false`.' );
		$this->assertTrue( $found, 'The key is still stored.' );
	}


	public function test_delete_multiple_reports_missing_key_as_false(): void {
		$this->object_cache->set( 'stored', 'value', self::GROUP );

		$deleted = $this->object_cache->delete_multiple( [ 'absent', 'stored' ], self::GROUP );

		$this->assertSame( [ 'absent' => false, 'stored' => true ], $deleted );
	}


	public function test_get_multiple_answers_ids_sharing_cache_key(): void {
		$this->object_cache->set_multiple( [ 'ab' => 'shared', 'other' => 'value', 'a b' => 'whitespace' ], self::GROUP );
		$this->object_cache->flush_runtime();
		$ids = [ 'a b', 'other', 'ab', 'absent' ];
		$expected = [ 'a b' => 'whitespace', 'other' => 'value', 'ab' => 'shared', 'absent' => false ];

		$from_store = $this->object_cache->get_multiple( $ids, self::GROUP );
		$from_runtime = $this->object_cache->get_multiple( $ids, self::GROUP );

		$this->assertSame( $expected, $from_store, 'Each id has its own result when read from the store.' );
		$this->assertSame( $expected, $from_runtime, 'Each id has its own result when read from the runtime cache.' );
	}


	public function test_delete_multiple_answers_ids_sharing_cache_key(): void {
		$this->object_cache->set_multiple( [ 'ab' => 'shared', 'other' => 'value' ], self::GROUP );

		$deleted = $this->object_cache->delete_multiple( [ 'a b', 'other', 'ab', 'absent' ], self::GROUP );

		$this->assertSame( [ 'a b' => false, 'other' => true, 'ab' => true, 'absent' => false ], $deleted, 'Each id has its own result.' );
		$this->assertFalse( $this->object_cache->get( 'ab', self::GROUP ), 'The shared value is gone.' );
	}


	public function test_decr_missing_key_stays_missing(): void {
		$result = $this->object_cache->decr( 'absent', 1, self::GROUP );

		$value = $this->object_cache->get( 'absent', self::GROUP, false, $found );

		$this->assertFalse( $result, 'There is nothing to decrement.' );
		$this->assertFalse( $value, 'The key has no value.' );
		$this->assertFalse( $found, 'The key was never stored.' );
	}


	public function test_incr_non_numeric_string_keeps_cached_value(): void {
		$this->object_cache->set( 'name', 'brodeur', self::GROUP );

		$result = $this->object_cache->incr( 'name', 1, self::GROUP );

		$this->assertFalse( $result, 'A name cannot be incremented.' );
		$this->assertSame( 'brodeur', $this->object_cache->get( 'name', self::GROUP ), 'The cached value is left alone.' );
	}


	public function test_incr_missing_key_by_negative_offset_warns_once(): void {
		$warnings = 0;
		\set_error_handler( function() use ( &$warnings ): bool {
			++ $warnings;
			return true;
		} );

		try {
			$result = $this->object_cache->incr( 'absent', - 1, self::GROUP );
		} finally {
			\restore_error_handler();
		}

		$this->assertFalse( $result, 'A negative offset is refused.' );
		$this->assertSame( 1, $warnings, 'The refused offset is not tried again.' );
		$this->assertSame( 0, $this->object_cache->get( 'absent', self::GROUP ), 'The missing key is still added.' );
	}


	public function test_decr_non_numeric_string_keeps_cached_value(): void {
		$this->object_cache->set( 'name', 'brodeur', self::GROUP );

		$result = $this->object_cache->decr( 'name', 1, self::GROUP );

		$this->assertFalse( $result, 'A name cannot be decremented.' );
		$this->assertSame( 'brodeur', $this->object_cache->get( 'name', self::GROUP ), 'The cached value is left alone.' );
	}


	public function test_value_survives_new_handler(): void {
		$this->object_cache->set( 'item', 'stored', self::GROUP );

		$value = ( new \WP_Object_Cache() )->get( 'item', self::GROUP );

		$this->assertSame( 'stored', $value );
	}


	public function test_flush_reaches_new_handler(): void {
		$this->object_cache->set( 'item', 'stored', self::GROUP );
		$before = ( new \WP_Object_Cache() )->get( 'item', self::GROUP );

		$this->object_cache->flush();
		( new \WP_Object_Cache() )->get( 'item', self::GROUP, false, $found );

		$this->assertSame( 'stored', $before, 'The value is stored before the flush.' );
		$this->assertFalse( $found, 'The value is gone.' );
	}


	public function test_any_class_persists(): void {
		$term = self::factory()->term->create_and_get( [ 'taxonomy' => 'category' ] );
		$this->object_cache->set( 'alone', $term, self::GROUP );
		$this->object_cache->set( 'nested', [ 'terms' => [ $term ] ], self::GROUP );
		$this->object_cache->flush_runtime();

		$alone = $this->object_cache->get( 'alone', self::GROUP );
		$nested = $this->object_cache->get( 'nested', self::GROUP );

		$this->assertEquals( $term, $alone, 'An object is stored on its own.' );
		$this->assertEquals( [ 'terms' => [ $term ] ], $nested, 'An object is stored inside an array.' );
	}


	public function test_expired_key_accepts_add(): void {
		$this->store_expired( 'lock' );

		$result = $this->object_cache->add( 'lock', 'new', self::GROUP );

		$this->assertTrue( $result, 'An expired lock is free, even when nothing read it.' );
		$this->assertSame( 'new', $this->object_cache->get( 'lock', self::GROUP, true ), 'The new value is stored.' );
	}


	public function test_expired_key_refuses_replace(): void {
		$this->store_expired( 'item' );

		$result = $this->object_cache->replace( 'item', 'new', self::GROUP );
		$this->object_cache->get( 'item', self::GROUP, true, $found );

		$this->assertFalse( $result, 'There is nothing to replace.' );
		$this->assertFalse( $found, 'Nothing is stored.' );
	}


	public function test_value_over_limit_is_refused(): void {
		$this->object_cache->set( 'item', 'old', self::GROUP );

		$result = $this->object_cache->set( 'item', \str_repeat( 'a', MB_IN_BYTES ), self::GROUP );
		$this->object_cache->get( 'item', self::GROUP, true, $found );

		$this->assertFalse( $result, 'The value is over 1MB with its key.' );
		$this->assertFalse( $found, 'The previous value is removed.' );
	}


	public function test_key_over_limit_is_refused(): void {
		$id = \str_repeat( 'k', 251 );

		$result = $this->object_cache->set( $id, 'value', self::GROUP );
		$this->object_cache->get( $id, self::GROUP, true, $found );

		$this->assertFalse( $result, 'The key is over 250 bytes.' );
		$this->assertFalse( $found, 'Nothing is stored.' );
	}


	/**
	 * @param \Closure( \WP_Object_Cache, object ): void $write
	 */
	#[DataProvider( 'providerObjectWrites' )]
	public function test_object_changed_after_write_keeps_cached_copy( \Closure $write, string $message ): void {
		$object = (object) [ 'name' => 'stored' ];
		$write( $this->object_cache, $object );

		$object->name = 'changed';

		$this->assertSame( 'stored', $this->object_cache->get( 'item', self::GROUP )->name, "Runtime cache: {$message}" );
		$this->assertSame( 'stored', $this->object_cache->get( 'item', self::GROUP, true )->name, "Store: {$message}" );
	}


	/**
	 * @param \Closure( \WP_Object_Cache ): object $read
	 */
	#[DataProvider( 'providerObjectReads' )]
	public function test_object_changed_after_read_keeps_cached_copy( \Closure $read, string $message ): void {
		$this->object_cache->set( 'item', (object) [ 'name' => 'stored' ], self::GROUP );
		$this->object_cache->flush_runtime();
		$from_store = $read( $this->object_cache );
		$from_store->name = 'changed';

		$from_runtime = $read( $this->object_cache );
		$from_runtime->name = 'changed again';

		$this->assertSame( 'stored', $this->object_cache->get( 'item', self::GROUP )->name, "Runtime cache: {$message}" );
		$this->assertSame( 'stored', $this->object_cache->get( 'item', self::GROUP, true )->name, "Store: {$message}" );
	}


	/**
	 * Store a value which has expired without anything reading it.
	 */
	private function store_expired( string $id ): void {
		$this->object_cache->set( $id, 'old', self::GROUP );
		$this->assertSame( 'old', $this->object_cache->get( $id, self::GROUP, true ), 'The key is stored before it expires.' );
		$this->object_cache->set( $id, 'old', self::GROUP, - 1 );
		$this->object_cache->flush_runtime();
	}


	/**
	 * @return array<string, array{write: \Closure( \WP_Object_Cache, object ): void, message: string}>
	 */
	public static function providerObjectWrites(): array {
		return [
			'set'          => [
				'write'   => function( \WP_Object_Cache $cache, object $value ): void {
					$cache->set( 'item', $value, self::GROUP );
				},
				'message' => '`set()` stores its own copy.',
			],
			'add'          => [
				'write'   => function( \WP_Object_Cache $cache, object $value ): void {
					$cache->add( 'item', $value, self::GROUP );
				},
				'message' => '`add()` stores its own copy.',
			],
			'replace'      => [
				'write'   => function( \WP_Object_Cache $cache, object $value ): void {
					$cache->set( 'item', 'old', self::GROUP );
					$cache->replace( 'item', $value, self::GROUP );
				},
				'message' => '`replace()` stores its own copy.',
			],
			'set_multiple' => [
				'write'   => function( \WP_Object_Cache $cache, object $value ): void {
					$cache->set_multiple( [ 'item' => $value ], self::GROUP );
				},
				'message' => '`set_multiple()` stores its own copy.',
			],
		];
	}


	/**
	 * @return array<string, array{read: \Closure( \WP_Object_Cache ): object, message: string}>
	 */
	public static function providerObjectReads(): array {
		return [
			'get'          => [
				'read'    => function( \WP_Object_Cache $cache ): object {
					return $cache->get( 'item', self::GROUP );
				},
				'message' => '`get()` returns a copy.',
			],
			'get_multiple' => [
				'read'    => function( \WP_Object_Cache $cache ): object {
					return $cache->get_multiple( [ 'item' ], self::GROUP )['item'];
				},
				'message' => '`get_multiple()` returns a copy.',
			],
		];
	}
}
