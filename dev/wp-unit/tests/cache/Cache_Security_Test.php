<?php
declare( strict_types=1 );

use Lipe\WP_Unit\Utils\PrivateAccess;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The opcache handler writes executable PHP into a directory which sits
 * inside the document root by default, so these cover what keeps that
 * from being reachable.
 */
#[CoversClass( WP_Object_Cache::class )]
final class Cache_Security_Test extends Object_Cache_TestCase {
	protected function setUp(): void {
		parent::setUp();
		if ( 'Opcache' !== PrivateAccess::in()->call_private_method( $this->object_cache, 'get_cache_type' ) ) {
			$this->markTestSkipped( 'Covered by the run on the OPcache handler.' );
		}
	}


	public function test_construct_writes_htaccess_deny_rule(): void {
		$htaccess = WP_CACHE_DIR . DIRECTORY_SEPARATOR . '.htaccess';
		\unlink( $htaccess );
		self::assertFileDoesNotExist( $htaccess, 'The arrange must start without the deny rule.' );

		new WP_Object_Cache();

		$this->assertStringContainsString( 'Require all denied', (string) \file_get_contents( $htaccess ), 'The cache directory must deny direct requests.' );
	}


	public function test_construct_writes_index_file(): void {
		$index = WP_CACHE_DIR . DIRECTORY_SEPARATOR . 'index.php';
		\unlink( $index );
		self::assertFileDoesNotExist( $index, 'The arrange must start without the index file.' );

		new WP_Object_Cache();

		$this->assertFileExists( $index, 'The cache directory must block folder indexing.' );
	}


	public function test_cache_file_uses_php_extension(): void {
		$this->object_cache->set( 'goalie', 'brodeur' );

		$path = $this->file_path( 'goalie' );

		$this->assertStringEndsWith( '.cache.php', $path, 'A direct request must hit PHP rather than return the value as text.' );
		$this->assertFileExists( $path, 'The value should have been written to that path.' );
	}


	/**
	 * Apache applies a deny rule to every directory below it, unless one has its own.
	 */
	public function test_deny_rule_covers_group_directories(): void {
		$this->object_cache->set( 'goalie', 'brodeur' );

		$file = $this->file_path( 'goalie' );

		$directory = \dirname( $file );
		$this->assertFileExists( $file, 'The group directory holds the value.' );
		$this->assertSame( \realpath( WP_CACHE_DIR ), \realpath( \dirname( $directory ) ), 'The group directory is inside of the protected one.' );
		$this->assertSame( [], \glob( $directory . '/.htaccess' ), 'Nothing replaces the deny rule.' );
	}


	public function test_flush_keeps_directory_protection(): void {
		$this->object_cache->set( 'goalie', 'brodeur' );
		$htaccess = WP_CACHE_DIR . DIRECTORY_SEPARATOR . '.htaccess';
		$this->assertFileExists( $htaccess, 'The arrange must start with the deny rule in place.' );

		$this->object_cache->flush();

		$this->assertFileExists( $htaccess, 'Flushing entries must leave the deny rule behind.' );
	}


	public function test_flush_removes_cache_files(): void {
		$this->object_cache->set( 'goalie', 'brodeur' );
		$this->assertFileExists( $this->file_path( 'goalie' ), 'The arrange must start with a cache file.' );

		$this->object_cache->flush();

		self::assertFileDoesNotExist( $this->file_path( 'goalie' ), 'Flushing must remove the entry from disk.' );
	}


	/**
	 * Resolve where an entry lands on disk, matching the handler's own naming.
	 */
	private function file_path( string $key, string $group = 'default' ): string {
		$store = PrivateAccess::in()->get_private_property( $this->object_cache, 'store' );
		return (string) PrivateAccess::in()->call_private_method( $store, 'file_path', [ $this->get_cache_key( $key, $group ), $group ] );
	}
}
