<?php
declare( strict_types=1 );

namespace Lipe\Mu\Cache;

use Lipe\WP_Unit\Utils\PrivateAccess;

/**
 * @author Mat Lipe
 * @since  November 2023
 *
 */
class Cache_Stats_Test extends \Object_Cache_TestCase {
	private const string GROUP         = 'unit-tests';
	private const string RUNTIME_GROUP = 'unit-tests-runtime';


	public function test_stats_structure(): void {
		$stats = $this->object_cache->get_stats();
		$this->assertIsArray( $stats );
		$expectedKeys = [ 'totals', 'operation_counts', 'operations', 'groups', 'slow-ops', 'slow-ops-groups' ];
		foreach ( $expectedKeys as $key ) {
			$this->assertArrayHasKey( $key, $stats );
		}
		$this->assertIsArray( $stats['totals'] );
		$this->assertArrayHasKey( 'query_time', $stats['totals'] );
		$this->assertArrayHasKey( 'size', $stats['totals'] );
		$this->assertIsArray( $stats['operation_counts'] );
		$this->assertIsArray( $stats['operations'] );
		$this->assertIsArray( $stats['groups'] );
		$this->assertIsArray( $stats['slow-ops'] );
		$this->assertIsArray( $stats['slow-ops-groups'] );
	}


	public function test_add_operation(): void {
		$key = 'testKey';
		$value = 'testValue';

		wp_cache_add( $key, $value );

		$stats = $this->object_cache->get_stats();
		$this->assertEquals( 1, $stats['operation_counts']['add'] );
		$actual = $stats['operations']['add']['testKey.default'];
		$this->assertIsFloat( $actual['time'] );
		unset( $actual['time'] );

		$this->assertEquals( [
			'count'  => 1,
			'group'  => 'default',
			'key'    => 'testKey',
			'size'   => 9,
			'result' => 'add',
		], $actual );
	}


	public function test_remove_operation(): void {
		$key = 'testKey';
		$value = 'testValue';

		wp_cache_add( $key, $value );
		wp_cache_delete( $key );

		$stats = $this->object_cache->get_stats();
		$this->assertEquals( 1, $stats['operation_counts']['delete'] );
		$actual = $stats['operations']['delete']['testKey.default'];
		$this->assertIsFloat( $actual['time'] );
		unset( $actual['time'] );

		$this->assertEquals( [
			'count'  => 1,
			'group'  => 'default',
			'key'    => 'testKey',
			'size'   => 0,
			'result' => 'delete',
		], $actual );
	}


	public function test_replace_operations(): void {
		$key = 'testKey';
		$value = 'testValue';
		$value2 = 'testValue2';

		wp_cache_add( $key, $value );
		wp_cache_replace( $key, $value2 );

		$stats = $this->object_cache->get_stats();
		$this->assertEquals( 1, $stats['operation_counts']['replace'] );
		$actual = $stats['operations']['replace']['testKey.default'];
		$this->assertIsFloat( $actual['time'] );
		unset( $actual['time'] );

		$this->assertEquals( [
			'count'  => 1,
			'group'  => 'default',
			'key'    => 'testKey',
			'size'   => 10,
			'result' => 'replace',
		], $actual );
	}


	public function test_incr_operation(): void {
		$key = 'testKey';
		$value = 10;

		wp_cache_add( $key, $value );
		wp_cache_incr( $key );

		$stats = $this->object_cache->get_stats();
		$this->assertEquals( 1, $stats['operation_counts']['incr'] );

		$this->assertEquals( 11, wp_cache_get( $key ) );
	}


	public function test_decr_operation(): void {
		$key = 'testKey';
		$value = 10;

		wp_cache_add( $key, $value );
		wp_cache_decr( $key );

		$stats = $this->object_cache->get_stats();
		$this->assertEquals( 1, $stats['operation_counts']['decr'] );

		$this->assertEquals( 9, wp_cache_get( $key ) );
	}


	public function test_get_multi_operation(): void {
		$keys = [ 'testKey1', 'testKey2' ];
		$values = [ 'testValue1', 'testValue2' ];

		wp_cache_set_multiple( array_combine( $keys, $values ) );
		$retrievedValues = wp_cache_get_multiple( $keys );

		$stats = $this->object_cache->get_stats();
		$this->assertEquals( 1, $stats['operation_counts']['get_multi'] );

		$this->assertEquals( array_combine( $keys, $values ), $retrievedValues );
	}


	public function test_delete_multi_operation(): void {
		$keys = [ 'testKey1', 'testKey2' ];
		$values = [ 'testValue1', 'testValue2' ];

		wp_cache_set_multiple( array_combine( $keys, $values ) );
		wp_cache_delete_multiple( $keys );

		$stats = $this->object_cache->get_stats();
		$this->assertEquals( 1, $stats['operation_counts']['delete_multi'] );

		foreach ( $keys as $key ) {
			$this->assertFalse( wp_cache_get( $key ) );
		}
	}


	public function test_wp_debug_false(): void {
		$this->assertTrue( WP_DEBUG );
		$cache = $this->object_cache;

		$statistics = Stats::factory( false );
		PrivateAccess::in()->set_private_property( $cache, 'statistics', $statistics );
		$statistics->timer_start();
		$this->assertEquals( 0, PrivateAccess::in()->get_private_property( $statistics, 'time_start' ) );
		$this->assertEquals( 0, $statistics->timer_stop() );

		wp_cache_add( 'test', 'nothing' );
		$stats = $cache->get_stats();
		$this->assertEquals( 0, $stats['totals']['query_time'] );
		$this->assertEquals( 0, $stats['totals']['size'] );
		$this->assertEquals( 0, $stats['operation_counts']['add'] );
	}


	public function test_object_vars_expose_hits_misses_and_counts_to_query_monitor(): void {
		$this->object_cache->set( 'stored', 'value' );
		$this->object_cache->cache = [];
		$this->object_cache->get( 'stored' );
		$this->object_cache->get( 'never-stored' );

		$vars = \get_object_vars( $this->object_cache );

		$counts = $this->object_cache->get_stats()['operation_counts'];
		$this->assertSame( 1, $counts['external'] );
		$this->assertSame( $counts['external'], $vars['cache_hits'] );
		$this->assertSame( 1, $vars['cache_misses'] );
		$this->assertSame( $counts, $vars['stats'] );
	}


	public function test_get_stored_value_counts_one_hit(): void {
		$this->object_cache->set( 'stored', 'value', self::GROUP );
		$this->object_cache->flush_runtime();

		$this->object_cache->get( 'stored', self::GROUP );

		$this->assertSame( 1, $this->object_cache->cache_hits, 'The value came from the persistent cache.' );
		$this->assertSame( 0, $this->object_cache->cache_misses, 'Nothing was missing.' );
	}


	public function test_get_absent_value_counts_one_miss(): void {
		$this->object_cache->get( 'absent', self::GROUP );

		$this->assertSame( 0, $this->object_cache->cache_hits, 'A miss is not a hit.' );
		$this->assertSame( 1, $this->object_cache->cache_misses );
	}


	public function test_get_repeated_miss_counts_one_miss(): void {
		$this->object_cache->get( 'absent', self::GROUP );
		$this->assertSame( 1, $this->object_cache->cache_misses, 'The first read misses.' );

		$this->object_cache->get( 'absent', self::GROUP );

		$this->assertSame( 1, $this->object_cache->cache_misses, 'The repeat never reached the persistent cache.' );
	}


	public function test_get_non_persistent_miss_leaves_hit_rate_alone(): void {
		$this->object_cache->add_non_persistent_groups( self::RUNTIME_GROUP );

		$this->object_cache->get( 'absent', self::RUNTIME_GROUP );

		$this->assertSame( 0, $this->object_cache->cache_hits );
		$this->assertSame( 0, $this->object_cache->cache_misses, 'The persistent cache was never asked.' );
	}


	public function test_get_and_get_multiple_count_alike(): void {
		$this->object_cache->set( 'stored', 'value', self::GROUP );
		$this->object_cache->flush_runtime();
		$this->object_cache->get( 'stored', self::GROUP );
		$this->object_cache->get( 'absent', self::GROUP );
		$single = [ $this->object_cache->cache_hits, $this->object_cache->cache_misses ];
		$this->object_cache->flush_runtime();

		$this->object_cache->get_multiple( [ 'stored', 'absent' ], self::GROUP );

		$this->assertSame( [ 1, 1 ], $single, 'One value is stored and one is absent.' );
		$this->assertSame( $single, [ $this->object_cache->cache_hits, $this->object_cache->cache_misses ] );
	}


	public function test_report_separates_slow_operations(): void {
		$statistics = Stats::factory( true );
		$statistics->record( Stats::STAT_GET, 'fast-group', 'quick', 0.001, 'abc' );
		$statistics->record( Stats::STAT_GET, 'slow-group', 'heavy', 1.5, 'abcd' );
		$statistics->record( Stats::STAT_GET, 'slow-group', 'heavy', 2.0, 'abcd' );

		$report = $statistics->get_report();

		$this->assertSame( [ 'totals', 'operation_counts', 'operations', 'groups', 'slow-ops', 'slow-ops-groups' ], \array_keys( $report ) );
		$this->assertSame( [ 'fast-group', 'slow-group' ], $report['groups'], 'Every group is listed once.' );
		$this->assertSame( [ 'slow-group' ], $report['slow-ops-groups'], 'Only groups with a slow operation are listed.' );
		$this->assertSame( [
			'quick.fast-group' => [ 'group' => 'fast-group', 'key' => 'quick', 'size' => 3, 'time' => 0.001, 'result' => 'get', 'count' => 1 ],
			'heavy.slow-group' => [ 'group' => 'slow-group', 'key' => 'heavy', 'size' => 8, 'time' => 3.5, 'result' => 'get', 'count' => 2 ],
		], $report['operations']['get'] );
		$slow = $report['slow-ops']['get']['heavy.slow-ops'];
		$this->assertStringContainsString( __FUNCTION__, $slow['backtrace'], 'The caller of a slow operation is reported.' );
		unset( $slow['backtrace'] );
		$this->assertSame( [ 'group' => 'slow-group', 'key' => 'heavy', 'size' => 8, 'time' => 3.5, 'result' => 'get', 'count' => 2 ], $slow );
	}


	public function test_multiple_groups_same_key(): void {
		$key = 'testKey';
		$value = 'testValue';

		wp_cache_add( $key, $value, 'group1' );
		wp_cache_add( $key, $value, 'group2' );

		$stats = $this->object_cache->get_stats();
		$this->assertCount( 2, $stats['operations']['add'] );
		$this->assertEquals( 1, \reset( $stats['operations']['add'] )['count'] );
		$this->assertSame( 'group1', \reset( $stats['operations']['add'] )['group'] );
		$this->assertEquals( 1, \end( $stats['operations']['add'] )['count'] );
		$this->assertSame( 'group2', \end( $stats['operations']['add'] )['group'] );
	}
}
