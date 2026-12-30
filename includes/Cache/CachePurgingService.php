<?php

namespace NewfoldLabs\WP\Module\Performance\Cache;

use NewfoldLabs\WP\Module\Performance\Performance;
use NewfoldLabs\WP\Module\Performance\Cache\Types\CacheBase;
use NewfoldLabs\WP\Module\Performance\Cache\Types\Cloudflare;
use NewfoldLabs\WP\Module\Performance\Cache\Types\ObjectCache;
use wpscholar\Url;

use function NewfoldLabs\WP\Module\Performance\to_studly_case;
use function NewfoldLabs\WP\Module\Performance\to_snake_case;

/**
 * Cache purging service.
 */
class CachePurgingService {

	/**
	 * Define cache types.
	 *
	 * @var array|CacheBase[] $cache_types Cache types.
	 */
	public $cache_types = array();

	/**
	 * Constructor.
	 *
	 * @param CacheBase[] $cache_types Cache types.
	 * @param bool        $epc_purges  Whether Endurance Page Cache purges Cloudflare when content changes.
	 */
	public function __construct( array $cache_types, $epc_purges = false ) {

		$this->cache_types = $cache_types;

		if ( ! $this->can_purge() ) {
			return;
		}

		// Handle manual purge requests
		add_action( 'init', array( $this, 'manual_purge_request' ) );

		// Endurance Page Cache only covers new comments, so these are always ours.
		add_action( 'transition_comment_status', array( $this, 'on_comment_status' ), 10, 3 );
		add_action( 'edit_comment', array( $this, 'on_update_comment' ) );

		$only_cloudflare = $this->only_purges_cloudflare();

		// Avoid a second Cloudflare purge for the same change.
		if ( $only_cloudflare && $epc_purges ) {
			return;
		}

		// Handle automatic purging
		add_action( 'transition_post_status', array( $this, 'on_save_post' ), 10, 3 );
		add_action( 'edit_terms', array( $this, 'on_edit_term' ) );
		add_action( 'comment_post', array( $this, 'on_update_comment' ) );
		// Cloudflare holds no object cache, so there is no need to flush it.
		add_action( 'wp_update_nav_menu', array( $this, $only_cloudflare ? 'purge_page_caches' : 'purge_all' ) );

		// Options can change on any request, and every Cloudflare purge clears
		// the whole host, so Cloudflare alone is not purged for them.
		if ( ! $only_cloudflare ) {
			add_action( 'updated_option', array( $this, 'on_update_option' ), 10, 3 );
		}
	}

	/**
	 * Check if the cache can be purged.
	 *
	 * @return bool
	 */
	public function can_purge() {
		foreach ( $this->cache_types as $instance ) {
			if ( array_key_exists( Purgeable::class, class_implements( $instance ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if Cloudflare is the only cache that can be purged.
	 *
	 * @return bool
	 */
	private function only_purges_cloudflare() {
		foreach ( $this->cache_types as $instance ) {
			if ( $instance instanceof Purgeable && ! $instance instanceof Cloudflare ) {
				return false;
			}
		}

		return $this->can_purge();
	}

	/**
	 * Listens for purge actions and handles based on type.
	 */
	public function manual_purge_request() {

		$purge_all = Performance::PURGE_ALL;
		$purge_url = Performance::PURGE_URL;

		if ( ( isset( $_GET[ $purge_all ] ) || isset( $_GET[ $purge_url ] ) ) && is_user_logged_in() && current_user_can( 'manage_options' ) ) {

			// Shows the standard "link has expired" page when the nonce is missing or wrong.
			check_admin_referer( Performance::PURGE_NONCE, Performance::PURGE_NONCE );

			$url = new Url();
			$url->removeQueryVar( $purge_all );
			$url->removeQueryVar( $purge_url );
			$url->removeQueryVar( Performance::PURGE_NONCE );

			if ( isset( $_GET[ $purge_all ] ) ) {
				$this->purge_all();
			} else {
				$this->purge_url( Url::stripQueryString( $url ) );
			}
			wp_safe_redirect(
				$url,
				302,
				'Newfold File Caching'
			);
			exit;
		}
	}

	/**
	 * Purge page caches only (File, Browser). Does not flush object cache.
	 * Use when enabling object cache so session/auth data is not flushed.
	 */
	public function purge_page_caches() {
		foreach ( $this->cache_types as $instance ) {
			if ( array_key_exists( Purgeable::class, class_implements( $instance ) ) ) {
				/**
				 * Purgeable instance.
				 *
				 * @var Purgeable $instance
				 */
				$instance->purge_all();
			}
		}
	}

	/**
	 * Purge everything (page caches and object cache).
	 */
	public function purge_all() {
		$this->purge_page_caches();
		ObjectCache::flush_object_cache();
	}

	/**
	 * Purge a specific URL.
	 *
	 * @param  string $url  The URL to be purged.
	 */
	public function purge_url( $url ) {
		foreach ( $this->cache_types as $instance ) {
			if ( array_key_exists( Purgeable::class, class_implements( $instance ) ) ) {
				/**
				 * Purgeable instance.
				 *
				 * @var Purgeable $instance
				 */
				$instance->purge_url( $url );
			}
		}
	}

	/**
	 * Purge appropriate caches when a post is updated.
	 *
	 * @param  string   $oldStatus  The previous post status
	 * @param  string   $newStatus  The new post status
	 * @param  \WP_Post $post  The post object of the edited or created post
	 */
	public function on_save_post( $oldStatus, $newStatus, \WP_Post $post ) {

		// Skip purging for non-public post types
		$post_type = get_post_type_object( $post->post_type );
		if ( ! $post_type || ! $post_type->public ) {
			return;
		}

		// Skip purging if the post wasn't public before and isn't now
		if ( 'publish' !== $oldStatus && 'publish' !== $newStatus ) {
			return;
		}

		// Purge post URL when post is updated.
		$permalink = get_permalink( $post );
		if ( $permalink ) {
			$this->purge_url( $permalink );
		}

		// Purge taxonomy term URLs for related terms.
		$taxonomies = get_post_taxonomies( $post );
		foreach ( $taxonomies as $taxonomy ) {
			if ( $this->is_public_taxonomy( $taxonomy ) ) {
				$terms = get_the_terms( $post, $taxonomy );
				if ( is_array( $terms ) ) {
					foreach ( $terms as $term ) {
						$term_link = get_term_link( $term );
						$this->purge_url( $term_link );
					}
				}
			}
		}

		// Purge post type archive URL when post is updated.
		$post_type_archive = get_post_type_archive_link( $post->post_type );
		if ( $post_type_archive ) {
			$this->purge_url( $post_type_archive );
		}

		// Purge date archive URL when post is updated.
		$year_archive = get_year_link( (int) get_the_date( 'Y', $post ) );
		$this->purge_url( $year_archive );
	}

	/**
	 * Purge taxonomy term URL when a term is updated.
	 *
	 * @param  int $termId  Term ID
	 */
	public function on_edit_term( $termId ) {
		$url = get_term_link( $termId );
		if ( ! is_wp_error( $url ) ) {
			$this->purge_url( $url );
		}
	}

	/**
	 * Purge a single post when a comment is added or edited. Spam and held comments are not shown, so they are skipped.
	 *
	 * @param  int $commentId  ID of the comment.
	 */
	public function on_update_comment( $commentId ) {
		$comment = get_comment( $commentId );
		if ( $comment && '1' === (string) $comment->comment_approved ) {
			$this->purge_post_of_comment( $comment );
		}
	}

	/**
	 * Purge a single post when one of its comments is shown or hidden, for example approved or marked as spam.
	 *
	 * @param string      $new_status New comment status.
	 * @param string      $old_status Old comment status.
	 * @param \WP_Comment $comment    The comment.
	 */
	public function on_comment_status( $new_status, $old_status, $comment ) {
		if ( 'approved' === $new_status || 'approved' === $old_status ) {
			$this->purge_post_of_comment( $comment );
		}
	}

	/**
	 * Purge the post a comment belongs to, if visitors can see both.
	 *
	 * Editor notes and WooCommerce order notes are stored as comments too.
	 *
	 * @param \WP_Comment $comment The comment.
	 */
	private function purge_post_of_comment( $comment ) {
		if ( 'note' === $comment->comment_type || ! is_post_publicly_viewable( (int) $comment->comment_post_ID ) ) {
			return;
		}

		$post_url = get_permalink( $comment->comment_post_ID );
		if ( $post_url ) {
			$this->purge_url( $post_url );
		}
	}

	/**
	 * Purge page caches when an option is updated. Does not flush object cache (Redis).
	 *
	 * @param  string $option    Option name.
	 * @param  mixed  $oldValue  Old option value.
	 * @param  mixed  $newValue  New option value.
	 *
	 * @return bool
	 */
	public function on_update_option( $option, $oldValue, $newValue ) {
		// No need to process if nothing was updated
		if ( $oldValue === $newValue ) {
			return false;
		}

		$exemptIfEquals = array(
			'active_plugins'    => true,
			'html_type'         => true,
			'fs_accounts'       => true,
			'rewrite_rules'     => true,
			'uninstall_plugins' => true,
			'wp_user_roles'     => true,
		);

		// If we have an exact match, we can just stop here.
		if ( array_key_exists( $option, $exemptIfEquals ) ) {
			return false;
		}

		$forceIfContains = array(
			'html',
			'css',
			'style',
			'query',
			'queries',
		);

		$exemptIfContains = array(
			'_active',
			'_activated',
			'_activation',
			'_attempts',
			'_available',
			'_blacklist',
			'_cache_validator',
			'_check_',
			'_checksum',
			'_config',
			'_count',
			'_dectivated',
			'_disable',
			'_enable',
			'_errors',
			'_hash',
			'_inactive',
			'_installed',
			'_key',
			'_last_',
			'_license',
			'_log_',
			'_mode',
			'_options',
			'_pageviews',
			'_redirects',
			'_rules',
			'_schedule',
			'_session',
			'_settings',
			'_shown',
			'_stats',
			'_status',
			'_statistics',
			'_supports',
			'_sync',
			'_task',
			'_time',
			'_token',
			'_traffic',
			'_transient',
			'_url_',
			'_version',
			'_views',
			'_visits',
			'_whitelist',
			'404s',
			'cron',
			'limit_login_',
			'nonce',
			'user_roles',
		);

		$force_purge = false;

		if ( ctype_upper( str_replace( array( '-', '_' ), '', $option ) ) ) {
			$option = strtolower( $option );
		}
		$option_name = '_' . to_snake_case( to_studly_case( $option ) ) . '_';

		foreach ( $forceIfContains as $slug ) {
			if ( false !== strpos( $option_name, $slug ) ) {
				$force_purge = true;
				break;
			}
		}

		if ( ! $force_purge ) {
			foreach ( $exemptIfContains as $slug ) {
				if ( false !== strpos( $option_name, $slug ) ) {
					return false;
				}
			}
		}

		$this->purge_page_caches();

		return true;
	}

	/**
	 * Checks if a taxonomy is public.
	 *
	 * @param  string $taxonomy  Taxonomy name.
	 *
	 * @return boolean
	 */
	protected function is_public_taxonomy( $taxonomy ) {
		$public          = false;
		$taxonomy_object = get_taxonomy( $taxonomy );
		if ( $taxonomy_object && isset( $taxonomy_object->public ) ) {
			$public = $taxonomy_object->public;
		}

		return $public;
	}
}
