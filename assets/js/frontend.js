/**
 * PowerPush front-end player: Watch Video / Listen to Audio toggle, and HLS
 * playback via hls.js, falling back to the browser's own HLS support or the
 * feed's direct video file (hls.js is loaded only on pages that actually
 * contain an HLS stream — see PowerPush\Renderer::maybe_enqueue_assets()).
 */
/* global Hls */
( function () {
	'use strict';

	// Drawn rather than typed, since text symbols look different in every font.
	var PLAY_ICON  = '<svg viewBox="0 0 16 16" width="16" height="16" fill="currentColor" aria-hidden="true"><path d="M4.5 2.5v11l9-5.5z"/></svg>';
	var PAUSE_ICON = '<svg viewBox="0 0 16 16" width="16" height="16" fill="currentColor" aria-hidden="true"><path d="M4 3h3v10H4zM9 3h3v10H9z"/></svg>';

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
			playBtn.innerHTML = video.paused ? PLAY_ICON : PAUSE_ICON;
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

	/**
	 * Set up HLS playback for one <video>, trying in turn: hls.js, the
	 * browser's own HLS support, the feed's direct video file (if it has
	 * one), and finally a message.
	 *
	 * hls.js goes first because some browsers claim to support HLS and then
	 * can't play it. If hls.js itself fails, the direct file is the safest
	 * bet, so native HLS is only tried when there isn't one.
	 *
	 * @param {Element} video The <video data-hls-src> element.
	 */
	function initHlsVideo( video ) {
		var hlsSrc    = video.getAttribute( 'data-hls-src' );
		var directSrc = video.getAttribute( 'data-fallback-src' );

		// Swap the source, carrying on from the same place.
		function useSource( src, state, onError ) {
			video.addEventListener( 'error', onError, { once: true } );
			video.src = src;
			if ( state.time ) {
				video.addEventListener( 'loadedmetadata', function () {
					video.currentTime = state.time;
				}, { once: true } );
			}
			if ( state.playing ) {
				var started = video.play();
				if ( started ) {
					started.catch( function () {} ); // The error event handles failures.
				}
			}
		}

		function currentState() {
			return { time: video.currentTime, playing: ! video.paused };
		}

		function showNotice() {
			var notice = document.createElement( 'p' );
			notice.className = 'powerpush-episode__hls-unsupported';
			notice.textContent = 'Your browser cannot play this video stream.';
			video.insertAdjacentElement( 'afterend', notice );
		}

		function useDirect( state ) {
			if ( directSrc ) {
				useSource( directSrc, state, showNotice );
			} else {
				showNotice();
			}
		}

		function useNative( state ) {
			if ( video.canPlayType( 'application/vnd.apple.mpegurl' ) ) {
				// Browsers may report a failed video as paused, so remember
				// that the viewer pressed play.
				var pressedPlay = state.playing;
				video.addEventListener( 'play', function () {
					pressedPlay = true;
				}, { once: true } );
				useSource( hlsSrc, state, function () {
					useDirect( { time: video.currentTime, playing: pressedPlay } );
				} );
			} else {
				useDirect( state );
			}
		}

		function start() {
			var state = { time: 0, playing: true };

			if ( 'undefined' === typeof Hls || ! Hls.isSupported() ) {
				useNative( state );
				return;
			}

			var hls = new Hls();
			hls.on( Hls.Events.ERROR, function ( event, data ) {
				if ( ! data.fatal ) {
					return;
				}
				var current = currentState();
				hls.destroy();
				if ( directSrc ) {
					useDirect( current );
				} else {
					useNative( current );
				}
			} );
			hls.loadSource( hlsSrc );
			hls.attachMedia( video );

			var started = video.play();
			if ( started ) {
				started.catch( function () {} ); // hls.js reports failures.
			}
		}

		// Nothing is connected until someone presses play: a stream that is
		// attached but waiting makes browsers show an endless loading
		// spinner. The browser's own controls can't start a video that has
		// no source yet, so a play button stands in for them until then.
		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'powerpush-episode__video-play';
		button.setAttribute( 'aria-label', 'Play video' );
		button.innerHTML = PLAY_ICON;
		video.controls = false;
		video.insertAdjacentElement( 'afterend', button );

		button.addEventListener( 'click', function () {
			video.play().catch( function () {} );
			video.focus();
		} );

		// Also covers the "Listen to Audio" play button.
		video.addEventListener( 'play', function () {
			button.remove();
			video.controls = true;
			start();
		}, { once: true } );
	}

	function initHls( root ) {
		root.querySelectorAll( 'video[data-hls-src]' ).forEach( initHlsVideo );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		document.querySelectorAll( '.powerpush-episode' ).forEach( function ( root ) {
			initTabs( root );
			initHls( root );
		} );
	} );
} )();
