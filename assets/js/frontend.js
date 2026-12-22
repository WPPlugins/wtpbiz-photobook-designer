( function ( $ ) {
	'use strict';

	$( function () {
		var $buttons = $( '.photobook-personalise-btn' );
		if ( ! $buttons.length ) {
			return;
		}

		// Selected variation per product (variable products).
		var selected = {};

		var STYLE_PROPS = [
			'background-color', 'background-image', 'color',
			'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
			'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
			'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
			'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius',
			'font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'letter-spacing', 'text-transform',
			'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'box-shadow'
		];

		// The theme's "Add to cart" button closest to our button.
		function findAddToCart( btn ) {
			var form = btn.closest( 'form.cart' );
			return ( form && form.querySelector( '.single_add_to_cart_button' ) ) ||
				document.querySelector( 'form.cart .single_add_to_cart_button' );
		}

		// Copy the visual style of the theme's "Add to cart" button, so it looks right in any theme.
		function matchStyle( btn ) {
			if ( String( btn.getAttribute( 'data-match-style' ) ) !== '1' ) {
				return;
			}
			var ref = findAddToCart( btn );
			if ( ! ref ) {
				return;
			}

			var cs = window.getComputedStyle( ref );
			STYLE_PROPS.forEach( function ( prop ) {
				btn.style.setProperty( prop, cs.getPropertyValue( prop ) );
			} );

			var height = ref.getBoundingClientRect().height;
			if ( height > 0 ) {
				btn.style.minHeight = height + 'px';
			}
			btn.classList.add( 'photobook-matched' );
		}

		// "Add to Cart + Options" block: move the button to the end of the row that holds "Add to cart"
		// (after the quantity selector too, whatever order the theme template uses).
		function fixPlacement( btn ) {
			var form = btn.closest( '.wc-block-add-to-cart-with-options' );
			if ( ! form ) {
				return;
			}
			var productButton = form.querySelector( '.wp-block-woocommerce-product-button' );
			var row = productButton && productButton.parentNode;
			if ( row && row !== form && btn.parentNode !== row ) {
				row.appendChild( btn );
			}
		}

		// Narrow columns: if the button doesn't fit next to "Add to cart", put it on its own line.
		function checkWrap( btn ) {
			var ref = findAddToCart( btn );
			btn.classList.remove( 'photobook-wrapped' );

			if ( ! ref || ! btn.offsetParent || ! ref.offsetParent || ref.closest( 'form' ) !== btn.closest( 'form' ) ) {
				return; // Hidden, or not next to an "Add to cart" button (e.g. shortcode elsewhere).
			}

			var r = ref.getBoundingClientRect();
			var b = btn.getBoundingClientRect();
			var container = btn.parentNode.getBoundingClientRect();

			var wrappedBelow = b.top >= r.bottom - 2;
			var overflows = b.right > container.right + 1;

			if ( wrappedBelow || overflows ) {
				btn.classList.add( 'photobook-wrapped' );
			}
		}

		// The add-to-cart area of the same product: the form/block holding the button,
		// or (shortcode placed elsewhere on the product page) the form of that product.
		function addToCartScope( btn ) {
			var scope = btn.closest( 'form.cart, .wc-block-add-to-cart-with-options' );
			if ( scope ) {
				return scope;
			}
			var id = String( btn.getAttribute( 'data-product-id' ) );
			var forms = document.querySelectorAll( 'form.cart' );
			for ( var i = 0; i < forms.length; i++ ) {
				var field = forms[ i ].querySelector( '[name="add-to-cart"]' );
				if ( String( forms[ i ].getAttribute( 'data-product_id' ) ) === id || ( field && String( field.value ) === id ) ) {
					return forms[ i ];
				}
			}
			return null;
		}

		// Photobook products are added to the cart from the editor: hide "Add to cart" + quantity
		// while the Personalise button is shown, show them again when it is hidden (variation without template).
		function syncAddToCart( btn ) {
			if ( String( btn.getAttribute( 'data-hide-add-to-cart' ) ) !== '1' ) {
				return;
			}
			var scope = addToCartScope( btn );
			if ( ! scope ) {
				return;
			}
			var hide = ! btn.classList.contains( 'photobook-hidden' );
			var els = scope.querySelectorAll(
				'.single_add_to_cart_button, .wp-block-woocommerce-product-button, .quantity, ' +
				'.wp-block-woocommerce-add-to-cart-with-options-quantity-selector'
			);
			Array.prototype.forEach.call( els, function ( el ) {
				if ( ! btn.contains( el ) ) {
					el.classList.toggle( 'photobook-atc-hidden', hide );
				}
			} );
			btn.classList.toggle( 'photobook-solo', hide && scope.contains( btn ) );
		}

		function refresh() {
			$buttons.each( function () {
				matchStyle( this );
				checkWrap( this );
			} );
		}

		$buttons.each( function () {
			fixPlacement( this );
			syncAddToCart( this );
		} );
		refresh();

		// Fonts and images can change sizes after load; re-check on resize too.
		var resizeTimer;
		$( window ).on( 'load', refresh ).on( 'resize orientationchange', function () {
			clearTimeout( resizeTimer );
			resizeTimer = setTimeout( refresh, 150 );
		} );

		function skuFor( $btn, variationId ) {
			var variationSkus = $btn.data( 'variation-skus' ) || {};
			return ( variationId && variationSkus[ variationId ] ) || $btn.data( 'template-sku' ) || '';
		}

		// Variable products: show the button(s) only when the chosen variation has a template SKU.
		$( 'form.variations_form' )
			.on( 'found_variation', function ( e, variation ) {
				var productId = String( $( this ).data( 'product_id' ) );
				selected[ productId ] = variation.variation_id;

				$buttons.filter( '[data-product-id="' + productId + '"]' ).each( function () {
					var $btn = $( this );
					var sku = skuFor( $btn, variation.variation_id );
					$btn.attr( 'data-current-sku', sku ).toggleClass( 'photobook-hidden', ! sku );
					syncAddToCart( this );
					if ( sku ) {
						checkWrap( this );
					}
				} );
			} )
			.on( 'reset_data hide_variation', function () {
				var productId = String( $( this ).data( 'product_id' ) );
				selected[ productId ] = 0;
				$buttons.filter( '[data-product-id="' + productId + '"]' ).addClass( 'photobook-hidden' ).each( function () {
					syncAddToCart( this );
				} );
			} );

		// "hi", "hi-IN", "zh-CN" → "hi", "hi", "zh" (same format as the server).
		function shortLang( value ) {
			var lang = /^([a-z]{2,3})(?:[-_][a-z0-9]{2,8})*$/i.exec( value || '' );
			return lang ? lang[1].toLowerCase() : '';
		}

		// Language this page is shown in:
		// - translated in the browser (Chrome / Google Translate / GTranslate): GTranslate's "googtrans" cookie ("/en/hi") or <html lang>;
		// - otherwise <html lang>, which Weglot, TranslatePress, WPML and Polylang set to the page language.
		function pageLanguage() {
			var html = document.documentElement;
			if ( /\btranslated-(ltr|rtl)\b/.test( html.className ) ) {
				var match = document.cookie.match( /(?:^|;\s*)googtrans=\/[^\/;]+\/([^;]+)/ );
				if ( match ) {
					return shortLang( decodeURIComponent( match[1] ) );
				}
			}
			return shortLang( html.lang );
		}

		function readSku( u ) {
			try {
				var raw = u.searchParams.get( 'sku' );
				var data = raw && JSON.parse( decodeURIComponent( escape( atob( raw ) ) ) );
				return data && data.skuData ? data : null;
			} catch ( err ) {
				return null;
			}
		}

		// Weglot-style URLs: this page is /hi/product/x/ but the editor link is /product/x/ → add the same "/hi/".
		function addLanguagePrefix( u, lang ) {
			var here = window.location.pathname;
			var path = u.pathname;
			if ( u.host !== window.location.host || here === path ) {
				return;
			}
			for ( var i = path.indexOf( '/' ); i > -1; i = path.indexOf( '/', i + 1 ) ) {
				var candidate = path.slice( 0, i + 1 ) + lang + '/' + path.slice( i + 1 );
				if ( candidate === here ) {
					u.pathname = candidate;
					return;
				}
			}
		}

		// The product title element: classic themes and Elementor (.product_title), block themes (.wp-block-post-title).
		var TITLE_SELECTOR = '.product_title, .wp-block-post-title, .wc-block-components-product-name';

		function findTitle( btn ) {
			// Nearest product box that holds a title (also for buttons placed with the shortcode).
			for ( var el = btn.parentElement; el && el !== document.body; el = el.parentElement ) {
				if ( el.matches( '.product, .type-product, .wp-block-woocommerce-single-product, [data-block-name="woocommerce/single-product"]' ) ) {
					var inBox = el.querySelector( TITLE_SELECTOR );
					if ( inBox ) {
						return inBox;
					}
				}
			}
			// Single product page: the page's product title, else its first main heading.
			if ( document.body.classList.contains( 'single-product' ) ) {
				return document.querySelector( TITLE_SELECTOR ) || document.querySelector( 'main h1, h1' );
			}
			return null;
		}

		$buttons.on( 'click', function ( e ) {
			e.preventDefault();

			var $btn = $( this );
			var productId = String( $btn.data( 'product-id' ) );
			var variationId = selected[ productId ] || 0;
			var detail = {
				productId: productId,
				variationId: variationId,
				templateSku: skuFor( $btn, variationId )
			};

			$( document.body ).trigger( 'photobook:personalise', [ detail ] );

			// Open the full-screen editor page.
			// Variations have their own link (the variation ID is inside the encoded ?sku= value).
			var url = $btn.data( 'editor-url' );
			var variationUrls = $btn.data( 'variation-urls' ) || {};
			if ( variationId ) {
				if ( ! variationUrls[ variationId ] ) {
					return; // Variation without a template: the button is hidden for it anyway.
				}
				url = variationUrls[ variationId ];
			}

			// Page shown in another language than the one WordPress built the link with
			// (Weglot, Google Translate, Chrome's translator): pass the page language and translated title on.
			var u;
			try {
				u = new URL( url, window.location.href );
			} catch ( err ) {
				window.location.href = url;
				return;
			}
			var data = readSku( u );
			var lang = pageLanguage();

			if ( data && lang && lang !== shortLang( data.skuData.lang ) ) {
				data.skuData.lang = lang;
				u.searchParams.set( 'sku', btoa( unescape( encodeURIComponent( JSON.stringify( data ) ) ) ) );
				u.searchParams.set( 'photobook_lang', lang );
			}

			// Product title as shown on this page. When a translation plugin or the browser translated it
			// (Weglot, Google Translate, Chrome), it differs from the original name WordPress has → pass it on.
			var titleEl = findTitle( this );
			var title = titleEl ? titleEl.textContent.replace( /\s+/g, ' ' ).trim().slice( 0, 200 ) : '';
			var original = String( $btn.data( 'product-title' ) || '' ).replace( /\s+/g, ' ' ).trim();
			if ( title && title !== original ) {
				u.searchParams.set( 'photobook_title', title );
			}
			if ( lang ) {
				addLanguagePrefix( u, lang ); // Stay on /hi/... so the editor page and cart stay in Hindi.
			}
			window.location.href = u.toString();
		} );
	} );
} )( jQuery );
