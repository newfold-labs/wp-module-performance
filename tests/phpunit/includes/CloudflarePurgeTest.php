<?php
// phpcs:disable

namespace NewfoldLabs\WP\Module\Performance\Cache;

use WP_Mock;
use WP_Mock\Matcher\AnyInstance;
use WP_Mock\Tools\TestCase;
use Patchwork;
use NewfoldLabs\WP\Module\Performance\Cache\Types\Browser;
use NewfoldLabs\WP\Module\Performance\Cache\Types\Cloudflare;
use NewfoldLabs\WP\Module\Performance\Cache\Types\File;
use NewfoldLabs\WP\Module\Performance\Cache\Types\ObjectCache;
use NewfoldLabs\WP\ModuleLoader\Container;

/**
 * Cloudflare purges: loading the type, sending the request, and when the hooks are wired.
 */
class CloudflarePurgeTest extends TestCase {

	/** @var array Requests captured from wp_remote_post(). */
	private $requests = array();

	/** @var mixed Value of the endurance_cloudflare_enabled option. */
	private $tier = 'basic';

	public function setUp(): void {
		WP_Mock::setUp();
		Patchwork\restoreAll();
		$this->requests         = array();
		$this->tier             = 'basic';
		$GLOBALS['wp_version'] = '7.2';

		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			function ( $name, $default = false ) {
				return 'endurance_cloudflare_enabled' === $name ? $this->tier : $default;
			}
		);
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://example.com' );
		WP_Mock::userFunction( 'wp_parse_url' )->andReturnUsing( 'parse_url' );
		WP_Mock::userFunction( 'wp_json_encode' )->andReturnUsing( 'json_encode' );
		WP_Mock::userFunction( 'wp_remote_post' )->andReturnUsing(
			function ( $url, $args ) {
				$this->requests[] = array( 'url' => $url, 'args' => $args );
				return array();
			}
		);
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		Patchwork\restoreAll();
	}

	private function container( $types ) {
		$plugin = new class() {
			public $version = '9.9.9';
			public function get( $key ) {
				return 'bluehost';
			}
		};
		$container = \Mockery::mock( Container::class );
		$container->shouldReceive( 'has' )->andReturn( true );
		$container->shouldReceive( 'get' )->with( 'cache_types' )->andReturn( $types );
		$container->shouldReceive( 'plugin' )->andReturn( $plugin );
		return $container;
	}

	private function cloudflare() {
		$instances = ( new CacheManager( $this->container( array( 'cloudflare', 'skip404' ) ) ) )->get_instances();
		return $instances['cloudflare'];
	}

	/** An instance of a type without running its constructor, which adds its own hooks. */
	private function bare( $class ) {
		return ( new \ReflectionClass( $class ) )->newInstanceWithoutConstructor();
	}

	/** Strict mode is on, so any hook that is added but not listed here fails the test. */
	private function expect_only_hooks( $hooks ) {
		foreach ( $hooks as $hook => $method ) {
			$args = array( 'transition_post_status' => 3, 'updated_option' => 3 );
			WP_Mock::expectActionAdded( $hook, array( new AnyInstance( CachePurgingService::class ), $method ), 10, $args[ $hook ] ?? 1 );
		}
	}

	/** Used to be an ArgumentCountError on every page load. */
	public function test_cache_manager_can_load_cloudflare() {
		$this->assertInstanceOf( Cloudflare::class, $this->cloudflare() );
	}

	public function test_cloudflare_is_not_loaded_when_off() {
		$this->tier = 0;
		$instances  = ( new CacheManager( $this->container( array( 'cloudflare' ) ) ) )->get_instances();
		$this->assertSame( array(), $instances );
	}

	public function test_purge_all_sends_one_request_for_the_host() {
		$this->cloudflare()->purge_all();

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'https://cachepurge.unifiedlayer.com/v0/purge?cf=basic', $this->requests[0]['url'] );
		$this->assertSame( '{"hosts":["example.com"]}', $this->requests[0]['args']['body'] );
		$this->assertSame( 1, $this->requests[0]['args']['headers']['X-BLUEHOST-PLUGIN-PURGE'] );
	}

	public function test_purge_url_names_the_url() {
		$this->cloudflare()->purge_url( 'https://example.com/about/' );

		$this->assertCount( 1, $this->requests );
		$body = json_decode( $this->requests[0]['args']['body'], true );
		$this->assertSame( array( 'https://example.com/about/' ), $body['assets'] );
	}

	public function test_hostgator_tier_is_passed_through() {
		$this->tier = 'hostgator';
		$this->cloudflare()->purge_all();
		$this->assertStringEndsWith( '?cf=hostgator', $this->requests[0]['url'] );
	}

	/** The state Bluehost shipped with: a Purge All button nothing listened to. */
	public function test_browser_alone_wires_nothing() {
		$service = new CachePurgingService( array( $this->bare( Browser::class ) ) );
		$this->assertFalse( $service->can_purge() );
	}

	public function test_cloudflare_alone_wires_the_buttons_but_not_the_automatic_purges() {
		$this->expect_only_hooks( array( 'init' => 'manual_purge_request' ) );
		new CachePurgingService( array( $this->bare( Browser::class ), $this->bare( Cloudflare::class ) ) );
		$this->assertHooksAdded();
	}

	public function test_file_cache_keeps_its_automatic_purges() {
		$this->expect_only_hooks(
			array(
				'init'                   => 'manual_purge_request',
				'transition_post_status' => 'on_save_post',
				'edit_terms'             => 'on_edit_term',
				'comment_post'           => 'on_update_comment',
				'updated_option'         => 'on_update_option',
				'wp_update_nav_menu'     => 'purge_all',
			)
		);
		new CachePurgingService( array( $this->bare( File::class ) ) );
		$this->assertHooksAdded();
	}

	public function test_service_purge_all_reaches_cloudflare_once() {
		$this->expect_only_hooks( array( 'init' => 'manual_purge_request' ) );
		Patchwork\redefine( array( ObjectCache::class, 'flush_object_cache' ), function () {} );
		( new CachePurgingService( array( $this->cloudflare() ) ) )->purge_all();
		$this->assertCount( 1, $this->requests );
	}

	public function test_purge_link_does_nothing_without_manage_options() {
		$this->expect_only_hooks( array( 'init' => 'manual_purge_request' ) );
		WP_Mock::userFunction( 'is_user_logged_in' )->andReturn( true );
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->andReturn( false );
		$service              = new CachePurgingService( array( $this->cloudflare() ) );
		$_GET['nfd_purge_all'] = '1';

		$service->manual_purge_request();

		unset( $_GET['nfd_purge_all'] );
		$this->assertSame( array(), $this->requests );
	}
}
