<?php
/**
 * Connection details for the Photobook (Next.js) admin.
 *
 * @package Photobook
 */

defined( 'ABSPATH' ) || exit;

class Photobook_Connection {

	/**
	 * Base URL of the Next.js admin. Override in wp-config.php with PHOTOBOOK_APP_URL for local/staging.
	 */
	public static function app_url() {
		$url = defined( 'PHOTOBOOK_APP_URL' ) ? PHOTOBOOK_APP_URL : 'https://photobook-woo.wtpbiz.com';
		return untrailingslashit( apply_filters( 'photobook_app_url', $url ) );
	}

	/**
	 * Store domain without scheme, e.g. "example.com" or "localhost/wtpbiz/photobook".
	 */
	public static function shop_domain() {
		$domain = preg_replace( '#^https?://#i', '', home_url() );
		return untrailingslashit( strtolower( $domain ) );
	}

	/**
	 * Shop name sent to the Photobook backend (it identifies the store there).
	 *
	 * Once connected, the name saved at connect time is used, so changing the Site Title later
	 * does not break the connection. Before connecting: Settings → General → Site Title.
	 */
	public static function shop_name() {
		// Saved at the first successful connect and kept from then on (also after Disconnect),
		// so changing the Site Title never changes the shop the store is registered as.
		$saved = self::saved_shop_name();
		if ( '' !== $saved ) {
			return $saved;
		}

		$name = trim( wp_strip_all_tags( html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ) );
		$name = (string) apply_filters( 'photobook_shop_name', $name );

		return '' !== $name ? $name : self::shop_domain();
	}

	/**
	 * Shop name saved at the first successful connect ('' before that).
	 */
	public static function saved_shop_name() {
		$settings = self::settings();
		return isset( $settings['shop_name'] ) ? (string) $settings['shop_name'] : '';
	}

	/**
	 * Base64-encoded shop name (same idea as the Shopify app).
	 */
	public static function shop_id() {
		return base64_encode( self::shop_name() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * Language code sent to the editor and with orders, e.g. "en", "mr", "hi", "fr"
	 * (Settings → General → Site Language; the current language with multilingual plugins).
	 *
	 * @param string $locale Locale to convert (default: the current one, e.g. "mr_IN").
	 */
	public static function language( $locale = '' ) {
		// Current visitor (no locale given): a language picked in Google Translate wins over the site language.
		$browser = '' === $locale ? self::browser_translate_language() : '';

		// Weglot translates the page output and leaves the WordPress locale as it is; ask Weglot for the page language.
		if ( '' === $locale && '' === $browser && function_exists( 'weglot_get_current_language' ) ) {
			$browser = strtolower( (string) strtok( (string) weglot_get_current_language(), '_-' ) );
		}

		$locale = '' !== $locale ? $locale : determine_locale();
		$lang   = '' !== $browser ? $browser : strtolower( (string) strtok( $locale, '_-' ) );
		return (string) apply_filters( 'photobook_language', '' !== $lang ? $lang : 'en', $locale );
	}

	/**
	 * Language the visitor translated the page to in the browser ('' if none).
	 *
	 * - GTranslate / Google Translate website widget: "googtrans" cookie, e.g. "/en/hi".
	 * - Chrome's built-in translator: no cookie; frontend.js adds ?photobook_lang=hi to the editor link.
	 */
	private static function browser_translate_language() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display language, validated below.
		$value = isset( $_GET['photobook_lang'] ) ? sanitize_text_field( wp_unslash( $_GET['photobook_lang'] ) ) : '';

		if ( '' === $value && isset( $_COOKIE['googtrans'] ) ) {
			$cookie = sanitize_text_field( wp_unslash( $_COOKIE['googtrans'] ) );
			if ( preg_match( '#^/[^/]+/([^/]+)$#', $cookie, $m ) ) {
				$value = $m[1];
			}
		}

		// "hi", "fil", "zh-CN" → "hi", "fil", "zh" (same format as the site language).
		if ( ! preg_match( '/^([a-z]{2,3})(?:[-_][a-z0-9]{2,8})?$/i', $value, $m ) ) {
			return '';
		}
		return strtolower( $m[1] );
	}

	public static function settings() {
		$settings = get_option( 'photobook_settings', array() );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Show the Personalise button automatically next to "Add to cart" (default: yes).
	 * When off, the button only appears where the [photobook_button] shortcode is placed.
	 */
	public static function auto_button_enabled() {
		$settings = self::settings();
		return ! isset( $settings['auto_button'] ) || ! empty( $settings['auto_button'] );
	}

	/**
	 * Button text on the product page (default "Personalise Design").
	 */
	public static function button_text() {
		$settings = self::settings();
		return ! empty( $settings['button_text'] ) ? $settings['button_text'] : __( 'Personalise Design', 'wtpbiz-photobook-designer' );
	}

	/**
	 * Button text on shop/category pages (default "Personalise").
	 */
	public static function shop_button_text() {
		$settings = self::settings();
		return ! empty( $settings['shop_button_text'] ) ? $settings['shop_button_text'] : __( 'Personalise', 'wtpbiz-photobook-designer' );
	}

	public static function is_connected() {
		$settings = self::settings();
		return ! empty( $settings['connected'] );
	}

	const SUBSCRIPTION_CACHE = 'photobook_subscription';

	/**
	 * Where the merchant manages/updates their plan in the Photobook admin.
	 * Override with PHOTOBOOK_BILLING_URL in wp-config.php or the photobook_billing_url filter.
	 */
	public static function billing_url() {
		$url = defined( 'PHOTOBOOK_BILLING_URL' ) ? PHOTOBOOK_BILLING_URL : self::app_url() . '/';
		return apply_filters( 'photobook_billing_url', $url );
	}

	/**
	 * Subscription of this store: GET {app}/api/subscriptions/shop?shop_id=...
	 * Cached for 1 hour (5 minutes after an error).
	 *
	 * @param bool $force Skip the cache.
	 * @return array{subscription?:array|null, error?:string}
	 */
	public static function subscription( $force = false ) {
		if ( ! self::is_connected() ) {
			return array( 'error' => __( 'Store is not connected.', 'wtpbiz-photobook-designer' ) );
		}

		if ( ! $force ) {
			$cached = get_transient( self::SUBSCRIPTION_CACHE );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$response = wp_remote_get(
			add_query_arg( 'shop_id', rawurlencode( self::shop_name() ), self::app_url() . '/api/subscriptions/shop' ),
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'    => 'application/json',
					'x-shop-id' => self::shop_name(),
				) + Photobook_Secure::auth_headers(), // Photobook key once securely connected.
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 === $code && is_array( $body ) && ! empty( $body['success'] ) ) {
			$result = array( 'subscription' => is_array( $body['subscription'] ?? null ) ? $body['subscription'] : null );
			set_transient( self::SUBSCRIPTION_CACHE, $result, HOUR_IN_SECONDS );
			return $result;
		}

		if ( 404 === $code ) {
			$result = array( 'error' => __( 'This shop was not found on Photobook. Please disconnect and connect again.', 'wtpbiz-photobook-designer' ) );
		} else {
			$result = array( 'error' => __( 'Could not check your plan right now.', 'wtpbiz-photobook-designer' ) );
		}
		set_transient( self::SUBSCRIPTION_CACHE, $result, 5 * MINUTE_IN_SECONDS );
		return $result;
	}

	/**
	 * Plan state for messages.
	 *
	 * active   – paid plan, running
	 * expiring – paid plan, ends soon
	 * free     – free plan / trial (not paid yet)
	 * expired  – plan or free trial ended, cancelled or payment failed
	 * none     – no plan yet (never paid)
	 * unknown  – could not check (server unreachable etc.)
	 *
	 * @return array{state:string, subscription:array|null, error:string}
	 */
	public static function plan_status( $force = false ) {
		$data = self::subscription( $force );
		$sub  = $data['subscription'] ?? null;

		if ( isset( $data['error'] ) ) {
			return array( 'state' => 'unknown', 'subscription' => null, 'error' => $data['error'] );
		}
		if ( ! $sub ) {
			$state = 'none';
		} else {
			$status  = strtolower( (string) ( $sub['status'] ?? '' ) );
			$plan    = strtolower( (string) ( $sub['planType'] ?? '' ) );
			$end     = ! empty( $sub['currentPeriodEnd'] ) ? strtotime( $sub['currentPeriodEnd'] ) : 0;
			$is_free = in_array( $plan, array( 'free', 'trial', 'free_trial', 'freetrial' ), true );

			if ( ! in_array( $status, array( 'active', 'trialing' ), true ) || ! empty( $sub['isFreeTrialExpired'] ) || ( $end && $end < time() ) ) {
				$state = 'expired';
			} elseif ( $is_free || empty( $sub['setupFeePaid'] ) ) {
				$state = 'free';
			} elseif ( ! empty( $sub['isExpiringSoon'] ) ) {
				$state = 'expiring';
			} else {
				$state = 'active';
			}
		}

		return array(
			'state'        => (string) apply_filters( 'photobook_plan_state', $state, $sub ),
			'subscription' => $sub,
			'error'        => '',
		);
	}

	/**
	 * Mark the store as connected (the keys are stored by Photobook_Secure).
	 *
	 * @param string $shop_name Shop name returned by Photobook.
	 */
	public static function save( $shop_name = '' ) {
		// Name given by Photobook (secure connect), else the saved name, else the current Site Title on the first connect.
		$shop_name             = '' !== $shop_name ? $shop_name : self::shop_name();
		$settings              = self::settings();
		$settings['connected'] = true;
		$settings['shop_name'] = $shop_name;
		$settings['shop_id']   = base64_encode( $shop_name ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( empty( $settings['connected_at'] ) ) {
			$settings['connected_at'] = time();
		}
		update_option( 'photobook_settings', $settings, false );
		delete_transient( self::SUBSCRIPTION_CACHE );
	}

	public static function clear() {
		delete_transient( self::SUBSCRIPTION_CACHE );
		$settings = self::settings();
		// shop_name / shop_id are kept: reconnecting uses the same registered shop.
		unset( $settings['connected'], $settings['api_key'], $settings['connected_at'] ); // api_key: left over from 1.0.1.
		update_option( 'photobook_settings', $settings, false );
	}
}
