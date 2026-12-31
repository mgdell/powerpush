/**
 * PowerPush admin screen: repeatable show panels — Add/Remove Show, the
 * destination-type toggle, and per-panel Preview Feed / Sync Now handlers.
 *
 * Feed content (titles, descriptions) originates from an external, admin
 * -supplied URL and is treated as untrusted: it is always inserted via
 * textContent, never innerHTML, so a hostile feed cannot inject markup.
 */
/* global jQuery, PowerPushAdmin */
( function ( $ ) {
	'use strict';

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( 'undefined' !== typeof text ) {
			node.textContent = text;
		}
		return node;
	}

	function setBusy( panel, isBusy ) {
		panel.find( '.powerpush-preview-btn, .powerpush-sync-btn' ).prop( 'disabled', isBusy );
		panel.find( '.powerpush-spinner' ).toggleClass( 'is-active', isBusy );
	}

	function renderError( panel, message ) {
		var wrap = panel.find( '.powerpush-results' );
		wrap.empty();
		wrap.append( el( 'div', 'notice notice-error', null ).append( el( 'p', null, message ) ) );
	}

	function renderPreview( panel, data ) {
		var wrap = panel.find( '.powerpush-results' ).empty();
		var box = el( 'div', 'powerpush-preview' );

		var feed = data.feed || {};
		box.appendChild( el( 'h3', null, feed.title || PowerPushAdmin.i18n.genericError ) );
		if ( feed.description ) {
			box.appendChild( el( 'p', 'description', feed.description ) );
		}
		box.appendChild( el( 'p', null, feed.item_count + ' episode(s) found in feed.' ) );
		if ( feed.subscribe_links && feed.subscribe_links.length ) {
			box.appendChild( el( 'p', null, feed.subscribe_links.length + ' subscribe link(s) found (rawvoice:subscribe).' ) );
		}
		if ( feed.funding_links && feed.funding_links.length ) {
			box.appendChild( el( 'p', null, feed.funding_links.length + ' funding link(s) found (podcast:funding).' ) );
		}

		var list = el( 'ul', 'powerpush-preview-list' );
		( data.sample_items || [] ).forEach( function ( item ) {
			var li = el( 'li' );
			li.appendChild( el( 'strong', null, item.title || '(untitled)' ) );

			var meta = [];
			if ( item.pubdate ) {
				meta.push( item.pubdate );
			}
			if ( item.has_audio ) {
				meta.push( 'audio' );
			}
			if ( item.has_video ) {
				meta.push( 'video' );
			}
			if ( item.has_hls ) {
				meta.push( 'HLS' );
			}
			if ( meta.length ) {
				li.appendChild( el( 'span', 'powerpush-preview-meta', ' — ' + meta.join( ', ' ) ) );
			}
			list.appendChild( li );
		} );
		box.appendChild( list );

		wrap.append( box );
	}

	function renderSyncStats( panel, stats, subscribeCount, fundingCount ) {
		var wrap = panel.find( '.powerpush-results' ).empty();
		var box = el( 'div', 'notice notice-success' );
		box.appendChild(
			el(
				'p',
				null,
				'Sync complete — found ' + stats.found + ', created ' + stats.created +
					', updated ' + stats.updated + ', skipped ' + stats.skipped + '.'
			)
		);
		wrap.append( box );

		// Refresh this panel's stats table values in place. Checked most
		// -specific label first since e.g. "Subscribe links found" also
		// contains the substring "found", and "Already on this site
		// (skipped)" also contains the substring "skipped".
		panel.find( '.powerpush-stats table tbody tr' ).each( function () {
			var label = $( this ).find( 'th' ).text().trim().toLowerCase();
			var cell  = $( this ).find( 'td' );
			if ( label.indexOf( 'subscribe' ) !== -1 ) {
				cell.text( subscribeCount );
			} else if ( label.indexOf( 'funding' ) !== -1 ) {
				cell.text( fundingCount );
			} else if ( label.indexOf( 'already on this site' ) !== -1 ) {
				cell.text( stats.native_skipped );
			} else if ( label.indexOf( 'episodes found' ) !== -1 ) {
				cell.text( stats.found );
			} else if ( label.indexOf( 'created' ) !== -1 ) {
				cell.text( stats.created );
			} else if ( label.indexOf( 'updated' ) !== -1 ) {
				cell.text( stats.updated );
			} else if ( label.indexOf( 'skipped' ) !== -1 ) {
				cell.text( stats.skipped );
			} else if ( label.indexOf( 'last sync' ) !== -1 ) {
				cell.text( stats.last_sync_time );
			}
		} );
	}

	/**
	 * Monotonically increasing show-row index, seeded from the highest
	 * index already present in the DOM. Never reused, even after a row is
	 * removed — reusing an index could collide with another still-present
	 * panel's fields and silently drop one of them on submit.
	 */
	function makeIndexCounter() {
		var max = -1;
		$( '#powerpush-shows-list .powerpush-show-id-field' ).each( function () {
			var match = ( $( this ).attr( 'name' ) || '' ).match( /shows\[(\d+)\]/ );
			if ( match ) {
				max = Math.max( max, parseInt( match[ 1 ], 10 ) );
			}
		} );
		return max + 1;
	}

	$( function () {
		var nextIndex = makeIndexCounter();

		$( '#powerpush-add-show' ).on( 'click', function () {
			var template = $( '#powerpush-show-template' ).html();
			if ( ! template ) {
				return;
			}
			var html = template.split( '__INDEX__' ).join( String( nextIndex++ ) );
			$( '#powerpush-shows-list' ).append( html );
		} );

		$( '#powerpush-shows-list' ).on( 'click', '.powerpush-remove-show', function () {
			$( this ).closest( '.powerpush-show-panel' ).remove();
		} );

		$( '#powerpush-shows-list' ).on( 'change', '.powerpush-destination-radio', function () {
			var panel = $( this ).closest( '.powerpush-show-panel' );
			panel.find( '.powerpush-post-type-name-row' ).toggle( 'cpt' === $( this ).val() );
		} );

		$( '#powerpush-shows-list' ).on( 'change', '.powerpush-powerpress-toggle', function () {
			$( this ).closest( '.powerpush-show-panel' ).find( '.powerpush-powerpress-options' ).toggle( this.checked );
		} );

		$( '#powerpush-shows-list' ).on( 'click', '.powerpush-preview-btn', function () {
			var panel   = $( this ).closest( '.powerpush-show-panel' );
			var feedUrl = panel.find( '.powerpush-feed-url' ).val();

			setBusy( panel, true );
			panel.find( '.powerpush-results' ).empty();

			$.post( PowerPushAdmin.ajaxUrl, {
				action: 'powerpush_preview_feed',
				nonce: PowerPushAdmin.nonce,
				feed_url: feedUrl,
			} )
				.done( function ( response ) {
					if ( response && response.success ) {
						renderPreview( panel, response.data );
					} else {
						renderError( panel, ( response && response.data && response.data.message ) || PowerPushAdmin.i18n.genericError );
					}
				} )
				.fail( function () {
					renderError( panel, PowerPushAdmin.i18n.genericError );
				} )
				.always( function () {
					setBusy( panel, false );
				} );
		} );

		$( '#powerpush-shows-list' ).on( 'click', '.powerpush-sync-btn', function () {
			var panel  = $( this ).closest( '.powerpush-show-panel' );
			var showId = panel.data( 'show-id' );

			setBusy( panel, true );
			panel.find( '.powerpush-results' ).empty();

			$.post( PowerPushAdmin.ajaxUrl, {
				action: 'powerpush_sync_now',
				nonce: PowerPushAdmin.nonce,
				show_id: showId,
			} )
				.done( function ( response ) {
					if ( response && response.success ) {
						renderSyncStats( panel, response.data.stats, response.data.subscribe_count, response.data.funding_count );
					} else {
						renderError( panel, ( response && response.data && response.data.message ) || PowerPushAdmin.i18n.genericError );
					}
				} )
				.fail( function () {
					renderError( panel, PowerPushAdmin.i18n.genericError );
				} )
				.always( function () {
					setBusy( panel, false );
				} );
		} );
	} );
} )( jQuery );
