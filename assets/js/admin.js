/* global photobookAdmin */
/**
 * Connect watcher: after the admin clicks "Connect to Photobook" (which opens the
 * Photobook register page in a new tab), Photobook pushes the keys to this store.
 * This checks the LOCAL "connected?" flag (no external calls) and reloads the page
 * to show "Connected" as soon as the keys have been received.
 */
( function () {
	'use strict';

	var cfg  = window.photobookAdmin;
	var form = document.getElementById( 'photobook-connect-form' );
	if ( ! form || ! cfg ) {
		return;
	}

	var hint     = document.getElementById( 'photobook-connect-hint' );
	var timer    = null;
	var tries    = 0;
	var MAX      = 100;  // ~5 minutes at 3s.
	var INTERVAL = 3000;

	form.addEventListener( 'submit', function () {
		if ( hint ) {
			hint.hidden = false;
		}
		if ( timer ) {
			return;
		}
		// Give the owner a moment to start registering before the first check.
		window.setTimeout( startPolling, INTERVAL );
	} );

	function startPolling() {
		poll();
		timer = window.setInterval( poll, INTERVAL );
	}

	function stop() {
		if ( timer ) {
			window.clearInterval( timer );
			timer = null;
		}
	}

	function poll() {
		if ( tries++ > MAX ) {
			stop();
			return;
		}

		var body = new FormData();
		body.append( 'action', 'photobook_check_connected' );
		body.append( 'nonce', cfg.nonce );

		fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( res && res.success && res.data && res.data.connected ) {
					stop();
					window.location.href = cfg.pageUrl;
				}
			} )
			.catch( function () { /* keep polling */ } );
	}
} )();
