<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\Groups;
use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Characterization of the built cache key, for every handler.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Key_Test extends \Object_Cache_TestCase {
	private const string GROUP        = 'unit-tests';
	private const string GLOBAL_GROUP = 'unit-tests-global';
	private const string LAST_FLUSHED = '0.250000001700000000';
	private const string FLUSH_KEY    = Groups::FLUSH_KEY;


	public function test_key_blog_group_uses_blog_prefix(): void {
		$this->seed_last_flushed( self::GROUP, self::LAST_FLUSHED );

		$key = $this->object_cache->key( 'item', self::GROUP );

		$this->assertSame( 'unit-tests:item:' . get_current_blog_id() . ':0.250000001700000000:' . WP_CACHE_KEY_SALT, $key );
	}


	public function test_key_global_group_uses_global_prefix(): void {
		$this->object_cache->add_global_groups( self::GLOBAL_GROUP );
		$this->seed_last_flushed( self::GLOBAL_GROUP, self::LAST_FLUSHED );

		$key = $this->object_cache->key( 'item', self::GLOBAL_GROUP );

		$this->assertSame( 'unit-tests-global:item:global:0.250000001700000000:' . WP_CACHE_KEY_SALT, $key );
	}


	public function test_key_empty_group_uses_default_group(): void {
		$this->seed_last_flushed( \WP_Object_Cache::DEFAULT_GROUP, self::LAST_FLUSHED );

		$key = $this->object_cache->key( 'item', '' );

		$this->assertSame( 'default:item:' . get_current_blog_id() . ':0.250000001700000000:' . WP_CACHE_KEY_SALT, $key );
	}


	public function test_key_after_switch_to_blog_uses_switched_blog(): void {
		$this->seed_last_flushed( self::GROUP, self::LAST_FLUSHED );
		$this->object_cache->key( 'item', self::GROUP );
		$this->object_cache->switch_to_blog( 7 );
		$this->seed_last_flushed( self::GROUP, '0.750000001700000007' );

		$key = $this->object_cache->key( 'item', self::GROUP );

		$this->assertSame( 'unit-tests:item:7:0.750000001700000007:' . WP_CACHE_KEY_SALT, $key );
	}


	public function test_key_switch_back_uses_original_blog_last_flushed(): void {
		$this->seed_last_flushed( self::GROUP, self::LAST_FLUSHED );
		$this->object_cache->key( 'item', self::GROUP );
		$this->object_cache->switch_to_blog( 7 );
		$this->seed_last_flushed( self::GROUP, '0.750000001700000007' );
		$this->object_cache->key( 'item', self::GROUP );

		$this->object_cache->switch_to_blog( get_current_blog_id() );
		$key = $this->object_cache->key( 'item', self::GROUP );

		$this->assertSame( 'unit-tests:item:' . get_current_blog_id() . ':0.250000001700000000:' . WP_CACHE_KEY_SALT, $key );
	}


	public function test_key_global_group_ignores_switch_to_blog(): void {
		$this->object_cache->add_global_groups( self::GLOBAL_GROUP );
		$this->seed_last_flushed( self::GLOBAL_GROUP, self::LAST_FLUSHED );
		$this->object_cache->switch_to_blog( 7 );

		$key = $this->object_cache->key( 'item', self::GLOBAL_GROUP );

		$this->assertSame( 'unit-tests-global:item:global:0.250000001700000000:' . WP_CACHE_KEY_SALT, $key );
	}


	public function test_key_of_flush_key_omits_last_flushed(): void {
		$this->seed_last_flushed( self::GROUP, self::LAST_FLUSHED );

		$key = $this->object_cache->key( self::FLUSH_KEY, self::GROUP );

		$this->assertSame( 'unit-tests:group_last_flushed:' . get_current_blog_id() . ':' . WP_CACHE_KEY_SALT, $key );
	}


	public function test_key_of_global_flush_key_uses_global_prefix(): void {
		$this->object_cache->add_global_groups( self::GLOBAL_GROUP );

		$key = $this->object_cache->key( self::FLUSH_KEY, self::GLOBAL_GROUP );

		$this->assertSame( 'unit-tests-global:group_last_flushed:global:' . WP_CACHE_KEY_SALT, $key );
	}


	#[DataProvider( 'providerIds' )]
	public function test_key_encodes_whitespace_and_control_characters( int|string|float $id, string $group, string $expected, string $message ): void {
		$this->seed_last_flushed( $group, self::LAST_FLUSHED );

		$key = $this->object_cache->key( $id, $group );

		$this->assertSame( $expected . ':' . get_current_blog_id() . ':0.250000001700000000:' . WP_CACHE_KEY_SALT, $key, $message );
	}


	#[DataProvider( 'providerSimilarIds' )]
	public function test_similar_ids_store_separate_values( string $id, string $message ): void {
		$this->object_cache->set( 'ab', 'plain', self::GROUP );
		$this->object_cache->set( 'a b', 'spaced', self::GROUP );
		$this->object_cache->set( $id, 'similar', self::GROUP );
		$this->object_cache->flush_runtime();

		$values = $this->object_cache->get_multiple( [ 'ab', 'a b', $id ], self::GROUP );

		$this->assertSame( [ 'ab' => 'plain', 'a b' => 'spaced', $id => 'similar' ], $values, $message );
	}


	#[DataProvider( 'providerIdPairs' )]
	public function test_id_pairs_store_separate_values( string $first, string $second, string $message ): void {
		$this->object_cache->set( $first, 'first', self::GROUP );
		$this->object_cache->set( $second, 'second', self::GROUP );
		$this->object_cache->flush_runtime();

		$values = $this->object_cache->get_multiple( [ $first, $second ], self::GROUP );

		$this->assertSame( [ $first => 'first', $second => 'second' ], $values, $message );
	}


	public function test_id_with_null_byte_leaves_other_values_readable(): void {
		$this->object_cache->set( 'other', 'other value', self::GROUP );

		$result = $this->object_cache->set( "a\0b", 'value', self::GROUP );
		$this->object_cache->flush_runtime();

		$this->assertTrue( $result, 'The value is stored.' );
		$this->assertSame( 'value', $this->object_cache->get( "a\0b", self::GROUP ), 'The value is read back.' );
		$this->assertSame( 'other value', $this->object_cache->get( 'other', self::GROUP ), 'The next read returns its own value.' );
	}


	public function test_long_id_with_symbols_stores_value(): void {
		$id = \str_repeat( 'a.', 95 );

		$result = $this->object_cache->set( $id, 'value', self::GROUP );
		$this->object_cache->flush_runtime();

		$this->assertTrue( $result, 'The value is stored.' );
		$this->assertSame( 'value', $this->object_cache->get( $id, self::GROUP ), 'The value is read back.' );
	}


	public function test_file_name_starts_with_group_and_id(): void {
		if ( 'Opcache' !== PrivateAccess::in()->call_private_method( $this->object_cache, 'get_cache_type' ) ) {
			$this->markTestSkipped( 'Covered by the run on the OPcache handler.' );
		}
		$this->seed_last_flushed( self::GROUP, self::LAST_FLUSHED );

		$store = PrivateAccess::in()->get_private_property( PrivateAccess::in()->get_private_property( $this->object_cache, 'store' ), 'store' );
		$path = PrivateAccess::in()->call_private_method( $store, 'file_path', [ $this->object_cache->key( 'item/one', self::GROUP ) ] );

		$this->assertStringStartsWith( 'unit-tests--item--one--', \basename( $path ) );
	}


	public function test_similar_groups_store_separate_values(): void {
		$this->object_cache->set( 'item', 'plain', 'unittests' );
		$this->object_cache->set( 'item', 'spaced', 'unit tests' );
		$this->object_cache->flush_runtime();

		$this->assertSame( 'plain', $this->object_cache->get( 'item', 'unittests' ), 'The plain group keeps its value.' );
		$this->assertSame( 'spaced', $this->object_cache->get( 'item', 'unit tests' ), 'The spaced group keeps its value.' );
	}


	public function test_key_empty_id_in_empty_group_uses_default_group(): void {
		$this->seed_last_flushed( \WP_Object_Cache::DEFAULT_GROUP, self::LAST_FLUSHED );

		$key = $this->object_cache->key( '', '' );

		$this->assertSame( 'default::' . get_current_blog_id() . ':0.250000001700000000:' . WP_CACHE_KEY_SALT, $key );
	}


	private function seed_last_flushed( string $group, string $value ): void {
		$this->object_cache->set( self::FLUSH_KEY, $value, $group );
	}


	/**
	 * @return array<string, array{ id: string, message: string }>
	 */
	public static function providerSimilarIds(): array {
		return [
			'two spaces'     => [
				'id'      => 'a  b',
				'message' => 'The number of spaces matters.',
			],
			'trailing space' => [
				'id'      => 'ab ',
				'message' => 'A trailing space matters.',
			],
			'tab'            => [
				'id'      => "a\tb",
				'message' => 'A tab is not a space.',
			],
			'newline'        => [
				'id'      => "a\nb",
				'message' => 'A newline is not a space.',
			],
			'encoded space'  => [
				'id'      => 'a%20b',
				'message' => 'An id holding the encoded form is not a space.',
			],
		];
	}


	/**
	 * @return array<string, array{ first: string, second: string, message: string }>
	 */
	public static function providerIdPairs(): array {
		return [
			'symbols'            => [
				'first'   => 'a.b',
				'second'  => 'a/b',
				'message' => 'Each symbol is its own id.',
			],
			'symbol and dashes'  => [
				'first'   => 'a.b',
				'second'  => 'a--b',
				'message' => 'Dashes never stand in for a symbol.',
			],
			'letter case'        => [
				'first'   => 'AB',
				'second'  => 'ab',
				'message' => 'Letter case matters, even where file names ignore it.',
			],
			'accented letters'   => [
				'first'   => 'é',
				'second'  => 'è',
				'message' => 'Each accented letter is its own id.',
			],
			'space and its code' => [
				'first'   => 'a b',
				'second'  => 'a:20b',
				'message' => 'An encoded space is not another symbol.',
			],
			'control and code'   => [
				'first'   => "a\x01b",
				'second'  => 'a%01b',
				'message' => 'An id holding the encoded form is not a control character.',
			],
			'null byte'          => [
				'first'   => "a\0b",
				'second'  => 'ab',
				'message' => 'A null byte is not dropped.',
			],
			'control characters' => [
				'first'   => "a\x7Fb",
				'second'  => "a\x1Fb",
				'message' => 'Each control character is its own id.',
			],
		];
	}


	/**
	 * @return array<string, array{
	 *     id: int|string|float,
	 *     group: string,
	 *     expected: string,
	 *     message: string,
	 * }>
	 */
	public static function providerIds(): array {
		return [
			'plain id'           => [
				'id'       => 'item',
				'group'    => self::GROUP,
				'expected' => 'unit-tests:item',
				'message'  => 'An id without whitespace is kept as is.',
			],
			'int id'             => [
				'id'       => 42,
				'group'    => self::GROUP,
				'expected' => 'unit-tests:42',
				'message'  => 'An int id is cast to its digits.',
			],
			'float id'           => [
				'id'       => 1.5,
				'group'    => self::GROUP,
				'expected' => 'unit-tests:1.5',
				'message'  => 'A float id is cast to its decimal form.',
			],
			'space in id'        => [
				'id'       => 'item one',
				'group'    => self::GROUP,
				'expected' => 'unit-tests:item%20one',
				'message'  => 'A space inside the id is encoded.',
			],
			'surrounding space'  => [
				'id'       => '  item  ',
				'group'    => self::GROUP,
				'expected' => 'unit-tests:%20%20item%20%20',
				'message'  => 'Leading and trailing spaces are encoded.',
			],
			'tab'                => [
				'id'       => "a\tb",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:a%09b',
				'message'  => 'A tab is encoded.',
			],
			'newline'            => [
				'id'       => "a\nb",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:a%0Ab',
				'message'  => 'A newline is encoded.',
			],
			'carriage return'    => [
				'id'       => "a\rb",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:a%0Db',
				'message'  => 'A carriage return is encoded.',
			],
			'form feed'          => [
				'id'       => "a\fb",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:a%0Cb',
				'message'  => 'A form feed is encoded.',
			],
			'vertical tab'       => [
				'id'       => "a\vb",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:a%0Bb',
				'message'  => 'A vertical tab is encoded.',
			],
			'mixed whitespace'   => [
				'id'       => "a\tb\nc\rd\fe\vf g",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:a%09b%0Ac%0Dd%0Ce%0Bf%20g',
				'message'  => 'Every kind of whitespace is encoded together.',
			],
			'whitespace only id' => [
				'id'       => " \t\n",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:%20%09%0A',
				'message'  => 'An id of only whitespace is not empty.',
			],
			'space in group'     => [
				'id'       => 'item',
				'group'    => 'unit tests',
				'expected' => 'unit%20tests:item',
				'message'  => 'A space inside the group is encoded.',
			],
			'percent sign'       => [
				'id'       => 'item%20one',
				'group'    => self::GROUP,
				'expected' => 'unit-tests:item%2520one',
				'message'  => 'A percent sign is encoded, so it never reads as an encoded space.',
			],
			'null byte'          => [
				'id'       => "a\0b",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:a%00b',
				'message'  => 'A null byte is encoded.',
			],
			'control character'  => [
				'id'       => "a\x01b",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:a%01b',
				'message'  => 'A control character is encoded.',
			],
			'unit separator'     => [
				'id'       => "a\x1Fb",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:a%1Fb',
				'message'  => 'The last control character before a space is encoded.',
			],
			'delete character'   => [
				'id'       => "a\x7Fb",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:a%7Fb',
				'message'  => 'The delete character is encoded.',
			],
			'control in group'   => [
				'id'       => 'item',
				'group'    => "unit\x01tests",
				'expected' => 'unit%01tests:item',
				'message'  => 'A control character inside the group is encoded.',
			],
			'printable symbols'  => [
				'id'       => '!"#$&\'()*+,-./:;<=>?@[\\]^_`{|}~',
				'group'    => self::GROUP,
				'expected' => 'unit-tests:!"#$&\'()*+,-./:;<=>?@[\\]^_`{|}~',
				'message'  => 'Printable symbols are kept.',
			],
			'non-breaking space' => [
				'id'       => "item\u{00A0}one",
				'group'    => self::GROUP,
				'expected' => "unit-tests:item\u{00A0}one",
				'message'  => 'A UTF-8 non-breaking space is not ASCII whitespace and is kept.',
			],
		];
	}
}
