<?php
/**
 * Admin settings page: a repeatable list of "shows" (each with its own
 * feed URL, destination post type, default status, import count),
 * Preview Feed / Sync Now actions per show, and one shared automatic-sync
 * schedule. Only administrators (manage_options) can view or use this page.
 *
 * @package Pod2WP
 */

namespace Pod2WP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin {

	const OPTION_SHOWS           = 'pod2wp_shows';
	const OPTION_AUTO_SYNC       = 'pod2wp_auto_sync';
	const OPTION_DISPLAY         = 'pod2wp_display_options';
	const OPTION_LEGACY_SETTINGS = 'pod2wp_settings'; // Pre-multi-show; read only for one-time migration.
	const NONCE_ACTION           = 'pod2wp_admin_action';
	const CAPABILITY             = 'manage_options';

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_post_pod2wp_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'wp_ajax_pod2wp_preview_feed', array( __CLASS__, 'ajax_preview_feed' ) );
		add_action( 'wp_ajax_pod2wp_sync_now', array( __CLASS__, 'ajax_sync_now' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Default (blank) show shape.
	 *
	 * @return array
	 */
	private static function default_show() {
		return array(
			'id'              => '',
			'name'            => '',
			'feed_url'        => '',
			'destination'     => 'post', // 'post' or 'cpt'.
			// post_type_slug is the internal WP post type identifier: opaque,
			// derived from the show ID, auto-generated once and permanent.
			// url_slug is what actually appears in permalinks/the archive
			// URL: human-readable, derived from the show name, also
			// auto-generated once and permanent (so renaming a show later
			// doesn't retroactively break its already-published links).
			// Both are only meaningful when destination is 'cpt'.
			'post_type_slug'  => '',
			'url_slug'        => '',
			'post_type_label' => '',
			'default_status'  => 'draft', // 'draft' or 'publish'.
			'import_count'    => 10,
			// Optional: also fill in PowerPress's episode fields.
			'powerpress'      => false,
			'powerpress_alternates' => true,
		);
	}

	/**
	 * Get all configured shows, normalized with defaults. Lazily migrates
	 * pre-multi-show settings from an earlier version of the plugin the
	 * first time this is called after upgrading.
	 *
	 * @return array List of show configs.
	 */
	public static function get_shows() {
		$shows = get_option( self::OPTION_SHOWS, null );

		if ( null === $shows ) {
			$shows = self::migrate_legacy_settings();
		}

		if ( ! is_array( $shows ) ) {
			$shows = array();
		}

		$normalized = array();
		foreach ( $shows as $show ) {
			if ( is_array( $show ) && ! empty( $show['id'] ) ) {
				$normalized[] = wp_parse_args( $show, self::default_show() );
			}
		}

		return $normalized;
	}

	/**
	 * Get a single show by ID.
	 *
	 * @param string $id Show ID.
	 * @return array|null
	 */
	public static function get_show( $id ) {
		foreach ( self::get_shows() as $show ) {
			if ( $show['id'] === $id ) {
				return $show;
			}
		}
		return null;
	}

	/**
	 * Every post type Pod2WP manages across all configured shows — 'post'
	 * plus each show's own custom post type slug — used to register the
	 * sync-lock meta box on the right edit screens.
	 *
	 * @return string[]
	 */
	public static function get_managed_post_types() {
		$types = array( 'post' );
		foreach ( self::get_shows() as $show ) {
			if ( 'cpt' === $show['destination'] && ! empty( $show['post_type_slug'] ) ) {
				$types[] = $show['post_type_slug'];
			}
		}
		return array_values( array_unique( $types ) );
	}

	/**
	 * Get the shared automatic-sync cadence.
	 *
	 * @return string One of 'disabled', 'hourly', 'twicedaily', 'daily'.
	 */
	public static function get_auto_sync() {
		$value = get_option( self::OPTION_AUTO_SYNC, 'disabled' );
		$valid = array( 'disabled', 'hourly', 'twicedaily', 'daily' );
		return in_array( $value, $valid, true ) ? $value : 'disabled';
	}

	/**
	 * Default (all-on) display options, so an upgrade from before this
	 * setting existed shows everything exactly as it already did.
	 *
	 * @return array
	 */
	private static function default_display_options() {
		return array(
			'transcripts' => true,
			'chapters'    => true,
			'funding'     => true,
			'subscribe'   => true,
		);
	}

	/**
	 * Get the shared, global display-option switches controlling which
	 * podcast:/rawvoice: namespace features the shortcode renders. These
	 * only gate what's displayed — the underlying data is always parsed
	 * and stored regardless, for every show, so flipping a switch back on
	 * later doesn't require a resync.
	 *
	 * @return array {
	 *     @type bool $transcripts Show podcast:transcript links.
	 *     @type bool $chapters    Show the podcast:chapters link.
	 *     @type bool $funding     Show the podcast:funding button.
	 *     @type bool $subscribe   Show the rawvoice:subscribe links row.
	 * }
	 */
	public static function get_display_options() {
		$stored = get_option( self::OPTION_DISPLAY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$merged = wp_parse_args( $stored, self::default_display_options() );

		// Coerce each value to a strict bool regardless of how it was
		// stored (checkbox saves write '1' or leave the key absent).
		foreach ( $merged as $key => $value ) {
			$merged[ $key ] = (bool) $value;
		}

		return $merged;
	}

	/**
	 * Persist the full list of shows.
	 *
	 * @param array $shows List of show configs.
	 */
	private static function save_shows( array $shows ) {
		update_option( self::OPTION_SHOWS, array_values( $shows ) );
	}

	/**
	 * Generate a new, stable, unique show ID.
	 *
	 * @return string
	 */
	public static function generate_show_id() {
		return 'show_' . substr( md5( uniqid( '', true ) ), 0, 10 );
	}

	/**
	 * Generate a post type slug from a show ID. Derived from the ID (not
	 * the admin-editable show name) so it's stable and collision-free even
	 * if the show is later renamed, and short enough for WordPress's
	 * 20-character post type name limit.
	 *
	 * @param string $show_id Show ID.
	 * @return string
	 */
	public static function generate_post_type_slug( $show_id ) {
		$suffix = substr( preg_replace( '/[^a-z0-9]/', '', strtolower( $show_id ) ), -8 );
		return 'p2w_' . $suffix;
	}

	/**
	 * Generate a human-readable, collision-free URL slug from a show name
	 * (falling back to a generic base when the name is blank), for use in
	 * permalinks and the archive URL — kept separate from the internal
	 * post_type_slug precisely so it can be readable without inheriting
	 * that slug's length/character constraints.
	 *
	 * @param string   $name       Show name (may be empty).
	 * @param string[] $used_slugs URL slugs already taken by other shows.
	 * @return string
	 */
	private static function generate_unique_url_slug( $name, $used_slugs ) {
		$base = sanitize_title( $name );
		if ( '' === $base ) {
			$base = 'show';
		}

		$slug = $base;
		$i    = 2;
		while ( in_array( $slug, $used_slugs, true ) ) {
			$slug = $base . '-' . $i;
			++$i;
		}

		return $slug;
	}

	/**
	 * One-time migration from the pre-multi-show `pod2wp_settings` option
	 * into a single show in the new `pod2wp_shows` list — preserving the
	 * original 'pod2wp_episode' post type slug so already-imported posts
	 * and their permalinks keep working unchanged.
	 *
	 * @return array The migrated (or empty, for a fresh install) show list.
	 */
	private static function migrate_legacy_settings() {
		$legacy = get_option( self::OPTION_LEGACY_SETTINGS );

		if ( empty( $legacy ) || empty( $legacy['feed_url'] ) ) {
			update_option( self::OPTION_SHOWS, array() );
			return array();
		}

		$is_cpt  = ! empty( $legacy['destination'] ) && 'post' !== $legacy['destination'];
		$show_id = self::generate_show_id();

		$show = array(
			'id'              => $show_id,
			'name'            => __( 'Podcast', 'pod2wp' ),
			'feed_url'        => $legacy['feed_url'],
			'destination'     => $is_cpt ? 'cpt' : 'post',
			'post_type_slug'  => $is_cpt ? POD2WP_CPT_SLUG : '',
			// The single-show version hardcoded this exact rewrite slug —
			// preserved so already-published permalinks keep working.
			'url_slug'        => $is_cpt ? 'podcast-episodes' : '',
			'post_type_label' => __( 'Podcast Episodes', 'pod2wp' ),
			'default_status'  => isset( $legacy['default_status'] ) ? $legacy['default_status'] : 'draft',
			'import_count'    => isset( $legacy['import_count'] ) ? (int) $legacy['import_count'] : 10,
		);

		update_option( self::OPTION_SHOWS, array( $show ) );

		if ( ! empty( $legacy['auto_sync'] ) ) {
			update_option( self::OPTION_AUTO_SYNC, $legacy['auto_sync'] );
		}

		// Re-key any previously-fetched stats/links under the new show ID
		// rather than losing them until the next sync.
		$legacy_stats = get_option( Sync::OPTION_STATS );
		if ( is_array( $legacy_stats ) && isset( $legacy_stats['found'] ) ) {
			update_option( Sync::OPTION_STATS, array( $show_id => $legacy_stats ) );
		}

		$legacy_subscribe = get_option( Sync::OPTION_SUBSCRIBE_LINKS );
		if ( is_array( $legacy_subscribe ) && isset( $legacy_subscribe[0]['type'] ) ) {
			update_option( Sync::OPTION_SUBSCRIBE_LINKS, array( $show_id => $legacy_subscribe ) );
		}

		$legacy_funding = get_option( Sync::OPTION_FUNDING_LINKS );
		if ( is_array( $legacy_funding ) && isset( $legacy_funding[0]['url'] ) ) {
			update_option( Sync::OPTION_FUNDING_LINKS, array( $show_id => $legacy_funding ) );
		}

		return array( $show );
	}

	/**
	 * Register the top-level admin menu page.
	 */
	public static function add_menu() {
		add_menu_page(
			__( 'Pod2WP', 'pod2wp' ),
			__( 'Pod2WP', 'pod2wp' ),
			self::CAPABILITY,
			'pod2wp',
			array( __CLASS__, 'render_page' ),
			'dashicons-microphone',
			26
		);
	}

	/**
	 * Only load admin JS/CSS on the Pod2WP settings screen.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue_assets( $hook ) {
		if ( 'toplevel_page_pod2wp' !== $hook ) {
			return;
		}

		wp_enqueue_style( 'pod2wp-admin', POD2WP_PLUGIN_URL . 'assets/css/admin.css', array(), POD2WP_VERSION );
		wp_enqueue_script( 'pod2wp-admin', POD2WP_PLUGIN_URL . 'assets/js/admin.js', array( 'jquery' ), POD2WP_VERSION, true );

		wp_localize_script(
			'pod2wp-admin',
			'Pod2WPAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
				'i18n'    => array(
					'genericError' => __( 'Something went wrong. Please try again.', 'pod2wp' ),
				),
			)
		);
	}

	/**
	 * Handle the settings form POST (admin-post.php). Parses the
	 * array-indexed `shows[]` rows submitted by the repeatable panel UI.
	 */
	public static function handle_save_settings() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change Pod2WP settings.', 'pod2wp' ) );
		}

		check_admin_referer( self::NONCE_ACTION, 'pod2wp_nonce' );

		$existing_by_id = array();
		$used_url_slugs = array();
		foreach ( self::get_shows() as $show ) {
			$existing_by_id[ $show['id'] ] = $show;
			if ( ! empty( $show['url_slug'] ) ) {
				$used_url_slugs[] = $show['url_slug'];
			}
		}

		$submitted = ( isset( $_POST['shows'] ) && is_array( $_POST['shows'] ) ) ? wp_unslash( $_POST['shows'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash

		$shows = array();

		foreach ( $submitted as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$name     = isset( $row['name'] ) ? sanitize_text_field( $row['name'] ) : '';
			$feed_url = isset( $row['feed_url'] ) ? esc_url_raw( trim( $row['feed_url'] ) ) : '';

			if ( '' === $name && '' === $feed_url ) {
				continue; // A blank "Add Show" row that was never filled in.
			}

			$id          = isset( $row['id'] ) ? sanitize_key( $row['id'] ) : '';
			$destination = ( isset( $row['destination'] ) && 'cpt' === $row['destination'] ) ? 'cpt' : 'post';

			$default_status = ( isset( $row['default_status'] ) && 'publish' === $row['default_status'] ) ? 'publish' : 'draft';

			$import_count = isset( $row['import_count'] ) ? absint( $row['import_count'] ) : 10;
			$import_count = max( 1, min( 200, $import_count ) );

			$post_type_label = isset( $row['post_type_label'] ) ? sanitize_text_field( $row['post_type_label'] ) : '';

			if ( $id && isset( $existing_by_id[ $id ] ) ) {
				// Existing show: keep its post type slug and URL slug
				// permanently. They must never change once episodes have
				// been imported under them, or their permalinks and
				// archive page would break. The one exception: a show
				// created before url_slug existed (pre-0.6.1) has none
				// stored yet, so it's generated now, on this save, and
				// then likewise never changes again.
				$post_type_slug = $existing_by_id[ $id ]['post_type_slug'];
				$url_slug       = $existing_by_id[ $id ]['url_slug'];
				if ( empty( $url_slug ) ) {
					$url_slug         = self::generate_unique_url_slug( $name ? $name : $post_type_slug, $used_url_slugs );
					$used_url_slugs[] = $url_slug;
				}
			} else {
				$id             = self::generate_show_id();
				$post_type_slug = self::generate_post_type_slug( $id );
				$url_slug       = self::generate_unique_url_slug( $name ? $name : $post_type_slug, $used_url_slugs );
				$used_url_slugs[] = $url_slug;
			}

			if ( 'cpt' === $destination && '' === $post_type_label ) {
				$post_type_label = $name
					/* translators: %s: show name */
					? sprintf( __( '%s Episodes', 'pod2wp' ), $name )
					: __( 'Episodes', 'pod2wp' );
			}

			$shows[] = array(
				'id'              => $id,
				'name'            => $name,
				'feed_url'        => $feed_url,
				'destination'     => $destination,
				'post_type_slug'  => $post_type_slug,
				'url_slug'        => $url_slug,
				'post_type_label' => $post_type_label,
				'default_status'  => $default_status,
				'import_count'    => $import_count,
				'powerpress'      => ! empty( $row['powerpress'] ),
				'powerpress_alternates' => ! empty( $row['powerpress_alternates'] ),
			);
		}

		self::save_shows( $shows );

		// A show that was switched off (or removed) comes back out of
		// PowerPress right away, not at its next sync.
		$still_on = wp_list_pluck( wp_list_filter( $shows, array( 'powerpress' => true ) ), 'id' );
		foreach ( $existing_by_id as $id => $show ) {
			if ( ! empty( $show['powerpress'] ) && ! in_array( $id, $still_on, true ) ) {
				PowerPress::remove_show( $id );
			}
		}

		$auto_sync_raw   = isset( $_POST['pod2wp_auto_sync'] ) ? sanitize_text_field( wp_unslash( $_POST['pod2wp_auto_sync'] ) ) : 'disabled';
		$valid_auto_sync = array( 'disabled', 'hourly', 'twicedaily', 'daily' );
		$auto_sync       = in_array( $auto_sync_raw, $valid_auto_sync, true ) ? $auto_sync_raw : 'disabled';
		update_option( self::OPTION_AUTO_SYNC, $auto_sync );

		Cron::reschedule( $auto_sync );

		// Unchecked checkboxes are simply absent from $_POST — their
		// presence (any value) means "on".
		update_option(
			self::OPTION_DISPLAY,
			array(
				'transcripts' => isset( $_POST['pod2wp_display_transcripts'] ),
				'chapters'    => isset( $_POST['pod2wp_display_chapters'] ),
				'funding'     => isset( $_POST['pod2wp_display_funding'] ),
				'subscribe'   => isset( $_POST['pod2wp_display_subscribe'] ),
			)
		);

		// A newly added (or newly-CPT-switched) show needs its archive
		// rewrite rules registered immediately, not just at next activation.
		CPT::register_post_types();
		flush_rewrite_rules();

		wp_safe_redirect( add_query_arg( array( 'page' => 'pod2wp', 'pod2wp_saved' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * AJAX: Preview Feed. Fetches and parses a feed URL but imports nothing.
	 * Works for unsaved shows too — only needs a URL, not a stored show ID.
	 */
	public static function ajax_preview_feed() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'pod2wp' ) ), 403 );
		}

		$feed_url = isset( $_POST['feed_url'] ) ? esc_url_raw( trim( wp_unslash( $_POST['feed_url'] ) ) ) : '';

		if ( empty( $feed_url ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a feed URL first.', 'pod2wp' ) ) );
		}

		$parsed = Feed_Parser::parse( $feed_url, 5 );

		if ( is_wp_error( $parsed ) ) {
			wp_send_json_error( array( 'message' => $parsed->get_error_message() ) );
		}

		$items = array();
		foreach ( $parsed['items'] as $item ) {
			$items[] = array(
				'title'     => $item['title'],
				'pubdate'   => mysql2date( get_option( 'date_format' ), $item['pubdate'] ),
				'has_audio' => 0 === strpos( (string) $item['enclosure_type'], 'audio/' ),
				'has_video' => 0 === strpos( (string) $item['enclosure_type'], 'video/' ),
				'has_hls'   => self::item_has_hls( $item ),
			);
		}

		wp_send_json_success(
			array(
				'feed'         => $parsed['feed'],
				'sample_items' => $items,
			)
		);
	}

	/**
	 * Whether a normalized feed item (from a preview parse) has an HLS alternate.
	 *
	 * @param array $item Normalized item.
	 * @return bool
	 */
	private static function item_has_hls( $item ) {
		foreach ( (array) $item['alt_enclosures'] as $alt ) {
			$type = strtolower( (string) $alt['type'] );
			$url  = strtolower( (string) $alt['url'] );
			if ( false !== strpos( $type, 'mpegurl' ) || '.m3u8' === substr( $url, -5 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * AJAX: Sync Now for one show. Runs a full import/update pass against
	 * that show's configured feed.
	 */
	public static function ajax_sync_now() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'pod2wp' ) ), 403 );
		}

		$show_id = isset( $_POST['show_id'] ) ? sanitize_key( wp_unslash( $_POST['show_id'] ) ) : '';
		$show    = $show_id ? self::get_show( $show_id ) : null;

		if ( ! $show ) {
			wp_send_json_error( array( 'message' => __( 'Unknown show — please save settings first.', 'pod2wp' ) ) );
		}

		$result = Sync::run_sync( $show );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'stats'           => Sync::get_stats( $show['id'] ),
				'subscribe_count' => count( Sync::get_subscribe_links( $show['id'] ) ),
				'funding_count'   => count( Sync::get_funding_links( $show['id'] ) ),
			)
		);
	}

	/**
	 * Render the settings page: one panel per configured show, an "Add
	 * Show" control, and the shared automatic-sync setting.
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'pod2wp' ) );
		}

		$shows = self::get_shows();
		if ( empty( $shows ) ) {
			$shows = array( self::default_show() );
		}

		$auto_sync       = self::get_auto_sync();
		$display_options = self::get_display_options();
		$saved           = isset( $_GET['pod2wp_saved'] );
		?>
		<div class="wrap pod2wp-admin">
			<h1><?php esc_html_e( 'Pod2WP', 'pod2wp' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Connects one or more existing podcast RSS feeds to this site and creates episode posts from them. Each feed remains its show’s authoritative feed — Pod2WP never generates a podcast feed of its own.', 'pod2wp' ); ?>
			</p>

			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Settings saved.', 'pod2wp' ); ?></p>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="pod2wp_save_settings" />
				<?php wp_nonce_field( self::NONCE_ACTION, 'pod2wp_nonce' ); ?>

				<div id="pod2wp-shows-list">
					<?php foreach ( $shows as $index => $show ) : ?>
						<?php self::render_show_panel( $show, $index ); ?>
					<?php endforeach; ?>
				</div>

				<p>
					<button type="button" class="button" id="pod2wp-add-show"><?php esc_html_e( '+ Add Another Show', 'pod2wp' ); ?></button>
				</p>

				<hr />

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="pod2wp_auto_sync"><?php esc_html_e( 'Automatic sync', 'pod2wp' ); ?></label></th>
						<td>
							<select id="pod2wp_auto_sync" name="pod2wp_auto_sync">
								<option value="disabled" <?php selected( $auto_sync, 'disabled' ); ?>><?php esc_html_e( 'Disabled', 'pod2wp' ); ?></option>
								<option value="hourly" <?php selected( $auto_sync, 'hourly' ); ?>><?php esc_html_e( 'Hourly', 'pod2wp' ); ?></option>
								<option value="twicedaily" <?php selected( $auto_sync, 'twicedaily' ); ?>><?php esc_html_e( 'Twice daily', 'pod2wp' ); ?></option>
								<option value="daily" <?php selected( $auto_sync, 'daily' ); ?>><?php esc_html_e( 'Daily', 'pod2wp' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Applies to every show above, on one shared schedule. Uses WP-Cron. Each show’s own “Sync Now” button always works regardless of this setting.', 'pod2wp' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Display options', 'pod2wp' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="pod2wp_display_transcripts" value="1" <?php checked( $display_options['transcripts'] ); ?> />
								<?php esc_html_e( 'Transcript links (podcast:transcript)', 'pod2wp' ); ?>
							</label>
							<br />
							<label>
								<input type="checkbox" name="pod2wp_display_chapters" value="1" <?php checked( $display_options['chapters'] ); ?> />
								<?php esc_html_e( 'Chapters link (podcast:chapters)', 'pod2wp' ); ?>
							</label>
							<br />
							<label>
								<input type="checkbox" name="pod2wp_display_funding" value="1" <?php checked( $display_options['funding'] ); ?> />
								<?php esc_html_e( 'Funding/donate button (podcast:funding)', 'pod2wp' ); ?>
							</label>
							<br />
							<label>
								<input type="checkbox" name="pod2wp_display_subscribe" value="1" <?php checked( $display_options['subscribe'] ); ?> />
								<?php esc_html_e( 'Subscribe links row (rawvoice:subscribe)', 'pod2wp' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Applies to every show. This only controls what the shortcode displays — the underlying feed data is still parsed and stored either way, so turning a switch back on later doesn’t require a resync.', 'pod2wp' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Save Settings', 'pod2wp' ) ); ?>
			</form>

			<script type="text/html" id="pod2wp-show-template">
				<?php self::render_show_panel( self::default_show(), '__INDEX__' ); ?>
			</script>
		</div>
		<?php
	}

	/**
	 * Render one show's settings panel. Also used (with a placeholder
	 * index and blank show data) to build the client-side "Add Show"
	 * template, so the two never drift out of sync.
	 *
	 * @param array      $show  Show config (or a blank default_show()).
	 * @param int|string $index Numeric index for real rows, or the literal
	 *                          string '__INDEX__' for the JS template.
	 */
	private static function render_show_panel( $show, $index ) {
		$is_saved = ! empty( $show['id'] );
		$name_for = function ( $field ) use ( $index ) {
			return 'shows[' . $index . '][' . $field . ']';
		};
		?>
		<div class="pod2wp-show-panel"<?php echo $is_saved ? ' data-show-id="' . esc_attr( $show['id'] ) . '"' : ''; ?>>
			<input type="hidden" class="pod2wp-show-id-field" name="<?php echo esc_attr( $name_for( 'id' ) ); ?>" value="<?php echo esc_attr( $show['id'] ); ?>" />

			<div class="pod2wp-show-panel__header">
				<input type="text" class="regular-text pod2wp-show-name" name="<?php echo esc_attr( $name_for( 'name' ) ); ?>"
					value="<?php echo esc_attr( $show['name'] ); ?>" placeholder="<?php esc_attr_e( 'Show name (e.g. My Podcast)', 'pod2wp' ); ?>" />
				<button type="button" class="button-link pod2wp-remove-show"><?php esc_html_e( 'Remove Show', 'pod2wp' ); ?></button>
			</div>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Podcast RSS Feed URL', 'pod2wp' ); ?></th>
					<td>
						<input type="url" class="regular-text pod2wp-feed-url" name="<?php echo esc_attr( $name_for( 'feed_url' ) ); ?>"
							value="<?php echo esc_attr( $show['feed_url'] ); ?>" placeholder="https://example.com/feed.xml" />
						<p class="description"><?php esc_html_e( 'The existing, authoritative podcast feed for this show. Pod2WP only reads from it.', 'pod2wp' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Destination', 'pod2wp' ); ?></th>
					<td>
						<label>
							<input type="radio" class="pod2wp-destination-radio" name="<?php echo esc_attr( $name_for( 'destination' ) ); ?>" value="post" <?php checked( $show['destination'], 'post' ); ?> />
							<?php esc_html_e( 'Regular WordPress posts', 'pod2wp' ); ?>
						</label>
						<br />
						<label>
							<input type="radio" class="pod2wp-destination-radio" name="<?php echo esc_attr( $name_for( 'destination' ) ); ?>" value="cpt" <?php checked( $show['destination'], 'cpt' ); ?> />
							<?php esc_html_e( 'Custom post type', 'pod2wp' ); ?>
						</label>

						<div class="pod2wp-post-type-name-row" <?php echo ( 'cpt' === $show['destination'] ) ? '' : 'style="display:none;"'; ?>>
							<label>
								<?php esc_html_e( 'Post type name:', 'pod2wp' ); ?>
								<input type="text" class="regular-text" name="<?php echo esc_attr( $name_for( 'post_type_label' ) ); ?>"
									value="<?php echo esc_attr( $show['post_type_label'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Second Show Episodes', 'pod2wp' ); ?>" />
							</label>
							<?php $display_slug = ! empty( $show['url_slug'] ) ? $show['url_slug'] : $show['post_type_slug']; ?>
							<?php if ( ! empty( $display_slug ) ) : ?>
								<p class="description">
									<?php
									printf(
										/* translators: %s: archive page URL */
										esc_html__( 'Landing page: %s', 'pod2wp' ),
										'<code>' . esc_html( home_url( '/' . $display_slug . '/' ) ) . '</code>'
									);
									?>
								</p>
								<?php if ( empty( $show['url_slug'] ) && ! empty( $show['post_type_slug'] ) ) : ?>
									<p class="description"><em><?php esc_html_e( 'This will switch to a readable URL the next time you click Save Settings.', 'pod2wp' ); ?></em></p>
								<?php endif; ?>
							<?php endif; ?>
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Default post status', 'pod2wp' ); ?></th>
					<td>
						<label>
							<input type="radio" name="<?php echo esc_attr( $name_for( 'default_status' ) ); ?>" value="draft" <?php checked( $show['default_status'], 'draft' ); ?> />
							<?php esc_html_e( 'Draft', 'pod2wp' ); ?>
						</label>
						<br />
						<label>
							<input type="radio" name="<?php echo esc_attr( $name_for( 'default_status' ) ); ?>" value="publish" <?php checked( $show['default_status'], 'publish' ); ?> />
							<?php esc_html_e( 'Published', 'pod2wp' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Episodes to import', 'pod2wp' ); ?></th>
					<td>
						<input type="number" min="1" max="200" class="small-text" name="<?php echo esc_attr( $name_for( 'import_count' ) ); ?>" value="<?php echo esc_attr( $show['import_count'] ); ?>" />
						<p class="description"><?php esc_html_e( 'How many of the most recent episodes to process on each sync of this show.', 'pod2wp' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'PowerPress', 'pod2wp' ); ?></th>
					<td>
						<label>
							<input type="checkbox" class="pod2wp-powerpress-toggle" name="<?php echo esc_attr( $name_for( 'powerpress' ) ); ?>" value="1" <?php checked( $show['powerpress'] ); ?> />
							<?php esc_html_e( 'Add these episodes to this site’s PowerPress podcast feed', 'pod2wp' ); ?>
						</label>
						<div class="pod2wp-powerpress-options" <?php echo $show['powerpress'] ? '' : 'style="display:none;"'; ?>>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $name_for( 'powerpress_alternates' ) ); ?>" value="1" <?php checked( $show['powerpress_alternates'] ); ?> />
								<?php esc_html_e( 'Include alternate enclosures, such as HLS video', 'pod2wp' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Takes effect the next time this show syncs. This makes a second public feed for the same show, so keep submitting only one of them to podcast directories. Every show with this on shares the one PowerPress feed.', 'pod2wp' ); ?></p>
							<?php if ( ! PowerPress::is_active() ) : ?>
								<p class="pod2wp-error"><?php esc_html_e( 'PowerPress isn’t active on this site, so this has no effect yet. Activate PowerPress, then sync.', 'pod2wp' ); ?></p>
							<?php elseif ( $show['powerpress'] ) : ?>
								<p class="description">
									<?php
									printf(
										/* translators: %s: PowerPress feed URL */
										esc_html__( 'PowerPress feed: %s', 'pod2wp' ),
										'<code>' . esc_html( get_feed_link( PowerPress::FEED_SLUG ) ) . '</code>'
									);
									?>
								</p>
							<?php endif; ?>
						</div>
					</td>
				</tr>
			</table>

			<p class="pod2wp-show-actions">
				<button type="button" class="button pod2wp-preview-btn"><?php esc_html_e( 'Preview Feed', 'pod2wp' ); ?></button>
				<?php if ( $is_saved ) : ?>
					<button type="button" class="button button-primary pod2wp-sync-btn"><?php esc_html_e( 'Sync Now', 'pod2wp' ); ?></button>
				<?php else : ?>
					<em class="description"><?php esc_html_e( 'Save Settings to enable Sync Now for this show.', 'pod2wp' ); ?></em>
				<?php endif; ?>
				<span class="spinner pod2wp-spinner" style="float:none;"></span>
			</p>

			<div class="pod2wp-results"></div>

			<?php if ( $is_saved ) : ?>
				<div class="pod2wp-stats">
					<?php self::render_stats_table( $show['id'] ); ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render one show's last-sync stats table. Also used to refresh a
	 * panel via AJAX (kept in PHP so markup only lives in one place).
	 *
	 * @param string $show_id Show ID.
	 */
	public static function render_stats_table( $show_id ) {
		$stats = Sync::get_stats( $show_id );

		$last_sync = $stats['last_sync_time']
			? mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $stats['last_sync_time'] )
			: __( 'Never', 'pod2wp' );

		$subscribe_count = count( Sync::get_subscribe_links( $show_id ) );
		$funding_count   = count( Sync::get_funding_links( $show_id ) );
		?>
		<table class="widefat striped">
			<tbody>
				<tr><th><?php esc_html_e( 'Last sync', 'pod2wp' ); ?></th><td><?php echo esc_html( $last_sync ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Episodes found', 'pod2wp' ); ?></th><td><?php echo esc_html( $stats['found'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Created', 'pod2wp' ); ?></th><td><?php echo esc_html( $stats['created'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Updated', 'pod2wp' ); ?></th><td><?php echo esc_html( $stats['updated'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Skipped', 'pod2wp' ); ?></th><td><?php echo esc_html( $stats['skipped'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Already on this site (skipped)', 'pod2wp' ); ?></th><td><?php echo esc_html( $stats['native_skipped'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Subscribe links found', 'pod2wp' ); ?></th><td><?php echo esc_html( $subscribe_count ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Funding links found', 'pod2wp' ); ?></th><td><?php echo esc_html( $funding_count ); ?></td></tr>
			</tbody>
		</table>
		<?php if ( ! empty( $stats['error'] ) ) : ?>
			<p class="pod2wp-error"><?php echo esc_html( $stats['error'] ); ?></p>
		<?php endif; ?>
		<?php
	}
}
