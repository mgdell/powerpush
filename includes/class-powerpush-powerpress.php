<?php
/**
 * Optional PowerPress integration, off by default and enabled per show.
 *
 * When on, each synced episode also gets PowerPress's own episode field
 * (the `enclosure` post meta), so PowerPress's podcast feed on this site
 * carries the imported episodes. PowerPush still generates no feed itself.
 *
 * Only ever touches a field it wrote: a value created or edited by
 * PowerPress, WordPress or a person is left alone.
 *
 * @package PowerPush
 */

namespace PowerPush;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PowerPress {

	/**
	 * PowerPress's episode field for its default podcast feed. Format:
	 * "url\nsize\ntype\n" followed by a serialized array of extra fields.
	 */
	const META_EPISODE = 'enclosure';

	/**
	 * What PowerPush last wrote to META_EPISODE, as "fingerprint:md5". Its
	 * presence marks a post as fed to PowerPress. If the field's current
	 * fingerprint differs, someone edited it and it's no longer ours to
	 * change; the md5 of the exact value tells whether the source feed has
	 * anything new since.
	 */
	const META_WRITTEN = '_powerpush_powerpress_written';

	/**
	 * Slug of PowerPress's default podcast feed.
	 */
	const FEED_SLUG = 'podcast';

	/**
	 * Hook registration.
	 */
	public static function init() {
		// After PowerPress's own 'request' filter (priority 10), which
		// limits its default feed to regular posts.
		add_filter( 'request', array( __CLASS__, 'include_show_post_types' ), 20 );
		add_filter( 'the_guid', array( __CLASS__, 'filter_feed_guid' ), 99, 2 );
	}

	/**
	 * Whether PowerPress is active.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return function_exists( 'powerpress_get_enclosure_data' );
	}

	/**
	 * Whether PowerPush currently feeds this post to PowerPress.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_fed( $post_id ) {
		return '' !== (string) get_post_meta( $post_id, self::META_WRITTEN, true );
	}

	/**
	 * Write (or refresh) one post's PowerPress field from its feed item, if
	 * its show has the option on.
	 *
	 * Does nothing while PowerPress is inactive: WordPress core would list
	 * the field in the site's ordinary feed, and its own enclosure cleanup
	 * would later delete it.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $item    Normalized item from Feed_Parser.
	 * @param array $show    Show config.
	 */
	public static function sync_post( $post_id, $item, $show ) {
		if ( empty( $show['powerpress'] ) || ! self::is_active() ) {
			return;
		}

		$current = (string) get_post_meta( $post_id, self::META_EPISODE, true );
		if ( '' === $current ? self::is_fed( $post_id ) : ! self::is_ours( $post_id, $current ) ) {
			return; // Edited, or removed from PowerPress, by someone else.
		}

		$value = self::build_value( $item, ! empty( $show['powerpress_alternates'] ) );
		if ( '' === $value ) {
			self::remove_from_post( $post_id );
			return;
		}

		// Nothing new from the source feed: keep the field as it is, since
		// PowerPress may have filled in details such as file sizes.
		$written = self::fingerprint( $value ) . ':' . md5( $value );
		if ( get_post_meta( $post_id, self::META_WRITTEN, true ) === $written ) {
			return;
		}

		// update_post_meta() unslashes; without wp_slash() a backslash in
		// any field would corrupt the serialized string lengths.
		update_post_meta( $post_id, self::META_EPISODE, wp_slash( $value ) );
		update_post_meta( $post_id, self::META_WRITTEN, $written );
	}

	/**
	 * Take every episode of a show back out of PowerPress, including those
	 * older than the show's "Episodes to import" window. Fields edited
	 * since PowerPush wrote them are kept.
	 *
	 * @param string $show_id Show ID.
	 */
	public static function remove_show( $show_id ) {
		$post_ids = get_posts(
			array(
				'post_type'        => get_post_types(),
				'post_status'      => array_keys( get_post_stati() ),
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => Sync::META_SHOW_ID,
						'value' => $show_id,
					),
					array(
						'key'     => self::META_WRITTEN,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		foreach ( $post_ids as $post_id ) {
			self::remove_from_post( $post_id );
		}
	}

	/**
	 * Remove the PowerPress field from one post, if it's still ours.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function remove_from_post( $post_id ) {
		$current = (string) get_post_meta( $post_id, self::META_EPISODE, true );
		if ( '' !== $current && self::is_ours( $post_id, $current ) ) {
			delete_post_meta( $post_id, self::META_EPISODE );
		}
		delete_post_meta( $post_id, self::META_WRITTEN );
	}

	/**
	 * Whether a field still says what PowerPush last wrote, even if
	 * PowerPress has since re-saved it in its own form.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $current Current field value.
	 * @return bool
	 */
	private static function is_ours( $post_id, $current ) {
		$written = explode( ':', (string) get_post_meta( $post_id, self::META_WRITTEN, true ) );
		return self::fingerprint( $current ) === $written[0];
	}

	/**
	 * Hash of a field's meaning rather than its exact text. PowerPress
	 * rewrites the whole field whenever a post is saved in the editor:
	 * reordering it, adding blank settings, and looking up file sizes and
	 * types. None of that is an edit; any other difference is.
	 *
	 * @param string $value Field value.
	 * @return string
	 */
	private static function fingerprint( $value ) {
		$parts = explode( "\n", $value, 4 );
		$extra = isset( $parts[3] ) ? @unserialize( $parts[3], array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		if ( ! is_array( $extra ) ) {
			return md5( $value );
		}

		if ( isset( $extra['duration'] ) && is_scalar( $extra['duration'] ) ) {
			$seconds = 0;
			foreach ( explode( ':', (string) $extra['duration'] ) as $unit ) {
				$seconds = $seconds * 60 + (int) $unit;
			}
			$extra['duration'] = $seconds;
		}

		return md5( wp_json_encode( array( trim( $parts[0] ), self::normalize_fields( $extra ) ) ) );
	}

	/**
	 * Reduce fields to what matters for fingerprint(): no blanks, nothing
	 * PowerPress fills in by itself, consistent order and types.
	 *
	 * @param array $fields Fields, possibly nested.
	 * @return array
	 */
	private static function normalize_fields( $fields ) {
		$automatic = array( 'length', 'size', 'type', 'contentType', 'hosting' );
		$result    = array();
		foreach ( $fields as $key => $value ) {
			if ( in_array( $key, $automatic, true ) ) {
				continue;
			}
			$value = is_array( $value ) ? self::normalize_fields( $value ) : trim( (string) $value );
			if ( ! empty( $value ) ) {
				$result[ $key ] = $value;
			}
		}
		ksort( $result );
		return $result;
	}

	/**
	 * Build PowerPress's episode field from a feed item. Keys match the
	 * ones PowerPress's own RSS importer stores.
	 *
	 * @param array $item               Normalized item.
	 * @param bool  $include_alternates Whether to include alternate enclosures.
	 * @return string Field value, or '' if the item has no usable media.
	 */
	private static function build_value( $item, $include_alternates ) {
		$url = esc_url_raw( $item['enclosure_url'] );
		if ( '' === $url ) {
			return '';
		}

		$source = $item['powerpress'];
		$extra  = array(
			'episode_type' => in_array( $source['episode_type'], array( 'full', 'trailer', 'bonus' ), true ) ? $source['episode_type'] : 'full',
			// PowerPush's shortcode already shows a player on the page.
			'no_player'    => 1,
			'no_links'     => 1,
		);

		$duration = sanitize_text_field( $item['duration'] );
		if ( '' !== $duration ) {
			$extra['duration'] = $duration;
		}

		$artwork = esc_url_raw( $item['episode_artwork'] );
		if ( '' !== $artwork ) {
			$extra['itunes_image'] = $artwork;
		}

		if ( is_numeric( $item['episode_number'] ) ) {
			$extra['episode_no'] = (int) $item['episode_number'];
		}
		if ( is_numeric( $item['season_number'] ) ) {
			$extra['season'] = (int) $item['season_number'];
		}

		// PowerPress codes: 1 = explicit, 2 = clean.
		$explicit = strtolower( trim( (string) $item['explicit'] ) );
		if ( in_array( $explicit, array( 'true', 'yes', 'explicit' ), true ) ) {
			$extra['explicit'] = 1;
		} elseif ( in_array( $explicit, array( 'false', 'no', 'clean' ), true ) ) {
			$extra['explicit'] = 2;
		}

		$chapters = esc_url_raw( $item['chapters_url'] );
		if ( '' !== $chapters ) {
			$extra['pci_chapters']     = 1;
			$extra['pci_chapters_url'] = $chapters;
		}

		$transcript = self::pick_transcript( $item['transcripts'] );
		if ( $transcript ) {
			$extra['pci_transcript']     = 1;
			$extra['pci_transcript_url'] = esc_url_raw( $transcript['url'] );
			if ( ! empty( $transcript['language'] ) ) {
				$extra['pci_transcript_language'] = sanitize_text_field( $transcript['language'] );
			}
		}

		if ( $include_alternates ) {
			$alternates = self::build_alternates( $source['alternates'] );
			if ( $alternates ) {
				$extra['alternate_enclosure'] = $alternates;
			}
		}

		return implode(
			"\n",
			array(
				$url,
				absint( $item['enclosure_length'] ),
				sanitize_text_field( $item['enclosure_type'] ),
				serialize( $extra ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- PowerPress's own storage format.
			)
		);
	}

	/**
	 * PowerPress holds one transcript per episode, so prefer the timed
	 * formats podcast apps can show as captions.
	 *
	 * @param array $transcripts Transcripts from Feed_Parser.
	 * @return array|null
	 */
	private static function pick_transcript( $transcripts ) {
		foreach ( array( 'vtt', 'srt', 'json' ) as $extension ) {
			foreach ( $transcripts as $transcript ) {
				$path = (string) wp_parse_url( $transcript['url'], PHP_URL_PATH );
				if ( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) === $extension ) {
					return $transcript;
				}
			}
		}
		return $transcripts ? $transcripts[0] : null;
	}

	/**
	 * Convert alternate enclosures to PowerPress's structure.
	 *
	 * @param array $alternates Alternates from Feed_Parser::parse_powerpress_fields().
	 * @return array
	 */
	private static function build_alternates( $alternates ) {
		$result = array();
		foreach ( $alternates as $alternate ) {
			$uris = array();
			foreach ( $alternate['sources'] as $source ) {
				$uri = esc_url_raw( $source['uri'] );
				if ( '' !== $uri ) {
					$uris[] = array(
						'uri'         => $uri,
						'contentType' => sanitize_text_field( $source['type'] ),
					);
				}
			}

			// PowerPress leaves out alternates that have no type.
			$type = sanitize_text_field( $alternate['type'] );
			if ( ! $uris || '' === $type ) {
				continue;
			}

			$primary  = array_shift( $uris );
			$result[] = array(
				'url'        => $primary['uri'],
				'type'       => $type,
				'length'     => absint( $alternate['length'] ),
				'bitrate'    => absint( $alternate['bitrate'] ),
				'height'     => absint( $alternate['height'] ),
				'title'      => sanitize_text_field( $alternate['title'] ),
				'lang'       => sanitize_text_field( $alternate['lang'] ),
				'rel'        => sanitize_text_field( $alternate['rel'] ),
				'codecs'     => sanitize_text_field( $alternate['codecs'] ),
				'is_default' => $alternate['default'],
				'uris'       => $uris,
			);
		}
		return $result;
	}

	/**
	 * Add enabled shows' custom post types to PowerPress's default feed,
	 * which otherwise lists regular posts only. If PowerPress has been set
	 * to one specific post type, that choice is respected.
	 *
	 * @param array $query_vars Request query vars.
	 * @return array
	 */
	public static function include_show_post_types( $query_vars ) {
		if ( ! self::is_active() || empty( $query_vars['feed'] ) || self::FEED_SLUG !== $query_vars['feed'] ) {
			return $query_vars;
		}

		if ( ! empty( $query_vars['post_type'] ) && 'post' !== $query_vars['post_type'] ) {
			return $query_vars;
		}

		$types = array();
		foreach ( Admin::get_shows() as $show ) {
			if ( ! empty( $show['powerpress'] ) && 'cpt' === $show['destination'] && ! empty( $show['post_type_slug'] ) ) {
				$types[] = $show['post_type_slug'];
			}
		}

		if ( $types ) {
			$query_vars['post_type'] = array_merge( array( 'post' ), $types );
		}
		return $query_vars;
	}

	/**
	 * Keep each episode's original GUID in this site's feeds, so podcast
	 * apps don't see already-known episodes as new ones.
	 *
	 * @param string $guid    Escaped GUID WordPress would print.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	public static function filter_feed_guid( $guid, $post_id = 0 ) {
		if ( ! $post_id || ! is_feed() || ! self::is_fed( $post_id ) ) {
			return $guid;
		}

		if ( '1' === get_post_meta( $post_id, Sync::META_GUID_IS_FALLBACK, true ) ) {
			return $guid;
		}

		$original = (string) get_post_meta( $post_id, Sync::META_GUID, true );
		return '' !== $original ? esc_html( $original ) : $guid;
	}
}
