<?php

namespace NewfoldLabs\WP\Module\Performance\Cache\Types;

use NewfoldLabs\WP\Module\Performance\Cache\Purgeable;
use NewfoldLabs\WP\ModuleLoader\Container;

/**
 * Cloudflare cache type.
 */
class Cloudflare extends CacheBase implements Purgeable {

	/**
	 * Cache Purge API endpoint.
	 *
	 * @var string
	 */
	const PURGE_API_URL = 'https://cachepurge.unifiedlayer.com/v0/purge';

	/**
	 * URLs to purge at the end of the request. Null when nothing is queued, and
	 * an empty array when everything should be purged.
	 *
	 * @var string[]|null
	 */
	private $queue = null;

	/**
	 * Whether or not the code for this cache type should be loaded.
	 *
	 * @param Container $container Method container.
	 * @return bool True if the cache type should be enabled, false otherwise.
	 */
	public static function should_enable( Container $container ) {
		return (bool) \get_option( 'endurance_cloudflare_enabled', false );
	}

	/**
	 * Check if Cloudflare is enabled.
	 *
	 * @return bool True if Cloudflare is enabled, false otherwise.
	 */
	public function isCoudflareEnabled() {
		return $this->getCloudflareTier() !== 0;
	}

	/**
	 * Get the Cloudflare tier.
	 *
	 * @return int|string The Cloudflare tier.
	 */
	public function getCloudflareTier() {
		$tier = \get_option( 'endurance_cloudflare_enabled', false );

		if ( ! $tier ) {
			return 0;
		}

		switch ( $tier ) {
			case 'hostgator':
				return 'hostgator';
			case 'india':
				return 'india';
			case 'premium':
				return 'premium';
			default:
				return 'basic';
		}
	}

	/**
	 * Purge all Cloudflare cache.
	 */
	public function purge_all() {
		if ( $this->isCoudflareEnabled() ) {
			$this->enqueue( array() );
		}
	}

	/**
	 * Purge a URL from Cloudflare cache.
	 *
	 * @param string $url URL to purge.
	 */
	public function purge_url( $url ) {
		if ( $this->isCoudflareEnabled() ) {
			$this->enqueue( array( $url ) );
		}
	}

	/**
	 * Queue a purge, so that a request which purges several URLs sends one call.
	 *
	 * @param string[] $urls URLs to purge, or an empty array for everything.
	 */
	private function enqueue( array $urls ) {
		if ( null === $this->queue ) {
			// Runs after every callback of the shutdown action, so a purge requested by one of those is sent too.
			register_shutdown_function( array( $this, 'send_queue' ) );
			$this->queue = $urls;
		} elseif ( ! $urls || ! $this->queue ) {
			$this->queue = array();
		} else {
			$this->queue = array_values( array_unique( array_merge( $this->queue, $urls ) ) );
		}
	}

	/**
	 * Send the queued purge.
	 */
	public function send_queue() {
		if ( null !== $this->queue ) {
			$urls        = $this->queue;
			$this->queue = null;
			$this->purgeRequest( $urls );
		}
	}

	/**
	 * Purge multiple URLs from the Cloudflare cache.
	 *
	 * @link https://confluence.newfold.com/pages/viewpage.action?spaceKey=UDEV&title=Cache+Purge+API
	 *
	 * @param array $urls URLs to purge.
	 */
	protected function purgeRequest( $urls = array() ) {
		global $wp_version;

		$queryString = http_build_query( array( 'cf' => $this->getCloudflareTier() ), '', '&' );
		$host        = wp_parse_url( \home_url(), PHP_URL_HOST );

		$plugin_brand   = $this->container->plugin()->get( 'id' );
		$plugin_version = $this->container->plugin()->version;

		$headerName = 'X-' . strtoupper( $plugin_brand ) . '-PLUGIN-PURGE';

		$body = array(
			'hosts' => array( $host ),
		);

		if ( $urls ) {
			$body['assets'] = $urls;
		}

		$args = array(
			'body'       => wp_json_encode( $body ),
			'compress'   => true,
			'headers'    => array(
				$headerName    => 1,
				'Content-Type' => 'application/json',
			),
			'user-agent' => "WordPress/{$wp_version}; {$host}; {$plugin_brand}/v{$plugin_version}",
		);

		// If WP_DEBUG is enabled, we want to wait for a response.
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			$args['blocking'] = false;
			$args['timeout']  = 0.01;
		}

		wp_remote_post( self::PURGE_API_URL . '?' . $queryString, $args );
	}
}
