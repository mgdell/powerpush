<?php
/**
 * Imports parsed feed items into WordPress posts, with GUID-based
 * duplicate protection and update-in-place for previously imported posts.
 *
 * Operates one show at a time — run_sync( $show ) takes a single show
 * config (see Admin::get_shows()) so multiple podcasts can each be synced
 * independently against their own destination post type.
 *
 * Never downloads media: only the remote enclosure/artwork URLs from the
 * authoritative podcast feed are stored and referenced.
 *
 * @package PowerPush
 */

namespace PowerPush;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sync {

	const META_MANAGED          = '_powerpush_managed';
	const META_SHOW_ID           = '_powerpush_show_id';
	const META_GUID              = '_powerpush_guid';
	const META_LOCKED            = '_powerpush_sync_locked';
	const META_HASH              = '_powerpush_content_hash';
	const META_ENCLOSURE_URL     = '_powerpush_enclosure_url';
	const META_ENCLOSURE_TYPE    = '_powerpush_enclosure_type';
	const META_ENCLOSURE_LEN     = '_powerpush_enclosure_length';
	const META_EPISODE_ART       = '_powerpush_episode_artwork';
	const META_PODCAST_ART       = '_powerpush_podcast_artwork';
	const META_EPISODE_NUMBER    = '_powerpush_episode_number';
	const META_SEASON_NUMBER     = '_powerpush_season_number';
	const META_EPISODE_TYPE      = '_powerpush_episode_type';
	const META_DURATION          = '_powerpush_duration';
	const META_EXPLICIT          = '_powerpush_explicit';
	const META_TRANSCRIPTS       = '_powerpush_transcripts';
	const META_CHAPTERS_URL      = '_powerpush_chapters_url';
	const META_ALT_ENCLOSURES    = '_powerpush_alt_enclosures';
	const META_PUBDATE           = '_powerpush_pubdate';
	const META_GUID_IS_FALLBACK  = '_powerpush_guid_is_fallback';
	const META_SOURCE_FEED_URL   = '_powerpush_source_feed_url';

	/**
	 * Sync stats, RawVoice subscribe links, and Podcasting 2.0 funding
	 * links are all podcast-level, so each option stores a map of
	 * show_id => data rather than a single flat value.
	 */
	const OPTION_STATS           = 'powerpush_sync_stats';
	const OPTION_SUBSCRIBE_LINKS = 'powerpush_subscribe_links';
	const OPTION_FUNDING_LINKS   = 'powerpush_funding_links';

	/**
	 * Run a full sync against a single show's configured feed.
	 *
	 * @param array $show Show config from Admin::get_shows()/get_show().
	 * @return array|\WP_Error Stats array, or WP_Error on fetch failure.
	 */
	public static function run_sync( $show ) {
		$feed_url = trim( $show['feed_url'] );

		if ( empty( $feed_url ) ) {
			$error = new \WP_Error( 'powerpush_no_feed', __( 'No feed URL is configured yet.', 'powerpush' ) );
			self::save_stats( $show['id'], array( 'error' => $error->get_error_message() ) );
			return $error;
		}

		$limit  = max( 0, intval( $show['import_count'] ) );
		$parsed = Feed_Parser::parse( $feed_url, $limit );

		if ( is_wp_error( $parsed ) ) {
			self::save_stats( $show['id'], array( 'error' => $parsed->get_error_message() ) );
			return $parsed;
		}

		self::save_subscribe_links( $show['id'], isset( $parsed['feed']['subscribe_links'] ) ? $parsed['feed']['subscribe_links'] : array() );
		self::save_funding_links( $show['id'], isset( $parsed['feed']['funding_links'] ) ? $parsed['feed']['funding_links'] : array() );

		$stats = array(
			'found'          => count( $parsed['items'] ),
			'created'        => 0,
			'updated'        => 0,
			'skipped'        => 0,
			'native_skipped' => 0,
			'error'          => '',
		);

		foreach ( $parsed['items'] as $item ) {
			$result = self::process_item( $item, $show, $feed_url );
			if ( 'skipped_native' === $result ) {
				// Counts toward 'skipped' too, so found = created + updated
				// + skipped always reconciles; native_skipped is just the
				// informational breakdown of why.
				++$stats['skipped'];
				++$stats['native_skipped'];
			} elseif ( isset( $stats[ $result ] ) ) {
				++$stats[ $result ];
			}
		}

		self::save_stats( $show['id'], $stats );

		return $stats;
	}

	/**
	 * Import or update a single normalized feed item for one show.
	 *
	 * @param array  $item     Normalized item from Feed_Parser.
	 * @param array  $show     Show config.
	 * @param string $feed_url Source feed URL (stored for reference).
	 * @return string One of 'created', 'updated', 'skipped', 'skipped_native'.
	 */
	private static function process_item( $item, $show, $feed_url ) {
		$post_type = ( 'cpt' === $show['destination'] && ! empty( $show['post_type_slug'] ) )
			? $show['post_type_slug']
			: 'post';

		$uid         = self::generate_uid( $item );
		$is_fallback = empty( trim( (string) $item['guid'] ) );
		$existing    = self::find_existing_post( $uid, $post_type, $show['id'] );

		if ( ! $existing && self::find_native_post_id( $item ) ) {
			// This episode is already represented by a real, non-PowerPush
			// post on this same site — e.g. one PowerPress created when
			// this WordPress install is also where the feed itself is
			// hosted. Importing it again would duplicate it, so skip
			// rather than create a second post for the same episode.
			return 'skipped_native';
		}

		if ( $existing ) {
			// Keep the stored show ID current regardless of anything else
			// below — this is internal bookkeeping (used only to resolve
			// this show's subscribe/funding links on the front end), not
			// user-facing content, so it's corrected even for locked posts
			// and even when nothing else changed. Covers both posts
			// imported before multi-show support existed (no show ID at
			// all yet) and posts whose stored show ID has gone stale, e.g.
			// after a show was removed and re-added, which generates a new
			// ID — find_existing_post()'s GUID-only fallback still matches
			// the post by GUID either way, but the old ID it's carrying
			// would otherwise never get corrected.
			if ( get_post_meta( $existing, self::META_SHOW_ID, true ) !== $show['id'] ) {
				update_post_meta( $existing, self::META_SHOW_ID, $show['id'] );
			}

			if ( '1' === get_post_meta( $existing, self::META_LOCKED, true ) ) {
				return 'skipped';
			}

			// Before the unchanged check below, so turning the option on
			// also reaches already-imported episodes.
			PowerPress::sync_post( $existing, $item, $show );

			$hash     = self::compute_hash( $item );
			$old_hash = get_post_meta( $existing, self::META_HASH, true );
			if ( $hash === $old_hash ) {
				return 'skipped';
			}

			wp_update_post(
				array(
					'ID'            => $existing,
					'post_title'    => wp_slash( self::sanitize_title( $item['title'] ) ),
					'post_content'  => wp_slash( self::build_content( $item ) ),
					// Re-applied on every update (not just at creation) so
					// an already-wrong date self-heals on the next sync,
					// and so the post stays fully feed-driven like every
					// other imported field. Skipped entirely above for
					// locked posts, same as any other field.
					'post_date'     => get_date_from_gmt( $item['pubdate'] ),
					'post_date_gmt' => $item['pubdate'],
					'edit_date'     => true,
				)
			);

			self::write_meta( $existing, $item, $show['id'], $uid, $is_fallback, $hash, $feed_url );

			return 'updated';
		}

		$post_status = ( 'publish' === $show['default_status'] ) ? 'publish' : 'draft';

		$postarr = array(
			'post_type'     => $post_type,
			// wp_insert_post() expects slashed data and strips backslashes.
			'post_title'    => wp_slash( self::sanitize_title( $item['title'] ) ),
			'post_content'  => wp_slash( self::build_content( $item ) ),
			'post_status'   => $post_status,
			// $item['pubdate'] is GMT (see Feed_Parser::normalize_item());
			// get_date_from_gmt() converts it to the site's configured
			// timezone for post_date, matching how WordPress itself always
			// pairs these two fields.
			'post_date'     => get_date_from_gmt( $item['pubdate'] ),
			'post_date_gmt' => $item['pubdate'],
			'edit_date'     => true,
		);

		$new_id = wp_insert_post( $postarr, true );

		if ( is_wp_error( $new_id ) ) {
			return 'skipped';
		}

		$hash = self::compute_hash( $item );
		self::write_meta( $new_id, $item, $show['id'], $uid, $is_fallback, $hash, $feed_url );
		PowerPress::sync_post( $new_id, $item, $show );

		return 'created';
	}

	/**
	 * Build the post_content: the shortcode first, then the episode's own
	 * show notes as ordinary (sanitized) post content. Raw enclosure URLs
	 * are never placed in visible content — only in post meta. Shortcodes and
	 * blocks in the show notes are shown as text or dropped, never run.
	 *
	 * @param array $item Normalized item.
	 * @return string
	 */
	private static function build_content( $item ) {
		$description = wp_kses_post( $item['description'] );

		// A feed must not be able to run this site's shortcodes or blocks.
		// Block markup lives in HTML comments. Brackets become the hex
		// entity because WordPress turns the decimal one back into "[".
		$description = preg_replace( '/<!--.*?-->/s', '', $description );
		$description = str_replace( '<!--', '&lt;!--', (string) $description );
		$description = preg_replace( '/\[|&#0*91;/', '&#x5B;', $description );

		return "[powerpush_episode]\n\n" . $description;
	}

	/**
	 * Sanitize an episode title, falling back to a placeholder when absent.
	 *
	 * @param string $title Raw title.
	 * @return string
	 */
	private static function sanitize_title( $title ) {
		$title = sanitize_text_field( $title );
		return '' !== $title ? $title : __( 'Untitled Episode', 'powerpush' );
	}

	/**
	 * Write/refresh all PowerPush post meta for an imported episode.
	 *
	 * @param int    $post_id     Post ID.
	 * @param array  $item        Normalized item.
	 * @param string $show_id     Owning show's ID.
	 * @param string $uid         Unique identifier used for duplicate detection.
	 * @param bool   $is_fallback Whether $uid was derived rather than a real GUID.
	 * @param string $hash        Content hash for change detection.
	 * @param string $feed_url    Source feed URL.
	 */
	private static function write_meta( $post_id, $item, $show_id, $uid, $is_fallback, $hash, $feed_url ) {
		update_post_meta( $post_id, self::META_MANAGED, '1' );
		update_post_meta( $post_id, self::META_SHOW_ID, $show_id );
		update_post_meta( $post_id, self::META_GUID, wp_slash( $uid ) );
		update_post_meta( $post_id, self::META_GUID_IS_FALLBACK, $is_fallback ? '1' : '' );
		update_post_meta( $post_id, self::META_HASH, $hash );
		update_post_meta( $post_id, self::META_SOURCE_FEED_URL, esc_url_raw( $feed_url ) );
		update_post_meta( $post_id, self::META_PUBDATE, sanitize_text_field( $item['pubdate'] ) );
		update_post_meta( $post_id, self::META_ENCLOSURE_URL, esc_url_raw( $item['enclosure_url'] ) );
		update_post_meta( $post_id, self::META_ENCLOSURE_TYPE, sanitize_text_field( $item['enclosure_type'] ) );
		update_post_meta( $post_id, self::META_ENCLOSURE_LEN, sanitize_text_field( $item['enclosure_length'] ) );
		update_post_meta( $post_id, self::META_EPISODE_ART, esc_url_raw( $item['episode_artwork'] ) );
		update_post_meta( $post_id, self::META_PODCAST_ART, esc_url_raw( $item['podcast_artwork'] ) );
		update_post_meta( $post_id, self::META_EPISODE_NUMBER, sanitize_text_field( $item['episode_number'] ) );
		update_post_meta( $post_id, self::META_SEASON_NUMBER, sanitize_text_field( $item['season_number'] ) );
		update_post_meta( $post_id, self::META_EPISODE_TYPE, sanitize_text_field( $item['episode_type'] ) );
		update_post_meta( $post_id, self::META_DURATION, sanitize_text_field( $item['duration'] ) );
		update_post_meta( $post_id, self::META_EXPLICIT, sanitize_text_field( $item['explicit'] ) );
		update_post_meta( $post_id, self::META_CHAPTERS_URL, esc_url_raw( $item['chapters_url'] ) );

		$transcripts = array();
		foreach ( (array) $item['transcripts'] as $t ) {
			$transcripts[] = array(
				'url'      => esc_url_raw( $t['url'] ),
				'type'     => sanitize_text_field( $t['type'] ),
				'language' => sanitize_text_field( $t['language'] ),
				'rel'      => sanitize_text_field( $t['rel'] ),
			);
		}
		update_post_meta( $post_id, self::META_TRANSCRIPTS, $transcripts );

		$alt_enclosures = array();
		foreach ( (array) $item['alt_enclosures'] as $a ) {
			$alt_enclosures[] = array(
				'url'     => esc_url_raw( $a['url'] ),
				'type'    => sanitize_text_field( $a['type'] ),
				'codecs'  => sanitize_text_field( $a['codecs'] ),
				'default' => ! empty( $a['default'] ),
				'title'   => sanitize_text_field( $a['title'] ),
			);
		}
		update_post_meta( $post_id, self::META_ALT_ENCLOSURES, $alt_enclosures );
	}

	/**
	 * Compute a stable hash of the fields that should trigger a post update
	 * when they change, so unchanged episodes are skipped on re-sync.
	 *
	 * @param array $item Normalized item.
	 * @return string
	 */
	private static function compute_hash( $item ) {
		$relevant = array(
			$item['title'],
			$item['description'],
			$item['episode_artwork'],
			$item['podcast_artwork'],
			$item['enclosure_url'],
			$item['enclosure_type'],
			$item['enclosure_length'],
			$item['episode_number'],
			$item['season_number'],
			$item['episode_type'],
			$item['duration'],
			$item['explicit'],
			$item['chapters_url'],
			$item['transcripts'],
			$item['alt_enclosures'],
			$item['pubdate'],
		);
		return md5( wp_json_encode( $relevant ) );
	}

	/**
	 * Determine the unique identifier used for duplicate detection.
	 *
	 * Uses the feed item's GUID when present. If a feed item has no GUID,
	 * falls back to a stable hash of the enclosure URL, then the permalink,
	 * then title+pubdate, so re-syncing the same feed never creates a
	 * second post for the same episode.
	 *
	 * @param array $item Normalized item.
	 * @return string
	 */
	private static function generate_uid( $item ) {
		$guid = trim( (string) $item['guid'] );
		if ( '' !== $guid ) {
			return $guid;
		}

		if ( ! empty( $item['enclosure_url'] ) ) {
			return 'powerpush-fallback-' . md5( $item['enclosure_url'] );
		}

		if ( ! empty( $item['link'] ) ) {
			return 'powerpush-fallback-' . md5( $item['link'] );
		}

		return 'powerpush-fallback-' . md5( $item['title'] . '|' . $item['pubdate'] );
	}

	/**
	 * Find a previously imported post for a given unique identifier.
	 *
	 * Tries a strict match (GUID + show ID) first, then falls back to a
	 * GUID-only match within the same post type. The fallback matters for
	 * posts imported before multi-show support existed and therefore have
	 * no show-ID meta yet — without it, this update would otherwise create
	 * a duplicate for every already-imported episode of that show. It never
	 * returns another configured show's post, so one feed can't take over a
	 * different show's episodes by reusing their GUIDs.
	 *
	 * @param string $uid       Unique identifier from generate_uid().
	 * @param string $post_type Destination post type to search within.
	 * @param string $show_id   Owning show's ID.
	 * @return int Post ID, or 0 if not found.
	 */
	private static function find_existing_post( $uid, $post_type, $show_id ) {
		$strict = new \WP_Query(
			array(
				'post_type'      => $post_type,
				'post_status'    => 'any',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => self::META_GUID,
						'value' => $uid,
						'type'  => 'BINARY', // GUIDs are case-sensitive; MySQL's default comparison isn't.
					),
					array(
						'key'   => self::META_SHOW_ID,
						'value' => $show_id,
					),
				),
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);

		if ( ! empty( $strict->posts ) ) {
			return (int) $strict->posts[0];
		}

		$fallback = new \WP_Query(
			array(
				'post_type'      => $post_type,
				'post_status'    => 'any',
				'meta_key'       => self::META_GUID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $uid, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_type'      => 'BINARY',
				'fields'         => 'ids',
				'posts_per_page' => 20,
				'no_found_rows'  => true,
			)
		);

		foreach ( $fallback->posts as $post_id ) {
			if ( ! self::belongs_to_other_show( $post_id, $show_id ) ) {
				return (int) $post_id;
			}
		}

		return 0;
	}

	/**
	 * Whether a post belongs to a different show that is still configured.
	 * Two shows reading the same feed count as one, so its episodes aren't
	 * imported twice.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $show_id ID of the show being synced.
	 * @return bool
	 */
	private static function belongs_to_other_show( $post_id, $show_id ) {
		$owner_id = (string) get_post_meta( $post_id, self::META_SHOW_ID, true );
		if ( '' === $owner_id || $owner_id === $show_id ) {
			return false;
		}

		$owner = Admin::get_show( $owner_id );
		if ( ! $owner ) {
			return false; // That show was removed (or removed and re-added).
		}

		$show = Admin::get_show( $show_id );
		return ! $show || $owner['feed_url'] !== $show['feed_url'];
	}

	/**
	 * Detect whether a feed item is already represented by a real,
	 * non-PowerPush post on this same WordPress site — e.g. a PowerPress post,
	 * when this install is also where the podcast's feed itself is hosted,
	 * or one brought in earlier by PowerPress's own RSS importer.
	 *
	 * Checks three signals, in order. The last two only apply when the
	 * item's GUID or link is on this site's own domain:
	 *  1. The GUID WordPress stored with the post. The importer keeps the
	 *     source feed's GUID there, and for the site's own posts it still
	 *     matches after the site's domain has changed.
	 *  2. WordPress's standard GUID "shortlink" format, `?p={post ID}` —
	 *     what WordPress itself puts in a post's <guid> regardless of the
	 *     site's permalink structure, so this is reliable for any
	 *     WordPress-generated feed (PowerPress included).
	 *  3. url_to_postid() on the item's <link>, for feeds whose GUID isn't
	 *     in that shortlink form.
	 *
	 * @param array $item Normalized item.
	 * @return int Matching post ID, or 0 if none.
	 */
	private static function find_native_post_id( $item ) {
		$post_id = self::find_native_post_by_guid( $item['guid'] );
		if ( $post_id ) {
			return $post_id;
		}

		$candidates = array_filter( array( $item['guid'], $item['link'] ) );

		foreach ( $candidates as $url ) {
			if ( ! self::url_is_this_site( $url ) ) {
				continue;
			}

			$post_id = self::post_id_from_shortlink( $url );
			if ( ! $post_id ) {
				$post_id = (int) url_to_postid( $url );
			}
			if ( ! $post_id ) {
				continue;
			}

			$post = get_post( $post_id );
			if ( ! $post || 'trash' === $post->post_status ) {
				continue;
			}
			if ( '1' === get_post_meta( $post_id, self::META_MANAGED, true ) ) {
				continue; // Already a PowerPush-managed post — handled by find_existing_post() instead.
			}

			return $post_id;
		}

		return 0;
	}

	/**
	 * Find a non-PowerPush post by the exact GUID WordPress stored with it.
	 *
	 * @param string $guid Feed item GUID.
	 * @return int Matching post ID, or 0 if none.
	 */
	private static function find_native_post_by_guid( $guid ) {
		global $wpdb;

		$guid = trim( (string) $guid );
		if ( '' === $guid ) {
			return 0;
		}

		// WordPress stores its own GUIDs with "&" escaped.
		$forms = array( $guid, str_replace( '&', '&#038;', $guid ), str_replace( '&', '&amp;', $guid ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WP_Query can't search by GUID.
		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, guid FROM {$wpdb->posts}
				WHERE guid IN ( %s, %s, %s )
				AND post_type NOT IN ( 'revision', 'attachment' )
				AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' )",
				$forms
			)
		);

		foreach ( $posts as $post ) {
			// The database compares case-insensitively; GUIDs are not.
			if ( in_array( $post->guid, $forms, true ) && '1' !== get_post_meta( $post->ID, self::META_MANAGED, true ) ) {
				return (int) $post->ID;
			}
		}

		return 0;
	}

	/**
	 * Extract a post ID from WordPress's standard GUID shortlink format
	 * (`?p=123`), if present.
	 *
	 * @param string $url URL to inspect.
	 * @return int
	 */
	private static function post_id_from_shortlink( $url ) {
		$query = wp_parse_url( $url, PHP_URL_QUERY );
		if ( empty( $query ) ) {
			return 0;
		}
		parse_str( $query, $args );
		return ! empty( $args['p'] ) ? absint( $args['p'] ) : 0;
	}

	/**
	 * Whether a URL's host matches this WordPress site's own host.
	 *
	 * @param string $url URL to check.
	 * @return bool
	 */
	private static function url_is_this_site( $url ) {
		$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$url_host  = wp_parse_url( (string) $url, PHP_URL_HOST );
		return ! empty( $site_host ) && ! empty( $url_host ) && strtolower( $site_host ) === strtolower( $url_host );
	}

	/**
	 * Persist the latest sync stats for one show.
	 *
	 * @param string $show_id Show ID.
	 * @param array  $stats   Partial or full stats to merge in.
	 */
	private static function save_stats( $show_id, $stats ) {
		$stats                   = wp_parse_args( $stats, self::default_stats() );
		$stats['last_sync_time'] = current_time( 'mysql' );

		$all = get_option( self::OPTION_STATS, array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$all[ $show_id ] = $stats;
		update_option( self::OPTION_STATS, $all );
	}

	/**
	 * Get the last-sync stats for one show, merged with defaults.
	 *
	 * @param string $show_id Show ID.
	 * @return array
	 */
	public static function get_stats( $show_id ) {
		$all = get_option( self::OPTION_STATS, array() );
		if ( is_array( $all ) && isset( $all[ $show_id ] ) && is_array( $all[ $show_id ] ) ) {
			return wp_parse_args( $all[ $show_id ], self::default_stats() );
		}
		return self::default_stats();
	}

	/**
	 * Default (empty) stats shape.
	 *
	 * @return array
	 */
	private static function default_stats() {
		return array(
			'last_sync_time' => '',
			'found'          => 0,
			'created'        => 0,
			'updated'        => 0,
			'skipped'        => 0,
			'native_skipped' => 0,
			'error'          => '',
		);
	}

	/**
	 * Persist the podcast-level subscribe links (from the RawVoice
	 * namespace) found on the most recent sync of one show.
	 *
	 * @param string $show_id Show ID.
	 * @param array  $links   List of ['type','url'] from Feed_Parser.
	 */
	private static function save_subscribe_links( $show_id, $links ) {
		$sanitized = array();

		foreach ( (array) $links as $link ) {
			if ( empty( $link['url'] ) ) {
				continue;
			}
			$sanitized[] = array(
				'type' => sanitize_text_field( isset( $link['type'] ) ? $link['type'] : '' ),
				'url'  => esc_url_raw( $link['url'] ),
			);
		}

		$all = get_option( self::OPTION_SUBSCRIBE_LINKS, array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$all[ $show_id ] = $sanitized;
		update_option( self::OPTION_SUBSCRIBE_LINKS, $all );
	}

	/**
	 * Get the subscribe links for one show.
	 *
	 * @param string $show_id Show ID.
	 * @return array
	 */
	public static function get_subscribe_links( $show_id ) {
		$all = get_option( self::OPTION_SUBSCRIBE_LINKS, array() );
		return ( is_array( $all ) && isset( $all[ $show_id ] ) && is_array( $all[ $show_id ] ) ) ? $all[ $show_id ] : array();
	}

	/**
	 * Persist the podcast-level funding/donate links (Podcasting 2.0
	 * <podcast:funding>) found on the most recent sync of one show.
	 *
	 * @param string $show_id Show ID.
	 * @param array  $links   List of ['url','label'] from Feed_Parser.
	 */
	private static function save_funding_links( $show_id, $links ) {
		$sanitized = array();

		foreach ( (array) $links as $link ) {
			if ( empty( $link['url'] ) ) {
				continue;
			}
			$sanitized[] = array(
				'url'   => esc_url_raw( $link['url'] ),
				'label' => sanitize_text_field( isset( $link['label'] ) ? $link['label'] : '' ),
			);
		}

		$all = get_option( self::OPTION_FUNDING_LINKS, array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$all[ $show_id ] = $sanitized;
		update_option( self::OPTION_FUNDING_LINKS, $all );
	}

	/**
	 * Get the funding links for one show.
	 *
	 * @param string $show_id Show ID.
	 * @return array
	 */
	public static function get_funding_links( $show_id ) {
		$all = get_option( self::OPTION_FUNDING_LINKS, array() );
		return ( is_array( $all ) && isset( $all[ $show_id ] ) && is_array( $all[ $show_id ] ) ) ? $all[ $show_id ] : array();
	}
}
