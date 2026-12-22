<?php
/**
 * Product fields: link a WooCommerce product (or variation) to a Photobook template by SKU.
 *
 * @package Photobook
 */

defined( 'ABSPATH' ) || exit;

class Photobook_Product {

	const META_KEY = '_photobook_template_sku';

	public function __construct() {
		// Fields only appear once the store is connected. Saved SKUs are kept while disconnected
		// (the save handlers only run when the field is on the page) and come back after reconnecting.
		if ( ! Photobook_Connection::is_connected() ) {
			return;
		}

		// Simple / parent product: "Photobook" tab in Product data.
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product' ) );

		// Variations.
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'render_variation_field' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'save_variation' ), 10, 2 );
	}

	/**
	 * Template SKU for a product. Variations fall back to the parent product's SKU.
	 *
	 * @param int|WC_Product $product Product or ID.
	 * @return string
	 */
	public static function get_template_sku( $product ) {
		$product = wc_get_product( $product );
		if ( ! $product ) {
			return '';
		}

		$sku = (string) $product->get_meta( self::META_KEY );

		if ( '' === $sku && $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$sku    = $parent ? (string) $parent->get_meta( self::META_KEY ) : '';
		}

		return $sku;
	}

	public function add_tab( $tabs ) {
		$tabs['photobook'] = array(
			'label'    => __( 'Photobook', 'wtpbiz-photobook-designer' ),
			'target'   => 'photobook_product_data',
			'class'    => array(),
			'priority' => 65,
		);
		return $tabs;
	}

	public function render_panel() {
		global $product_object;
		?>
		<div id="photobook_product_data" class="panel woocommerce_options_panel hidden">
			<div class="options_group">
				<?php
				woocommerce_wp_text_input(
					array(
						'id'          => self::META_KEY,
						'label'       => __( 'Template SKU', 'wtpbiz-photobook-designer' ),
						'placeholder' => __( 'e.g. PB-A4-LANDSCAPE', 'wtpbiz-photobook-designer' ),
						'desc_tip'    => true,
						'description' => __( 'SKU of the template design from the Photobook admin. Leave empty to disable personalization for this product.', 'wtpbiz-photobook-designer' ),
						'value'       => $product_object ? $product_object->get_meta( self::META_KEY ) : '',
					)
				);
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * @param WC_Product $product Product being saved.
	 */
	public function save_product( $product ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the product save nonce.
		if ( ! isset( $_POST[ self::META_KEY ] ) ) {
			return;
		}
		$sku = sanitize_text_field( wp_unslash( $_POST[ self::META_KEY ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$this->update_sku( $product, $sku );
	}

	/**
	 * @param int     $loop           Variation index.
	 * @param array   $variation_data Variation data.
	 * @param WP_Post $variation      Variation post.
	 */
	public function render_variation_field( $loop, $variation_data, $variation ) {
		woocommerce_wp_text_input(
			array(
				'id'            => self::META_KEY . "_{$loop}",
				'name'          => self::META_KEY . "[{$loop}]",
				'label'         => __( 'Photobook template SKU', 'wtpbiz-photobook-designer' ),
				'placeholder'   => __( 'Same as parent', 'wtpbiz-photobook-designer' ),
				'desc_tip'      => true,
				'description'   => __( 'Leave empty to use the template SKU from the Photobook tab of the parent product.', 'wtpbiz-photobook-designer' ),
				'value'         => get_post_meta( $variation->ID, self::META_KEY, true ),
				'wrapper_class' => 'form-row form-row-full',
			)
		);
	}

	/**
	 * @param WC_Product_Variation $variation Variation being saved.
	 * @param int                  $i         Variation index.
	 */
	public function save_variation( $variation, $i ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the variations save nonce.
		if ( ! isset( $_POST[ self::META_KEY ][ $i ] ) ) {
			return;
		}
		$sku = sanitize_text_field( wp_unslash( $_POST[ self::META_KEY ][ $i ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$this->update_sku( $variation, $sku );
	}

	/**
	 * @param WC_Product $product Product or variation.
	 * @param string     $sku     Template SKU.
	 */
	private function update_sku( $product, $sku ) {
		if ( '' === $sku ) {
			$product->delete_meta_data( self::META_KEY );
		} else {
			$product->update_meta_data( self::META_KEY, $sku );
		}
	}
}
