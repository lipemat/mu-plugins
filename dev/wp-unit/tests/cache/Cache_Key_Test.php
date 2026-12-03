<?php
declare( strict_types=1 );

use Lipe\Mu\Cache\Groups;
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
	public function test_key_strips_whitespace( int|string|float $id, string $group, string $expected, string $message ): void {
		$this->seed_last_flushed( $group, self::LAST_FLUSHED );

		$key = $this->object_cache->key( $id, $group );

		$this->assertSame( $expected . ':' . get_current_blog_id() . ':0.250000001700000000:' . WP_CACHE_KEY_SALT, $key, $message );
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
				'expected' => 'unit-tests:itemone',
				'message'  => 'A space inside the id is removed.',
			],
			'surrounding space'  => [
				'id'       => '  item  ',
				'group'    => self::GROUP,
				'expected' => 'unit-tests:item',
				'message'  => 'Leading and trailing spaces are removed.',
			],
			'tab'                => [
				'id'       => "a\tb",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:ab',
				'message'  => 'A tab is removed.',
			],
			'newline'            => [
				'id'       => "a\nb",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:ab',
				'message'  => 'A newline is removed.',
			],
			'carriage return'    => [
				'id'       => "a\rb",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:ab',
				'message'  => 'A carriage return is removed.',
			],
			'form feed'          => [
				'id'       => "a\fb",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:ab',
				'message'  => 'A form feed is removed.',
			],
			'vertical tab'       => [
				'id'       => "a\vb",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:ab',
				'message'  => 'A vertical tab is removed.',
			],
			'mixed whitespace'   => [
				'id'       => "a\tb\nc\rd\fe\vf g",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:abcdefg',
				'message'  => 'Every kind of whitespace is removed together.',
			],
			'whitespace only id' => [
				'id'       => " \t\n",
				'group'    => self::GROUP,
				'expected' => 'unit-tests:',
				'message'  => 'An id of only whitespace becomes empty.',
			],
			'space in group'     => [
				'id'       => 'item',
				'group'    => 'unit tests',
				'expected' => 'unittests:item',
				'message'  => 'A space inside the group is removed.',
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
