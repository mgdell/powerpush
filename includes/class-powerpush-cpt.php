<?php
/**
 * Registers one custom post type per configured show that uses a "Custom
 * post type" destination, each with its own landing/archive page.
 *
 * Each archive's own feed route (e.g. /that-shows-slug/feed/) is left
 * enabled at the WordPress level so it resolves to a real, recognizable
 * request rather than a bare 404 — but that request is then always
 * intercepted and 301-redirected to that show's own authoritative podcast
 * feed (or, if none is configured yet, to the archive page itself).
 * WordPress's own feed template is never allowed to actually render for
 * any of these post types, so PowerPush itself never serves a second podcast
 * feed for any show. (PowerPress's separate feed can include a show's
 * episodes if that show opts in — see class-powerpush-powerpress.php.)
 *
 * @package PowerPush
 */

namespace PowerPush;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPT {

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_types' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect_archive_feed' ) );
	}

	/**
	 * Register a post type for every configured show whose destination is
	 * a custom post type (shows using "Regular WordPress posts" need
	 * nothing registered here).
	 */
	public static function register_post_types() {
		foreach ( Admin::get_shows() as $show ) {
			if ( 'cpt' !== $show['destination'] || empty( $show['post_type_slug'] ) ) {
				continue;
			}
			self::register_show_post_type( $show );
		}
	}

	/**
	 * Register one show's post type, with a public archive page.
	 *
	 * @param array $show Show config from Admin::get_shows().
	 */
	private static function register_show_post_type( $show ) {
		$label_plural   = ! empty( $show['post_type_label'] ) ? $show['post_type_label'] : __( 'Episodes', 'powerpush' );
		$label_singular = self::singularize( $label_plural );

		// url_slug is the human-readable permalink/archive slug (derived
		// from the show name); post_type_slug is the opaque, ID-derived
		// internal identifier. A show saved before url_slug existed falls
		// back to the internal one until its next save backfills it — see
		// Admin::handle_save_settings().
		$url_slug = ! empty( $show['url_slug'] ) ? $show['url_slug'] : $show['post_type_slug'];

		$labels = array(
			'name'               => $label_plural,
			'singular_name'      => $label_singular,
			'add_new'            => __( 'Add New', 'powerpush' ),
			/* translators: %s: episode label, e.g. "Episode" */
			'add_new_item'       => sprintf( __( 'Add New %s', 'powerpush' ), $label_singular ),
			/* translators: %s: episode label, e.g. "Episode" */
			'edit_item'          => sprintf( __( 'Edit %s', 'powerpush' ), $label_singular ),
			/* translators: %s: episode label, e.g. "Episode" */
			'new_item'           => sprintf( __( 'New %s', 'powerpush' ), $label_singular ),
			/* translators: %s: episode label, e.g. "Episode" */
			'view_item'          => sprintf( __( 'View %s', 'powerpush' ), $label_singular ),
			/* translators: %s: episode label plural, e.g. "Episodes" */
			'search_items'       => sprintf( __( 'Search %s', 'powerpush' ), $label_plural ),
			'not_found'          => __( 'No episodes found', 'powerpush' ),
			'not_found_in_trash' => __( 'No episodes found in Trash', 'powerpush' ),
			'all_items'          => $label_plural,
			'menu_name'          => $label_plural,
			'archives'           => $label_plural,
		);

		$args = array(
			'labels'              => $labels,
			'public'              => true,
			'publicly_queryable'  => true,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'show_in_rest'        => true,
			'menu_icon'           => 'dashicons-microphone',
			'supports'            => array( 'title', 'editor', 'thumbnail', 'custom-fields', 'excerpt' ),
			'has_archive'         => $url_slug,
			'exclude_from_search' => false,
			'rewrite'             => array(
				'slug'  => $url_slug,
				'feeds' => true, // Routed, not disabled — see maybe_redirect_archive_feed().
			),
			'capability_type'     => 'post',
		);

		register_post_type( $show['post_type_slug'], $args );
	}

	/**
	 * Very small heuristic for turning a plural label into a singular one
	 * for use in "Add New X" / "Edit X" style labels — handles the common
	 * "Episodes" -> "Episode" case. Anything it can't confidently singularize
	 * (no trailing "s", or a trailing "ss") is returned unchanged, which is
	 * still a perfectly usable WordPress admin label either way.
	 *
	 * @param string $label Plural label.
	 * @return string
	 */
	private static function singularize( $label ) {
		$lower = strtolower( $label );
		if ( 's' === substr( $lower, -1 ) && 'ss' !== substr( $lower, -2 ) ) {
			return substr( $label, 0, -1 );
		}
		return $label;
	}

	/**
	 * Redirect any request for a show's archive feed to that show's
	 * authoritative podcast feed instead of letting WordPress generate one.
	 *
	 * Runs on every front-end request; exits early unless the current
	 * request is specifically a feed for one of PowerPush's registered
	 * per-show post types.
	 */
	public static function maybe_redirect_archive_feed() {
		if ( ! is_feed() ) {
			return;
		}

		$post_type = get_query_var( 'post_type' );
		if ( empty( $post_type ) ) {
			return;
		}

		foreach ( Admin::get_shows() as $show ) {
			if ( 'cpt' !== $show['destination'] || $show['post_type_slug'] !== $post_type ) {
				continue;
			}

			// PowerPress's own podcast feed, set in PowerPress to this post
			// type: the show has opted in, so let it render.
			if ( ! empty( $show['powerpress'] ) && PowerPress::is_active() && PowerPress::FEED_SLUG === get_query_var( 'feed' ) ) {
				return;
			}

			$target = ! empty( $show['feed_url'] ) ? $show['feed_url'] : get_post_type_archive_link( $post_type );
			if ( empty( $target ) ) {
				$target = home_url( '/' );
			}

			wp_redirect( esc_url_raw( $target ), 301 );
			exit;
		}
	}
}
