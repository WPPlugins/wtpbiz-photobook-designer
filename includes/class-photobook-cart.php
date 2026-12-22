<?php
/**
 * Cart & order: add a personalised product (Photobook project) to the cart and keep the project ID on the order.
 *
 * @package Photobook
 */

defined( 'ABSPATH' ) || exit;

class Photobook_Cart {

	const CART_KEY       = 'photobook';
	const ORDER_META_KEY = 'photobook_project_id';

	/** Max add-to-cart requests per visitor (IP) per window. */
	const RATE_LIMIT        = 20;
	const RATE_LIMIT_WINDOW = 600; // 10 minutes.

	/**
	 * True only while the plugin itself adds a designed product (so validation lets it through).
	 *
	 * @var bool
	 */
	private static $adding_with_design = false;

	public function __construct() {
		add_action( 'wp_ajax_photobook_add_to_cart', array( $this, 'ajax_add_to_cart' ) );
		add_action( 'wp_ajax_nopriv_photobook_add_to_cart', array( $this, 'ajax_add_to_cart' ) );

		add_filter( 'woocommerce_get_item_data', array( $this, 'cart_item_data' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'save_order_item_meta' ), 10, 3 );
		add_filter( 'woocommerce_order_item_display_meta_key', array( $this, 'order_meta_label' ), 10, 2 );

		// Security: a photobook product can only be added to the cart with a design (Project ID).
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'require_design' ), 10, 6 );
		add_filter( 'woocommerce_order_again_cart_item_data', array( $this, 'order_again_data' ), 10, 2 );

		// Shop/category pages: "Personalise" link instead of a direct "Add to cart".
		add_filter( 'woocommerce_product_add_to_cart_text', array( $this, 'loop_button_text' ), 20, 2 );
		add_filter( 'woocommerce_product_add_to_cart_url', array( $this, 'loop_button_url' ), 20, 2 );
		add_filter( 'woocommerce_product_supports', array( $this, 'disable_ajax_add_to_cart' ), 20, 3 );
	}

	/**
	 * Is this product (or its variations) a photobook product?
	 *
	 * @param WC_Product $product Product.
	 */
	private static function is_photobook_product( $product ) {
		// Store disconnected: photobook products behave like normal products.
		if ( ! $product instanceof WC_Product || ! Photobook_Connection::is_connected() ) {
			return false;
		}
		if ( '' !== Photobook_Product::get_template_sku( $product ) ) {
			return true;
		}
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				if ( '' !== Photobook_Product::get_template_sku( $child_id ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Block every add-to-cart of a photobook product that does not come with a design
	 * (product page button, shop pages, ?add-to-cart= links, Store API / blocks, other plugins).
	 *
	 * @param bool  $passed         Validation result.
	 * @param int   $product_id     Product ID.
	 * @param int   $quantity       Quantity.
	 * @param int   $variation_id   Variation ID.
	 * @param array $variations     Variation attributes.
	 * @param array $cart_item_data Cart item data (passed by "Order again").
	 */
	public function require_design( $passed, $product_id, $quantity = 1, $variation_id = 0, $variations = array(), $cart_item_data = array() ) {
		if ( ! $passed || self::$adding_with_design || ! empty( $cart_item_data[ self::CART_KEY ]['project_id'] ) || ! Photobook_Connection::is_connected() ) {
			return $passed;
		}

		$sku = Photobook_Product::get_template_sku( $variation_id ? $variation_id : $product_id );
		if ( '' === $sku ) {
			return $passed; // Not a photobook product.
		}

		$product = wc_get_product( $product_id );
		wc_add_notice(
			sprintf(
				/* translators: %s: product name */
				__( 'Please personalise your design for "%s" before adding it to the cart.', 'wtpbiz-photobook-designer' ),
				$product ? $product->get_name() : ''
			),
			'error'
		);
		return false;
	}

	/**
	 * "Order again": keep the original design on the re-ordered item.
	 *
	 * @param array                 $cart_item_data Cart item data.
	 * @param WC_Order_Item_Product $item           Previous order item.
	 */
	public function order_again_data( $cart_item_data, $item ) {
		$project_id = $item->get_meta( self::ORDER_META_KEY );
		if ( $project_id ) {
			$cart_item_data[ self::CART_KEY ] = array(
				'project_id'   => $project_id,
				'template_sku' => $item->get_meta( '_photobook_template_sku' ),
			);
		}
		return $cart_item_data;
	}

	public function loop_button_text( $text, $product ) {
		return is_admin() || ! self::is_photobook_product( $product ) ? $text : Photobook_Connection::shop_button_text();
	}

	public function loop_button_url( $url, $product ) {
		return is_admin() || ! self::is_photobook_product( $product ) ? $url : $product->get_permalink();
	}

	/**
	 * No AJAX add-to-cart from shop pages for photobook products (the button becomes a plain link).
	 *
	 * @param bool       $supports Supports feature.
	 * @param string     $feature  Feature name.
	 * @param WC_Product $product  Product.
	 */
	public function disable_ajax_add_to_cart( $supports, $feature, $product ) {
		if ( 'ajax_add_to_cart' === $feature && $supports && self::is_photobook_product( $product ) ) {
			return false;
		}
		return $supports;
	}

	/**
	 * Simple per-IP rate limit for the public add-to-cart endpoint.
	 */
	private function rate_limited() {
		$ip    = WC_Geolocation::get_ip_address();
		$key   = 'photobook_rl_' . md5( $ip );
		$count = (int) get_transient( $key );

		if ( $count >= self::RATE_LIMIT ) {
			return true;
		}
		set_transient( $key, $count + 1, self::RATE_LIMIT_WINDOW );
		return false;
	}

	/**
	 * Called from the editor page when the editor sends ADD_TO_CART.
	 * Product/variation come from the editor page (server-side IDs), the project ID from the editor.
	 */
	public function ajax_add_to_cart() {
		check_ajax_referer( 'photobook_add_to_cart', 'nonce' );

		if ( ! Photobook_Connection::is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'Personalisation is currently unavailable.', 'wtpbiz-photobook-designer' ) ) );
		}

		if ( $this->rate_limited() ) {
			wp_send_json_error( array( 'message' => __( 'Too many requests. Please wait a few minutes and try again.', 'wtpbiz-photobook-designer' ) ), 429 );
		}

		$product_id   = absint( $_POST['product_id'] ?? 0 );
		$variation_id = absint( $_POST['variation_id'] ?? 0 );
		$project_id   = sanitize_text_field( wp_unslash( $_POST['project_id'] ?? '' ) );

		if ( '' === $project_id || ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $project_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid design. Please try again.', 'wtpbiz-photobook-designer' ) ) );
		}

		$added = self::add_design_to_cart( $product_id, $variation_id, $project_id );
		if ( is_wp_error( $added ) ) {
			wp_send_json_error( array( 'message' => $added->get_error_message() ) );
		}

		wp_send_json_success( array( 'cart_url' => wc_get_cart_url() ) );
	}

	/**
	 * Add a personalised product with its design (Project ID) to the cart.
	 * Used by the editor when the customer adds their design.
	 *
	 * @param int    $product_id   Product ID.
	 * @param int    $variation_id Variation ID (0 for simple products).
	 * @param string $project_id   Photobook project ID.
	 * @return string|WP_Error Cart item key, or an error with a message for the customer.
	 */
	public static function add_design_to_cart( $product_id, $variation_id, $project_id ) {
		$product_id   = absint( $product_id );
		$variation_id = absint( $variation_id );
		$product      = wc_get_product( $product_id );
		$variation    = $variation_id ? wc_get_product( $variation_id ) : null;

		if ( $variation && $variation->get_parent_id() !== $product_id ) {
			$variation = null;
		}

		if ( ! $product || 'publish' !== $product->get_status() ) {
			return new WP_Error( 'photobook_no_product', __( 'Product not found.', 'wtpbiz-photobook-designer' ) );
		}

		$sku = Photobook_Product::get_template_sku( $variation ? $variation : $product );
		if ( '' === $sku || ( $product->is_type( 'variable' ) && ! $variation ) ) {
			return new WP_Error( 'photobook_no_template', __( 'This product cannot be personalised.', 'wtpbiz-photobook-designer' ) );
		}

		if ( null === WC()->cart && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}

		$attributes = $variation ? wc_get_product_variation_attributes( $variation->get_id() ) : array();

		self::$adding_with_design = true;
		$cart_item_key            = WC()->cart->add_to_cart(
			$product->get_id(),
			1,
			$variation ? $variation->get_id() : 0,
			$attributes,
			array(
				self::CART_KEY => array(
					'project_id'   => (string) $project_id,
					'template_sku' => $sku,
				),
			)
		);
		self::$adding_with_design = false;

		if ( ! $cart_item_key ) {
			$notices = wc_get_notices( 'error' );
			wc_clear_notices();
			$message = $notices ? wp_strip_all_tags( $notices[0]['notice'] ?? '' ) : __( 'Could not add the product to the cart.', 'wtpbiz-photobook-designer' );
			return new WP_Error( 'photobook_cart', $message );
		}

		return $cart_item_key;
	}

	/**
	 * Show the design under the product name in cart/checkout.
	 *
	 * @param array $item_data Displayed data.
	 * @param array $cart_item Cart item.
	 */
	public function cart_item_data( $item_data, $cart_item ) {
		if ( ! empty( $cart_item[ self::CART_KEY ]['project_id'] ) ) {
			$item_data[] = array(
				'key'   => __( 'Project ID', 'wtpbiz-photobook-designer' ),
				'value' => $cart_item[ self::CART_KEY ]['project_id'],
			);
		}
		return $item_data;
	}

	/**
	 * Copy the project ID to the order item.
	 *
	 * @param WC_Order_Item_Product $item          Order item.
	 * @param string                $cart_item_key Cart item key.
	 * @param array                 $values        Cart item.
	 */
	public function save_order_item_meta( $item, $cart_item_key, $values ) {
		if ( empty( $values[ self::CART_KEY ]['project_id'] ) ) {
			return;
		}
		$item->add_meta_data( self::ORDER_META_KEY, $values[ self::CART_KEY ]['project_id'], true );
		$item->add_meta_data( '_photobook_template_sku', $values[ self::CART_KEY ]['template_sku'] ?? '', true );
	}

	public function order_meta_label( $display_key, $meta ) {
		$labels = array(
			self::ORDER_META_KEY      => __( 'Project ID', 'wtpbiz-photobook-designer' ),
			'_photobook_template_sku' => __( 'Photobook SKU', 'wtpbiz-photobook-designer' ),
		);
		return $labels[ $meta->key ] ?? $display_key;
	}
}
