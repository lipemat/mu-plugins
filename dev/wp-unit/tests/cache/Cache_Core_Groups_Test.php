<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * WordPress core's use of the groups it registers as non-persistent, for every handler.
 */
#[CoversClass( \WP_Object_Cache::class )]
final class Cache_Core_Groups_Test extends \Object_Cache_TestCase {
	private const string THEME = 'unit-tests-theme';

	private string $theme_root;


	protected function setUp(): void {
		parent::setUp();
		wp_cache_add_non_persistent_groups( [ 'counts', 'plugins', 'theme_json', 'themes' ] );

		$this->theme_root = get_temp_dir() . 'unit-tests-themes';
		wp_mkdir_p( $this->theme_root . '/' . self::THEME );
		$this->write_theme_version( '1.0.0' );
	}


	protected function tearDown(): void {
		\unlink( $this->get_stylesheet() );
		\rmdir( $this->theme_root . '/' . self::THEME );
		\rmdir( $this->theme_root );
		parent::tearDown();
	}


	public function test_theme_version_is_cached(): void {
		$first = new \WP_Theme( self::THEME, $this->theme_root )->get( 'Version' );
		$this->write_theme_version( '2.0.0' );

		$second = new \WP_Theme( self::THEME, $this->theme_root )->get( 'Version' );

		$this->assertSame( '1.0.0', $first, 'The version comes from the stylesheet.' );
		$this->assertSame( '1.0.0', $second, 'The version comes from the cache.' );
	}


	public function test_theme_version_changes_after_cache_delete(): void {
		$theme = new \WP_Theme( self::THEME, $this->theme_root );
		$before = $theme->get( 'Version' );
		$this->write_theme_version( '2.0.0' );

		$theme->cache_delete();
		$after = new \WP_Theme( self::THEME, $this->theme_root )->get( 'Version' );

		$this->assertSame( '1.0.0', $before, 'The old version is cached.' );
		$this->assertSame( '2.0.0', $after, 'The deleted keys take the new version.' );
	}


	public function test_post_count_includes_new_post(): void {
		$before = (int) wp_count_posts()->publish;

		self::factory()->post->create();
		$after = (int) wp_count_posts()->publish;

		$this->assertSame( $before + 1, $after );
	}


	public function test_plugins_listed_again_after_clean(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		wp_cache_set( 'plugins', [ '' => [ 'stale.php' => [] ] ], 'plugins' );
		$stale = get_plugins();

		wp_clean_plugins_cache( false );
		$listed = get_plugins();

		$this->assertArrayHasKey( 'stale.php', $stale, 'The cached list is used.' );
		$this->assertArrayNotHasKey( 'stale.php', $listed, 'The list is built again.' );
	}


	public function test_global_stylesheet_built_again_after_clean(): void {
		wp_cache_set( 'wp_get_global_stylesheet', 'stale', 'theme_json' );
		$stale = wp_get_global_stylesheet();

		wp_clean_theme_json_cache();
		$built = wp_get_global_stylesheet();

		$this->assertSame( 'stale', $stale, 'The cached stylesheet is used.' );
		$this->assertStringContainsString( '--wp--preset--', $built, 'The stylesheet is built again.' );
	}


	private function write_theme_version( string $version ): void {
		\file_put_contents( $this->get_stylesheet(), "/*\nTheme Name: Unit Tests\nVersion: {$version}\n*/" );
	}


	private function get_stylesheet(): string {
		return $this->theme_root . '/' . self::THEME . '/style.css';
	}
}
