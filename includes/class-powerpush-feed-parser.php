<?php
/**
 * Parses a podcast RSS feed using WordPress's built-in fetch_feed() /
 * SimplePie support. Understands plain RSS enclosures, the iTunes podcast
 * namespace, and the Podcasting 2.0 namespace (alternate enclosures,
 * transcripts, chapters).
 *
 * This is a proof of concept: it prioritizes compatibility with
 * well-formed podcast feeds over attempting to repair malformed ones.
 *
 * @package PowerPush
 */

namespace PowerPush;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Feed_Parser {

	const NS_ITUNES  = 'http://www.itunes.com/dtds/podcast-1.0.dtd';
	const NS_PODCAST = 'https://podcastindex.org/namespace/1.0';
	const NS_CONTENT = 'http://purl.org/rss/1.0/modules/content/';

	/**
	 * The RawVoice namespace URI has changed over the years (Blubrry's
	 * current feeds use the first; older RawVoice-generated feeds use the
	 * second) — both are checked so subscribe links parse either way.
	 */
	const NS_RAWVOICE_VARIANTS = array(
		'https://blubrry.com/developer/rawvoice-rss/',
		'http://www.rawvoice.com/rawvoiceRssModule/',
	);

	/**
	 * Fetch and parse a podcast feed.
	 *
	 * @param string $url   Feed URL.
	 * @param int    $limit Maximum number of items to return (0 = all).
	 * @return array|\WP_Error {
	 *     @type array $feed  Channel-level info (title, description, image, item_count).
	 *     @type array $items List of normalized episode arrays.
	 * }
	 */
	public static function parse( $url, $limit = 0 ) {
		$url = esc_url_raw( trim( $url ) );

		if ( empty( $url ) ) {
			return new \WP_Error( 'powerpush_no_url', __( 'No feed URL provided.', 'powerpush' ) );
		}

		if ( ! function_exists( 'fetch_feed' ) ) {
			require_once ABSPATH . WPINC . '/feed.php';
		}

		// Keep the fetch reasonably fresh for preview/sync purposes.
		add_filter( 'wp_feed_cache_transient_lifetime', array( __CLASS__, 'cache_lifetime' ) );
		$feed = fetch_feed( $url );
		remove_filter( 'wp_feed_cache_transient_lifetime', array( __CLASS__, 'cache_lifetime' ) );

		if ( is_wp_error( $feed ) ) {
			return new \WP_Error( 'powerpush_fetch_failed', sprintf(
				/* translators: %s: underlying error message */
				__( 'Could not read the podcast feed: %s', 'powerpush' ),
				$feed->get_error_message()
			) );
		}

		$total_items = (int) $feed->get_item_quantity( 0 );
		$max_items   = $limit > 0 ? $limit : $total_items;
		$raw_items   = $feed->get_items( 0, $max_items );

		$podcast_artwork = self::get_feed_image( $feed );

		$items = array();
		foreach ( $raw_items as $item ) {
			$items[] = self::normalize_item( $item, $podcast_artwork );
		}

		$extras = self::parse_channel_extras( $url );

		$feed_info = array(
			'title'           => $feed->get_title() ? $feed->get_title() : '',
			'description'     => $feed->get_description() ? $feed->get_description() : '',
			'image'           => $podcast_artwork,
			'item_count'      => $total_items,
			'subscribe_links' => $extras['subscribe_links'],
			'funding_links'   => $extras['funding_links'],
		);

		return array(
			'feed'  => $feed_info,
			'items' => $items,
		);
	}

	/**
	 * Short cache lifetime for feed fetches so Preview/Sync reflect recent
	 * changes without hammering the source feed on every click.
	 *
	 * @return int
	 */
	public static function cache_lifetime() {
		return 5 * MINUTE_IN_SECONDS;
	}

	/**
	 * Determine the channel-level (podcast) artwork URL.
	 *
	 * @param \SimplePie $feed SimplePie feed object.
	 * @return string
	 */
	private static function get_feed_image( $feed ) {
		$itunes_image = self::first_feed_tag_attribs( $feed, self::NS_ITUNES, 'image' );
		$href         = self::attrib_value( $itunes_image, 'href' );
		if ( ! empty( $href ) ) {
			return $href;
		}

		$image_url = $feed->get_image_url();
		return $image_url ? $image_url : '';
	}

	/**
	 * Parse channel-level "extras" that live outside what SimplePie's own
	 * get_feed_tags() reliably surfaced in testing: RawVoice subscribe
	 * links and Podcasting 2.0 funding links. Both are channel-wide
	 * (podcast-wide), not per-episode.
	 *
	 * Parsed via a small standalone fetch + SimpleXML rather than through
	 * the already-fetched SimplePie object — SimplePie's channel-tag
	 * lookup did not reliably find rawvoice:subscribe even though it's a
	 * well-formed direct child of <channel>, so PHP's built-in,
	 * namespace-aware SimpleXML is used instead for both. One fetch is
	 * shared between the two rather than issuing it twice, and the result
	 * is cached briefly since it's a second HTTP request against the same
	 * feed URL.
	 *
	 * @param string $url Feed URL.
	 * @return array {
	 *     @type array $subscribe_links List of ['type' => attribute name, 'url' => value].
	 *     @type array $funding_links   List of ['url' => string, 'label' => string].
	 * }
	 */
	private static function parse_channel_extras( $url ) {
		$cache_key = 'powerpush_extras_' . md5( $url );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$extras = array(
			'subscribe_links' => array(),
			'funding_links'   => array(),
		);

		$response = wp_safe_remote_get( $url, array( 'timeout' => 15 ) ); // Refuses private network addresses, like fetch_feed().
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$body = wp_remote_retrieve_body( $response );
			if ( ! empty( $body ) ) {
				$previous_setting = libxml_use_internal_errors( true );
				$xml               = simplexml_load_string( $body, 'SimpleXMLElement', LIBXML_NONET );
				libxml_use_internal_errors( $previous_setting );

				if ( false !== $xml && isset( $xml->channel ) ) {
					$extras['subscribe_links'] = self::extract_subscribe_links( $xml->channel );
					$extras['funding_links']   = self::extract_funding_links( $xml->channel );
				}
			}
		}

		set_transient( $cache_key, $extras, 5 * MINUTE_IN_SECONDS );

		return $extras;
	}

	/**
	 * Extract RawVoice subscribe links from an already-parsed <channel> node.
	 *
	 * Unlike most namespaced tags, RawVoice puts one platform link per
	 * *attribute* on a single element rather than one child element per
	 * platform, e.g.:
	 *   <rawvoice:subscribe feed="..." itunes="..." spotify="..." email="..." />
	 *
	 * @param \SimpleXMLElement $channel Parsed <channel> node.
	 * @return array List of ['type' => attribute name, 'url' => value].
	 */
	private static function extract_subscribe_links( $channel ) {
		$links = array();

		foreach ( self::NS_RAWVOICE_VARIANTS as $ns ) {
			$rawvoice_children = $channel->children( $ns );

			foreach ( $rawvoice_children->subscribe as $subscribe_node ) {
				foreach ( $subscribe_node->attributes() as $name => $value ) {
					$value = trim( (string) $value );
					if ( '' === $value ) {
						continue;
					}
					$links[] = array(
						'type' => strtolower( (string) $name ),
						'url'  => $value,
					);
				}
				break; // Only the first <rawvoice:subscribe> element.
			}

			if ( ! empty( $links ) ) {
				break;
			}
		}

		return $links;
	}

	/**
	 * Extract Podcasting 2.0 <podcast:funding> links from an already-parsed
	 * <channel> node. A feed may include more than one; each carries its
	 * own display label as the element's text content, e.g.:
	 *   <podcast:funding url="https://buymeacoffee.com/mikedell">Buy Mike A Coffee</podcast:funding>
	 *
	 * @param \SimpleXMLElement $channel Parsed <channel> node.
	 * @return array List of ['url' => string, 'label' => string].
	 */
	private static function extract_funding_links( $channel ) {
		$links = array();

		$podcast_children = $channel->children( self::NS_PODCAST );

		foreach ( $podcast_children->funding as $funding_node ) {
			$url_attr = $funding_node->attributes()['url'] ?? null;
			$url      = $url_attr ? trim( (string) $url_attr ) : '';
			if ( empty( $url ) ) {
				continue;
			}
			$links[] = array(
				'url'   => $url,
				'label' => trim( (string) $funding_node ),
			);
		}

		return $links;
	}

	/**
	 * Normalize a single SimplePie item into a plain array with everything
	 * PowerPush needs to store.
	 *
	 * @param \SimplePie_Item $item            SimplePie item.
	 * @param string          $podcast_artwork Channel-level artwork fallback.
	 * @return array
	 */
	private static function normalize_item( $item, $podcast_artwork ) {
		// Raw <guid> only — deliberately NOT defaulted to the permalink here.
		// Sync::generate_uid() applies the spec's fallback order (enclosure
		// URL, then permalink, then title+pubdate) when this is empty, and
		// needs to know whether a real GUID was present.
		$guid_tag = self::first_tag_data( $item, '', 'guid' );
		$guid     = $guid_tag ? trim( $guid_tag ) : '';
		$link     = $item->get_permalink() ? $item->get_permalink() : '';

		$title = $item->get_title() ? $item->get_title() : '';

		// Pulled as a Unix timestamp (timezone-agnostic) rather than via
		// SimplePie's own get_date( 'Y-m-d H:i:s' ), which formats using
		// PHP's server default timezone — not WordPress's configured site
		// timezone — and would silently produce the wrong wall-clock time
		// (and potentially the wrong calendar day) whenever those differ.
		// This value is always GMT; Sync::process_item() converts it to
		// the site's local time via get_date_from_gmt() when saving.
		$pubdate_timestamp = $item->get_date( 'U' );
		if ( empty( $pubdate_timestamp ) ) {
			$pubdate_timestamp = time();
		}
		$pubdate = gmdate( 'Y-m-d H:i:s', $pubdate_timestamp );

		// Description: content:encoded > SimplePie description > itunes:summary.
		$content_encoded = self::first_tag_data( $item, self::NS_CONTENT, 'encoded' );
		$description     = $content_encoded;
		if ( empty( $description ) ) {
			$description = $item->get_description() ? $item->get_description() : '';
		}
		if ( empty( $description ) ) {
			$description = self::first_tag_data( $item, self::NS_ITUNES, 'summary' );
		}

		// Main enclosure.
		$enclosure        = $item->get_enclosure();
		$enclosure_url    = '';
		$enclosure_type   = '';
		$enclosure_length = '';
		$enclosure_thumb  = '';
		if ( $enclosure ) {
			$enclosure_url    = $enclosure->get_link() ? $enclosure->get_link() : '';
			$enclosure_type   = $enclosure->get_type() ? $enclosure->get_type() : '';
			$enclosure_length = $enclosure->get_length() ? $enclosure->get_length() : '';
			$enclosure_thumb  = $enclosure->get_thumbnail() ? $enclosure->get_thumbnail() : '';
		}

		// Episode artwork: itunes:image on the item, else enclosure thumbnail, else podcast artwork.
		$itunes_item_image = self::first_tag_attribs( $item, self::NS_ITUNES, 'image' );
		$episode_artwork   = self::attrib_value( $itunes_item_image, 'href' );
		if ( empty( $episode_artwork ) ) {
			$episode_artwork = $enclosure_thumb;
		}

		$episode_number = self::first_tag_data( $item, self::NS_ITUNES, 'episode' );
		$season_number  = self::first_tag_data( $item, self::NS_ITUNES, 'season' );
		$episode_type   = self::first_tag_data( $item, self::NS_ITUNES, 'episodetype' );
		$duration       = self::first_tag_data( $item, self::NS_ITUNES, 'duration' );
		$explicit       = self::first_tag_data( $item, self::NS_ITUNES, 'explicit' );

		$transcripts   = self::parse_transcripts( $item );
		$chapters_url  = self::parse_chapters_url( $item );
		$alt_enclosures = self::parse_alternate_enclosures( $item );

		return array(
			'guid'            => $guid,
			'link'            => $link,
			'title'           => $title,
			'pubdate'         => $pubdate,
			'description'     => $description,
			'enclosure_url'   => $enclosure_url,
			'enclosure_type'  => $enclosure_type,
			'enclosure_length' => $enclosure_length,
			'episode_artwork' => $episode_artwork,
			'podcast_artwork' => $podcast_artwork,
			'episode_number'  => $episode_number,
			'season_number'   => $season_number,
			'episode_type'    => $episode_type,
			'duration'        => $duration,
			'explicit'        => $explicit,
			'transcripts'     => $transcripts,
			'chapters_url'    => $chapters_url,
			'alt_enclosures'  => $alt_enclosures,
			'powerpress'      => self::parse_powerpress_fields( $item ),
		);
	}

	/**
	 * Parse podcast:transcript elements (there can be several, one per format).
	 *
	 * @param \SimplePie_Item $item SimplePie item.
	 * @return array List of ['url','type','language','rel'].
	 */
	private static function parse_transcripts( $item ) {
		$transcripts = array();
		$raw         = $item->get_item_tags( self::NS_PODCAST, 'transcript' );
		if ( empty( $raw ) || ! is_array( $raw ) ) {
			return $transcripts;
		}

		foreach ( $raw as $tag ) {
			$url = self::attrib_value( $tag, 'url' );
			if ( empty( $url ) ) {
				continue;
			}
			$transcripts[] = array(
				'url'      => $url,
				'type'     => self::attrib_value( $tag, 'type' ),
				'language' => self::attrib_value( $tag, 'language' ),
				'rel'      => self::attrib_value( $tag, 'rel' ),
			);
		}

		return $transcripts;
	}

	/**
	 * Parse the podcast:chapters element (only one expected per item).
	 *
	 * @param \SimplePie_Item $item SimplePie item.
	 * @return string
	 */
	private static function parse_chapters_url( $item ) {
		$raw = $item->get_item_tags( self::NS_PODCAST, 'chapters' );
		if ( empty( $raw ) || ! is_array( $raw ) ) {
			return '';
		}
		return self::attrib_value( $raw[0], 'url' );
	}

	/**
	 * Parse podcast:alternateEnclosure elements, each of which wraps one or
	 * more podcast:source children carrying the actual URI. This is how
	 * Podcasting 2.0 feeds usually advertise an HLS (.m3u8) stream.
	 *
	 * @param \SimplePie_Item $item SimplePie item.
	 * @return array List of ['url','type','codecs','default','title'].
	 */
	private static function parse_alternate_enclosures( $item ) {
		$alternates = array();
		$raw        = $item->get_item_tags( self::NS_PODCAST, 'alternateEnclosure' );
		if ( empty( $raw ) || ! is_array( $raw ) ) {
			return $alternates;
		}

		foreach ( $raw as $alt ) {
			$type    = self::attrib_value( $alt, 'type' );
			$codecs  = self::attrib_value( $alt, 'codecs' );
			$default = strtolower( (string) self::attrib_value( $alt, 'default' ) ) === 'true';
			$title   = self::attrib_value( $alt, 'title' );

			$sources = array();
			if ( ! empty( $alt['child'][ self::NS_PODCAST ]['source'] ) ) {
				foreach ( $alt['child'][ self::NS_PODCAST ]['source'] as $source ) {
					$uri = self::attrib_value( $source, 'uri' );
					if ( empty( $uri ) ) {
						continue;
					}
					$sources[] = array(
						'uri'  => $uri,
						'type' => self::attrib_value( $source, 'contentType' ),
					);
				}
			}

			if ( empty( $sources ) ) {
				continue;
			}

			foreach ( $sources as $source ) {
				$resolved_type = ! empty( $source['type'] ) ? $source['type'] : $type;
				if ( empty( $resolved_type ) ) {
					// Some feeds omit type on both <podcast:alternateEnclosure>
					// and <podcast:source> (e.g. a plain MP4 alternate) —
					// fall back to sniffing the file extension so the
					// renderer can still recognize it as playable video.
					$resolved_type = self::infer_type_from_url( $source['uri'] );
				}

				$alternates[] = array(
					'url'     => $source['uri'],
					'type'    => $resolved_type,
					'codecs'  => $codecs,
					'default' => $default,
					'title'   => $title,
				);
			}
		}

		return $alternates;
	}

	/**
	 * Extra detail only the PowerPress integration needs: alternates with
	 * every attribute and their sources still grouped (the player's own
	 * list above is flattened), and the episode type.
	 *
	 * Kept separate, and out of Sync::compute_hash(), so adding it doesn't
	 * mark every already-imported episode as changed.
	 *
	 * @param \SimplePie_Item $item SimplePie item.
	 * @return array ['episode_type' => string, 'alternates' => array].
	 */
	private static function parse_powerpress_fields( $item ) {
		$alternates = array();
		$raw        = $item->get_item_tags( self::NS_PODCAST, 'alternateEnclosure' );

		foreach ( is_array( $raw ) ? $raw : array() as $alt ) {
			$sources  = array();
			$children = isset( $alt['child'][ self::NS_PODCAST ]['source'] ) ? $alt['child'][ self::NS_PODCAST ]['source'] : array();
			foreach ( $children as $source ) {
				$uri = self::attrib_value( $source, 'uri' );
				if ( empty( $uri ) ) {
					continue;
				}
				$source_type = self::attrib_value( $source, 'contentType' );
				$sources[]   = array(
					'uri'  => $uri,
					'type' => $source_type ? $source_type : self::infer_type_from_url( $uri ),
				);
			}

			if ( empty( $sources ) ) {
				continue;
			}

			$type      = self::attrib_value( $alt, 'type' );
			$alternate = array(
				'type'    => $type ? $type : $sources[0]['type'],
				'default' => 'true' === strtolower( (string) self::attrib_value( $alt, 'default' ) ),
				'sources' => $sources,
			);
			foreach ( array( 'length', 'bitrate', 'height', 'title', 'lang', 'rel', 'codecs' ) as $name ) {
				$alternate[ $name ] = (string) self::attrib_value( $alt, $name );
			}
			$alternates[] = $alternate;
		}

		return array(
			'episode_type' => strtolower( trim( (string) self::first_tag_data( $item, self::NS_ITUNES, 'episodeType' ) ) ),
			'alternates'   => $alternates,
		);
	}

	/**
	 * Best-effort MIME type guess from a URL's file extension, used only
	 * when a feed omits the type on an alternate enclosure/source.
	 *
	 * @param string $url URL to inspect.
	 * @return string MIME type, or '' if the extension isn't recognized.
	 */
	private static function infer_type_from_url( $url ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		$ext  = $path ? strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) : '';

		$map = array(
			'mp4'  => 'video/mp4',
			'm4v'  => 'video/mp4',
			'mov'  => 'video/quicktime',
			'webm' => 'video/webm',
			'm3u8' => 'application/vnd.apple.mpegurl',
			'mp3'  => 'audio/mpeg',
			'm4a'  => 'audio/mp4',
		);

		return isset( $map[ $ext ] ) ? $map[ $ext ] : '';
	}

	/**
	 * Get the text content of the first matching item-level tag in a namespace.
	 *
	 * @param \SimplePie_Item $item Item.
	 * @param string          $ns   Namespace URI ('' for none).
	 * @param string          $tag  Tag name.
	 * @return string
	 */
	private static function first_tag_data( $item, $ns, $tag ) {
		$raw = $item->get_item_tags( $ns, $tag );
		if ( empty( $raw ) || ! is_array( $raw ) || empty( $raw[0]['data'] ) ) {
			return '';
		}
		return trim( $raw[0]['data'] );
	}

	/**
	 * Get the attribs array of the first matching item-level tag.
	 *
	 * @param \SimplePie_Item $item Item.
	 * @param string          $ns   Namespace URI.
	 * @param string          $tag  Tag name.
	 * @return array|null SimplePie "tag" structure (has an 'attribs' key), or null.
	 */
	private static function first_tag_attribs( $item, $ns, $tag ) {
		$raw = $item->get_item_tags( $ns, $tag );
		if ( empty( $raw ) || ! is_array( $raw ) ) {
			return null;
		}
		return $raw[0];
	}

	/**
	 * Get the attribs array of the first matching channel-level tag.
	 *
	 * @param \SimplePie $feed SimplePie feed.
	 * @param string     $ns   Namespace URI.
	 * @param string     $tag  Tag name.
	 * @return array|null
	 */
	private static function first_feed_tag_attribs( $feed, $ns, $tag ) {
		$raw = $feed->get_feed_tags( $ns, $tag );
		if ( empty( $raw ) || ! is_array( $raw ) ) {
			return null;
		}
		return $raw[0];
	}

	/**
	 * Read a named attribute off a SimplePie tag structure, case-insensitively
	 * and regardless of which (possibly empty) attribute namespace it lives in.
	 *
	 * @param array|null $tag  SimplePie tag structure (has an 'attribs' key), or null.
	 * @param string     $name Attribute name to look up.
	 * @return string
	 */
	private static function attrib_value( $tag, $name ) {
		if ( empty( $tag ) || empty( $tag['attribs'] ) || ! is_array( $tag['attribs'] ) ) {
			return '';
		}

		$name = strtolower( $name );
		foreach ( $tag['attribs'] as $attrs ) {
			if ( ! is_array( $attrs ) ) {
				continue;
			}
			foreach ( $attrs as $key => $value ) {
				if ( strtolower( $key ) === $name ) {
					return trim( (string) $value );
				}
			}
		}

		return '';
	}
}
