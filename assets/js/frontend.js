/**
 * PowerPush front-end player: Watch Video / Listen to Audio toggle, and HLS
 * playback via the native <video> element where supported, falling back to
 * hls.js (loaded only on pages that actually contain an HLS stream — see
 * PowerPush\Renderer::maybe_enqueue_assets()).
 */
/* global Hls */
( function () {
	'use strict';

	function initTabs( root ) {
		var tabs = root.querySelectorAll( '[data-powerpush-tab]' );
		if ( ! tabs.length ) {
			return;
		}

		// When a video source exists alongside a raw audio track, PowerPush
		// renders ONE shared <video> element for both tabs (see
		// Renderer::render_shortcode()) so switching never stops or
		// restarts playback — nothing to keep in sync since it's the same
		// element the whole time. The tabs just toggle a CSS class that
		// hides the video off-screen and shows a small custom play/pause +
		// progress bar (native <video controls> don't render usable
		// buttons when squished down small, so audio mode doesn't rely on
		// them at all — see initAudioUI()).
		var sharedPanel = root.querySelector( '[data-powerpush-panel="video"][data-powerpush-shared]' );

		if ( sharedPanel ) {
			initAudioUI( sharedPanel );
		}

		tabs.forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				var target = tab.getAttribute( 'data-powerpush-tab' );

				tabs.forEach( function ( t ) {
					var isActive = t === tab;
					t.classList.toggle( 'is-active', isActive );
					t.setAttribute( 'aria-selected', isActive ? 'true' : 'false' );
				} );

				if ( sharedPanel ) {
					sharedPanel.classList.toggle( 'powerpush-episode__panel--audio-view', 'audio' === target );
				}
			} );
		} );
	}

	/**
	 * Custom play/pause + seek bar for "Listen to Audio" mode on a shared
	 * <video> element. Kept in sync with the video's real state via its
	 * native play/pause/timeupdate events, so it also reflects playback
	 * started from the (visible) native controls in "Watch Video" mode.
	 *
	 * @param {Element} panel The shared panel containing both the <video>
	 *                        and the .powerpush-episode__audio-ui bar.
	 */
	function initAudioUI( panel ) {
		var video = panel.querySelector( 'video' );
		var ui    = panel.querySelector( '.powerpush-episode__audio-ui' );
		if ( ! video || ! ui ) {
			return;
		}

		var playBtn  = ui.querySelector( '.powerpush-episode__audio-play' );
		var progress = ui.querySelector( '.powerpush-episode__audio-progress' );
		var fill     = ui.querySelector( '.powerpush-episode__audio-progress-fill' );
		var timeEl   = ui.querySelector( '.powerpush-episode__audio-time' );

		function formatTime( seconds ) {
			if ( ! isFinite( seconds ) || seconds < 0 ) {
				return '0:00';
			}
			var m = Math.floor( seconds / 60 );
			var s = Math.floor( seconds % 60 );
			return m + ':' + ( s < 10 ? '0' : '' ) + s;
		}

		function updatePlayButton() {
			playBtn.innerHTML = video.paused ? '&#9654;' : '&#10074;&#10074;';
			playBtn.setAttribute( 'aria-label', video.paused ? 'Play' : 'Pause' );
		}

		function updateProgress() {
			if ( fill && video.duration ) {
				fill.style.width = ( ( video.currentTime / video.duration ) * 100 ) + '%';
			}
			if ( timeEl ) {
				timeEl.textContent = formatTime( video.currentTime );
			}
		}

		if ( playBtn ) {
			playBtn.addEventListener( 'click', function () {
				if ( video.paused ) {
					video.play();
				} else {
					video.pause();
				}
			} );
		}

		if ( progress ) {
			progress.addEventListener( 'click', function ( e ) {
				if ( ! video.duration ) {
					return;
				}
				var rect  = progress.getBoundingClientRect();
				var ratio = Math.max( 0, Math.min( 1, ( e.clientX - rect.left ) / rect.width ) );
				video.currentTime = ratio * video.duration;
			} );
		}

		video.addEventListener( 'play', updatePlayButton );
		video.addEventListener( 'pause', updatePlayButton );
		video.addEventListener( 'timeupdate', updateProgress );
		video.addEventListener( 'loadedmetadata', updateProgress );

		updatePlayButton();
	}

	function initHls( root ) {
		var videos = root.querySelectorAll( 'video[data-hls-src]' );

		videos.forEach( function ( video ) {
			var src = video.getAttribute( 'data-hls-src' );
			if ( ! src ) {
				return;
			}

			if ( video.canPlayType( 'application/vnd.apple.mpegurl' ) ) {
				// Native HLS support (e.g. Safari).
				video.src = src;
				return;
			}

			if ( 'undefined' !== typeof Hls && Hls.isSupported() ) {
				var hls = new Hls();
				hls.loadSource( src );
				hls.attachMedia( video );
				return;
			}

			var notice = document.createElement( 'p' );
			notice.className = 'powerpush-episode__hls-unsupported';
			notice.textContent = 'Your browser cannot play this video stream.';
			video.insertAdjacentElement( 'afterend', notice );
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		document.querySelectorAll( '.powerpush-episode' ).forEach( function ( root ) {
			initTabs( root );
			initHls( root );
		} );
	} );
} )();
