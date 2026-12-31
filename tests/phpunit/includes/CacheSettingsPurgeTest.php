<?php
// phpcs:disable

namespace NewfoldLabs\WP\Module\Performance\Cache;

use Patchwork;
use WP_Mock;
use WP_Mock\Tools\TestCase;
use NewfoldLabs\WP\Module\Performance\Cache\Types\CacheBase;
use NewfoldLabs\WP\Module\Performance\Cache\Types\ObjectCache;
use NewfoldLabs\WP\Module\Performance\RestApi\CacheController;
use NewfoldLabs\WP\ModuleLoader\Container;

use function NewfoldLabs\WP\ModuleLoader\container;

require_once __DIR__ . '/CacheExclusionTest.php'; // WP_REST_Request and WP_REST_Response stubs.

/**
 * Saving the cache level or the exclusions purges the page caches.
 */
class CacheSettingsPurgeTest extends TestCase {

	/** @var string[] What happened, in order. */
	private $log = array();

	public function setUp(): void {
		WP_Mock::setUp();
		Patchwork\restoreAll();
		WP_Mock::passthruFunction( '__' );
		$this->log = array();

		$page_cache = \Mockery::mock( CacheBase::class . ', ' . Purgeable::class );
		$page_cache->shouldReceive( 'purge_all' )->andReturnUsing(
			function () {
				$this->log[] = 'page caches purged';
			}
		);
		$service = ( new \ReflectionClass( CachePurgingService::class ) )->newInstanceWithoutConstructor();
		$types   = new \ReflectionProperty( CachePurgingService::class, 'cache_types' );
		$types->setAccessible( true );
		$types->setValue( $service, array( $page_cache ) );
		$container = new Container();
		WP_Mock::onAction( 'newfold_container_set' )->with( $container )->perform( 'time' );
		container( $container )->set( 'cachePurger', $service );

		foreach ( array( 'disable' => array( 'success' => true ), 'flush_object_cache' => true, 'get_state' => array() ) as $method => $return ) {
			Patchwork\redefine(
				array( ObjectCache::class, $method ),
				function () use ( $method, $return ) {
					if ( 'get_state' !== $method ) {
						$this->log[] = $method;
					}
					return $return;
				}
			);
		}
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		Patchwork\restoreAll();
	}

	/**
	 * update_option() returns false when the value is unchanged or the write fails.
	 *
	 * @dataProvider saves
	 */
	public function test_only_a_successful_save_purges( $param, $value, $updated, $status, $expected ) {
		WP_Mock::userFunction( 'update_option' )->andReturnUsing(
			function () use ( $updated ) {
				$this->log[] = 'saved';
				return $updated;
			}
		);
		$request = new \WP_REST_Request();
		$request->set_param( $param, $value );

		$response = ( new CacheController() )->update_settings( $request );

		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( $expected, $this->log );
	}

	public function saves() {
		return array(
			'level'                => array( 'cacheLevel', 2, true, 200, array( 'saved', 'page caches purged' ) ),
			'level off'            => array( 'cacheLevel', 0, true, 200, array( 'saved', 'disable', 'page caches purged' ) ),
			'level unchanged'      => array( 'cacheLevel', 2, false, 400, array( 'saved' ) ),
			'exclusions'           => array( 'cacheExclusion', 'cart,checkout', true, 200, array( 'saved', 'page caches purged' ) ),
			'exclusions unchanged' => array( 'cacheExclusion', 'cart,checkout', false, 400, array( 'saved' ) ),
			'exclusions invalid'   => array( 'cacheExclusion', '/A_b', true, 400, array() ),
		);
	}
}
