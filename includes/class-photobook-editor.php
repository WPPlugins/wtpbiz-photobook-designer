<?php
/**
 * Full-screen editor page (no theme header/footer) that loads the Photobook editor in an iframe.
 *
 * URL: /?photobook_editor=1&product_id=34&variation_id=0
 *
 * @package Photobook
 */

defined( 'ABSPATH' ) || exit;

class Photobook_Editor {

	public function __construct() {
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_action( 'template_redirect', array( $this, 'maybe_render' ), 1 );
	}

	public function query_vars( $vars ) {
		$vars[] = 'photobook_editor';
		return $vars;
	}

	/**
	 * Editor page URL for a product (variation ID is appended by JS on variable products).
	 *
	 * @param int $product_id Product ID.
	 * @param int $variation_id Variation ID.
	 */
	/**
	 * Editor page URL, Shopify style: {product URL}?sku=base64({"skuData":{...}})
	 *
	 * The value is only encoded (not secret). The server reads just the product/variation IDs from it,
	 * checks them, and rebuilds everything else (template, price, email) itself — editing it changes nothing.
	 *
	 * @param int $product_id   Product ID.
	 * @param int $variation_id Variation ID (optional).
	 */
	public static function page_url( $product_id, $variation_id = 0 ) {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return '';
		}
		$variation = $variation_id ? wc_get_product( $variation_id ) : null;

		$data = array(
			'skuData' => array(
				'productId' => (string) $product->get_id(),
				'varientId' => (string) ( $variation ? $variation->get_id() : $product->get_id() ),
				'sku'       => Photobook_Product::get_template_sku( $variation ? $variation : $product ),
				'lang'      => Photobook_Connection::language(),
				'shop'      => Photobook_Connection::shop_name(),
			),
		);
		$token = base64_encode( wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- encoding only, same format as the Shopify app.

		return add_query_arg( 'sku', rawurlencode( $token ), $product->get_permalink() );
	}

	/**
	 * Read product/variation IDs from the ?sku= value on a product page.
	 *
	 * @return array{product_id:int, variation_id:int}|null
	 */
	private static function read_sku_param() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only page; IDs are validated below.
		$raw = isset( $_GET['sku'] ) ? sanitize_text_field( wp_unslash( $_GET['sku'] ) ) : '';
		$raw = str_replace( ' ', '+', $raw ); // A "+" that was not URL-encoded arrives as a space.
		if ( '' === $raw || ! preg_match( '#^[A-Za-z0-9+/=_-]{1,4000}$#', $raw ) ) {
			return null;
		}

		$json = base64_decode( strtr( $raw, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- decoding the editor link.
		$data = $json ? json_decode( $json, true ) : null;
		if ( ! is_array( $data ) || empty( $data['skuData']['productId'] ) ) {
			return null;
		}

		$product_id   = absint( $data['skuData']['productId'] );
		$variation_id = absint( $data['skuData']['varientId'] ?? 0 );

		return array(
			'product_id'   => $product_id,
			'variation_id' => $variation_id === $product_id ? 0 : $variation_id,
		);
	}

	public function maybe_render() {
		// Old links (?photobook_editor=1&product_id=..) → new product-URL format.
		if ( get_query_var( 'photobook_editor' ) ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public read-only page.
			$old_product   = absint( $_GET['product_id'] ?? 0 );
			$old_variation = absint( $_GET['variation_id'] ?? 0 );
			// phpcs:enable
			$url = $old_product ? self::page_url( $old_product, $old_variation ) : '';
			wp_safe_redirect( $url ? $url : wc_get_page_permalink( 'shop' ) );
			exit;
		}

		if ( ! is_singular( 'product' ) ) {
			return;
		}
		$ids = self::read_sku_param();
		if ( ! $ids ) {
			return; // Normal product page (no or unrelated ?sku=).
		}

		$product_id   = $ids['product_id'];
		$variation_id = $ids['variation_id'];

		// The link must belong to the product page it is opened on.
		if ( get_queried_object_id() !== $product_id ) {
			wp_safe_redirect( get_permalink( get_queried_object_id() ) );
			exit;
		}

		$product   = wc_get_product( $product_id );
		$variation = $variation_id ? wc_get_product( $variation_id ) : null;

		// Variation must belong to the product.
		if ( $variation && $variation->get_parent_id() !== $product_id ) {
			$variation = null;
		}

		if ( ! $product || 'publish' !== $product->get_status() || ! Photobook_Connection::is_connected() ) {
			wp_safe_redirect( wc_get_page_permalink( 'shop' ) );
			exit;
		}

		$sku = Photobook_Product::get_template_sku( $variation ? $variation : $product );
		if ( '' === $sku || ( $product->is_type( 'variable' ) && ! $variation ) ) {
			wp_safe_redirect( $product->get_permalink() );
			exit;
		}

		$this->render( $product, $variation, $sku );
		exit;
	}

	/**
	 * Data sent to the editor (same structure as the Shopify app).
	 *
	 * @param WC_Product      $product   Product.
	 * @param WC_Product|null $variation Selected variation.
	 * @param string          $sku       Template SKU.
	 * @return array
	 */
	/**
	 * Text in the visitor's current language.
	 *
	 * WPML / Polylang: products are separate posts per language, so the name is already translated.
	 * TranslatePress: translations are only swapped into the page output, so ask TranslatePress for it.
	 *
	 * @param string $text Original text.
	 */
	private static function translated( $text ) {
		if ( function_exists( 'trp_translate' ) && '' !== $text ) {
			$translated = trim( wp_strip_all_tags( (string) trp_translate( $text, null, false ) ) );
			if ( '' !== $translated ) {
				$text = $translated;
			}
		}
		return (string) apply_filters( 'photobook_translated_text', $text );
	}

	/**
	 * Product title as Google Translate / Chrome showed it on the product page (?photobook_title=, added by frontend.js).
	 * Display text for the editor only; the server never trusts it for prices or IDs.
	 */
	private static function browser_title() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display text only, sanitized.
		$title = isset( $_GET['photobook_title'] ) ? sanitize_text_field( wp_unslash( $_GET['photobook_title'] ) ) : '';
		return mb_substr( $title, 0, 200 );
	}

	public static function get_sku_data( $product, $variation, $sku ) {
		$item = $variation ? $variation : $product;
		$user = wp_get_current_user();

		$data = array(
			'productId'          => (string) $product->get_id(),
			'sku'                => $sku,
			'uniqueId'           => $sku,
			'varientId'          => (string) $item->get_id(),
			'preview'            => '',
			'type'               => 'editor',
			'email'              => $user->exists() ? $user->user_email : '',
			'title'              => self::browser_title() ?: self::translated( $product->get_name() ),
			'extraPageVariantId' => '',
			'extraPageprice'     => '',
			'productPrice'       => (string) wc_get_price_to_display( $item ), // Price actually charged (sale price when on sale).
			'compareAtprice'     => '' !== $item->get_regular_price()
				? (string) wc_get_price_to_display( $item, array( 'price' => $item->get_regular_price() ) )
				: (string) wc_get_price_to_display( $item ),                    // Original price (struck through on the product page).
			'salePrice'          => $item->is_on_sale()
				? (string) wc_get_price_to_display( $item, array( 'price' => $item->get_sale_price() ) )
				: '',                                                           // Sale price when on sale, else empty.
			'currencySymbol'     => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
			'lang'               => Photobook_Connection::language(),
			'shop'               => Photobook_Connection::shop_name(),
		);

		// "Edit design" from My Account → Saved designs: reopen the customer's saved project.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only page; value is validated and only passed to the editor.
		$pb_project = isset( $_GET['pb_project'] ) ? sanitize_text_field( wp_unslash( $_GET['pb_project'] ) ) : '';
		if ( '' !== $pb_project && preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $pb_project ) ) {
			$data['project_id'] = $pb_project;
		}

		return apply_filters( 'photobook_editor_sku_data', $data, $product, $variation );
	}

	/**
	 * Editor iframe URL: {app}/frontend/?sku=base64({"skuData":{...}})
	 *
	 * @param array $sku_data Data from get_sku_data().
	 */
	public static function iframe_url( $sku_data ) {
		$json    = wp_json_encode( array( 'skuData' => $sku_data ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$encoded = base64_encode( $json ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions

		return Photobook_Connection::app_url() . '/frontend/?sku=' . rawurlencode( $encoded );
	}

	/**
	 * Plugin version + file modified time, so browsers reload changed assets.
	 *
	 * @param string $file Path relative to the plugin folder.
	 */
	private static function asset_version( $file ) {
		$mtime = file_exists( PHOTOBOOK_PATH . $file ) ? filemtime( PHOTOBOOK_PATH . $file ) : 0;
		return PHOTOBOOK_VERSION . ( $mtime ? '.' . $mtime : '' );
	}

	/**
	 * Config for the editor page script.
	 *
	 * @param WC_Product      $product   Product.
	 * @param WC_Product|null $variation Variation.
	 */
	private function script_config( $product, $variation ) {
		$app   = wp_parse_url( Photobook_Connection::app_url() );
		$port  = isset( $app['port'] ) ? ':' . $app['port'] : '';
		$link  = $variation ? $variation->get_permalink() : $product->get_permalink();

		return array(
			'appOrigin'   => $app['scheme'] . '://' . $app['host'] . $port,
			'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			'nonce'       => wp_create_nonce( 'photobook_add_to_cart' ),
			'productId'   => $product->get_id(),
			'variationId' => $variation ? $variation->get_id() : 0,
			'productUrl'  => $link,
			'lang'        => Photobook_Connection::language(),
			// Built on this page (e.g. /hi/product/...) so multilingual plugins return the cart in the same language;
			// the AJAX request runs on admin-ajax.php, which has no language in its URL.
			'cartUrl'     => apply_filters( 'photobook_after_add_to_cart_url', wc_get_cart_url(), $product, $variation ),
			// Log the decoded skuData in the browser console: store admins, or anyone when PHOTOBOOK_DEBUG is on.
			'debug'       => ( defined( 'PHOTOBOOK_DEBUG' ) && PHOTOBOOK_DEBUG ) || current_user_can( 'manage_woocommerce' ),
			'i18n'        => array(
				'adding' => __( 'Adding your design to the cart…', 'wtpbiz-photobook-designer' ),
				'error'  => __( 'Could not add your design to the cart. Please try again.', 'wtpbiz-photobook-designer' ),
				'saving' => __( 'Saving your design…', 'wtpbiz-photobook-designer' ),
				'saveError' => __( 'Could not save your design. Please try again.', 'wtpbiz-photobook-designer' ),
			),
		);
	}

	/**
	 * @param WC_Product      $product   Product.
	 * @param WC_Product|null $variation Variation.
	 * @param string          $sku       Template SKU.
	 */
	private function render( $product, $variation, $sku ) {
		$iframe_url = self::iframe_url( self::get_sku_data( $product, $variation, $sku ) );

		wp_register_style( 'photobook-editor', PHOTOBOOK_URL . 'assets/css/editor.css', array(), self::asset_version( 'assets/css/editor.css' ) );
		wp_register_script( 'photobook-editor', PHOTOBOOK_URL . 'assets/js/editor.js', array(), self::asset_version( 'assets/js/editor.js' ), true );
		wp_localize_script( 'photobook-editor', 'photobookEditor', $this->script_config( $product, $variation ) );

		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		// Clickjacking protection: only this site may embed the editor page.
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( "Content-Security-Policy: frame-ancestors 'self'" );
		header( 'Referrer-Policy: origin' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<?php // The editor posts messages to document.referrer's origin, so it must always receive our origin. ?>
	<meta name="referrer" content="origin">
	<title><?php echo esc_html( sprintf( /* translators: %s: product name */ __( 'Personalise %s', 'wtpbiz-photobook-designer' ), $product->get_name() ) ); ?></title>
	<?php wp_print_styles( 'photobook-editor' ); ?>
</head>
<body>
	<iframe id="photobook-editor"
		src="<?php echo esc_url( $iframe_url ); ?>"
		title="<?php esc_attr_e( 'Photobook editor', 'wtpbiz-photobook-designer' ); ?>"
		allow="clipboard-read; clipboard-write; fullscreen"
		allowfullscreen></iframe>

	<div id="photobook-overlay" role="status" aria-live="polite">
		<div class="pb-spinner"></div>
		<div class="pb-message"></div>
		<a class="pb-login" href="#" hidden><?php esc_html_e( 'Log in / Create account', 'wtpbiz-photobook-designer' ); ?></a>
		<button type="button" class="pb-close" hidden><?php esc_html_e( 'Back to editor', 'wtpbiz-photobook-designer' ); ?></button>
	</div>

	<div id="photobook-toast" role="status" aria-live="polite" hidden><?php /* Filled by editor.js after "Save". */ ?>
	</div>

	<?php wp_print_scripts( 'photobook-editor' ); ?>
</body>
</html>
		<?php
	}
}
