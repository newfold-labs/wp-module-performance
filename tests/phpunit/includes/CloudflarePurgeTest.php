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
use NewfoldLabs\WP\Module\Performance\Performance;
use NewfoldLabs\WP\ModuleLoader\Container;

// Same guard as DisableEpcCacheLevelTest: a directory of our own, so no real EPC is found.
if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
	define( 'WPMU_PLUGIN_DIR', sys_get_temp_dir() . '/nfd-perf-mu-plugins-' . getmypid() . '-' . uniqid() );
}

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
				$options = array( 'endurance_cloudflare_enabled' => $this->tier, 'newfold_cache_level' => 1 );
				return $options[ $name ] ?? $default;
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
		unset( $_GET['nfd_purge_all'], $_GET['nfd_purge_url'], $_GET['nfd_purge_nonce'], $_SERVER['HTTP_HOST'], $_SERVER['HTTPS'], $_SERVER['REQUEST_URI'] );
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
		if ( $hooks ) {
			$hooks += array( 'transition_comment_status' => 'on_comment_status', 'edit_comment' => 'on_update_comment' );
		}
		foreach ( $hooks as $hook => $method ) {
			$args = array( 'transition_post_status' => 3, 'transition_comment_status' => 3, 'updated_option' => 3 );
			WP_Mock::expectActionAdded( $hook, array( new AnyInstance( CachePurgingService::class ), $method ), 10, $args[ $hook ] ?? 1 );
		}
	}

	/** Cloudflare sends its purge at shutdown, which WP_Mock does not run. */
	private function expect_queued() {
		WP_Mock::expectActionAdded( 'shutdown', array( new AnyInstance( Cloudflare::class ), 'send_queue' ), 100, 1 );
	}

	/** Click a purge link as an administrator. The redirect throws, because the handler exits after it. */
	private function click( $param, $nonce_ok = true ) {
		$_GET[ $param ]            = '1';
		$_GET['nfd_purge_nonce']   = 'abc';
		$_SERVER['HTTP_HOST']      = 'example.com';
		$_SERVER['REQUEST_URI']    = "/about/?keep=1&$param=1&nfd_purge_nonce=abc";
		$_SERVER['HTTPS']          = 'on';
		WP_Mock::userFunction( 'is_user_logged_in' )->andReturn( true );
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->andReturn( true );
		WP_Mock::userFunction( 'check_admin_referer' )->once()->with( 'nfd_purge_nonce', 'nfd_purge_nonce' )->andReturnUsing(
			function () use ( $nonce_ok ) {
				if ( ! $nonce_ok ) {
					throw new \RuntimeException( 'expired' );
				}
				return 1;
			}
		);
		WP_Mock::userFunction( 'wp_safe_redirect' )->andReturnUsing(
			function ( $url ) {
				throw new \RuntimeException( 'redirect ' . $url );
			}
		);
		Patchwork\redefine( array( ObjectCache::class, 'flush_object_cache' ), function () {} );

		$cloudflare = $this->cloudflare();
		$service    = new CachePurgingService( array( $cloudflare ), true );
		try {
			$service->manual_purge_request();
		} catch ( \RuntimeException $e ) {
			$cloudflare->send_queue();
			return $e->getMessage();
		}
		return 'nothing';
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
		$this->expect_queued();
		$cloudflare = $this->cloudflare();
		$cloudflare->purge_all();
		$cloudflare->send_queue();

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'https://cachepurge.unifiedlayer.com/v0/purge?cf=basic', $this->requests[0]['url'] );
		$this->assertSame( '{"hosts":["example.com"]}', $this->requests[0]['args']['body'] );
		$this->assertSame( 1, $this->requests[0]['args']['headers']['X-BLUEHOST-PLUGIN-PURGE'] );
		$this->assertArrayNotHasKey( 'sslverify', $this->requests[0]['args'], 'The certificate must be checked.' );
		$this->assertArrayNotHasKey( 'timeout', $this->requests[0]['args'], 'A tiny timeout can drop the purge.' );
	}

	public function test_purge_url_names_the_url() {
		$this->expect_queued();
		$cloudflare = $this->cloudflare();
		$cloudflare->purge_url( 'https://example.com/about/' );
		$cloudflare->send_queue();

		$this->assertCount( 1, $this->requests );
		$body = json_decode( $this->requests[0]['args']['body'], true );
		$this->assertSame( array( 'https://example.com/about/' ), $body['assets'] );
	}

	public function test_hostgator_tier_is_passed_through() {
		$this->tier = 'hostgator';
		$this->expect_queued();
		$cloudflare = $this->cloudflare();
		$cloudflare->purge_all();
		$cloudflare->send_queue();
		$this->assertStringEndsWith( '?cf=hostgator', $this->requests[0]['url'] );
	}

	/** The state Bluehost shipped with: a Purge All button nothing listened to. */
	public function test_browser_alone_wires_nothing() {
		$service = new CachePurgingService( array( $this->bare( Browser::class ) ) );
		$this->assertFalse( $service->can_purge() );
	}

	public function test_several_urls_are_sent_as_one_request() {
		$this->expect_queued();
		$cloudflare = $this->cloudflare();
		$cloudflare->purge_url( 'https://example.com/a/' );
		$cloudflare->purge_url( 'https://example.com/b/' );
		$cloudflare->purge_url( 'https://example.com/a/' );
		$cloudflare->send_queue();
		$cloudflare->send_queue();

		$this->assertCount( 1, $this->requests );
		$body = json_decode( $this->requests[0]['args']['body'], true );
		$this->assertSame( array( 'https://example.com/a/', 'https://example.com/b/' ), $body['assets'] );
	}

	public function test_a_full_purge_wins_over_single_urls() {
		$this->expect_queued();
		$cloudflare = $this->cloudflare();
		$cloudflare->purge_url( 'https://example.com/a/' );
		$cloudflare->purge_all();
		$cloudflare->purge_url( 'https://example.com/b/' );
		$cloudflare->send_queue();

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '{"hosts":["example.com"]}', $this->requests[0]['args']['body'] );
	}

	public function test_cloudflare_with_epc_wires_the_buttons_only() {
		$this->expect_only_hooks( array( 'init' => 'manual_purge_request' ) );
		new CachePurgingService( array( $this->bare( Browser::class ), $this->bare( Cloudflare::class ) ), true );
		$this->assertHooksAdded();
	}

	/** Content changes would otherwise leave Cloudflare stale. Options are left out: they change on any request. */
	public function test_cloudflare_without_epc_wires_content_changes_but_not_options() {
		$this->expect_only_hooks(
			array(
				'init'                   => 'manual_purge_request',
				'transition_post_status' => 'on_save_post',
				'edit_terms'             => 'on_edit_term',
				'comment_post'           => 'on_update_comment',
				'wp_update_nav_menu'     => 'purge_page_caches',
			)
		);
		new CachePurgingService( array( $this->bare( Browser::class ), $this->bare( Cloudflare::class ) ), false );
		$this->assertHooksAdded();
	}

	/** @dataProvider file_cache_types */
	public function test_file_cache_keeps_its_automatic_purges( $types, $has_epc ) {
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
		new CachePurgingService( array_map( array( $this, 'bare' ), $types ), $has_epc );
		$this->assertHooksAdded();
	}

	public function file_cache_types() {
		return array(
			'file'                              => array( array( File::class ), false ),
			'file with EPC'                     => array( array( File::class ), true ),
			'file and Cloudflare'               => array( array( File::class, Cloudflare::class ), false ),
			'file and Cloudflare with EPC'      => array( array( File::class, Cloudflare::class ), true ),
		);
	}

	/**
	 * EPC adds no content hooks when WP-Cron runs over HTTP, so scheduled posts need ours.
	 *
	 * @dataProvider epc_states
	 */
	public function test_cache_hooks_content_changes_only_when_epc_does_not( $installed, $cron, $ours ) {
		$hooks = array( 'init' => 'manual_purge_request' );
		if ( $ours ) {
			$hooks += array(
				'transition_post_status' => 'on_save_post',
				'edit_terms'             => 'on_edit_term',
				'comment_post'           => 'on_update_comment',
				'wp_update_nav_menu'     => 'purge_page_caches',
			);
		}
		$this->expect_only_hooks( $hooks );
		WP_Mock::expectActionAdded( 'after_mod_rewrite_rules', array( new AnyInstance( Cache::class ), 'on_rewrite' ) );
		WP_Mock::expectActionAdded( 'admin_init', array( new AnyInstance( Cache::class ), 'on_cache_level_change' ), 5 );
		WP_Mock::expectFilterAdded( 'newfold-runtime', array( new AnyInstance( Cache::class ), 'add_to_runtime' ), 100 );
		WP_Mock::expectFilterAdded( 'newfold-runtime', array( new AnyInstance( CacheExclusion::class ), 'add_to_runtime' ) );

		$values    = array( 'cache_types' => array( 'cloudflare' ) );
		$container = \Mockery::mock( Container::class );
		$container->shouldReceive( 'has' )->andReturn( true );
		$container->shouldReceive( 'set' )->andReturnUsing( function ( $key, $value ) use ( &$values ) { $values[ $key ] = $value; } );
		$container->shouldReceive( 'get' )->andReturnUsing( function ( $key ) use ( &$values ) { return $values[ $key ]; } );

		$file = WPMU_PLUGIN_DIR . '/endurance-page-cache.php';
		if ( $installed ) {
			mkdir( WPMU_PLUGIN_DIR, 0777, true );
			touch( $file );
		}
		if ( $cron ) {
			$_GET['doing_wp_cron'] = '1';
		}

		try {
			new Cache( $container );
		} finally {
			unset( $_GET['doing_wp_cron'] );
			if ( $installed ) {
				unlink( $file );
				rmdir( WPMU_PLUGIN_DIR );
			}
		}

		$this->assertHooksAdded();
	}

	public function epc_states() {
		return array(
			'EPC installed'            => array( true, false, false ),
			'EPC installed, WP-Cron'   => array( true, true, true ),
			'no EPC'                   => array( false, false, true ),
		);
	}

	/** @dataProvider comment_states */
	public function test_only_visible_comments_purge( $approved, $requests ) {
		$this->expect_only_hooks(
			array(
				'init'                   => 'manual_purge_request',
				'transition_post_status' => 'on_save_post',
				'edit_terms'             => 'on_edit_term',
				'comment_post'           => 'on_update_comment',
				'wp_update_nav_menu'     => 'purge_page_caches',
			)
		);
		if ( $requests ) {
			$this->expect_queued();
		}
		$comment                   = new \stdClass();
		$comment->comment_post_ID  = 5;
		$comment->comment_approved = $approved;
		$comment->comment_type     = 'comment';
		WP_Mock::userFunction( 'is_post_publicly_viewable' )->andReturn( true );
		WP_Mock::userFunction( 'get_comment' )->andReturn( $comment );
		WP_Mock::userFunction( 'get_permalink' )->andReturn( 'https://example.com/post/' );
		$cloudflare = $this->cloudflare();

		( new CachePurgingService( array( $cloudflare ) ) )->on_update_comment( 1 );
		$cloudflare->send_queue();

		$this->assertCount( $requests, $this->requests );
	}

	public function comment_states() {
		return array(
			'approved' => array( '1', 1 ),
			'held'     => array( '0', 0 ),
			'spam'     => array( 'spam', 0 ),
		);
	}

	/** @dataProvider comment_status_changes */
	public function test_showing_or_hiding_a_comment_purges( $new, $old, $requests, $type = 'comment', $viewable = true ) {
		if ( $requests ) {
			$this->expect_queued();
		}
		WP_Mock::userFunction( 'get_permalink' )->andReturn( 'https://example.com/post/' );
		$comment                  = new \stdClass();
		$comment->comment_post_ID = 5;
		$comment->comment_type    = $type;
		WP_Mock::userFunction( 'is_post_publicly_viewable' )->andReturn( $viewable );
		$cloudflare               = $this->cloudflare();
		$service                  = $this->bare( CachePurgingService::class );
		$service->cache_types     = array( $cloudflare );

		$service->on_comment_status( $new, $old, $comment );
		$cloudflare->send_queue();

		$this->assertCount( $requests, $this->requests );
	}

	public function comment_status_changes() {
		return array(
			'held comment approved'   => array( 'approved', 'unapproved', 1 ),
			'approved marked as spam' => array( 'spam', 'approved', 1 ),
			'held marked as spam'     => array( 'spam', 'unapproved', 0 ),
			'editor note resolved'    => array( 'approved', 'unapproved', 0, 'note' ),
			'order note deleted'      => array( 'delete', 'approved', 0, 'order_note', false ),
		);
	}

	public function test_saving_a_post_purges_its_pages_in_one_request() {
		$this->expect_queued();
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn( (object) array( 'public' => true ) );
		WP_Mock::userFunction( 'get_permalink' )->andReturn( 'https://example.com/post/' );
		WP_Mock::userFunction( 'get_post_taxonomies' )->andReturn( array( 'category' ) );
		WP_Mock::userFunction( 'get_taxonomy' )->andReturn( (object) array( 'public' => true ) );
		WP_Mock::userFunction( 'get_the_terms' )->andReturn( array( (object) array( 'term_id' => 3 ) ) );
		WP_Mock::userFunction( 'get_term_link' )->andReturn( 'https://example.com/category/news/' );
		WP_Mock::userFunction( 'get_post_type_archive_link' )->andReturn( 'https://example.com/blog/' );
		WP_Mock::userFunction( 'get_the_date' )->andReturnUsing( function ( $format ) { return gmdate( $format, 1798646400 ); } );
		WP_Mock::userFunction( 'get_year_link' )->andReturnUsing( function ( $year ) { return "https://example.com/$year/"; } );
		$cloudflare           = $this->cloudflare();
		$service              = $this->bare( CachePurgingService::class );
		$service->cache_types = array( $cloudflare );

		$service->on_save_post( 'publish', 'publish', $this->post( 'post' ) );
		$cloudflare->send_queue();

		$this->assertCount( 1, $this->requests );
		$body = json_decode( $this->requests[0]['args']['body'], true );
		$this->assertSame(
			array( 'https://example.com/post/', 'https://example.com/category/news/', 'https://example.com/blog/', 'https://example.com/2026/' ),
			$body['assets']
		);
	}

	/** A scheduled post can publish after the plugin that registered its type is gone. */
	public function test_a_post_of_an_unregistered_type_purges_nothing() {
		WP_Mock::userFunction( 'get_post_type_object' )->andReturn( null );
		$cloudflare           = $this->cloudflare();
		$service              = $this->bare( CachePurgingService::class );
		$service->cache_types = array( $cloudflare );

		$service->on_save_post( 'publish', 'future', $this->post( 'gone' ) );
		$cloudflare->send_queue();

		$this->assertSame( array(), $this->requests );
	}

	public function test_editing_a_term_purges_its_page() {
		$this->expect_queued();
		WP_Mock::userFunction( 'get_term_link' )->andReturn( 'https://example.com/category/news/' );
		WP_Mock::userFunction( 'is_wp_error' )->andReturn( false );
		$cloudflare           = $this->cloudflare();
		$service              = $this->bare( CachePurgingService::class );
		$service->cache_types = array( $cloudflare );

		$service->on_edit_term( 3 );
		$cloudflare->send_queue();

		$this->assertCount( 1, $this->requests );
	}

	private function post( $type ) {
		$post            = \Mockery::mock( 'WP_Post' );
		$post->post_type = $type;
		return $post;
	}

	public function test_purge_all_link_sends_one_request_and_cleans_the_url() {
		$this->expect_only_hooks( array( 'init' => 'manual_purge_request' ) );
		$this->expect_queued();

		$this->assertSame( 'redirect https://example.com/about/?keep=1', $this->click( 'nfd_purge_all' ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '{"hosts":["example.com"]}', $this->requests[0]['args']['body'] );
	}

	public function test_purge_this_page_link_names_the_page() {
		$this->expect_only_hooks( array( 'init' => 'manual_purge_request' ) );
		$this->expect_queued();

		$this->assertSame( 'redirect https://example.com/about/?keep=1', $this->click( 'nfd_purge_url' ) );
		$this->assertCount( 1, $this->requests );
		$body = json_decode( $this->requests[0]['args']['body'], true );
		$this->assertSame( array( 'https://example.com/about/' ), $body['assets'] );
	}

	public function test_purge_link_with_a_bad_nonce_purges_nothing() {
		$this->expect_only_hooks( array( 'init' => 'manual_purge_request' ) );

		$this->assertSame( 'expired', $this->click( 'nfd_purge_all', false ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_purge_link_does_nothing_without_manage_options() {
		$this->expect_only_hooks( array( 'init' => 'manual_purge_request' ) );
		WP_Mock::userFunction( 'is_user_logged_in' )->andReturn( true );
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->andReturn( false );
		WP_Mock::userFunction( 'check_admin_referer' )->never();
		$cloudflare            = $this->cloudflare();
		$service               = new CachePurgingService( array( $cloudflare ), true );
		$_GET['nfd_purge_all'] = '1';

		$service->manual_purge_request();
		$cloudflare->send_queue();

		$this->assertSame( array(), $this->requests );
	}

	public function test_admin_bar_links_carry_the_nonce() {
		WP_Mock::userFunction( 'current_user_can' )->andReturn( true );
		WP_Mock::userFunction( 'is_admin' )->andReturn( false );
		WP_Mock::userFunction( '__' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'admin_url' )->andReturnArg( 0 );
		WP_Mock::userFunction( 'absint' )->andReturnUsing( 'intval' );
		WP_Mock::userFunction( 'wp_create_nonce' )->with( Performance::PURGE_NONCE )->andReturn( 'abc' );
		WP_Mock::userFunction( 'add_query_arg' )->andReturnUsing( 'http_build_query' );
		foreach ( array( 'nfd_purge_all=1&nfd_purge_nonce=abc', 'nfd_purge_url=1&nfd_purge_nonce=abc', 'tools.php?page=nfd-performance' ) as $href ) {
			WP_Mock::onFilter( 'nfd_build_url' )->with( $href )->reply( $href );
		}
		$container = \Mockery::mock( Container::class );
		$container->shouldReceive( 'get' )->with( 'hasMustUsePlugin' )->andReturn( false );
		$performance = $this->bare( Performance::class );
		$property    = new \ReflectionProperty( Performance::class, 'container' );
		$property->setAccessible( true );
		$property->setValue( $performance, $container );
		$links = array();
		$bar   = \Mockery::mock( 'WP_Admin_Bar' );
		$bar->shouldReceive( 'add_node' )->andReturnUsing(
			function ( $node ) use ( &$links ) {
				$links[ $node['id'] ] = $node['href'] ?? '';
			}
		);

		$performance->admin_bar_menu( $bar );

		$this->assertSame( 'nfd_purge_all=1&nfd_purge_nonce=abc', $links['nfd_purge_menu-purge_all'] );
		$this->assertSame( 'nfd_purge_url=1&nfd_purge_nonce=abc', $links['nfd_purge_menu-purge_single'] );
	}
}
