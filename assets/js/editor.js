/**
 * Photobook full-screen editor page: listens to messages from the editor iframe.
 * Config comes from wp_localize_script() as window.photobookEditor.
 */
( function () {
	var cfg = window.photobookEditor;
	var overlay = document.getElementById( 'photobook-overlay' );
	if ( ! cfg || ! overlay ) {
		return;
	}
	// Debug: show the skuData sent to the editor (decoded from the iframe's ?sku= value).
	if ( cfg.debug && window.console ) {
		try {
			var frame = document.getElementById( 'photobook-editor' );
			var sku = new URL( frame.src ).searchParams.get( 'sku' ) || '';
			var bytes = atob( sku );
			var json = decodeURIComponent( Array.prototype.map.call( bytes, function ( c ) {
				return '%' + ( '00' + c.charCodeAt( 0 ).toString( 16 ) ).slice( -2 );
			} ).join( '' ) ); // UTF-8 safe (shop names, product titles in Hindi etc.).
			console.log( '[Photobook] iframe URL:', frame.src );
			console.log( '[Photobook] skuData sent to editor:', JSON.parse( json ) );		} catch ( err ) {
			console.log( '[Photobook] Could not decode ?sku=', err );
		}
	}

	// Weglot-style URLs: this page is /hi/product/x/ while WordPress gave /product/x/ and /cart/.
	// Find the "/hi/" spot by comparing this page with the product link, then add it to the cart and product links.
	( function keepLanguagePrefix() {
		if ( ! cfg.lang ) {
			return;
		}
		try {
			var here = window.location.pathname;
			var product = new URL( cfg.productUrl, window.location.href );
			var path = product.pathname;
			var base = null;
			for ( var i = path.indexOf( '/' ); i > -1; i = path.indexOf( '/', i + 1 ) ) {
				if ( path.slice( 0, i + 1 ) + cfg.lang + '/' + path.slice( i + 1 ) === here ) {
					base = path.slice( 0, i + 1 ); // e.g. "/" or "/shop-folder/"
					break;
				}
			}
			if ( null === base ) {
				return; // Same URL as WordPress gave (no prefix, or TranslatePress already added it).
			}
			var prefix = base + cfg.lang + '/';
			[ 'cartUrl', 'productUrl' ].forEach( function ( key ) {
				var u = new URL( cfg[ key ], window.location.href );
				if ( u.host === window.location.host && u.pathname.indexOf( base ) === 0 && u.pathname.indexOf( prefix ) !== 0 ) {
					u.pathname = prefix + u.pathname.slice( base.length );
					cfg[ key ] = u.toString();
				}
			} );
		} catch ( err ) {
			// Keep the links as they are.
		}
	} )();

	if ( cfg.debug && window.console ) {
		console.log( '[Photobook] after add to cart, go to:', cfg.cartUrl );
	}

	var message = overlay.querySelector( '.pb-message' );
	var closeBtn = overlay.querySelector( '.pb-close' );
	var busy = false;

	function show( text, isError ) {
		message.textContent = text;
		overlay.classList.add( 'is-visible' );
		overlay.classList.toggle( 'is-error', !! isError );
		closeBtn.hidden = ! isError;
	}

	closeBtn.addEventListener( 'click', function () {
		overlay.classList.remove( 'is-visible' );
		loginLink.hidden = true;
		busy = false;
	} );

	function addToCart( payload ) {
		var items = ( payload && payload.items ) || [];
		var props = ( items[0] && items[0].properties ) || {};
		var projectId = props.Project || props.project_id;

		if ( busy ) {
			return;
		}
		if ( ! projectId ) {
			show( cfg.i18n.error, true );
			return;
		}

		busy = true;
		show( cfg.i18n.adding );

		var body = new FormData();
		body.append( 'action', 'photobook_add_to_cart' );
		body.append( 'nonce', cfg.nonce );
		body.append( 'product_id', cfg.productId );
		body.append( 'variation_id', cfg.variationId );
		body.append( 'project_id', projectId );

		fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( res.success ) {
					window.location.href = cfg.cartUrl || res.data.cart_url;
				} else {
					show( ( res.data && res.data.message ) || cfg.i18n.error, true );
				}
			} )
			.catch( function () { show( cfg.i18n.error, true ); } );
	}

	var toast = document.getElementById( 'photobook-toast' );
	var loginLink = overlay.querySelector( '.pb-login' );
	var toastTimer;

	function showToast( text, isError ) {
		if ( ! toast ) {
			return;
		}
		toast.textContent = text;
		toast.classList.toggle( 'is-error', !! isError );
		toast.hidden = false;
		clearTimeout( toastTimer );
		toastTimer = setTimeout( function () { toast.hidden = true; }, 5000 );
	}

	// Tell the editor how saving went (it can show its own message too).
	function replyToEditor( data ) {
		var frame = document.getElementById( 'photobook-editor' );
		if ( frame && frame.contentWindow ) {
			frame.contentWindow.postMessage( data, cfg.appOrigin );
		}
	}

	window.addEventListener( 'message', function ( e ) {
		if ( e.origin !== cfg.appOrigin || ! e.data || ! e.data.type ) {
			return;
		}
		switch ( e.data.type ) {
			case 'ADD_TO_CART':
				addToCart( e.data.payload );
				break;
			case 'CLOSE_PROJECT':
			case 'NAVIGATION_CONFIRMED':
				window.location.href = cfg.productUrl;
				break;
		}
	} );
} )();
