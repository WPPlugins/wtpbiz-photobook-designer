<?php
/**
 * Saved designs: the logged-in customer's designs, kept on the Photobook service.
 *
 * The list is fetched live from Photobook (no data is stored in WordPress):
 *   GET {app}/api/draft/by-email/{email}   with header  x-shop-id: <shop name>
 *   -> { success: true, data: [ { project_id, product_name, sku, createdAt, ... } ], total }
 *
 * The "sku" field is the editor link token (base64 of {"skuData":{"productId":...}}),
 * so each saved design can be reopened in the editor and mapped to its WooCommerce product.
 *
 * My Account -> Saved designs shows the list with "Edit design" and "Add to cart".
 *
 * @package Photobook
 */

defined( 'ABSPATH' ) || exit;

class Photobook_Saved_Designs {

	const ENDPOINT   = 'saved-designs';
	const EDIT_PARAM = 'pb_project'; // Editor link: project ID of the saved design to open.
	const EP_VERSION = '1';          // Bump to flush rewrite rules when the endpoint changes.

	public function __construct() {
		add_filter( 'woocommerce_get_query_vars', array( $this, 'add_query_var' ) );
		add_action( 'init', array( $this, 'maybe_flush' ), 20 );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( $this, 'title' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( $this, 'render' ) );

		if ( ! Photobook_Connection::is_connected() ) {
			return; // Not connected: no menu item and no actions (the page shows a short notice).
		}

		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu_item' ) );
		add_action( 'wp_loaded', array( $this, 'handle_actions' ), 20 );
	}

	/* ---------------------------------------------------------------------
	 * Photobook service: list the customer's saved designs
	 * ------------------------------------------------------------------- */

	/**
	 * Saved designs (drafts) of a customer, from the Photobook service.
	 *
	 * @param string $email Customer email.
	 * @return array<int, array> List of drafts (may be empty).
	 */
	public static function fetch_drafts( $email ) {
		$email = sanitize_email( $email );
		if ( '' === $email || ! is_email( $email ) ) {
			return array();
		}

		$url = Photobook_Connection::app_url() . '/api/draft/by-email/' . rawurlencode( $email );

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'    => 'application/json',
					'x-shop-id' => Photobook_Connection::shop_name(),
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['data'] ) || ! is_array( $body['data'] ) ) {
			return array();
		}

		return $body['data'];
	}

	/**
	 * Read product/variation IDs from a draft's "sku" token (base64 of {"skuData":{...}}).
	 *
	 * @param string $sku Draft sku token.
	 * @return array{product_id:int, variation_id:int}
	 */
	private static function decode_sku( $sku ) {
		$json    = base64_decode( (string) $sku, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- decoding the editor link token.
		$data    = $json ? json_decode( $json, true ) : null;
		$sku_data = is_array( $data ) && isset( $data['skuData'] ) && is_array( $data['skuData'] ) ? $data['skuData'] : array();

		$product_id   = isset( $sku_data['productId'] ) ? absint( $sku_data['productId'] ) : 0;
		$variation_id = isset( $sku_data['varientId'] ) ? absint( $sku_data['varientId'] ) : 0;
		if ( $variation_id === $product_id ) {
			$variation_id = 0; // Simple product: varientId mirrors productId.
		}

		return array(
			'product_id'   => $product_id,
			'variation_id' => $variation_id,
		);
	}

	/**
	 * Can this design still be ordered/edited? (product published and still a Photobook product)
	 *
	 * @param int $product_id   Product ID.
	 * @param int $variation_id Variation ID (0 for simple products).
	 */
	private static function is_available( $product_id, $variation_id ) {
		if ( ! $product_id ) {
			return false;
		}
		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! $product || 'publish' !== get_post_status( $product_id ) || ! $product->is_purchasable() ) {
			return false;
		}
		return '' !== Photobook_Product::get_template_sku( $product );
	}

	/**
	 * Editor link that reopens a saved design (product page ?sku=... with the project ID added).
	 *
	 * @param int    $product_id   Product ID.
	 * @param int    $variation_id Variation ID.
	 * @param string $project_id   Photobook project ID.
	 */
	private static function edit_url( $product_id, $variation_id, $project_id ) {
		$url = Photobook_Editor::page_url( (int) $product_id, (int) $variation_id );
		if ( '' === $url || '' === (string) $project_id ) {
			return '';
		}
		return add_query_arg( self::EDIT_PARAM, rawurlencode( (string) $project_id ), $url );
	}

	/* ---------------------------------------------------------------------
	 * My Account -> Saved designs
	 * ------------------------------------------------------------------- */

	public function add_query_var( $vars ) {
		$vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $vars;
	}

	/**
	 * New endpoint -> refresh the permalink rules once (after install or update), not on every request.
	 */
	public function maybe_flush() {
		if ( get_option( 'photobook_sd_rewrite' ) !== self::EP_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'photobook_sd_rewrite', self::EP_VERSION, false );
		}
	}

	/**
	 * "Saved designs" right after "Orders".
	 *
	 * @param array $items Menu items.
	 */
	public function menu_item( $items ) {
		$label = __( 'Saved designs', 'wtpbiz-photobook-designer' );
		$new   = array();
		foreach ( $items as $key => $text ) {
			$new[ $key ] = $text;
			if ( 'orders' === $key ) {
				$new[ self::ENDPOINT ] = $label;
			}
		}
		if ( ! isset( $new[ self::ENDPOINT ] ) ) {
			$new[ self::ENDPOINT ] = $label;
		}
		return $new;
	}

	public function title() {
		return __( 'Saved designs', 'wtpbiz-photobook-designer' );
	}

	/**
	 * "Add to cart" button on the Saved designs page.
	 */
	public function handle_actions() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked below.
		$action = isset( $_POST['photobook_design_action'] ) ? sanitize_key( wp_unslash( $_POST['photobook_design_action'] ) ) : '';
		if ( 'cart' !== $action ) {
			return;
		}
		$project_id   = isset( $_POST['project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) : '';
		$product_id   = absint( $_POST['product_id'] ?? 0 );
		$variation_id = absint( $_POST['variation_id'] ?? 0 );
		// phpcs:enable

		if ( ! is_user_logged_in() ) {
			return; // Saved designs are a logged-in customer feature.
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), 'photobook_design_cart' ) ) {
			wc_add_notice( __( 'This link has expired. Please try again.', 'wtpbiz-photobook-designer' ), 'error' );
			return;
		}
		if ( '' === $project_id || ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $project_id ) || ! $product_id ) {
			wc_add_notice( __( 'This design could not be added to the cart.', 'wtpbiz-photobook-designer' ), 'error' );
			return;
		}
		if ( ! self::is_available( $product_id, $variation_id ) ) {
			wc_add_notice( __( 'This product is no longer available.', 'wtpbiz-photobook-designer' ), 'error' );
			return;
		}

		$added = Photobook_Cart::add_design_to_cart( $product_id, $variation_id, $project_id );
		if ( is_wp_error( $added ) ) {
			wc_add_notice( $added->get_error_message(), 'error' );
			return;
		}

		wc_add_notice( __( 'Your design has been added to the cart.', 'wtpbiz-photobook-designer' ) );
		wp_safe_redirect( wc_get_cart_url() );
		exit;
	}

	public function render() {
		if ( ! Photobook_Connection::is_connected() ) {
			wc_print_notice( esc_html__( 'Saved designs are currently unavailable.', 'wtpbiz-photobook-designer' ), 'notice' );
			return;
		}

		$user = wp_get_current_user();
		if ( ! $user->exists() || '' === $user->user_email ) {
			wc_print_notice( esc_html__( 'Please log in to see your saved designs.', 'wtpbiz-photobook-designer' ), 'notice' );
			return;
		}

		wp_enqueue_style( 'photobook-frontend' );
		$drafts    = self::fetch_drafts( $user->user_email );
		$btn_class = function_exists( 'wc_wp_theme_get_element_class_name' ) ? wc_wp_theme_get_element_class_name( 'button' ) : '';
		$btn_class = $btn_class ? ' ' . $btn_class : '';

		if ( ! $drafts ) {
			wc_print_notice(
				sprintf(
					'%s <a class="button" href="%s">%s</a>',
					esc_html__( 'You have no saved designs yet.', 'wtpbiz-photobook-designer' ),
					esc_url( wc_get_page_permalink( 'shop' ) ),
					esc_html__( 'Browse products', 'wtpbiz-photobook-designer' )
				),
				'notice'
			);
			return;
		}
		?>
		<p><?php esc_html_e( 'Your saved designs. Add a design to your cart, or open it in the editor to make changes.', 'wtpbiz-photobook-designer' ); ?></p>

		<table class="woocommerce-orders-table shop_table shop_table_responsive my_account_orders photobook-saved-designs">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Design', 'wtpbiz-photobook-designer' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Saved on', 'wtpbiz-photobook-designer' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'wtpbiz-photobook-designer' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $drafts as $draft ) :
					if ( ! is_array( $draft ) ) {
						continue;
					}
					$project_id = isset( $draft['project_id'] ) ? (string) $draft['project_id'] : '';
					$name       = isset( $draft['product_name'] ) && '' !== $draft['product_name']
						? (string) $draft['product_name']
						: __( 'Saved design', 'wtpbiz-photobook-designer' );
					$ids          = self::decode_sku( $draft['sku'] ?? '' );
					$product_id   = $ids['product_id'];
					$variation_id = $ids['variation_id'];
					$available    = self::is_available( $product_id, $variation_id );
					$product      = $product_id ? wc_get_product( $variation_id ? $variation_id : $product_id ) : null;

					$saved_raw = isset( $draft['createdAt'] ) ? (string) $draft['createdAt'] : '';
					$saved_ts  = $saved_raw ? strtotime( $saved_raw ) : 0;

					$image = $product ? $product->get_image( 'woocommerce_gallery_thumbnail' ) : wc_placeholder_img( 'woocommerce_gallery_thumbnail' );
					$edit  = $available ? self::edit_url( $product_id, $variation_id, $project_id ) : '';
					?>
					<tr>
						<td data-title="<?php esc_attr_e( 'Design', 'wtpbiz-photobook-designer' ); ?>">
							<div class="photobook-design">
								<?php echo wp_kses_post( $image ); ?>
								<strong><?php echo esc_html( $name ); ?></strong>
							</div>
						</td>
						<td data-title="<?php esc_attr_e( 'Saved on', 'wtpbiz-photobook-designer' ); ?>">
							<?php echo esc_html( $saved_ts ? date_i18n( get_option( 'date_format' ), $saved_ts ) : '' ); ?>
						</td>
						<td class="photobook-design-actions">
							<?php if ( $available ) : ?>
								<form method="post" action="">
									<?php wp_nonce_field( 'photobook_design_cart' ); ?>
									<input type="hidden" name="project_id" value="<?php echo esc_attr( $project_id ); ?>">
									<input type="hidden" name="product_id" value="<?php echo esc_attr( $product_id ); ?>">
									<input type="hidden" name="variation_id" value="<?php echo esc_attr( $variation_id ); ?>">
									<button type="submit" class="button alt<?php echo esc_attr( $btn_class ); ?>" name="photobook_design_action" value="cart">
										<?php esc_html_e( 'Add to cart', 'wtpbiz-photobook-designer' ); ?>
									</button>
								</form>
								<?php if ( '' !== $edit ) : ?>
									<a class="button<?php echo esc_attr( $btn_class ); ?>" href="<?php echo esc_url( $edit ); ?>">
										<?php esc_html_e( 'Edit design', 'wtpbiz-photobook-designer' ); ?>
									</a>
								<?php endif; ?>
							<?php else : ?>
								<small><?php esc_html_e( 'This product is no longer available.', 'wtpbiz-photobook-designer' ); ?></small>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
