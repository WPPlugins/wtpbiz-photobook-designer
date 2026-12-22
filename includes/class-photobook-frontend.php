<?php
/**
 * Front end: "Personalise Design" button on product pages that have a Photobook template SKU.
 *
 * @package Photobook
 */

defined( 'ABSPATH' ) || exit;

class Photobook_Frontend {

	private $rendered = false;

	public function __construct() {
		add_action( 'woocommerce_after_add_to_cart_button', array( $this, 'render_button' ) );
		add_shortcode( 'photobook_button', array( $this, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
	}

	public function register_assets() {
		wp_register_style( 'photobook-frontend', PHOTOBOOK_URL . 'assets/css/frontend.css', array(), self::asset_version( 'assets/css/frontend.css' ) );
		wp_register_script( 'photobook-frontend', PHOTOBOOK_URL . 'assets/js/frontend.js', array( 'jquery' ), self::asset_version( 'assets/js/frontend.js' ), true );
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
	 * Template SKUs for a product: simple product → its SKU; variable → SKU per variation (with parent fallback).
	 *
	 * @param WC_Product $product Product.
	 * @return array{sku:string, variations:array<int,string>}
	 */
	private function get_skus( $product ) {
		$data = array(
			'sku'        => Photobook_Product::get_template_sku( $product ),
			'variations' => array(),
		);

		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $variation_id ) {
				$sku = Photobook_Product::get_template_sku( $variation_id );
				if ( '' !== $sku ) {
					$data['variations'][ $variation_id ] = $sku;
				}
			}
		}

		return $data;
	}

	public function render_button() {
		// Automatic button next to "Add to cart" (can be turned off on the Photobook settings page).
		if ( $this->rendered || ! Photobook_Connection::auto_button_enabled() ) {
			return;
		}

		global $product;
		$html = $this->get_button_html( $product );

		if ( '' !== $html ) {
			$this->rendered = true;
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in get_button_html().
		}
	}

	/**
	 * Shortcode for custom layouts (Elementor, page builders, product descriptions):
	 *
	 * [photobook_button]
	 * [photobook_button product_id="34" text="Design your book" class="my-btn"]
	 *
	 * @param array $atts Shortcode attributes.
	 */
	public function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'product_id' => 0,
				'text'       => '',
				'class'      => '',
			),
			$atts,
			'photobook_button'
		);

		$product = $atts['product_id']
			? wc_get_product( absint( $atts['product_id'] ) )
			: ( $GLOBALS['product'] ?? null );

		// Inside an Elementor/loop context the global may be a post ID or WP_Post.
		if ( $product && ! $product instanceof WC_Product ) {
			$product = wc_get_product( $product );
		}
		if ( ! $product && is_singular( 'product' ) ) {
			$product = wc_get_product( get_queried_object_id() );
		}

		return $this->get_button_html( $product, $atts['text'], $atts['class'] );
	}

	/**
	 * @param WC_Product|null $product Product.
	 * @param string          $text    Custom button text.
	 * @param string          $class   Extra CSS classes.
	 * @return string
	 */
	private function get_button_html( $product, $text = '', $class = '' ) {
		if ( ! $product instanceof WC_Product || ! Photobook_Connection::is_connected() ) {
			return '';
		}

		$skus = $this->get_skus( $product );

		if ( '' === $skus['sku'] && empty( $skus['variations'] ) ) {
			return ''; // Not a photobook product.
		}

		wp_enqueue_style( 'photobook-frontend' );
		wp_enqueue_script( 'photobook-frontend' );

		$is_variable = $product->is_type( 'variable' );
		$text        = '' !== $text ? $text : Photobook_Connection::button_text();
		$classes     = array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', 'photobook-personalise-btn button alt ' . $class ) ) );

		// Block themes (theme.json) style buttons through .wp-element-button.
		if ( function_exists( 'wp_theme_has_theme_json' ) && wp_theme_has_theme_json() ) {
			$classes[] = 'wp-element-button';
		}

		if ( $is_variable ) {
			$classes[] = 'photobook-hidden';
		}

		// Copy the look of the theme's "Add to cart" button unless the shortcode sets its own class.
		$match_style = '' === trim( $class ) ? 1 : 0;

		// Photobook products are added to the cart from the editor, so the normal "Add to cart"
		// button and quantity box are hidden while this button is shown (per variation for variable products).
		$hide_add_to_cart = apply_filters( 'photobook_hide_add_to_cart', true, $product ) ? 1 : 0;

		// Editor link per variation (the variation ID is part of the encoded ?sku= value).
		$variation_urls = array();
		foreach ( array_keys( $skus['variations'] ) as $variation_id ) {
			$variation_urls[ $variation_id ] = Photobook_Editor::page_url( $product->get_id(), $variation_id );
		}

		ob_start();
		?>
		<button type="button"
			class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>"
			data-product-id="<?php echo esc_attr( $product->get_id() ); ?>"
			data-product-title="<?php echo esc_attr( $product->get_name() ); ?>"
			data-match-style="<?php echo esc_attr( $match_style ); ?>"
			data-hide-add-to-cart="<?php echo esc_attr( $hide_add_to_cart ); ?>"
			data-editor-url="<?php echo esc_url( Photobook_Editor::page_url( $product->get_id() ) ); ?>"
			data-template-sku="<?php echo esc_attr( $skus['sku'] ); ?>"
			data-variation-skus="<?php echo esc_attr( wp_json_encode( (object) $skus['variations'] ) ); ?>"
			data-variation-urls="<?php echo esc_attr( wp_json_encode( (object) $variation_urls ) ); ?>">
			<?php echo esc_html( apply_filters( 'photobook_button_text', $text, $product ) ); ?>
		</button>
		<?php
		return ob_get_clean();
	}
}
