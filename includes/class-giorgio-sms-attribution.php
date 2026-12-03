<?php
/**
 * Exact SMS attribution (1.15.0, Giorgio marketing - 30.11.2026).
 *
 * A Giorgio SMS link lands on the site as ...?gsms=<token>&utm_source=sms... (Giorgio adds it on the redirect).
 * - The token is kept in a first-party cookie (giorgio_sms, 7 days = Giorgio's longest attribution window) and in the
 *   WooCommerce session, so it survives browsing, the cart and a payment-page round trip.
 * - When an order is created (classic checkout or the block / Store API checkout) it is saved as order meta _giorgio_sms_token.
 * - The order payload sends it to Giorgio as marketingToken (see OC_StoreOS_Integration::build_order_payload) - Giorgio
 *   credits the order to that exact message. No token = no marketing credit.
 * - After an order took it, the cookie is cleared: the next order counts only if the customer clicks a message again.
 *
 * @package OC_StoreOS_Integration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class OC_Giorgio_SMS_Attribution {

    const PARAM       = 'gsms';
    const COOKIE      = 'giorgio_sms';
    const SESSION_KEY = 'giorgio_sms_token';
    const META        = '_giorgio_sms_token';
    const TTL         = 7 * DAY_IN_SECONDS;

    public function __construct() {
        add_action( 'template_redirect', array( $this, 'capture_from_url' ), 1 );
        add_action( 'woocommerce_checkout_create_order', array( $this, 'save_on_order' ), 30, 1 );
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'save_on_order' ), 30, 1 );
        add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'render_admin_line' ), 6, 1 );
    }

    /** Giorgio tokens: 5-8 chars of its own alphabet (no vowels, no 0/1). */
    public static function sanitize_token( $raw ) {
        $t = strtolower( trim( (string) $raw ) );
        return preg_match( '/^[bcdfghjkmnpqrstvwxz2-9]{5,8}$/', $t ) ? $t : '';
    }

    public function capture_from_url() {
        if ( is_admin() || ! isset( $_GET[ self::PARAM ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return;
        }
        $token = self::sanitize_token( wp_unslash( $_GET[ self::PARAM ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( '' === $token ) {
            return;
        }
        if ( ! headers_sent() ) {
            setcookie(
                self::COOKIE,
                $token,
                array(
                    'expires'  => time() + self::TTL,
                    'path'     => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
                    'domain'   => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
                    'secure'   => is_ssl(),
                    'httponly' => true,
                    'samesite' => 'Lax',
                )
            );
        }
        $_COOKIE[ self::COOKIE ] = $token;
        if ( function_exists( 'WC' ) && WC()->session ) {
            WC()->session->set( self::SESSION_KEY, $token );
        }
    }

    /** The token this visitor came with (cookie first, then the WC session). */
    public static function current_token() {
        $token = isset( $_COOKIE[ self::COOKIE ] ) ? self::sanitize_token( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
        if ( '' === $token && function_exists( 'WC' ) && WC()->session ) {
            $token = self::sanitize_token( WC()->session->get( self::SESSION_KEY ) );
        }
        return $token;
    }

    /** @param WC_Order $order */
    public function save_on_order( $order ) {
        if ( ! $order instanceof WC_Order || '' !== (string) $order->get_meta( self::META ) ) {
            return;
        }
        $token = self::current_token();
        if ( '' === $token ) {
            return;
        }
        $order->update_meta_data( self::META, $token );
        // One click, one order: a later order is credited only after another click.
        if ( ! headers_sent() ) {
            setcookie( self::COOKIE, '', array( 'expires' => time() - HOUR_IN_SECONDS, 'path' => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/', 'domain' => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '' ) );
        }
        unset( $_COOKIE[ self::COOKIE ] );
        if ( function_exists( 'WC' ) && WC()->session ) {
            WC()->session->set( self::SESSION_KEY, null );
        }
    }

    /** For the order payload: the saved token, or null. */
    public static function order_token( $order ) {
        if ( ! $order instanceof WC_Order ) {
            return null;
        }
        $t = self::sanitize_token( $order->get_meta( self::META ) );
        return '' === $t ? null : $t;
    }

    public function render_admin_line( $order ) {
        if ( null !== self::order_token( $order ) ) {
            echo '<p style="margin:4px 0;"><strong>' . esc_html__( 'מקור:', 'oc-storeos-integration' ) . '</strong> ' . esc_html__( 'הודעת SMS מ-Giorgio', 'oc-storeos-integration' ) . '</p>';
        }
    }
}
