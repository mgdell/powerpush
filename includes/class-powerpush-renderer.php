<?php
/**
 * Front-end rendering: the [powerpush_episode] shortcode and the conditional
 * enqueueing of its CSS/JS (including hls.js, which is only loaded on pages
 * that actually contain an HLS stream).
 *
 * Design note: the shortcode renders the "player card" (artwork, title,
 * audio/video player(s), transcript & chapter links). It intentionally does
 * NOT re-render the show notes text, because Sync::build_content() already
 * places the show notes immediately below the shortcode in the post's own
 * content — rendering them again here would duplicate them on the page.
 *
 * @package PowerPush
 */

namespace PowerPush;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Renderer {

	/**
	 * Version of the bundled, unmodified copy of hls.js. Its URL can be
	 * changed with the powerpush_hls_js_src filter.
	 */
	const HLS_JS_VERSION = '1.5.17';

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_shortcode( 'powerpush_episode', array( __CLASS__, 'render_shortcode' ) );
		add_shortcode( 'pod2wp_episode', array( __CLASS__, 'render_shortcode' ) ); // Old name, still in existing posts.
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_assets' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_lock_meta_box' ) );
		add_action( 'save_post', array( __CLASS__, 'save_lock_meta_box' ), 10, 2 );
	}

	/**
	 * Conditionally enqueue front-end CSS/JS.
	 *
	 * Checks every post in the current main query, not just a single
	 * queried object — otherwise blog index/archive views that render full
	 * post content (rather than excerpts) would show the shortcode's markup
	 * completely unstyled, since is_singular() is false there. Only pulls
	 * in hls.js when at least one visible episode has an HLS alternate
	 * enclosure.
	 */
	public static function maybe_enqueue_assets() {
		global $wp_query;

		if ( is_admin() || empty( $wp_query->posts ) ) {
			return;
		}

		$needs_assets = false;
		$needs_hls    = false;

		foreach ( $wp_query->posts as $queried_post ) {
			if ( ! has_shortcode( $queried_post->post_content, 'powerpush_episode' ) && ! has_shortcode( $queried_post->post_content, 'pod2wp_episode' ) ) {
				continue;
			}
			$needs_assets = true;
			if ( ! empty( self::resolve_video( $queried_post->ID )['hls_url'] ) ) {
				$needs_hls = true;
				break;
			}
		}

		if ( ! $needs_assets ) {
			return;
		}

		wp_enqueue_style(
			'powerpush-frontend',
			POWERPUSH_PLUGIN_URL . 'assets/css/frontend.css',
			array(),
			POWERPUSH_VERSION
		);

		$script_deps = array();

		if ( $needs_hls ) {
			$hls_src = apply_filters( 'powerpush_hls_js_src', POWERPUSH_PLUGIN_URL . 'assets/js/vendor/hls.min.js' );
			$hls_src = apply_filters_deprecated( 'pod2wp_hls_js_src', array( $hls_src ), '0.9.0', 'powerpush_hls_js_src' );

			wp_register_script( 'powerpush-hls-js', $hls_src, array(), self::HLS_JS_VERSION, true );
			wp_enqueue_script( 'powerpush-hls-js' );

			$script_deps[] = 'powerpush-hls-js';
		}

		wp_register_script(
			'powerpush-frontend',
			POWERPUSH_PLUGIN_URL . 'assets/js/frontend.js',
			$script_deps,
			POWERPUSH_VERSION,
			true
		);
		wp_enqueue_script( 'powerpush-frontend' );
	}

	/**
	 * Resolve which video sources a post can play.
	 *
	 * HLS is preferred whenever the feed offers it, since it adapts to the
	 * viewer's connection. A direct source (the main enclosure if it's
	 * video, or a non-HLS `video/*` alternate enclosure) is then the
	 * fallback: hls.js fetches the stream itself, which fails on hosts that
	 * don't send CORS headers, while a plain <video src> always works.
	 *
	 * @param int $post_id Post ID.
	 * @return array {
	 *     @type array|null $direct  ['url','type'] for a directly playable video, or null.
	 *     @type string     $hls_url HLS (.m3u8) URL, or '' if none.
	 * }
	 */
	private static function resolve_video( $post_id ) {
		$enclosure_url  = get_post_meta( $post_id, Sync::META_ENCLOSURE_URL, true );
		$enclosure_type = get_post_meta( $post_id, Sync::META_ENCLOSURE_TYPE, true );
		$alt_enclosures = get_post_meta( $post_id, Sync::META_ALT_ENCLOSURES, true );
		$alt_enclosures = is_array( $alt_enclosures ) ? $alt_enclosures : array();

		$direct  = null;
		$hls_url = '';

		if ( 0 === strpos( (string) $enclosure_type, 'video/' ) && ! self::is_hls( $enclosure_type, $enclosure_url ) ) {
			$direct = array( 'url' => $enclosure_url, 'type' => $enclosure_type );
		}

		foreach ( $alt_enclosures as $alt ) {
			$type = isset( $alt['type'] ) ? $alt['type'] : '';
			$url  = isset( $alt['url'] ) ? $alt['url'] : '';

			if ( self::is_hls( $type, $url ) ) {
				if ( ! $hls_url ) {
					$hls_url = $url;
				}
				continue;
			}

			if ( ! $direct && 0 === strpos( (string) $type, 'video/' ) ) {
				$direct = array( 'url' => $url, 'type' => $type );
			}
		}

		return array(
			'direct'  => $direct,
			'hls_url' => $hls_url,
		);
	}

	/**
	 * Heuristic for detecting an HLS stream from its MIME type and/or URL.
	 *
	 * @param string $type MIME type.
	 * @param string $url  URL.
	 * @return bool
	 */
	private static function is_hls( $type, $url ) {
		$type = strtolower( (string) $type );
		$url  = strtolower( (string) $url );

		if ( false !== strpos( $type, 'mpegurl' ) ) {
			return true;
		}

		return '.m3u8' === substr( $url, -5 );
	}

	/**
	 * Render the [powerpush_episode] shortcode.
	 *
	 * @param array $atts Shortcode attributes ('id' optional).
	 * @return string
	 */
	public static function render_shortcode( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'powerpush_episode' );

		$post_id = $atts['id'] ? (int) $atts['id'] : get_the_ID();
		if ( ! $post_id ) {
			return '';
		}

		// In a feed, PowerPress supplies the media itself; the player card
		// would only add its buttons and links to the episode's show notes.
		if ( is_feed() && PowerPress::is_fed( $post_id ) ) {
			return '';
		}

		if ( ! self::can_show( $post_id ) ) {
			return '';
		}

		$is_managed = '1' === get_post_meta( $post_id, Sync::META_MANAGED, true );
		if ( ! $is_managed ) {
			if ( current_user_can( 'manage_options' ) ) {
				return '<p class="powerpush-notice">' . esc_html__( 'PowerPush: this post has no imported episode data.', 'powerpush' ) . '</p>';
			}
			return '';
		}

		$title           = get_the_title( $post_id );
		$episode_art     = get_post_meta( $post_id, Sync::META_EPISODE_ART, true );
		$podcast_art     = get_post_meta( $post_id, Sync::META_PODCAST_ART, true );
		$artwork         = $episode_art ? $episode_art : $podcast_art;
		$enclosure_url   = get_post_meta( $post_id, Sync::META_ENCLOSURE_URL, true );
		$enclosure_type  = get_post_meta( $post_id, Sync::META_ENCLOSURE_TYPE, true );
		$duration        = get_post_meta( $post_id, Sync::META_DURATION, true );

		// Global on/off switches for the podcast:/rawvoice: namespace
		// features below (Admin settings page). They only gate what's
		// displayed here — Sync always parses and stores this data for
		// every show regardless, so flipping a switch back on later works
		// immediately without a resync.
		$display = Admin::get_display_options();

		$chapters_url = $display['chapters'] ? get_post_meta( $post_id, Sync::META_CHAPTERS_URL, true ) : '';

		$transcripts = array();
		if ( $display['transcripts'] ) {
			$transcripts = get_post_meta( $post_id, Sync::META_TRANSCRIPTS, true );
			$transcripts = is_array( $transcripts ) ? $transcripts : array();
		}

		// Podcast-level (not per-episode), refreshed on every sync — see
		// Sync::save_subscribe_links() / Sync::save_funding_links(). Scoped
		// to whichever show this post belongs to; posts synced before
		// multi-show support existed get their show ID backfilled on their
		// next sync (see Sync::process_item()), so until then these are
		// simply empty for such posts rather than guessing which show.
		$show_id         = get_post_meta( $post_id, Sync::META_SHOW_ID, true );
		$subscribe_links = ( $display['subscribe'] && $show_id ) ? Sync::get_subscribe_links( $show_id ) : array();
		$funding_links   = ( $display['funding'] && $show_id ) ? Sync::get_funding_links( $show_id ) : array();

		$video      = self::resolve_video( $post_id );
		$direct     = $video['direct'];
		$hls_url    = $video['hls_url'];
		$is_audio   = 0 === strpos( (string) $enclosure_type, 'audio/' );
		$has_audio  = $is_audio && ! empty( $enclosure_url );
		$has_video  = ! empty( $direct ) || ! empty( $hls_url );
		$video_src  = $direct ? $direct['url'] : '';
		$video_type = $direct ? $direct['type'] : '';

		// When both a raw audio track and a video source exist, reuse ONE
		// <video> element for both views instead of two separate media
		// elements: the "Listen to Audio" tab just visually collapses the
		// video frame via CSS (see frontend.js/frontend.css), so playback
		// never stops or restarts when switching — impossible to get out
		// of sync since it's literally the same element the whole time.
		$shared_player = $has_audio && $has_video;

		$uid = 'powerpush-episode-' . $post_id . '-' . wp_unique_id();

		ob_start();
		?>
		<div class="powerpush-episode" id="<?php echo esc_attr( $uid ); ?>">
			<?php if ( $artwork ) : ?>
				<div class="powerpush-episode__art">
					<img src="<?php echo esc_url( $artwork ); ?>" alt="<?php echo esc_attr( $title ); ?>" loading="lazy" />
				</div>
			<?php endif; ?>

			<div class="powerpush-episode__body">
				<h3 class="powerpush-episode__title"><?php echo esc_html( $title ); ?></h3>

				<?php if ( $duration ) : ?>
					<p class="powerpush-episode__duration"><?php echo esc_html( self::format_duration( $duration ) ); ?></p>
				<?php endif; ?>

				<?php if ( $has_audio && $has_video ) : ?>
					<div class="powerpush-episode__tabs" role="tablist">
						<button type="button" class="powerpush-episode__tab is-active" data-powerpush-tab="video" role="tab" aria-selected="true">
							<?php esc_html_e( 'Watch Video', 'powerpush' ); ?>
						</button>
						<button type="button" class="powerpush-episode__tab" data-powerpush-tab="audio" role="tab" aria-selected="false">
							<?php esc_html_e( 'Listen to Audio', 'powerpush' ); ?>
						</button>
					</div>
				<?php endif; ?>

				<?php if ( $has_video ) : ?>
					<div class="powerpush-episode__panel" data-powerpush-panel="video" <?php echo $shared_player ? 'data-powerpush-shared="1"' : ''; ?>>
						<?php if ( $hls_url ) : ?>
							<video class="powerpush-episode__video" controls preload="none" data-hls-src="<?php echo esc_url( $hls_url ); ?>"
								<?php if ( $video_src ) : ?>data-fallback-src="<?php echo esc_url( $video_src ); ?>"<?php endif; ?>
								<?php if ( $artwork ) : ?>poster="<?php echo esc_url( $artwork ); ?>"<?php endif; ?>>
							</video>
						<?php else : ?>
							<video class="powerpush-episode__video" controls preload="none"
								<?php if ( $artwork ) : ?>poster="<?php echo esc_url( $artwork ); ?>"<?php endif; ?>>
								<source src="<?php echo esc_url( $video_src ); ?>" type="<?php echo esc_attr( $video_type ); ?>" />
							</video>
						<?php endif; ?>

						<?php if ( $shared_player ) : ?>
							<?php
							/*
							 * "Listen to Audio" mode for the shared player: native
							 * <video controls> don't render a usable button set when
							 * squished down small (confirmed in testing — the play
							 * button itself disappeared), so instead the video is
							 * hidden off-screen (still playing) and this small custom
							 * bar drives it via JS. See frontend.js initAudioUI().
							 */
							?>
							<div class="powerpush-episode__audio-ui">
								<button type="button" class="powerpush-episode__audio-play" aria-label="<?php esc_attr_e( 'Play', 'powerpush' ); ?>"><svg viewBox="0 0 16 16" width="16" height="16" fill="currentColor" aria-hidden="true"><path d="M4.5 2.5v11l9-5.5z"/></svg></button>
								<div class="powerpush-episode__audio-progress">
									<div class="powerpush-episode__audio-progress-fill"></div>
								</div>
								<span class="powerpush-episode__audio-time">0:00</span>
							</div>
						<?php endif; ?>
					</div>
				<?php endif; ?>

				<?php if ( $has_audio && ! $shared_player ) : ?>
					<div class="powerpush-episode__panel" data-powerpush-panel="audio">
						<audio class="powerpush-episode__audio" controls preload="none">
							<source src="<?php echo esc_url( $enclosure_url ); ?>" type="<?php echo esc_attr( $enclosure_type ); ?>" />
						</audio>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $transcripts ) || $chapters_url ) : ?>
					<ul class="powerpush-episode__links">
						<?php foreach ( $transcripts as $t ) : ?>
							<?php if ( empty( $t['url'] ) ) { continue; } ?>
							<li>
								<a href="<?php echo esc_url( $t['url'] ); ?>" target="_blank" rel="noopener noreferrer">
									<?php echo esc_html( self::transcript_label( $t ) ); ?>
								</a>
							</li>
						<?php endforeach; ?>
						<?php if ( $chapters_url ) : ?>
							<li>
								<a href="<?php echo esc_url( $chapters_url ); ?>" target="_blank" rel="noopener noreferrer">
									<?php esc_html_e( 'Chapters', 'powerpush' ); ?>
								</a>
							</li>
						<?php endif; ?>
					</ul>
				<?php endif; ?>

				<?php if ( ! empty( $subscribe_links ) ) : ?>
					<div class="powerpush-episode__subscribe">
						<span class="powerpush-episode__subscribe-label"><?php esc_html_e( 'Subscribe:', 'powerpush' ); ?></span>
						<ul class="powerpush-episode__links">
							<?php foreach ( $subscribe_links as $link ) : ?>
								<?php if ( empty( $link['url'] ) ) { continue; } ?>
								<li>
									<a href="<?php echo esc_url( $link['url'] ); ?>" target="_blank" rel="noopener noreferrer">
										<?php echo esc_html( self::subscribe_label( $link['type'] ) ); ?>
									</a>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $funding_links ) ) : ?>
					<div class="powerpush-episode__funding">
						<?php foreach ( $funding_links as $link ) : ?>
							<?php if ( empty( $link['url'] ) ) { continue; } ?>
							<a class="powerpush-episode__funding-link" href="<?php echo esc_url( $link['url'] ); ?>" target="_blank" rel="noopener noreferrer">
								<?php echo esc_html( ! empty( $link['label'] ) ? $link['label'] : __( 'Support the Show', 'powerpush' ) ); ?>
							</a>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Build a readable label for a transcript link, e.g. "Transcript (VTT)".
	 *
	 * @param array $transcript Transcript entry ['url','type','language','rel'].
	 * @return string
	 */
	private static function transcript_label( $transcript ) {
		$type = '';
		if ( ! empty( $transcript['type'] ) ) {
			if ( false !== strpos( $transcript['type'], 'vtt' ) ) {
				$type = 'VTT';
			} elseif ( false !== strpos( $transcript['type'], 'srt' ) ) {
				$type = 'SRT';
			} elseif ( false !== strpos( $transcript['type'], 'json' ) ) {
				$type = 'JSON';
			} elseif ( false !== strpos( $transcript['type'], 'html' ) ) {
				$type = 'HTML';
			} elseif ( false !== strpos( $transcript['type'], 'text' ) ) {
				$type = 'Text';
			}
		}

		if ( $type ) {
			/* translators: %s: transcript format, e.g. VTT */
			return sprintf( __( 'Transcript (%s)', 'powerpush' ), $type );
		}

		return __( 'Transcript', 'powerpush' );
	}

	/**
	 * Whether the current visitor may see an episode embedded with
	 * [powerpush_episode id="..."]. Without this, embedding a draft, private
	 * or password-protected episode would reveal its title and media.
	 *
	 * @param int $post_id Episode post ID.
	 * @return bool
	 */
	private static function can_show( $post_id ) {
		if ( (int) get_the_ID() === $post_id ) {
			return true; // The episode's own page: WordPress has already decided.
		}

		if ( is_post_publicly_viewable( $post_id ) ) {
			return ! post_password_required( $post_id );
		}

		return current_user_can( 'read_post', $post_id );
	}

	/**
	 * Human-readable label for a RawVoice subscribe-link attribute name.
	 * Falls back to a title-cased version of the attribute for platforms
	 * this list doesn't know about, rather than showing nothing.
	 *
	 * @param string $type Attribute name, e.g. 'itunes', 'feed', 'spotify'.
	 * @return string
	 */
	private static function subscribe_label( $type ) {
		$labels = array(
			'feed'        => __( 'RSS', 'powerpush' ),
			'rss'         => __( 'RSS', 'powerpush' ),
			'itunes'      => __( 'Apple Podcasts', 'powerpush' ),
			'google'      => __( 'Google Podcasts', 'powerpush' ),
			'googleplay'  => __( 'Google Podcasts', 'powerpush' ),
			'spotify'     => __( 'Spotify', 'powerpush' ),
			'stitcher'    => __( 'Stitcher', 'powerpush' ),
			'android'     => __( 'Android', 'powerpush' ),
			'email'       => __( 'Email', 'powerpush' ),
			'deezer'      => __( 'Deezer', 'powerpush' ),
			'iheartradio' => __( 'iHeartRadio', 'powerpush' ),
			'pcindex'     => __( 'Podcast Index', 'powerpush' ),
			'tunein'      => __( 'TuneIn', 'powerpush' ),
			'youtube'     => __( 'YouTube', 'powerpush' ),
			'amazon'      => __( 'Amazon Music', 'powerpush' ),
			'pocketcasts' => __( 'Pocket Casts', 'powerpush' ),
			'overcast'    => __( 'Overcast', 'powerpush' ),
		);

		$key = strtolower( (string) $type );
		if ( isset( $labels[ $key ] ) ) {
			return $labels[ $key ];
		}

		return ucwords( str_replace( array( '-', '_' ), ' ', $key ) );
	}

	/**
	 * Format an iTunes-style duration (seconds, or HH:MM:SS / MM:SS) for display.
	 *
	 * @param string $duration Raw duration value.
	 * @return string
	 */
	private static function format_duration( $duration ) {
		if ( preg_match( '/^\d+$/', trim( $duration ) ) ) {
			$seconds = (int) $duration;
			$h       = floor( $seconds / 3600 );
			$m       = floor( ( $seconds % 3600 ) / 60 );
			$s       = $seconds % 60;
			return $h > 0
				? sprintf( '%d:%02d:%02d', $h, $m, $s )
				: sprintf( '%d:%02d', $m, $s );
		}

		return $duration;
	}

	/**
	 * Add the "PowerPush" meta box (sync-lock checkbox + read-only source info)
	 * to imported episode edit screens only.
	 */
	public static function add_lock_meta_box() {
		foreach ( Admin::get_managed_post_types() as $screen ) {
			add_meta_box(
				'powerpush-sync',
				__( 'PowerPush', 'powerpush' ),
				array( __CLASS__, 'render_lock_meta_box' ),
				$screen,
				'side',
				'default'
			);
		}
	}

	/**
	 * Render the meta box. Only shows meaningful content for posts that
	 * PowerPush actually imported; otherwise explains it's not managed.
	 *
	 * @param \WP_Post $post Current post.
	 */
	public static function render_lock_meta_box( $post ) {
		$is_managed = '1' === get_post_meta( $post->ID, Sync::META_MANAGED, true );

		wp_nonce_field( 'powerpush_save_lock', 'powerpush_lock_nonce' );

		if ( ! $is_managed ) {
			echo '<p>' . esc_html__( 'This post was not imported by PowerPush.', 'powerpush' ) . '</p>';
			return;
		}

		$locked        = '1' === get_post_meta( $post->ID, Sync::META_LOCKED, true );
		$guid          = get_post_meta( $post->ID, Sync::META_GUID, true );
		$enclosure_url = get_post_meta( $post->ID, Sync::META_ENCLOSURE_URL, true );
		?>
		<p>
			<label>
				<input type="checkbox" name="powerpush_sync_locked" value="1" <?php checked( $locked ); ?> />
				<?php esc_html_e( 'Stop PowerPush from updating this post', 'powerpush' ); ?>
			</label>
		</p>
		<p class="description">
			<?php esc_html_e( 'When checked, future syncs will skip this post instead of overwriting your edits. The post is never deleted by a sync either way.', 'powerpush' ); ?>
		</p>
		<p class="description">
			<strong><?php esc_html_e( 'Managed by PowerPush', 'powerpush' ); ?></strong><br />
			<?php esc_html_e( 'Episode GUID:', 'powerpush' ); ?> <code><?php echo esc_html( $guid ); ?></code>
			<?php if ( $enclosure_url ) : ?>
				<br /><?php esc_html_e( 'Enclosure:', 'powerpush' ); ?> <code><?php echo esc_html( $enclosure_url ); ?></code>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * Save the sync-lock checkbox from the meta box.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 */
	public static function save_lock_meta_box( $post_id, $post ) {
		if ( ! isset( $_POST['powerpush_lock_nonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['powerpush_lock_nonce'] ), 'powerpush_save_lock' ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! in_array( $post->post_type, Admin::get_managed_post_types(), true ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( '1' !== get_post_meta( $post_id, Sync::META_MANAGED, true ) ) {
			return;
		}

		$locked = isset( $_POST['powerpush_sync_locked'] ) && '1' === $_POST['powerpush_sync_locked'];
		update_post_meta( $post_id, Sync::META_LOCKED, $locked ? '1' : '' );
	}
}
