<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Global and non-persistent group registration, for every handler.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Groups_Test extends \Object_Cache_TestCase {
	private const string GROUP       = 'unit-tests';
	private const string OTHER_GROUP = 'unit-tests-other';
	private const string VALUE       = 'stored';


	/**
	 * @param string|string[] $groups
	 */
	#[DataProvider( 'providerAddedGroups' )]
	public function test_add_non_persistent_groups_keeps_value_out_of_backend( string|array $groups, string $group, string $message ): void {
		$this->object_cache->add_non_persistent_groups( $groups );

		$value = $this->get_after_runtime_flush( $group );

		$this->assertFalse( $value, $message );
	}


	public function test_add_non_persistent_groups_twice_keeps_value_out_of_backend(): void {
		$this->object_cache->add_non_persistent_groups( self::GROUP );
		$this->object_cache->add_non_persistent_groups( self::GROUP );

		$value = $this->get_after_runtime_flush( self::GROUP );

		$this->assertFalse( $value );
	}


	public function test_add_non_persistent_groups_leaves_other_groups_persistent(): void {
		$this->object_cache->add_non_persistent_groups( self::GROUP );

		$value = $this->get_after_runtime_flush( self::OTHER_GROUP );

		$this->assertSame( self::VALUE, $value );
	}


	/**
	 * @param string|string[] $removed
	 */
	#[DataProvider( 'providerRemovedGroups' )]
	public function test_remove_non_persistent_groups_restores_persistence( string|array $removed, string $group, string $message ): void {
		$this->object_cache->add_non_persistent_groups( [ self::GROUP, self::OTHER_GROUP, '123' ] );
		$this->object_cache->remove_non_persistent_groups( $removed );

		$value = $this->get_after_runtime_flush( $group );

		$this->assertSame( self::VALUE, $value, $message );
	}


	public function test_remove_non_persistent_groups_after_duplicate_adds_restores_persistence(): void {
		$this->object_cache->add_non_persistent_groups( [ self::GROUP, self::GROUP ] );
		$this->object_cache->add_non_persistent_groups( self::GROUP );
		$this->object_cache->remove_non_persistent_groups( self::GROUP );

		$value = $this->get_after_runtime_flush( self::GROUP );

		$this->assertSame( self::VALUE, $value );
	}


	public function test_remove_non_persistent_groups_keeps_unremoved_groups(): void {
		$this->object_cache->add_non_persistent_groups( [ self::GROUP, self::OTHER_GROUP ] );
		$this->object_cache->remove_non_persistent_groups( self::GROUP );

		$value = $this->get_after_runtime_flush( self::OTHER_GROUP );

		$this->assertFalse( $value );
	}


	public function test_remove_non_persistent_groups_of_unknown_group_keeps_existing(): void {
		$this->object_cache->add_non_persistent_groups( self::GROUP );
		$this->object_cache->remove_non_persistent_groups( 'unit-tests-never-added' );

		$value = $this->get_after_runtime_flush( self::GROUP );

		$this->assertFalse( $value );
	}


	/**
	 * @param string|string[] $groups
	 */
	#[DataProvider( 'providerAddedGroups' )]
	public function test_add_global_groups_uses_global_prefix( string|array $groups, string $group, string $message ): void {
		$this->object_cache->add_global_groups( $groups );

		$key = $this->object_cache->key( 'item', $group );

		$this->assertStringStartsWith( $group . ':item:global:', $key, $message );
	}


	public function test_add_global_groups_twice_uses_global_prefix(): void {
		$this->object_cache->add_global_groups( self::GROUP );
		$this->object_cache->add_global_groups( [ self::GROUP ] );

		$key = $this->object_cache->key( 'item', self::GROUP );

		$this->assertStringStartsWith( self::GROUP . ':item:global:', $key );
	}


	public function test_add_global_groups_leaves_other_groups_on_blog_prefix(): void {
		$this->object_cache->add_global_groups( self::GROUP );

		$key = $this->object_cache->key( 'item', self::OTHER_GROUP );

		$this->assertStringStartsWith( self::OTHER_GROUP . ':item:' . get_current_blog_id() . ':', $key );
	}


	/**
	 * Set a value, drop the runtime cache, then read it back.
	 *
	 * @param string $group - Group to round trip.
	 *
	 * @return string|false `false` when the value never reached the backend.
	 */
	private function get_after_runtime_flush( string $group ): string|false {
		$this->object_cache->set( 'item', self::VALUE, $group );
		$this->object_cache->flush_runtime();

		return $this->object_cache->get( 'item', $group );
	}


	/**
	 * @return array<string, array{
	 *     groups: string|string[],
	 *     group: string,
	 *     message: string,
	 * }>
	 */
	public static function providerAddedGroups(): array {
		return [
			'String'            => [
				'groups'  => self::GROUP,
				'group'   => self::GROUP,
				'message' => 'A single group name registers that group.',
			],
			'Array first'       => [
				'groups'  => [ self::GROUP, self::OTHER_GROUP ],
				'group'   => self::GROUP,
				'message' => 'The first group of an array is registered.',
			],
			'Array last'        => [
				'groups'  => [ self::GROUP, self::OTHER_GROUP ],
				'group'   => self::OTHER_GROUP,
				'message' => 'The last group of an array is registered.',
			],
			'Duplicate in call' => [
				'groups'  => [ self::GROUP, self::GROUP ],
				'group'   => self::GROUP,
				'message' => 'A group repeated within one call is registered.',
			],
			'Numeric name'      => [
				'groups'  => [ '123' ],
				'group'   => '123',
				'message' => 'A numeric group name is registered.',
			],
		];
	}


	/**
	 * @return array<string, array{
	 *     removed: string|string[],
	 *     group: string,
	 *     message: string,
	 * }>
	 */
	public static function providerRemovedGroups(): array {
		return [
			'String'       => [
				'removed' => self::GROUP,
				'group'   => self::GROUP,
				'message' => 'A single removed group becomes persistent.',
			],
			'Array first'  => [
				'removed' => [ self::GROUP, self::OTHER_GROUP ],
				'group'   => self::GROUP,
				'message' => 'The first removed group of an array becomes persistent.',
			],
			'Array last'   => [
				'removed' => [ self::GROUP, self::OTHER_GROUP ],
				'group'   => self::OTHER_GROUP,
				'message' => 'The last removed group of an array becomes persistent.',
			],
			'Numeric name' => [
				'removed' => '123',
				'group'   => '123',
				'message' => 'A removed numeric group name becomes persistent.',
			],
		];
	}
}
