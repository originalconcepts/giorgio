<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class OC_StoreOS_Integration {
    const OPTION_GROUP   = 'oc_storeos_integration_options_group';
    const OPTION_NAME    = 'oc_storeos_integration_options';
    const META_SYNCED    = '_oc_storeos_synced';
    const META_LAST_ERR  = '_oc_storeos_last_error';
    const META_LAST_SYNC = '_oc_storeos_last_sync';

    /** Hash of the last OrderPayment v2 payload Giorgio accepted — cross-request duplicate guard. */
    const META_PAYMENT_WEBHOOK_V2_HASH = '_oc_storeos_payment_webhook_v2_hash';

    /**
     * Uploads-relative directory for the REST logs. Dot-prefixed on purpose: these servers serve
     * wp-content/uploads as static files, so the previous 'giorgio' directory handed the logs —
     * customer names, phones, addresses, order contents, Cardcom deal numbers and, in
     * Giorgio-owns-capture mode, the card token — to anyone who guessed the URL. A dot-named
     * directory is refused by the web server, so the files stay readable to the site and to
     * support tooling but not to the public.
     */
    const REST_INCOMING_LOG_DIR = '.giorgio';

    /** @var string Log file name (under REST_INCOMING_LOG_DIR or WP_CONTENT_DIR fallback). */
    const REST_INCOMING_LOG_FILE = 'incoming-rest-orders.log';

    /**
     * Outgoing (WooCommerce → Giorgio/Giorgio) payload log file. Same directory as the incoming log.
     */
    const REST_OUTGOING_LOG_FILE = 'outgoing-rest-orders.log';

    /**
     * Transient: hash of last successful WooCommerce/Order JSON per order (duplicate POST guard).
     */
    const TRANSIENT_OUT_ORDER_HASH_PREFIX = 'oc_storeos_out_order_hash_';

    /** Seconds: ignore identical outgoing Order payload when repeated (double webhook / HTTP retry). */
    const OUT_ORDER_DEDUP_TTL = 45;

    /**
     * Cross-request lock rows in wp_options ({@see acquire_lock}). Every guard that came before this one
     * — META_SYNCED, the payload-hash transient, the per-request static flags — is read BEFORE the work
     * and written AFTER it, so two PHP processes that enter within the same few seconds both pass.
     */
    const LOCK_OPTION_PREFIX = 'oc_storeos_lock_';

    /** Seconds after which a lock row is considered abandoned (request died mid-flight) and may be taken. */
    const LOCK_TTL = 120;

    /**
     * Payment-method row: "do not send order to Giorgio for this gateway" (per-method override).
     */
    const PAYMENT_METHOD_SEND_ORDER_STATUS_OFF = '__oc_storeos_send_order_off__';

    /**
     * Cardcom internal deal number stored on the order by the gateway (preferred transaction id for OrderPayment).
     */
    const META_CARDCOM_PAYMENT_ID = 'Cardcom Payment ID';

    /**
     * Cardcom internal deal number from woo-cardcom-payment-gateway (J5 / capture / token charge).
     */
    const META_CARDCOM_INTERNAL_DEAL_NUMBER = 'CardcomInternalDealNumber';

    /**
     * woo-cardcom-payment-gateway flag: has the J5 hold actually been charged ('no' while pending).
     * The ONLY meta that says the money moved — the deal number above is written at the
     * AUTHORIZATION stage and survives a failed capture. {@see get_cardcom_capture_state}.
     */
    const META_CARDCOM_CHARGE_CAPTURED = 'cardcom_charge_captured';

    /**
     * Saved Cardcom token expiry month/year on the order (woo-cardcom-payment-gateway).
     */
    const META_CARDCOM_TOKEN_EXPIRY_MONTH = 'CardcomToken_expiry_month';
    const META_CARDCOM_TOKEN_EXPIRY_YEAR  = 'CardcomToken_expiry_year';

    /**
     * Number of Cardcom installments on the order (woo-cardcom-payment-gateway).
     */
    const META_CARDCOM_NUM_OF_PAYMENTS = 'cardcom_NumOfPayments';

    /**
     * Masked card number / last digits from Cardcom (woo-cardcom-payment-gateway).
     */
    const META_CARDCOM_CC_NUMBER = 'cc_number';

    /**
     * WooCommerce payment method id for Cardcom (woo-cardcom-payment-gateway).
     */
    const GATEWAY_CARDCOM = 'cardcom';

    /**
     * WooCommerce payment method id for PayPlus (payplus-payment-gateway — vendor plugin, verified
     * against includes/wc_payplus_gateway.php:23 `public $id = 'payplus-payment-gateway'`). We only ever
     * match this exact id, not the wallet sub-gateway ids (payplus-payment-gateway-applepay/-googlepay/
     * etc.) — this integration treats wallets as tabs on the one hosted page, not separate WC gateways,
     * so the store should keep only this main gateway selectable.
     */
    const GATEWAY_PAYPLUS = 'payplus-payment-gateway';

    /**
     * PayPlus card-flow gateway ids: the main gateway and the sub-gateways that extend it with the same
     * J5 hold, token and transaction meta (vendor includes/wc_payplus_subgateways.php). PayPlus also
     * rewrites the order's payment method to the wallet actually used (wc_payplus_gateway.php, method map:
     * apple-pay → payplus-payment-gateway-applepay), so an Apple Pay / Google Pay order paid on the main
     * page arrives here with the wallet id (PEPE #13846, 25/11/2026: no handover, Giorgio could not charge).
     * Not bit / MULTIPASS / PayPal / gift cards: those are not card holds.
     */
    const PAYPLUS_CARD_GATEWAYS = array(
        'payplus-payment-gateway',
        'payplus-payment-gateway-applepay',
        'payplus-payment-gateway-googlepay',
        'payplus-payment-gateway-hostedfields',
    );

    /** True for the PayPlus gateway and its card-flow wallets (see PAYPLUS_CARD_GATEWAYS). */
    protected static function is_payplus_card_gateway( $gateway_id ) {
        return in_array( (string) $gateway_id, self::PAYPLUS_CARD_GATEWAYS, true );
    }

    /**
     * PayPlus transaction_uid (payplus-payment-gateway) — unlike Cardcom's token+approval pair, PayPlus
     * captures/refunds/voids using the SAME id the checkout authorization returned.
     */
    const META_PAYPLUS_TRANSACTION_UID = 'payplus_transaction_uid';

    /** Installments the customer chose at checkout (payplus-payment-gateway). */
    const META_PAYPLUS_NUMBER_OF_PAYMENTS = 'payplus_number_of_payments';

    /** Last 4 card digits from PayPlus (payplus-payment-gateway). */
    const META_PAYPLUS_FOUR_DIGITS = 'payplus_four_digits';

    /** Card brand from PayPlus (payplus-payment-gateway). */
    const META_PAYPLUS_BRAND_NAME = 'payplus_brand_name';

    /** Checkout token PayPlus issued for the card (payplus-payment-gateway, create_token). */
    const META_PAYPLUS_TOKEN_UID = 'payplus_token_uid';

    /** PayPlus checkout response JSON (flat: customer_uid, terminal_uid, cashier_uid). */
    const META_PAYPLUS_RESPONSE = 'payplus_response';

    /** PayPlus IPN/callback JSON (the same ids under data). */
    const META_PAYPLUS_CALLBACK_RESPONSE = 'payplus_callback_response';

    /**
     * payplus-payment-gateway's OWN double-capture guard (checked by its manual "Make Payment" wp-admin
     * action before allowing another capture click) — Giorgio writes this defensively after it charges,
     * so an accidental manual click in wp-admin cannot double-charge. Same defensive purpose as
     * META_CARDCOM_CHARGE_CAPTURED, different mechanism (an amount, not a yes/no flag).
     */
    const META_PAYPLUS_CHARGED_J5_AMOUNT = 'payplus_charged_j5_amount';

    /**
     * WooCommerce logger source (WooCommerce → Status → Logs).
     */
    const WC_LOG_SOURCE = 'giorgio';

    /**
     * REST namespace for inbound Giorgio calls. The new brand namespace is primary; the legacy
     * namespace is still registered as an alias so the Giorgio backend keeps working until it is
     * updated to call the new one. The settings page shows the primary namespace only.
     */
    const REST_NAMESPACE        = 'giorgio/v1';
    const REST_NAMESPACE_LEGACY = 'oc-storeos/v1';

    /**
     * Preferred header name for the inbound shared secret (Giorgio → WooCommerce).
     * `X-Api-Key` and `Authorization: Bearer <token>` are also accepted for symmetry
     * with the outbound calls.
     */
    const HEADER_INCOMING_TOKEN = 'X-OC-Giorgio-Token';

    /**
     * Inbound auth enforcement modes (option `incoming_auth_mode`).
     * - off     : no checking (legacy behavior). Default, so updating never breaks a live site.
     * - log     : verify + log the result, but allow every request through (rollout / debugging).
     * - enforce : reject (HTTP 401) when the secret is configured and the request token is missing/wrong.
     */
    const INCOMING_AUTH_MODE_OFF     = 'off';
    const INCOMING_AUTH_MODE_LOG     = 'log';
    const INCOMING_AUTH_MODE_ENFORCE = 'enforce';

    /**
     * Guard against nested / duplicate dispatch in the same request (e.g. payment_complete + status completed).
     *
     * @var array<int, bool>
     */
    protected static $payment_webhook_v2_dispatching = array();

    /**
     * Same PHP request: skip sending an identical successful payload twice (payment_complete + completed).
     *
     * @var array<int, string> order_id => md5( json payload )
     */
    protected static $payment_webhook_v2_ok_payload_hash = array();

    /**
     * One outgoing Order sync per order per HTTP request (avoid double POST from status + REST echo).
     *
     * @var array<int, true>
     */
    protected static $outgoing_sync_after_creation_done = array();

    /**
     * Re-entrancy guard for the HPOS-safe `woocommerce_update_order` Cardcom trigger,
     * so meta saved by our own dispatch cannot recurse into another dispatch.
     *
     * @var array<int, true>
     */
    protected static $cardcom_order_save_trigger_running = array();

    /**
     * Singleton instance.
     *
     * @var OC_StoreOS_Integration|null
     */
    protected static $instance = null;

    /**
     * Get singleton instance.
     *
     * @return OC_StoreOS_Integration
     */
    public static function get_instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Constructor.
     */
    private function __construct() {
        // Admin settings.
        add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );

        // "Settings" link on the Plugins list row.
        if ( defined( 'OC_STOREOS_INTEGRATION_PLUGIN_FILE' ) ) {
            add_filter(
                'plugin_action_links_' . plugin_basename( OC_STOREOS_INTEGRATION_PLUGIN_FILE ),
                array( $this, 'add_settings_action_link' )
            );
        }

        // Add optional percentage fee to the cart/checkout totals.
        add_action( 'woocommerce_cart_calculate_fees', array( $this, 'add_order_percentage_fee' ), 20, 1 );
        add_action( 'wp_head', array( $this, 'render_fee_tooltip_styles' ) );

        // REST API.
        add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
        add_action( 'deliz_marketing_consent_changed', array( $this, 'on_marketing_consent_changed' ), 10, 4 );
        add_action( 'oc_storeos_push_consent', array( $this, 'push_customer_consent' ), 10, 2 );
        add_filter( 'rest_pre_dispatch', array( $this, 'log_rest_orders_pre_dispatch' ), 5, 3 );

        // Outgoing order: sync when the order hits the effective WC status for that order's payment method (not on creation).
        add_action( 'woocommerce_order_status_changed', array( $this, 'handle_order_status_for_storeos_outgoing' ), 20, 4 );

        // Payment webhook (Woo → Giorgio OrderPayment), new format — late so Cardcom meta is saved first.
        add_action( 'woocommerce_payment_complete', array( $this, 'handle_payment_complete_webhook_v2' ), 99, 1 );
        add_action( 'woocommerce_order_status_changed', array( $this, 'handle_order_completed_payment_webhook_v2' ), 99, 4 );

        // Safety net: if an order is already completed and Cardcom transaction meta is saved later,
        // send OrderPayment v2 right after the meta is persisted.
        add_action( 'updated_post_meta', array( $this, 'maybe_send_payment_webhook_v2_after_cardcom_meta_saved' ), 20, 4 );
        add_action( 'added_post_meta', array( $this, 'maybe_send_payment_webhook_v2_after_cardcom_meta_saved' ), 20, 4 );

        // HPOS-safe complementary trigger: under custom order tables the postmeta hooks above do not
        // fire for order meta, so also re-check on order save (cheap no-op unless a Cardcom deal exists).
        add_action( 'woocommerce_update_order', array( $this, 'maybe_trigger_after_order_save_for_cardcom' ), 20, 2 );

        // Retry outgoing order shortly when waiting for Cardcom transaction meta.
        add_action( 'oc_storeos_retry_outgoing_order_after_cardcom_tx', array( $this, 'retry_outgoing_order_after_cardcom_tx' ), 10, 1 );

        // Cardcom מתחבר ל־woocommerce_order_status_completed בעדיפות 10; ריענון סכום ב־DB לפני כן (מתעלמים מתוסף Cardcom).
        add_action( 'woocommerce_order_status_completed', array( $this, 'maybe_refresh_order_totals_before_cardcom_capture' ), 5, 2 );

        // Giorgio-owns-capture mode: the Cardcom gateway must never charge (Giorgio does, at picking).
        // Unhook its capture callbacks once gateways exist; the priority-5 handlers above/below also
        // unhook as a fallback right before the gateway's priority-10 callback would run.
        add_action( 'wp_loaded', array( $this, 'maybe_unhook_cardcom_gateway_capture' ), 20 );
        add_action( 'woocommerce_order_status_processing', array( $this, 'maybe_unhook_cardcom_gateway_capture' ), 5, 0 );
        add_action( 'oc_storeos_giorgio_handover_backfill', array( $this, 'run_giorgio_handover_backfill' ), 10, 2 );

        // Make sure Giorgio-created orders have a nice, readable address
        // in the WooCommerce order screen preview, even when OC Woo Shipping
        // overrides the default formatting.
        add_filter( 'woocommerce_order_get_formatted_billing_address', array( $this, 'filter_formatted_billing_address' ), 20, 2 );
        add_filter( 'woocommerce_order_get_formatted_shipping_address', array( $this, 'filter_formatted_shipping_address' ), 20, 2 );
    }

    /**
     * When Cardcom transaction meta is saved after the order is already completed,
     * trigger OrderPayment v2 dispatch (same flow as handle_order_completed_payment_webhook_v2).
     *
     * @param int    $meta_id     Meta row ID.
     * @param int    $object_id   Post ID (order).
     * @param string $meta_key    Meta key.
     * @param mixed  $_meta_value Meta value.
     */
    public function maybe_send_payment_webhook_v2_after_cardcom_meta_saved( $meta_id, $object_id, $meta_key, $_meta_value ) {
        if ( self::META_CARDCOM_PAYMENT_ID !== (string) $meta_key && self::META_CARDCOM_INTERNAL_DEAL_NUMBER !== (string) $meta_key ) {
            return;
        }
        $v = is_scalar( $_meta_value ) ? trim( (string) $_meta_value ) : '';
        if ( '' === $v || '0' === $v ) {
            return;
        }
        if ( ! is_numeric( $object_id ) || (int) $object_id < 1 ) {
            return;
        }

        // NB: do not gate on get_post_type() === 'shop_order'. Under HPOS the order is not a post,
        // so that check would wrongly reject. wc_get_order() resolves the id in both storage modes;
        // the instanceof check below is the real guard.
        $order = wc_get_order( (int) $object_id );
        if ( ! $order instanceof WC_Order ) {
            return;
        }

        $this->maybe_debug_log( sprintf( '[OC Giorgio] cardcom meta saved (postmeta hook). order_id=%d meta_key=%s', (int) $object_id, (string) $meta_key ) );
        $this->process_cardcom_meta_present_for_order( $order, 'postmeta_hook' );
    }

    /**
     * HPOS-safe complementary trigger. Under custom order tables the postmeta hooks do not fire for
     * order meta, so we also re-check whenever an order is saved. Cheap no-op unless a Cardcom deal
     * number is present on the order. Guarded against re-entrancy from our own meta saves.
     *
     * @param int            $order_id Order ID.
     * @param WC_Order|mixed $order    Order instance (passed by recent WooCommerce).
     */
    public function maybe_trigger_after_order_save_for_cardcom( $order_id, $order = null ) {
        $order_id = (int) $order_id;
        if ( $order_id < 1 ) {
            return;
        }
        if ( ! empty( self::$cardcom_order_save_trigger_running[ $order_id ] ) ) {
            return;
        }
        if ( ! $order instanceof WC_Order ) {
            $order = wc_get_order( $order_id );
        }
        if ( ! $order instanceof WC_Order ) {
            return;
        }

        $deal = trim( (string) $order->get_meta( self::META_CARDCOM_PAYMENT_ID, true ) );
        if ( '' === $deal ) {
            $deal = trim( (string) $order->get_meta( self::META_CARDCOM_INTERNAL_DEAL_NUMBER, true ) );
        }
        if ( '' === $deal || '0' === $deal ) {
            return; // No Cardcom transaction yet — nothing to trigger.
        }

        self::$cardcom_order_save_trigger_running[ $order_id ] = true;
        try {
            $this->process_cardcom_meta_present_for_order( $order, 'order_save_hook' );
        } finally {
            unset( self::$cardcom_order_save_trigger_running[ $order_id ] );
        }
    }

    /**
     * Shared logic once a Cardcom transaction id is known to exist on the order:
     * (1) send the outgoing Order to Giorgio if the order sits at its trigger status and is not yet synced;
     * (2) send the OrderPayment v2 webhook when the order is completed.
     * Both downstream calls are independently de-duplicated, so invoking this from several hooks is safe.
     *
     * @param WC_Order $order  Order.
     * @param string   $source Label for logging (which hook called).
     */
    protected function process_cardcom_meta_present_for_order( WC_Order $order, $source = '' ) {
        if ( ! $order instanceof WC_Order ) {
            return;
        }
        $order_id = $order->get_id();

        $trigger = $this->get_effective_send_order_to_storeos_status_for_order( $order );
        if ( '' !== (string) $trigger
            && self::PAYMENT_METHOD_SEND_ORDER_STATUS_OFF !== (string) $trigger
            && (string) $order->get_status() === (string) $trigger
            && (int) $order->get_meta( self::META_SYNCED, true ) !== 1
        ) {
            $this->oc_storeos_wc_log(
                'info',
                sprintf(
                    'Outgoing Order: Cardcom transaction present — triggering order sync. order_id=%d status=%s trigger=%s source=%s',
                    (int) $order_id,
                    (string) $order->get_status(),
                    (string) $trigger,
                    (string) $source
                ),
                array( 'order_id' => (int) $order_id )
            );
            $this->send_outgoing_when_order_enters( $order );
        }

        if ( 'completed' === (string) $order->get_status() ) {
            // Giorgio-owns-capture: Giorgio charged and pushed the paid state here; nothing to report back.
            if ( self::GATEWAY_CARDCOM === (string) $order->get_payment_method()
                && $this->giorgio_owns_cardcom_capture() ) {
                return;
            }

            // Save/meta hooks run after the `completed` status is persisted but BEFORE the gateway's
            // capture hook (`woocommerce_order_status_completed`, priority 10) has finished charging
            // the J5 hold, so the capture flag still reads 'no' and the dispatch would report
            // `failed: cardcom_capture_not_confirmed` for a charge that succeeds seconds later
            // (zano-dagim order 43663: "failed" sent at 10:33:31, capture succeeded 10:33:33).
            // A genuine capture failure is still reported: `woocommerce_order_status_changed`
            // (priority 99) fires after the capture hook and dispatches with the persisted outcome.
            if ( 'cardcom' === $this->resolve_storeos_payment_gateway_profile( $order )
                && 'not_captured' === $this->get_cardcom_capture_state( $order ) ) {
                $this->oc_storeos_wc_log(
                    'info',
                    sprintf(
                        'OrderPayment v2: not dispatching from save/meta hook — Cardcom capture not confirmed yet (possibly mid-capture). Leaving the report to the status-transition hooks. order_id=%d source=%s',
                        (int) $order_id,
                        (string) $source
                    ),
                    array( 'order_id' => (int) $order_id )
                );
                return;
            }

            $this->oc_storeos_wc_log(
                'info',
                sprintf(
                    'OrderPayment v2: Cardcom transaction present on completed order — triggering dispatch. order_id=%d source=%s',
                    (int) $order_id,
                    (string) $source
                ),
                array( 'order_id' => (int) $order_id )
            );
            $this->maybe_send_order_payment_webhook_v2( $order );
        }
    }

    /**
     * Scheduled retry: after Cardcom transaction meta is expected to exist, re-attempt outgoing order sync.
     *
     * @param int $order_id Order ID.
     */
    public function retry_outgoing_order_after_cardcom_tx( $order_id ) {
        $order_id = (int) $order_id;
        if ( $order_id < 1 ) {
            return;
        }
        $order = wc_get_order( $order_id );
        if ( ! $order instanceof WC_Order ) {
            return;
        }
        if ( (int) $order->get_meta( self::META_SYNCED, true ) === 1 ) {
            return;
        }
        $this->maybe_debug_log( sprintf( '[OC Giorgio] Outgoing Order: scheduled retry running. order_id=%d status=%s', (int) $order_id, (string) $order->get_status() ) );
        $this->send_outgoing_when_order_enters( $order );
    }

    /**
     * Improve formatted billing address preview for Giorgio-created orders.
     *
     * @param string   $formatted The current formatted address string.
     * @param WC_Order $order     Order object.
     *
     * @return string
     */
    public function filter_formatted_billing_address( $formatted, $order ) {
        if ( ! $order instanceof WC_Order ) {
            return $formatted;
        }

        // Only touch orders that came from the external system.
        $external_id = $order->get_meta( '_oc_storeos_external_order_id', true );
        if ( '' === (string) $external_id ) {
            return $formatted;
        }

        $street  = trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() );
        $city    = $order->get_billing_city();
        $zip     = $order->get_billing_postcode();

        $parts = array();
        if ( '' !== $street ) {
            $parts[] = $street;
        }
        if ( '' !== $city ) {
            $parts[] = $city;
        }
        if ( '' !== $zip ) {
            $parts[] = $zip;
        }

        if ( empty( $parts ) ) {
            return $formatted;
        }

        return implode( ', ', $parts );
    }

    /**
     * Improve formatted shipping address preview for Giorgio-created orders.
     *
     * @param string   $formatted The current formatted address string.
     * @param WC_Order $order     Order object.
     *
     * @return string
     */
    public function filter_formatted_shipping_address( $formatted, $order ) {
        if ( ! $order instanceof WC_Order ) {
            return $formatted;
        }

        $external_id = $order->get_meta( '_oc_storeos_external_order_id', true );
        if ( '' === (string) $external_id ) {
            return $formatted;
        }

        $street  = trim( $order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2() );
        $city    = $order->get_shipping_city();
        $zip     = $order->get_shipping_postcode();

        // Fallback to billing if shipping fields are empty.
        if ( '' === $street && '' === $city && '' === $zip ) {
            $street = trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() );
            $city   = $order->get_billing_city();
            $zip    = $order->get_billing_postcode();
        }

        $parts = array();
        if ( '' !== $street ) {
            $parts[] = $street;
        }
        if ( '' !== $city ) {
            $parts[] = $city;
        }
        if ( '' !== $zip ) {
            $parts[] = $zip;
        }

        if ( empty( $parts ) ) {
            return $formatted;
        }

        return implode( ', ', $parts );
    }

    /**
     * Register REST API routes.
     */
    public function register_rest_routes() {
        // Register the order endpoints under the new brand namespace AND the legacy namespace,
        // so Giorgio's existing calls keep working until its backend is pointed at the new one.
        foreach ( array( self::REST_NAMESPACE, self::REST_NAMESPACE_LEGACY ) as $ns ) {
            register_rest_route(
                $ns,
                '/orders',
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array( $this, 'rest_create_order' ),
                    'permission_callback' => array( $this, 'rest_check_incoming_auth' ),
                )
            );

            register_rest_route(
                $ns,
                '/customer-consent',
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array( $this, 'rest_customer_consent' ),
                    'permission_callback' => array( $this, 'rest_check_incoming_auth_strict' ),
                )
            );

            register_rest_route(
                $ns,
                '/default-closing-dates',
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array( $this, 'rest_update_default_closing_dates' ),
                    'permission_callback' => array( $this, 'rest_check_incoming_auth' ),
                    'args'                => array(),
                )
            );
        }

        // Giorgio product labels probe (used by external product sync).
        register_rest_route(
            'ed/v1',
            '/capabilities',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'rest_ed_capabilities' ),
                'permission_callback' => array( $this, 'rest_check_incoming_auth' ),
            )
        );

        register_rest_route(
            'ed/v1',
            '/wolt',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'rest_ed_wolt' ),
                'permission_callback' => array( $this, 'rest_check_incoming_auth' ),
            )
        );
    }

    /**
     * Permission callback for every inbound Giorgio/Giorgio REST route.
     *
     * Compares a shared secret (option `incoming_api_token`) against the request token, read from
     * {@see HEADER_INCOMING_TOKEN}, `X-Api-Key`, or `Authorization: Bearer <token>` (first match wins).
     * Comparison is constant-time ({@see hash_equals}).
     *
     * Behavior is staged via option `incoming_auth_mode` so updating a live site never breaks the
     * integration before Giorgio starts sending the header:
     * - off     → always allow (legacy). No checking, no log.
     * - log     → always allow, but record the auth result so the rollout can be verified.
     * - enforce → reject with 401 when a secret is configured and the token is missing/wrong.
     *             If no secret is configured yet, allow + log a warning (fail-open while unconfigured,
     *             so enforce can never lock Giorgio out by accident).
     *
     * @param WP_REST_Request $request Request.
     * @return true|WP_Error True to allow; WP_Error (401) to block.
     */
    /**
     * Strict auth for routes that change customer data (customer-consent): a secret MUST be configured and
     * the request MUST present it — regardless of incoming_auth_mode (whose off/log/unconfigured states fail
     * open for the legacy order routes). Otherwise anyone could subscribe / unsubscribe customers by phone.
     */
    public function rest_check_incoming_auth_strict( $request ) {
        $options = $this->get_options();
        // Accepted: the incoming token, or the plugin's API token - the key this store already shares with Giorgio
        // (Giorgio's Site.InternalApiKey), so consent sync works with no extra setup (1.14.1).
        $accepted = array_filter( array(
            isset( $options['incoming_api_token'] ) ? (string) $options['incoming_api_token'] : '',
            isset( $options['api_token'] ) ? (string) $options['api_token'] : '',
        ), static function ( $t ) { return '' !== trim( $t ); } );
        if ( empty( $accepted ) ) {
            return new WP_Error( 'oc_storeos_incoming_token_not_configured', 'Incoming token is not configured on this site.', array( 'status' => 401 ) );
        }
        $presented = $this->get_presented_incoming_token( $request );
        if ( '' !== $presented ) {
            foreach ( $accepted as $expected ) {
                if ( hash_equals( trim( $expected ), $presented ) ) {
                    return true;
                }
            }
        }
        return new WP_Error( 'oc_storeos_incoming_unauthorized', 'Unauthorized.', array( 'status' => 401 ) );
    }

    public function rest_check_incoming_auth( $request ) {
        $options   = $this->get_options();
        $mode      = isset( $options['incoming_auth_mode'] ) ? (string) $options['incoming_auth_mode'] : self::INCOMING_AUTH_MODE_OFF;
        $expected  = isset( $options['incoming_api_token'] ) ? (string) $options['incoming_api_token'] : '';
        if ( ! in_array( $mode, array( self::INCOMING_AUTH_MODE_OFF, self::INCOMING_AUTH_MODE_LOG, self::INCOMING_AUTH_MODE_ENFORCE ), true ) ) {
            $mode = self::INCOMING_AUTH_MODE_OFF;
        }

        // Escape hatch (e.g. to allow an external WAF/mTLS layer to own auth instead).
        if ( true === apply_filters( 'oc_storeos_bypass_incoming_auth', false, $request ) ) {
            return true;
        }

        // Mode "off": preserve legacy behavior exactly — no checking, no logging.
        if ( self::INCOMING_AUTH_MODE_OFF === $mode ) {
            return true;
        }

        $presented   = $this->get_presented_incoming_token( $request );
        $has_secret  = ( '' !== $expected );
        $has_token   = ( '' !== $presented );
        $matched     = ( $has_secret && $has_token && hash_equals( $expected, $presented ) );

        $route       = method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
        $remote_ip   = function_exists( 'rest_get_ip_address' )
            ? rest_get_ip_address()
            : ( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );

        $this->log_rest_incoming_order( array(
            'time_utc'   => gmdate( 'c' ),
            'remote_ip'  => $remote_ip,
            'result'     => 'auth',
            'route'      => $route,
            'mode'       => $mode,
            'has_secret' => $has_secret ? 'yes' : 'no',
            'has_token'  => $has_token ? 'yes' : 'no',
            'matched'    => $matched ? 'yes' : 'no',
        ) );

        // Mode "log": never block — only observe. Lets you confirm Giorgio sends the header correctly
        // before flipping to "enforce".
        if ( self::INCOMING_AUTH_MODE_LOG === $mode ) {
            return true;
        }

        // Mode "enforce".
        if ( ! $has_secret ) {
            // Fail-open while unconfigured so "enforce" can't accidentally lock the integration out.
            $this->oc_storeos_wc_log(
                'warning',
                sprintf( 'Inbound auth: enforce mode but no incoming_api_token configured — allowing request. route=%s ip=%s', $route, $remote_ip ),
                array( 'route' => $route )
            );
            return true;
        }

        if ( $matched ) {
            return true;
        }

        $this->oc_storeos_wc_log(
            'notice',
            sprintf( 'Inbound auth: rejected request (token missing/invalid). route=%s ip=%s has_token=%s', $route, $remote_ip, $has_token ? 'yes' : 'no' ),
            array( 'route' => $route )
        );

        return new WP_Error(
            'oc_storeos_unauthorized',
            __( 'Unauthorized.', 'oc-storeos-integration' ),
            array( 'status' => 401 )
        );
    }

    /**
     * Read the inbound shared secret from the request headers.
     * Order of precedence: {@see HEADER_INCOMING_TOKEN}, then `X-Api-Key`, then `Authorization: Bearer <token>`.
     *
     * @param WP_REST_Request $request Request.
     * @return string Token string, or '' when none is present.
     */
    protected function get_presented_incoming_token( $request ) {
        if ( ! ( $request instanceof WP_REST_Request ) ) {
            return '';
        }

        $token = (string) $request->get_header( self::HEADER_INCOMING_TOKEN );
        if ( '' !== trim( $token ) ) {
            return trim( $token );
        }

        $token = (string) $request->get_header( 'X-Api-Key' );
        if ( '' !== trim( $token ) ) {
            return trim( $token );
        }

        $auth = (string) $request->get_header( 'Authorization' );
        if ( '' !== trim( $auth ) && stripos( $auth, 'Bearer ' ) === 0 ) {
            return trim( substr( $auth, 7 ) );
        }

        return '';
    }

    /**
     * REST: capabilities probe endpoint for product labels.
     *
     * GET /wp-json/ed/v1/capabilities
     *
     * @return WP_REST_Response
     */
    public function rest_ed_capabilities() {
        return new WP_REST_Response(
            array(
                'product_labels' => (bool) $this->ed_product_labels_are_available(),
            ),
            200
        );
    }

    /**
     * Whether the site supports ACF-based product labels (any one field is enough).
     *
     * @return bool
     */
    protected function ed_product_labels_are_available() {
        if ( ! function_exists( 'acf_get_field' ) ) {
            return false;
        }
        return ( ! empty( acf_get_field( 'kosher_for_passover' ) ) || ! empty( acf_get_field( 'readytocook' ) ) );
    }

    /**
     * REST: Wolt plugin presence probe.
     *
     * GET /wp-json/ed/v1/wolt
     *
     * @return WP_REST_Response
     */
    public function rest_ed_wolt() {
        return new WP_REST_Response(
            array(
                'wolt' => class_exists( 'OCWS_Wolt' ),
            ),
            200
        );
    }

    /**
     * REST: set OC Woo Shipping "אל תכלול תאריכים" for default shipping or default local pickup.
     * - ocws_default_closing_dates — משלוח (קבוצה כללית).
     * - ocws_lp_default_closing_dates — איסוף עצמי (ברירת מחדל affiliate, טאב default-affiliate).
     * Stored as comma-separated d/m/Y strings, same as the admin multi-date picker.
     *
     * Body JSON:
     * { "type": "shipping", "dates": [ "09/04/2026" ] }
     * type/scope/delivery_type: shipping|delivery|general → משלוח; pickup|local_pickup|lp → איסוף (optional, default shipping).
     * Also accepts Y-m-d per date entry.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response|WP_Error
     */
    public function rest_update_default_closing_dates( $request ) {
        $data = $request->get_json_params();
        if ( ! is_array( $data ) ) {
            return new WP_Error(
                'oc_storeos_invalid_body',
                __( 'Invalid JSON payload.', 'oc-storeos-integration' ),
                array( 'status' => 400 )
            );
        }

        $scope_raw = null;
        if ( isset( $data['type'] ) ) {
            $scope_raw = $data['type'];
        } elseif ( isset( $data['scope'] ) ) {
            $scope_raw = $data['scope'];
        } elseif ( isset( $data['delivery_type'] ) ) {
            $scope_raw = $data['delivery_type'];
        }

        $option_resolution = $this->resolve_default_closing_dates_option( $scope_raw );
        if ( is_wp_error( $option_resolution ) ) {
            return $option_resolution;
        }
        $option_name = $option_resolution['option'];
        $scope_key   = $option_resolution['scope'];

        $dates_in = array();
        if ( isset( $data['dates'] ) && is_array( $data['dates'] ) ) {
            $dates_in = $data['dates'];
        } elseif ( isset( $data['closing_dates'] ) && is_array( $data['closing_dates'] ) ) {
            $dates_in = $data['closing_dates'];
        } else {
            return new WP_Error(
                'oc_storeos_missing_dates',
                __( 'Missing "dates" array (or "closing_dates").', 'oc-storeos-integration' ),
                array( 'status' => 400 )
            );
        }

        $normalized = array();
        $invalid    = array();

        foreach ( $dates_in as $raw ) {
            if ( is_string( $raw ) || is_numeric( $raw ) ) {
                $parsed = $this->parse_incoming_closing_date_to_dmY( (string) $raw );
                if ( null !== $parsed ) {
                    $normalized[] = $parsed;
                } else {
                    $invalid[] = (string) $raw;
                }
            }
        }

        $normalized = array_values( array_unique( $normalized ) );

        if ( ! empty( $invalid ) ) {
            return new WP_Error(
                'oc_storeos_invalid_dates',
                __( 'One or more dates could not be parsed.', 'oc-storeos-integration' ),
                array(
                    'status'  => 400,
                    'invalid' => $invalid,
                )
            );
        }

        $stored = '';
        if ( function_exists( 'ocws_dates_array_to_string' ) ) {
            $stored = ocws_dates_array_to_string( $normalized );
        } else {
            $stored = implode( ',', $normalized );
        }

        update_option( $option_name, $stored );

        return new WP_REST_Response(
            array(
                'success' => true,
                'scope'   => $scope_key,
                'option'  => $option_name,
                'stored'  => $stored,
                'dates'   => $normalized,
            ),
            200
        );
    }

    /**
     * Map API scope to wp_option name for closing dates.
     *
     * @param mixed $scope_raw From JSON: type / scope / delivery_type.
     * @return array{ option: string, scope: string }|WP_Error
     */
    protected function resolve_default_closing_dates_option( $scope_raw ) {
        if ( null === $scope_raw || '' === trim( (string) $scope_raw ) ) {
            return array(
                'option' => 'ocws_default_closing_dates',
                'scope'  => 'shipping',
            );
        }

        $t = trim( (string) $scope_raw );
        if ( function_exists( 'mb_strtolower' ) ) {
            $s = mb_strtolower( $t, 'UTF-8' );
        } else {
            $s = strtolower( $t );
        }

        $shipping_aliases = array(
            'shipping',
            'delivery',
            'delivery_shipping',
            'general',
            'ship',
            'משלוח',
        );
        $pickup_aliases   = array(
            'pickup',
            'local_pickup',
            'local-pickup',
            'lp',
            'collection',
            'local_pickup_default',
            'איסוף',
            'איסוף עצמי',
        );

        if ( in_array( $s, $shipping_aliases, true ) ) {
            return array(
                'option' => 'ocws_default_closing_dates',
                'scope'  => 'shipping',
            );
        }
        if ( in_array( $s, $pickup_aliases, true ) ) {
            return array(
                'option' => 'ocws_lp_default_closing_dates',
                'scope'  => 'pickup',
            );
        }

        return new WP_Error(
            'oc_storeos_invalid_scope',
            __( 'Invalid type/scope for closing dates.', 'oc-storeos-integration' ),
            array(
                'status' => 400,
                'hint'   => 'Use type/scope/delivery_type: shipping (משלוח) or pickup (איסוף).',
            )
        );
    }

    /**
     * Parse a single date string to d/m/Y for closing-dates option storage.
     *
     * @param string $raw Raw date from API.
     * @return string|null Normalized d/m/Y or null.
     */
    protected function parse_incoming_closing_date_to_dmY( $raw ) {
        $raw = trim( (string) $raw );
        if ( '' === $raw ) {
            return null;
        }

        $formats = array( 'd/m/Y', 'd/m/y', 'Y-m-d' );

        if ( class_exists( '\Carbon\Carbon' ) && function_exists( 'ocws_get_timezone' ) ) {
            foreach ( $formats as $fmt ) {
                try {
                    $d = \Carbon\Carbon::createFromFormat( $fmt, $raw, ocws_get_timezone() );
                    return $d->format( 'd/m/Y' );
                } catch ( \InvalidArgumentException $e ) {
                    continue;
                }
            }
            return null;
        }

        $tz = wp_timezone();
        foreach ( $formats as $fmt ) {
            $dt = \DateTimeImmutable::createFromFormat( $fmt, $raw, $tz );
            if ( $dt instanceof \DateTimeImmutable ) {
                $errors = \DateTime::getLastErrors();
                if ( is_array( $errors ) && ( (int) $errors['error_count'] > 0 || (int) $errors['warning_count'] > 0 ) ) {
                    continue;
                }
                return $dt->format( 'd/m/Y' );
            }
        }

        return null;
    }

    /**
     * Log that WordPress reached REST dispatch for POST /orders (before callback).
     * If Postman shows logs but server-side calls show only this line (or nothing), the problem is before REST or after dispatch — compare with callback logs.
     *
     * @param mixed             $result  Short-circuit response or null.
     * @param WP_REST_Server    $server  Server.
     * @param WP_REST_Request   $request Request.
     * @return mixed
     */
    public function log_rest_orders_pre_dispatch( $result, $server, $request ) {
        if ( ! $request instanceof WP_REST_Request ) {
            return $result;
        }
        $route = $request->get_route();
        if ( false === strpos( (string) $route, 'oc-storeos/v1/orders' ) ) {
            return $result;
        }
        if ( 'POST' !== strtoupper( $request->get_method() ) ) {
            return $result;
        }
        $remote_ip = function_exists( 'rest_get_ip_address' ) ? rest_get_ip_address() : ( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
        $this->log_rest_incoming_order(
            array(
                'time_utc'    => gmdate( 'c' ),
                'result'      => 'rest_dispatch_reached',
                'route'       => $route,
                'remote_ip'   => $remote_ip,
                'user_agent'  => $request->get_header( 'user_agent' ),
                'auth_header' => $request->get_header( 'authorization' ) ? '(present)' : '(none)',
            )
        );
        return $result;
    }

    /**
     * הוספת שורת מוצר מ־REST Giorgio עם subtotal/total מה־payload כשקיימים (אחרת קטלוג × כמות).
     *
     * ברירת מחדל: lineTotal / unitPrice כולל מחיר נטו (ללא מע״מ), כמו ב־payload היוצא. פילטר:
     * `oc_storeos_rest_item_line_amount_includes_tax` — החזיר true כשהסכום מה־Giorgio כולל מע״מ.
     *
     * @param WC_Order   $order        Order.
     * @param WC_Product $product      מוצר שזוהה.
     * @param float      $quantity     כמות.
     * @param array      $payload_item איבר מתוך `items`.
     *
     * @return int|false מזהה שורת הזמנה מ־add_product או false.
     */
    protected function add_storeos_rest_order_line_from_payload( WC_Order $order, WC_Product $product, $quantity, array $payload_item ) {
        if ( ! $order instanceof WC_Order || ! $product instanceof WC_Product || $quantity <= 0 ) {
            return false;
        }

        $decimals = wc_get_price_decimals();
        $raw      = null;

        if ( isset( $payload_item['lineTotal'] ) && is_numeric( $payload_item['lineTotal'] ) ) {
            $raw = (float) $payload_item['lineTotal'];
        } elseif ( isset( $payload_item['line_total'] ) && is_numeric( $payload_item['line_total'] ) ) {
            $raw = (float) $payload_item['line_total'];
        } elseif ( isset( $payload_item['unitPrice'] ) && is_numeric( $payload_item['unitPrice'] ) ) {
            $raw = (float) $payload_item['unitPrice'] * (float) $quantity;
        } elseif ( isset( $payload_item['unit_price'] ) && is_numeric( $payload_item['unit_price'] ) ) {
            $raw = (float) $payload_item['unit_price'] * (float) $quantity;
        }

        if ( null === $raw || $raw < 0 ) {
            $line_id = $order->add_product(
                $product,
                $quantity,
                array(
                    'order' => $order,
                )
            );

            return $line_id ? (int) $line_id : false;
        }

        $amount = wc_format_decimal( $raw, $decimals );

        $includes_tax = (bool) apply_filters(
            'oc_storeos_rest_item_line_amount_includes_tax',
            false,
            $payload_item,
            $product,
            $order
        );

        $rates_kw = array(
            'country'   => $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country(),
            'state'     => $order->get_shipping_state() ? $order->get_shipping_state() : $order->get_billing_state(),
            'postcode'  => $order->get_shipping_postcode() ? $order->get_shipping_postcode() : $order->get_billing_postcode(),
            'city'      => $order->get_shipping_city() ? $order->get_shipping_city() : $order->get_billing_city(),
            'tax_class' => $product->get_tax_class(),
        );

        $tax_rates = class_exists( 'WC_Tax' ) ? WC_Tax::find_rates( $rates_kw ) : array();
        $net_line  = $amount;

        if ( $includes_tax && wc_tax_enabled() && $product->is_taxable() && ! empty( $tax_rates ) ) {
            $tax_parts = WC_Tax::calc_tax( $amount, $tax_rates, true );
            $net_line  = wc_format_decimal( $amount - array_sum( $tax_parts ), $decimals );
        }

        $args = array(
            'order'    => $order,
            'subtotal' => $net_line,
            'total'    => $net_line,
        );

        $line_id = $order->add_product( $product, $quantity, $args );

        return $line_id ? (int) $line_id : false;
    }

    /**
     * הוספת שורת פריט מותאמת (ללא מוצר קטלוגי) מתוך payload — עבור "מוצר כללי" שנוסף בליקוט
     * ואין לו SKU/productId בקטלוג ה-WooCommerce. בלי זה השורה נשמטת בשקט וההזמנה באתר חסרה אותה.
     * מטפל במע"מ באותה דרך כמו add_storeos_rest_order_line_from_payload (filter oc_storeos_rest_item_line_amount_includes_tax).
     *
     * @param WC_Order $order        ההזמנה.
     * @param float    $quantity     כמות (>0).
     * @param array    $payload_item שורת ה-payload (name + lineTotal/unitPrice).
     * @return bool true אם נוספה שורה.
     */
    protected function add_storeos_rest_custom_order_line_from_payload( WC_Order $order, $quantity, array $payload_item ) {
        if ( ! $order instanceof WC_Order || $quantity <= 0 ) {
            return false;
        }

        $name = isset( $payload_item['name'] ) ? sanitize_text_field( (string) $payload_item['name'] ) : '';
        if ( '' === $name ) {
            return false; // ללא שם אין מה להציג — לא נוסיף שורה אנונימית.
        }

        $raw = null;
        if ( isset( $payload_item['lineTotal'] ) && is_numeric( $payload_item['lineTotal'] ) ) {
            $raw = (float) $payload_item['lineTotal'];
        } elseif ( isset( $payload_item['line_total'] ) && is_numeric( $payload_item['line_total'] ) ) {
            $raw = (float) $payload_item['line_total'];
        } elseif ( isset( $payload_item['unitPrice'] ) && is_numeric( $payload_item['unitPrice'] ) ) {
            $raw = (float) $payload_item['unitPrice'] * (float) $quantity;
        } elseif ( isset( $payload_item['unit_price'] ) && is_numeric( $payload_item['unit_price'] ) ) {
            $raw = (float) $payload_item['unit_price'] * (float) $quantity;
        }

        if ( null === $raw || $raw < 0 ) {
            return false; // ללא סכום אי אפשר לחשב שורת חיוב.
        }

        $decimals = wc_get_price_decimals();
        $amount   = wc_format_decimal( $raw, $decimals );

        $includes_tax = (bool) apply_filters(
            'oc_storeos_rest_item_line_amount_includes_tax',
            false,
            $payload_item,
            null,
            $order
        );

        $net_line = $amount;
        if ( $includes_tax && wc_tax_enabled() && class_exists( 'WC_Tax' ) ) {
            $rates_kw = array(
                'country'   => $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country(),
                'state'     => $order->get_shipping_state() ? $order->get_shipping_state() : $order->get_billing_state(),
                'postcode'  => $order->get_shipping_postcode() ? $order->get_shipping_postcode() : $order->get_billing_postcode(),
                'city'      => $order->get_shipping_city() ? $order->get_shipping_city() : $order->get_billing_city(),
                'tax_class' => '',
            );
            $tax_rates = WC_Tax::find_rates( $rates_kw );
            if ( ! empty( $tax_rates ) ) {
                $tax_parts = WC_Tax::calc_tax( $amount, $tax_rates, true );
                $net_line  = wc_format_decimal( $amount - array_sum( $tax_parts ), $decimals );
            }
        }

        $line = new WC_Order_Item_Product();
        $line->set_name( $name );
        $line->set_quantity( $quantity );
        $line->set_subtotal( $net_line );
        $line->set_total( $net_line );
        $line->update_meta_data( '_oc_storeos_custom_line', 1 );
        $order->add_item( $line );

        return true;
    }

    /**
     * OC Bundles בגרסה שתומכת בסנכרון המארזים של Giorgio (BUNDLES_SYNC_SPEC §5.6): ה-API של שורות ההזמנה
     * קיים, והגרסה 1.5.2+ (qty/unit של רכיב שהוחלף, line_total שנשמר). בדיקת function_exists לבדה לא מספיקה:
     * גרסה ישנה יותר עם אותן פונקציות זורקת בשקט את השדות החדשים והמשקלים מסתנכרנים שגוי - במקרה כזה
     * חוזרים להתנהגות הקודמת (המארז נכנס כמוצר רגיל) ורושמים אזהרה פעם אחת לבקשה.
     *
     * @return bool
     */
    protected function oc_bundles_supports_giorgio_sync() {
        if (
            ! function_exists( 'oc_bundles_is_bundle_order_item' )
            || ! function_exists( 'oc_bundles_update_order_line' )
            || ! function_exists( 'oc_bundles_add_order_line' )
        ) {
            return false;
        }
        if ( defined( 'OC_BUNDLES_VERSION' ) && version_compare( (string) OC_BUNDLES_VERSION, '1.5.2', '>=' ) ) {
            return true;
        }
        if ( ! $this->oc_bundles_version_warning_logged ) {
            $this->oc_bundles_version_warning_logged = true;
            $this->oc_storeos_wc_log(
                'warning',
                sprintf(
                    'OC Bundles %s is older than 1.5.2 - bundle lines from Giorgio are handled as regular products until it is updated.',
                    defined( 'OC_BUNDLES_VERSION' ) ? (string) OC_BUNDLES_VERSION : '(unknown version)'
                )
            );
        }
        return false;
    }

    /** @var bool אזהרת גרסת OC Bundles נרשמת פעם אחת לבקשה. */
    protected $oc_bundles_version_warning_logged = false;

    /** @var array bundle.itemId שכבר טופלו בבקשה הנוכחית (מפתח = item id). */
    protected $handled_bundle_item_ids = array();

    /**
     * מארזים (OC Bundles) בעדכון הזמנה קיימת מ-Giorgio (BUNDLES_SYNC_SPEC §6): שורות מארז קיימות
     * ש-Giorgio מחזיר עם bundle.itemId תואם (וכמות > 0) מתעדכנות במקום (oc_bundles_update_order_line)
     * ולא נמחקות בבנייה ההורסת. שורות הפיצול שלהן (_oc_bundle_component_of) אינן נשמרות — הן נמחקות
     * עם שאר הפריטים והעדכון מפצל מחדש. כש-OC Bundles לא פעיל מחזיר ריק (התנהגות קודמת: הכל נמחק).
     *
     * @param WC_Order $order ההזמנה הקיימת (לפני הסרת הפריטים).
     * @param array    $data  גוף הבקשה.
     * @return array item id => WC_Order_Item_Product — שורות מארז שיש להשאיר ולעדכן.
     */
    protected function collect_storeos_rest_bundle_lines_to_update( WC_Order $order, array $data ) {
        $this->handled_bundle_item_ids = array();
        if (
            ! $this->oc_bundles_supports_giorgio_sync()
            || empty( $data['items'] )
            || ! is_array( $data['items'] )
        ) {
            return array();
        }

        $incoming_item_ids = array();
        foreach ( $data['items'] as $payload_item ) {
            if ( ! is_array( $payload_item ) || empty( $payload_item['bundle'] ) || ! is_array( $payload_item['bundle'] ) ) {
                continue;
            }
            $quantity = isset( $payload_item['quantity'] ) ? (float) $payload_item['quantity'] : 0;
            if ( $quantity <= 0 ) {
                continue; // כמות 0 = השורה הוסרה ב-Giorgio → נמחקת כמו כל פריט.
            }
            $bundle_item_id = ( isset( $payload_item['bundle']['itemId'] ) && is_numeric( $payload_item['bundle']['itemId'] ) ) ? (int) $payload_item['bundle']['itemId'] : 0;
            if ( $bundle_item_id > 0 ) {
                $incoming_item_ids[ $bundle_item_id ] = true;
            }
        }
        if ( empty( $incoming_item_ids ) ) {
            return array();
        }

        $bundle_lines = array();
        $split_lines  = array();
        foreach ( $order->get_items() as $item_id => $item ) {
            if ( ! $item instanceof WC_Order_Item_Product ) {
                continue;
            }
            if ( function_exists( 'oc_bundles_is_component_line' ) && oc_bundles_is_component_line( $item ) ) {
                $split_lines[] = (int) $item_id;
                continue;
            }
            if ( isset( $incoming_item_ids[ (int) $item_id ] ) && oc_bundles_is_bundle_order_item( $item ) ) {
                $bundle_lines[ (int) $item_id ] = $item;
            }
        }

        if ( ! empty( $bundle_lines ) ) {
            $this->oc_storeos_wc_log(
                'info',
                sprintf(
                    'Incoming REST rebuild: keeping %d bundle line(s) on order %d for in-place update (item ids: %s); %d split component line(s) removed (re-split by OC Bundles).',
                    count( $bundle_lines ),
                    (int) $order->get_id(),
                    implode( ',', array_keys( $bundle_lines ) ),
                    count( $split_lines )
                ),
                array( 'order_id' => (int) $order->get_id() )
            );
        }

        return $bundle_lines;
    }

    /**
     * שורת מארז (OC Bundles) מ-payload נכנס (BUNDLES_SYNC_SPEC §6): עדכון במקום כש-bundle.itemId תואם
     * שורה שנשמרה ב-collect_storeos_rest_bundle_lines_to_update, אחרת יצירה דרך oc_bundles_add_order_line
     * (מוצר המארז לפי bundle.wooProductId, אחר כך sku / productId).
     *
     * @param WC_Order $order                 ההזמנה.
     * @param array    $payload_item          איבר מתוך `items`.
     * @param float    $quantity              כמות מארזים (>0).
     * @param array    $existing_bundle_lines item id => שורת מארז קיימת (השורה מוסרת מהמערך אחרי עדכון).
     * @return bool|null true = נוספה/עודכנה; null = לא טופל כאן (לא מארז / OC Bundles לא פעיל / כשל) — הנתיב הרגיל ממשיך.
     */
    protected function handle_storeos_rest_bundle_line_from_payload( WC_Order $order, array $payload_item, $quantity, array &$existing_bundle_lines ) {
        if ( empty( $payload_item['bundle'] ) || ! is_array( $payload_item['bundle'] ) ) {
            return null;
        }
        if ( ! $this->oc_bundles_supports_giorgio_sync() ) {
            return null; // OC Bundles לא פעיל / ישן מ-1.5.2 — השורה נוספת כמוצר רגיל (התנהגות קודמת).
        }

        $bundle         = $payload_item['bundle'];
        $order_id       = (int) $order->get_id();
        $bundle_item_id = ( isset( $bundle['itemId'] ) && is_numeric( $bundle['itemId'] ) ) ? (int) $bundle['itemId'] : 0;

        // מארזים נמכרים ביחידות שלמות בלבד (Giorgio אוכף זאת). כמות שבורה הייתה נחתכת ל-0 ב-set_quantity
        // (wc_stock_amount) ומשאירה שורת מארז בלי כמות - מעגלים, ולפחות 1.
        $quantity = max( 1, (int) round( (float) $quantity ) );

        // אותו bundle.itemId פעמיים באותה בקשה: הראשון עדכן את השורה; השני היה נופל לנתיב היצירה ומוסיף
        // שורת מארז שנייה שמכפילה את הסכום. מתעלמים ממנו (נחשב "טופל") ורושמים אזהרה.
        if ( $bundle_item_id > 0 && isset( $this->handled_bundle_item_ids[ $bundle_item_id ] ) ) {
            $this->oc_storeos_wc_log(
                'warning',
                sprintf( 'Incoming REST: bundle itemId %d appears more than once on order %d; the repeated item was ignored.', $bundle_item_id, $order_id ),
                array( 'order_id' => $order_id )
            );
            return true;
        }

        // א. עדכון במקום של שורת מארז קיימת.
        if ( $bundle_item_id > 0 && isset( $existing_bundle_lines[ $bundle_item_id ] ) ) {
            $line = $existing_bundle_lines[ $bundle_item_id ];
            unset( $existing_bundle_lines[ $bundle_item_id ] ); // כל שורה מתעדכנת פעם אחת.
            $this->handled_bundle_item_ids[ $bundle_item_id ] = true;

            // בלי רשימת components (עדכון חלקי / שולח ישן) oc_bundles_update_order_line בונה כל חריץ מברירת
            // המחדל של המארז: ההחלפות שהלקוח בחר נמחקות, מלאי משוחרר וסכום השורה משתנה.
            // אסור לצאת כאן בלי עדכון: הבנייה מחדש כבר מחקה את שורות הפיצול של המארז (רכיבים לחשבונית) ורק
            // העדכון יוצר אותן מחדש - שורה שנשארת "כמו שהיא" מחזיקה רק את השארית שאחרי הפיצול, סכום ההזמנה
            // יורד והחיוב נעשה על הסכום המופחת. לכן בונים את הרשימה מהרכיבים שהשורה עצמה מחזיקה (אותה צורה
            // ש-Giorgio שולח) והעדכון רץ כרגיל: הבחירה של הלקוח נשמרת, השורה מתפצלת מחדש והסכום נשמר.
            if ( ! isset( $bundle['components'] ) || ! is_array( $bundle['components'] ) || empty( $bundle['components'] ) ) {
                $existing_payload = $this->build_order_line_bundle_payload( $line );
                $existing_components = ( is_array( $existing_payload ) && ! empty( $existing_payload['components'] ) && is_array( $existing_payload['components'] ) )
                    ? $existing_payload['components']
                    : array();
                // actualQty של השורה הקיימת נשאר כפי שהוא ב-Woo: רק מפתח שנשלח במפורש מעדכן/מנקה אותו.
                foreach ( $existing_components as $ci => $existing_component ) {
                    unset( $existing_components[ $ci ]['actualQty'] );
                }
                $payload_item['bundle']['components'] = $existing_components;
                $this->oc_storeos_wc_log(
                    'warning',
                    sprintf(
                        'Incoming REST: bundle item %d on order %d arrived without a components list; the update was rebuilt from the %d component(s) already on the line.',
                        $bundle_item_id,
                        $order_id,
                        count( $existing_components )
                    ),
                    array( 'order_id' => $order_id )
                );
            }

            $spec = $this->build_oc_bundles_spec_from_payload( $order, $line->get_product(), $quantity, $payload_item );

            if ( abs( (float) $line->get_quantity() - (float) $quantity ) > 0.0001 ) {
                $line->set_quantity( $quantity );
            }

            // ההזמנה החיה עוברת כארגומנט שלישי כדי ששורות הפיצול המחודש ינחתו על אותו אובייקט בזיכרון
            // (בלי טעינה/שמירה נפרדת בתוך OC Bundles) — calculate_totals() כאן רואה אותן.
            $result = oc_bundles_update_order_line( $line, $spec, $order );
            if ( is_wp_error( $result ) ) {
                $this->oc_storeos_wc_log(
                    'warning',
                    sprintf(
                        'Incoming REST: oc_bundles_update_order_line failed on order %d item %d (%s: %s); line removed and re-added through the regular product path.',
                        $order_id,
                        $bundle_item_id,
                        $result->get_error_code(),
                        $result->get_error_message()
                    ),
                    array( 'order_id' => $order_id )
                );
                // השורה הישנה יוצאת והנתיב הרגיל מוסיף את הפריט כמוצר רגיל — הכסף נשמר בהזמנה.
                // לפני ההסרה מחזירים למלאי את מה שהשורה לקחה מהרכיבים (OC Bundles מנהל מלאי רכיבים
                // בעצמו; ה-hooks של WooCommerce לא רואים אותם).
                if ( function_exists( 'oc_bundles_release_order_line' ) ) {
                    oc_bundles_release_order_line( $order, $line );
                    $this->persist_released_bundle_line( $line );
                }
                $order->remove_item( $bundle_item_id );
                return null;
            }

            return true;
        }

        // ב. יצירה: מוצר המארז לפי bundle.wooProductId, אחר כך sku / productId.
        $product = $this->resolve_bundle_product_from_payload( $payload_item );
        if ( ! $product instanceof WC_Product ) {
            return null; // הנתיב הרגיל: מוצר רגיל / שורה מותאמת + דיווח "לא נמצא".
        }

        $spec   = $this->build_oc_bundles_spec_from_payload( $order, $product, $quantity, $payload_item );
        // הצלחה = WC_Order_Item_Product (השורה נוספה ל-$order בזיכרון ועדיין ללא id — נשמרת ב-save של ההזמנה);
        // כישלון = WP_Error או ערך ריק.
        $result = oc_bundles_add_order_line( $order, (int) $product->get_id(), (float) $quantity, $spec );
        if ( $result instanceof WC_Order_Item_Product ) {
            // itemId שלא התאים לשורה קיימת ומופיע שוב באותה בקשה היה יוצר שורת מארז שנייה (סכום כפול).
            if ( $bundle_item_id > 0 ) {
                $this->handled_bundle_item_ids[ $bundle_item_id ] = true;
            }
            // OC Bundles לקח את מלאי הרכיבים בכתיבה מיידית, אבל לשורה חדשה עדיין אין id - הרישום (ledger) קיים
            // רק בזיכרון. כישלון לפני ה-save של ההזמנה משאיר מלאי שנלקח בלי שורה שמחזיקה אותו, וניסיון חוזר
            // לוקח שוב. שומרים את השורה כבר עכשיו: בניסיון חוזר היא תימצא, תשוחרר ותיבנה מחדש.
            if ( $result->get_id() <= 0 && $order->get_id() > 0 ) {
                $result->set_order_id( (int) $order->get_id() );
                $result->save();
            }
            return true;
        }
        if ( is_wp_error( $result ) || ! $result ) {
            $this->oc_storeos_wc_log(
                'warning',
                sprintf(
                    'Incoming REST: oc_bundles_add_order_line failed on order %d for bundle product %d (%s); item added through the regular product path.',
                    $order_id,
                    (int) $product->get_id(),
                    is_wp_error( $result ) ? $result->get_error_code() . ': ' . $result->get_error_message() : 'no order line returned'
                ),
                array( 'order_id' => $order_id )
            );
            return null;
        }

        return true; // ערך אמת אחר (למשל item id מגרסה ישנה של OC Bundles) — נחשב הצלחה.
    }

    /**
     * אחרי oc_bundles_release_order_line: המלאי של הרכיבים כבר הוחזר (כתיבה מיידית ל-DB), אבל איפוס הרישום של
     * השורה (ledger) נמצא רק בזיכרון והשורה עצמה נמחקת רק ב-save של ההזמנה בסוף הבנייה מחדש. שגיאה באמצע הייתה
     * משאירה שורה שעדיין "מחזיקה" מלאי שכבר הוחזר - וכל ניסיון חוזר מחזיר אותו שוב (מלאי מנופח). שמירת השורה
     * מיד הופכת את ההחזרה לחד-פעמית: בניסיון חוזר הרישום ריק ואין מה להחזיר; שורה שנשארת ומתעדכנת במקום
     * לוקחת את המלאי מחדש דרך oc_bundles_update_order_line.
     *
     * @param WC_Order_Item_Product $item שורת מארז שמלאי הרכיבים שלה שוחרר.
     * @return void
     */
    protected function persist_released_bundle_line( $item ) {
        if ( $item instanceof WC_Order_Item_Product && $item->get_id() > 0 ) {
            $item->save();
        }
    }

    /**
     * מוצר המארז עבור שורת `bundle` נכנסת: bundle.wooProductId, אחר כך sku, אחר כך productId.
     * מוצר שאינו מארז (oc_bundles_is_bundle_product) נדחה — הנתיב הרגיל יוסיף אותו כמוצר רגיל.
     *
     * @param array $payload_item איבר מתוך `items` (עם מפתח `bundle`).
     * @return WC_Product|null
     */
    protected function resolve_bundle_product_from_payload( array $payload_item ) {
        $bundle     = ( isset( $payload_item['bundle'] ) && is_array( $payload_item['bundle'] ) ) ? $payload_item['bundle'] : array();
        $candidates = array();

        if ( isset( $bundle['wooProductId'] ) && is_numeric( $bundle['wooProductId'] ) && (int) $bundle['wooProductId'] > 0 ) {
            $candidates[] = (int) $bundle['wooProductId'];
        }
        if ( ! empty( $payload_item['sku'] ) && function_exists( 'wc_get_product_id_by_sku' ) ) {
            $pid = wc_get_product_id_by_sku( (string) $payload_item['sku'] );
            if ( $pid ) {
                $candidates[] = (int) $pid;
            }
        }
        if ( isset( $payload_item['productId'] ) && is_numeric( $payload_item['productId'] ) && (int) $payload_item['productId'] > 0 ) {
            $candidates[] = (int) $payload_item['productId'];
        }

        foreach ( array_unique( $candidates ) as $pid ) {
            $product = wc_get_product( $pid );
            if ( ! $product instanceof WC_Product ) {
                continue;
            }
            if ( function_exists( 'oc_bundles_is_bundle_product' ) && ! oc_bundles_is_bundle_product( $product ) ) {
                continue;
            }
            return $product;
        }

        return null;
    }

    /**
     * $spec ל-oc_bundles_add_order_line / oc_bundles_update_order_line (BUNDLES_SYNC_SPEC §5.6) מתוך
     * שורת payload נכנסת: components (index/key/product_id/variation_id/surcharge/actual_qty),
     * line_total (lineTotal או unitPrice×quantity, נטו לפי אותו פילטר מע"מ כמו שאר השורות) ו-external_id.
     * כש-line_total ניתן OC Bundles קובע את subtotal+total לפיו ולא מתמחר מחדש — Giorgio בעל המחיר.
     *
     * @param WC_Order        $order        ההזמנה.
     * @param WC_Product|null $product      מוצר המארז (ל-tax_class), או null.
     * @param float           $quantity     כמות מארזים.
     * @param array           $payload_item איבר מתוך `items` (עם מפתח `bundle`).
     * @return array
     */
    protected function build_oc_bundles_spec_from_payload( WC_Order $order, $product, $quantity, array $payload_item ) {
        $bundle     = ( isset( $payload_item['bundle'] ) && is_array( $payload_item['bundle'] ) ) ? $payload_item['bundle'] : array();
        $components = array();

        if ( isset( $bundle['components'] ) && is_array( $bundle['components'] ) ) {
            foreach ( $bundle['components'] as $c ) {
                if ( ! is_array( $c ) ) {
                    continue;
                }
                $entry = array();
                if ( isset( $c['index'] ) && is_numeric( $c['index'] ) ) {
                    $entry['index'] = (int) $c['index'];
                }
                if ( isset( $c['key'] ) && is_scalar( $c['key'] ) && '' !== trim( (string) $c['key'] ) ) {
                    $entry['key'] = sanitize_text_field( (string) $c['key'] );
                }
                if ( ! isset( $entry['index'] ) && ! isset( $entry['key'] ) ) {
                    continue; // בלי index/key אין למה להתאים את החריץ.
                }
                if ( isset( $c['productId'] ) && is_numeric( $c['productId'] ) && (int) $c['productId'] > 0 ) {
                    $entry['product_id']   = (int) $c['productId'];
                    $entry['variation_id'] = ( isset( $c['variationId'] ) && is_numeric( $c['variationId'] ) ) ? (int) $c['variationId'] : 0;
                }
                if ( isset( $c['surcharge'] ) && is_numeric( $c['surcharge'] ) ) {
                    $entry['surcharge'] = (float) $c['surcharge'];
                }
                // רכיב שהוחלף: Giorgio שולח את הכמות למארז והיחידה של השורה כפי שהיא אצלו (חלופה עם כמות משלה,
                // או החלפה למוצר שנמדד אחרת - 2 מנות של 0.2 ק"ג -> 0.4 ק"ג). OC Bundles 1.5.2+ מכבד אותם.
                if ( isset( $c['swappedFromProductId'] ) && is_numeric( $c['swappedFromProductId'] ) && (int) $c['swappedFromProductId'] > 0 ) {
                    if ( isset( $c['qty'] ) && is_numeric( $c['qty'] ) && (float) $c['qty'] > 0 ) {
                        $entry['qty'] = (float) $c['qty'];
                    }
                    if ( isset( $c['unit'] ) && is_scalar( $c['unit'] ) && in_array( (string) $c['unit'], array( 'kg', 'grams', 'unit' ), true ) ) {
                        $entry['unit'] = (string) $c['unit'];
                    }
                }
                // BUNDLES_SYNC_SPEC §5.6/§6: המפתח actualQty נשלח תמיד; ערך מספרי = כמות שקולה, null (או לא-מספרי)
                // = ניקוי הכמות השקולה. רק היעדר המפתח משאיר את הכמות הקיימת ב-Woo כפי שהיא.
                if ( array_key_exists( 'actualQty', $c ) ) {
                    $entry['actual_qty'] = is_numeric( $c['actualQty'] ) ? (float) $c['actualQty'] : null;
                }
                $components[] = $entry;
            }
        }

        $external_id = null;
        if ( isset( $bundle['externalId'] ) && is_scalar( $bundle['externalId'] ) ) {
            $external_id = sanitize_text_field( (string) $bundle['externalId'] );
            if ( '' === $external_id ) {
                $external_id = null;
            }
        }

        return array(
            'components'  => $components,
            'line_total'  => $this->get_storeos_rest_payload_line_net_total( $order, $product, $quantity, $payload_item ),
            'external_id' => $external_id,
        );
    }

    /**
     * סכום השורה נטו מתוך payload נכנס (lineTotal / line_total / unitPrice×quantity / unit_price×quantity),
     * עם אותו טיפול במע"מ כמו add_storeos_rest_order_line_from_payload (פילטר
     * `oc_storeos_rest_item_line_amount_includes_tax`). null כשאין סכום תקין.
     *
     * @param WC_Order        $order        ההזמנה.
     * @param WC_Product|null $product      המוצר (ל-tax_class / is_taxable), או null.
     * @param float           $quantity     כמות.
     * @param array           $payload_item איבר מתוך `items`.
     * @return float|null
     */
    protected function get_storeos_rest_payload_line_net_total( WC_Order $order, $product, $quantity, array $payload_item ) {
        $raw = null;
        if ( isset( $payload_item['lineTotal'] ) && is_numeric( $payload_item['lineTotal'] ) ) {
            $raw = (float) $payload_item['lineTotal'];
        } elseif ( isset( $payload_item['line_total'] ) && is_numeric( $payload_item['line_total'] ) ) {
            $raw = (float) $payload_item['line_total'];
        } elseif ( isset( $payload_item['unitPrice'] ) && is_numeric( $payload_item['unitPrice'] ) ) {
            $raw = (float) $payload_item['unitPrice'] * (float) $quantity;
        } elseif ( isset( $payload_item['unit_price'] ) && is_numeric( $payload_item['unit_price'] ) ) {
            $raw = (float) $payload_item['unit_price'] * (float) $quantity;
        }

        if ( null === $raw || $raw < 0 ) {
            return null;
        }

        $product  = $product instanceof WC_Product ? $product : null;
        $decimals = wc_get_price_decimals();
        $amount   = wc_format_decimal( $raw, $decimals );

        $includes_tax = (bool) apply_filters(
            'oc_storeos_rest_item_line_amount_includes_tax',
            false,
            $payload_item,
            $product,
            $order
        );

        $net_line = $amount;
        if ( $includes_tax && wc_tax_enabled() && class_exists( 'WC_Tax' ) && ( null === $product || $product->is_taxable() ) ) {
            $rates_kw = array(
                'country'   => $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country(),
                'state'     => $order->get_shipping_state() ? $order->get_shipping_state() : $order->get_billing_state(),
                'postcode'  => $order->get_shipping_postcode() ? $order->get_shipping_postcode() : $order->get_billing_postcode(),
                'city'      => $order->get_shipping_city() ? $order->get_shipping_city() : $order->get_billing_city(),
                'tax_class' => null !== $product ? $product->get_tax_class() : '',
            );
            $tax_rates = WC_Tax::find_rates( $rates_kw );
            if ( ! empty( $tax_rates ) ) {
                $tax_parts = WC_Tax::calc_tax( $amount, $tax_rates, true );
                $net_line  = wc_format_decimal( $amount - array_sum( $tax_parts ), $decimals );
            }
        }

        return (float) $net_line;
    }

    /**
     * Cardcom capture state for an order, read from the gateway's own flag.
     *
     * woo-cardcom-payment-gateway keeps {@see META_CARDCOM_CHARGE_CAPTURED} at 'no' while a J5 hold is
     * waiting to be charged and flips it once the charge actually goes through. That flag is the only
     * signal that says the money moved. The Cardcom deal number ({@see META_CARDCOM_PAYMENT_ID} /
     * {@see META_CARDCOM_INTERNAL_DEAL_NUMBER}) is written at the AUTHORIZATION stage and stays on the
     * order even when the later capture fails, so it must never be read as "charged".
     *
     * 'unknown' is returned when the flag is absent: flows without a hold (direct charge, token charge,
     * a non-Cardcom gateway) never write it, and those keep their previous behaviour.
     *
     * The flag can be stored more than once on one order — a second payment attempt adds a row instead
     * of replacing the first. The NEWEST row wins, because it is the one that describes how the order
     * ended: an attempt that failed and left 'no' followed by an attempt that succeeded and wrote 'yes'
     * is a paid order, and reading any earlier row would report it as failed. Mixed values are logged.
     *
     * Filter: `oc_storeos_cardcom_capture_state` — for a gateway build that records capture elsewhere.
     *
     * @param WC_Order $order Order.
     * @return string 'captured'|'not_captured'|'unknown'
     */
    protected function get_cardcom_capture_state( WC_Order $order ) {
        $order_id = $order->get_id();

        // Straight from the database: the gateway writes this flag from its own code path, on its own
        // order instance, during the same request we are judging. {@see get_order_meta_values_uncached}.
        $values = $this->get_order_meta_values_uncached( $order_id, self::META_CARDCOM_CHARGE_CAPTURED );

        if ( empty( $values ) ) {
            $state = $this->normalize_cardcom_capture_value( $order->get_meta( self::META_CARDCOM_CHARGE_CAPTURED, true ) );
        } else {
            $state = $this->normalize_cardcom_capture_value( end( $values ) );

            // Two attempts that disagree. The newest row is still the right answer, but this is worth
            // seeing in the log: it means one order carries more than one payment attempt.
            $distinct = array_unique( array_map( array( $this, 'normalize_cardcom_capture_value' ), $values ) );
            if ( count( $distinct ) > 1 ) {
                $this->oc_storeos_wc_log(
                    'warning',
                    sprintf(
                        'Cardcom capture flag stored more than once with different values on order %d: [%s] (oldest first). Using the newest row → %s.',
                        (int) $order_id,
                        implode( ', ', $values ),
                        $state
                    ),
                    array( 'order_id' => (int) $order_id )
                );
            }
        }

        return (string) apply_filters( 'oc_storeos_cardcom_capture_state', $state, $order );
    }

    /**
     * One stored value of {@see META_CARDCOM_CHARGE_CAPTURED} → capture state.
     *
     * On delinka the gateway only ever writes 'yes' or 'no'; the other spellings are accepted so a
     * different gateway build cannot land in 'captured' by writing a falsey value we did not expect.
     *
     * @param mixed $raw Stored value.
     * @return string 'captured'|'not_captured'|'unknown'
     */
    protected function normalize_cardcom_capture_value( $raw ) {
        if ( is_bool( $raw ) ) {
            return $raw ? 'captured' : 'not_captured';
        }

        $value = strtolower( trim( (string) $raw ) );

        if ( '' === $value ) {
            return 'unknown';
        }
        if ( in_array( $value, array( 'no', '0', 'false', 'pending' ), true ) ) {
            return 'not_captured';
        }

        return 'captured';
    }

    /**
     * Cardcom capture outcome for the incoming-REST response, read after the payload was saved.
     *
     * The capture runs inside the transition to `completed` (the gateway hooks
     * `woocommerce_order_status_completed` at priority 10), i.e. during the `$order->save()` that
     * applies the incoming payload. On the gateway side a failed capture is an order note plus a log
     * line, never an exception — so without this check the endpoint answers 200 / `success: true` and
     * Giorgio records an order that was never charged.
     *
     * Returns null when no capture is expected: another gateway, or an order that is not completed
     * (a pending hold is the normal state there and must not be reported as a failure).
     *
     * @param WC_Order $order Saved order.
     * @return array|null Keys: `status` ('captured'|'not_captured'|'unknown'), `gateway`.
     */
    protected function build_rest_payment_capture_summary( WC_Order $order ) {
        if ( self::is_payplus_card_gateway( $order->get_payment_method() ) ) {
            // PayPlus never auto-captures on any status change (unlike Cardcom) — there is no capture
            // flag to judge here at all; the charge outcome always arrives via
            // apply_giorgio_payment_result_to_order's `payment` block, whether or not the toggle is on.
            return array(
                'status'  => 'giorgio_owned',
                'gateway' => self::GATEWAY_PAYPLUS,
            );
        }

        if ( self::GATEWAY_CARDCOM !== (string) $order->get_payment_method() ) {
            return null;
        }
        if ( 'completed' !== (string) $order->get_status() ) {
            return null;
        }

        // Giorgio-owns-capture: the gateway never captures, so its flag stays 'no' by design. The
        // charge outcome arrives in the payload's `payment` block (apply_giorgio_payment_result_to_order)
        // and must not be reported as "capture not confirmed".
        if ( $this->giorgio_owns_cardcom_capture() ) {
            return array(
                'status'  => 'giorgio_owned',
                'gateway' => self::GATEWAY_CARDCOM,
            );
        }

        // The gateway wrote the flag on its own order instance during the transition; re-read from the
        // database so we judge the capture on persisted state rather than on our pre-capture copy.
        wp_cache_delete( 'order-' . $order->get_id(), 'orders' );
        $fresh = wc_get_order( $order->get_id() );
        if ( $fresh instanceof WC_Order ) {
            $order = $fresh;
        }

        return array(
            'status'  => $this->get_cardcom_capture_state( $order ),
            'gateway' => self::GATEWAY_CARDCOM,
        );
    }

    /**
     * Payment result pushed by Giorgio for an order it charged itself (payload `payment` block with
     * `captureOwner: "giorgio"`, see Giorgio backend WooCommerceService.BuildOcStoreosGiorgioPaymentBlock):
     *   status: paid | refunded | partiallyRefunded | failed | authorized | unpaid
     *   transactionId, invoiceNumber, documentUrl, paidAt, amount, refundedAmount, refundedAt,
     *   refundInvoiceNumber, refundDocumentUrl, cardLast4, installments
     *
     * Applies the order-level fields (transaction id, paid date, Cardcom meta the rest of the
     * ecosystem reads, one order note per state change). Never changes the order status — Giorgio
     * sends that separately in `status`. Refund records are created after save
     * ({@see apply_giorgio_refund_after_save}). Idempotent: the last applied state is kept in
     * `_oc_storeos_giorgio_payment_state` and identical pushes are no-ops.
     *
     * @param WC_Order $order Order.
     * @param array    $data  Incoming payload.
     * @return bool True when a Giorgio payment block was present (and handled).
     */
    protected function apply_giorgio_payment_result_to_order( WC_Order $order, array $data ) {
        $payment = isset( $data['payment'] ) && is_array( $data['payment'] ) ? $data['payment'] : null;
        if ( null === $payment ) {
            return false;
        }
        $owner = isset( $payment['captureOwner'] ) ? strtolower( trim( (string) $payment['captureOwner'] ) ) : '';
        if ( 'giorgio' !== $owner ) {
            return false;
        }

        $status         = isset( $payment['status'] ) ? sanitize_key( (string) $payment['status'] ) : '';
        $transaction_id = isset( $payment['transactionId'] ) ? trim( (string) $payment['transactionId'] ) : '';
        $invoice_no     = isset( $payment['invoiceNumber'] ) ? trim( (string) $payment['invoiceNumber'] ) : '';
        $document_url   = isset( $payment['documentUrl'] ) ? esc_url_raw( (string) $payment['documentUrl'] ) : '';
        $amount         = isset( $payment['amount'] ) && is_numeric( $payment['amount'] ) ? (float) $payment['amount'] : null;
        $refunded       = isset( $payment['refundedAmount'] ) && is_numeric( $payment['refundedAmount'] ) ? (float) $payment['refundedAmount'] : 0.0;

        $state_key = wp_json_encode( array( $status, $transaction_id, $invoice_no, round( $refunded, 2 ) ) );
        $last_key  = (string) $order->get_meta( '_oc_storeos_giorgio_payment_state', true );
        $changed   = ( $state_key !== $last_key );

        $order->update_meta_data( '_oc_storeos_giorgio_capture_owner', 'giorgio' );

        $is_paid_state = in_array( $status, array( 'paid', 'refunded', 'partiallyrefunded' ), true );

        $profile = $this->resolve_storeos_payment_gateway_profile( $order );

        if ( $is_paid_state && '' !== $transaction_id ) {
            if ( 'payplus' === $profile ) {
                // payplus-payment-gateway's OWN double-capture guard (checked before its manual "Make
                // Payment" AJAX action) — same defensive purpose as META_CARDCOM_CHARGE_CAPTURED below,
                // different mechanism (an amount, not a yes/no flag).
                $order->update_meta_data(
                    self::META_PAYPLUS_CHARGED_J5_AMOUNT,
                    null !== $amount ? $amount : $order->get_total()
                );
            } else {
                // Unchanged for 'cardcom' and the historical 'unknown' fallback — preserves exact
                // pre-existing behaviour for any order this already ran against before PayPlus existed.
                // The gateway's own flag: once Giorgio charged, nothing on this site may capture again
                // (belt and braces on top of the detached hooks).
                $order->update_meta_data( self::META_CARDCOM_CHARGE_CAPTURED, 'yes' );
                $order->update_meta_data( self::META_CARDCOM_PAYMENT_ID, $transaction_id );
                $order->update_meta_data( self::META_CARDCOM_INTERNAL_DEAL_NUMBER, $transaction_id );
            }
            if ( (string) $order->get_transaction_id() !== $transaction_id ) {
                $order->set_transaction_id( $transaction_id );
            }
            if ( ! $order->get_date_paid() ) {
                $paid_at = isset( $payment['paidAt'] ) ? strtotime( (string) $payment['paidAt'] ) : false;
                $order->set_date_paid( $paid_at ? $paid_at : time() );
            }
            if ( '' !== $invoice_no ) {
                $order->update_meta_data( 'initial_document_no', $invoice_no );
                $order->update_meta_data( '_oc_storeos_giorgio_invoice_number', $invoice_no );
            }
            if ( '' !== $document_url ) {
                $order->update_meta_data( '_oc_storeos_giorgio_invoice_url', $document_url );
            }
        }

        if ( $changed ) {
            $order->update_meta_data( '_oc_storeos_giorgio_payment_state', $state_key );
            // "ב" + gateway name: "בקארדקום"/"ב-PayPlus" — PayPlus keeps a hyphen so the Hebrew prefix
            // reads naturally against a Latin brand name instead of running the letters together.
            $gateway_note_label = ( 'payplus' === $profile ) ? __( 'ב-PayPlus', 'oc-storeos-integration' ) : __( 'בקארדקום', 'oc-storeos-integration' );
            $note = '';
            switch ( $status ) {
                case 'paid':
                    $note = sprintf(
                        /* translators: 1: gateway label ("בקארדקום"/"ב-PayPlus"), 2: amount, 3: transaction id, 4: invoice number */
                        __( 'Giorgio: החיוב %1$s בוצע — %2$s, עסקה %3$s%4$s', 'oc-storeos-integration' ),
                        $gateway_note_label,
                        null !== $amount ? wc_price( $amount ) : '',
                        $transaction_id,
                        '' !== $invoice_no ? sprintf( __( ', חשבונית %s', 'oc-storeos-integration' ), $invoice_no ) : ''
                    );
                    break;
                case 'failed':
                    $note = sprintf(
                        /* translators: 1: gateway label ("בקארדקום"/"ב-PayPlus") */
                        __( 'Giorgio: החיוב %1$s נכשל — יש להשלים תשלום מתוך Giorgio.', 'oc-storeos-integration' ),
                        $gateway_note_label
                    );
                    break;
                case 'refunded':
                case 'partiallyrefunded':
                    $note = sprintf(
                        /* translators: 1: gateway label ("בקארדקום"/"ב-PayPlus"), 2: refunded amount */
                        __( 'Giorgio: בוצע זיכוי %1$s — %2$s', 'oc-storeos-integration' ),
                        $gateway_note_label,
                        wc_price( $refunded )
                    );
                    break;
            }
            if ( '' !== $note ) {
                $order->add_order_note( wp_strip_all_tags( $note ), false, false );
            }
            $this->oc_storeos_wc_log(
                'info',
                sprintf(
                    'Giorgio payment result applied. order_id=%d status=%s txn=%s invoice=%s refunded=%s',
                    (int) $order->get_id(),
                    $status,
                    $transaction_id,
                    $invoice_no,
                    (string) $refunded
                ),
                array( 'order_id' => (int) $order->get_id() )
            );
        }

        return true;
    }

    /**
     * Mirror a Giorgio refund as a WooCommerce refund record (no gateway call — the money already
     * moved at Cardcom). Creates one refund for the difference between Giorgio's refundedAmount and
     * what this order already has refunded, so repeated pushes never double-book.
     *
     * @param WC_Order $order Saved order.
     * @param array    $data  Incoming payload.
     */
    protected function apply_giorgio_refund_after_save( WC_Order $order, array $data ) {
        $payment  = isset( $data['payment'] ) && is_array( $data['payment'] ) ? $data['payment'] : array();
        $refunded = isset( $payment['refundedAmount'] ) && is_numeric( $payment['refundedAmount'] ) ? round( (float) $payment['refundedAmount'], 2 ) : 0.0;
        if ( $refunded <= 0 ) {
            return;
        }
        $already = round( (float) $order->get_total_refunded(), 2 );
        $diff    = round( $refunded - $already, 2 );
        if ( $diff < 0.01 ) {
            return;
        }
        $reason = isset( $payment['refundInvoiceNumber'] ) && '' !== trim( (string) $payment['refundInvoiceNumber'] )
            ? sprintf( __( 'זיכוי מ־Giorgio (חשבונית זיכוי %s)', 'oc-storeos-integration' ), trim( (string) $payment['refundInvoiceNumber'] ) )
            : __( 'זיכוי מ־Giorgio', 'oc-storeos-integration' );
        $refund = wc_create_refund(
            array(
                'amount'         => $diff,
                'reason'         => $reason,
                'order_id'       => $order->get_id(),
                'refund_payment' => false,
                'restock_items'  => false,
            )
        );
        if ( is_wp_error( $refund ) ) {
            $this->oc_storeos_wc_log(
                'error',
                sprintf( 'Giorgio refund mirror failed. order_id=%d amount=%s error=%s', (int) $order->get_id(), (string) $diff, $refund->get_error_message() ),
                array( 'order_id' => (int) $order->get_id() )
            );
            return;
        }
        $this->oc_storeos_wc_log(
            'info',
            sprintf( 'Giorgio refund mirrored. order_id=%d amount=%s total_refunded=%s', (int) $order->get_id(), (string) $diff, (string) $refunded ),
            array( 'order_id' => (int) $order->get_id() )
        );
    }

    /**
     * One-time handover for orders that existed BEFORE the option was switched on: every open Cardcom
     * order (hold placed, never captured, not cancelled/refunded) re-sends its OrderPayment v2 — which
     * now carries the token — so Giorgio takes ownership of those orders as well. Without this, the
     * detached gateway hooks would leave them with nobody to charge. Batches of 25 via WP-Cron,
     * newest first, 60 days back; orders the gateway already captured are skipped.
     *
     * @param int $page 1-based batch index.
     */
    public function run_giorgio_handover_backfill( $page = 1, $profile = 'cardcom' ) {
        $profile = ( 'payplus' === $profile ) ? 'payplus' : 'cardcom';

        if ( 'cardcom' === $profile && ! $this->giorgio_owns_cardcom_capture() ) {
            return;
        }
        if ( 'payplus' === $profile && ! $this->giorgio_owns_payplus_capture() ) {
            return;
        }
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return;
        }
        $page       = max( 1, (int) $page );
        $limit      = 25;
        // PayPlus: the wallet sub-gateways too (an Apple Pay order carries the wallet id, see PAYPLUS_CARD_GATEWAYS).
        $gateway_id = ( 'payplus' === $profile ) ? self::PAYPLUS_CARD_GATEWAYS : self::GATEWAY_CARDCOM;

        $orders = wc_get_orders(
            array(
                'limit'          => $limit,
                'page'           => $page,
                'orderby'        => 'ID',
                'order'          => 'DESC',
                'payment_method' => $gateway_id,
                'status'         => array( 'pending', 'on-hold', 'processing', 'completed' ),
                'date_created'   => '>' . ( time() - 60 * DAY_IN_SECONDS ),
                'return'         => 'objects',
            )
        );

        $sent = 0;
        foreach ( (array) $orders as $order ) {
            if ( ! $order instanceof WC_Order ) {
                continue;
            }
            if ( 'cardcom' === $profile ) {
                if ( 'captured' === $this->get_cardcom_capture_state( $order ) ) {
                    continue; // Already charged by the gateway — Giorgio knows it from the old flow.
                }
                if ( '' === $this->get_newest_order_meta_value( $order, 'cardcom_token_val' ) ) {
                    continue; // Nothing to hand over.
                }
            } else {
                // PayPlus vendor plugin's own double-capture guard: if set, it already captured.
                if ( '' !== trim( (string) $order->get_meta( self::META_PAYPLUS_CHARGED_J5_AMOUNT, true ) ) ) {
                    continue;
                }
                if ( '' === $this->get_newest_order_meta_value( $order, self::META_PAYPLUS_TRANSACTION_UID ) ) {
                    continue; // Nothing to hand over.
                }
            }
            $this->maybe_send_order_payment_webhook_v2( $order );
            $sent++;
        }

        $this->oc_storeos_wc_log(
            'info',
            sprintf( 'Giorgio handover backfill: profile=%s page=%d orders=%d sent=%d', $profile, $page, count( (array) $orders ), $sent ),
            array()
        );

        if ( count( (array) $orders ) === $limit ) {
            wp_schedule_single_event( time() + 30, 'oc_storeos_giorgio_handover_backfill', array( $page + 1, $profile ) );
        }
    }

    /**
     * Giorgio-owns-capture mode: detach the Cardcom gateway's capture callbacks
     * (`cardcom_on_order_status_completed` / `cardcom_on_order_status_processing`, both priority 10 —
     * woo-cardcom-payment-gateway/cardcom.php:202-203) so a status change never charges the token.
     * Giorgio charges at picking and reports back via the `payment` block of the incoming order
     * payload (see apply_giorgio_payment_result_to_order). Idempotent; no-op when the option is off
     * or the gateway is not loaded.
     */
    public function maybe_unhook_cardcom_gateway_capture() {
        static $done = false;
        if ( $done || ! $this->giorgio_owns_cardcom_capture() ) {
            return;
        }
        if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways ) {
            return;
        }
        $gateways = WC()->payment_gateways->payment_gateways();
        if ( ! is_array( $gateways ) ) {
            return;
        }
        foreach ( $gateways as $gateway ) {
            if ( ! is_object( $gateway ) || self::GATEWAY_CARDCOM !== (string) $gateway->id ) {
                continue;
            }
            $removed_completed  = remove_action( 'woocommerce_order_status_completed', array( $gateway, 'cardcom_on_order_status_completed' ), 10 );
            $removed_processing = remove_action( 'woocommerce_order_status_processing', array( $gateway, 'cardcom_on_order_status_processing' ), 10 );
            $done = true;
            $this->maybe_debug_log( sprintf(
                '[OC Giorgio] Giorgio-owns-capture: Cardcom gateway capture hooks detached (completed=%s, processing=%s).',
                $removed_completed ? 'yes' : 'not-found',
                $removed_processing ? 'yes' : 'not-found'
            ) );
            return;
        }
    }

    /**
     * לפני חיוב טוקן Cardcom (priority 10): מאלץ calculate_totals + save כדי ש־initTerminal עם wc_get_order יראה סכום מעודכן.
     *
     * @param int               $order_id Order ID.
     * @param WC_Order|mixed    $order    Order instance.
     */
    public function maybe_refresh_order_totals_before_cardcom_capture( $order_id, $order ) {
        // Fallback unhook: runs at priority 5, before the gateway's priority-10 capture on this very hook.
        $this->maybe_unhook_cardcom_gateway_capture();

        if ( ! apply_filters( 'oc_storeos_refresh_order_totals_before_cardcom_capture', true, $order_id, $order ) ) {
            return;
        }
        if ( ! $order instanceof WC_Order ) {
            $order = wc_get_order( $order_id );
        }
        if ( ! $order instanceof WC_Order ) {
            return;
        }
        if ( self::GATEWAY_CARDCOM !== $order->get_payment_method() ) {
            return;
        }
        if ( 'not_captured' !== $this->get_cardcom_capture_state( $order ) ) {
            return;
        }

        $order->calculate_totals();
        $order->save();
        wp_cache_delete( 'order-' . $order->get_id(), 'orders' );
    }

    /**
     * Whether an incoming REST payload status slug should be applied to the WooCommerce order.
     * Default: skip `processing` (typically shown as "בטיפול" in Hebrew admin) so Giorgio does not overwrite local handling status.
     *
     * Filter: `oc_storeos_rest_incoming_status_updates_skip_slugs` — array of WC status slugs (no `wc-` prefix) to ignore.
     *
     * @param string $wc_status_slug Sanitized slug from payload `status`.
     * @return bool True to apply `set_status` / `wc_create_order( status )`.
     */
    protected function should_apply_incoming_rest_order_status( $wc_status_slug ) {
        $slug = sanitize_key( (string) $wc_status_slug );
        if ( '' === $slug ) {
            return false;
        }

        $skip = apply_filters(
            'oc_storeos_rest_incoming_status_updates_skip_slugs',
            array( 'processing' ),
            $wc_status_slug
        );

        if ( ! is_array( $skip ) ) {
            return true;
        }

        $skip = array_map( 'sanitize_key', $skip );

        return ! in_array( $slug, $skip, true );
    }

    /**
     * REST callback to create or update a WooCommerce order from external system.
     *
     * Response: 201 when a new order is created, 200 when an existing order is updated.
     * `orderOperation` is `created` or `updated`. `storeosSync.status` is `ok`, `skipped`, or `error`.
     *
     * Payment (Woo gateway slug): optional `paymentMethod`, `paymentMethodId`, or `wcPaymentMethod`
     * (e.g. `cardcom`). Applied before `status` on updates so completed + capture see the gateway.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response|WP_Error
     */
    public function rest_create_order( $request ) {
        $remote_ip = function_exists( 'rest_get_ip_address' ) ? rest_get_ip_address() : ( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );

        if ( ! class_exists( 'WC_Order' ) ) {
            $this->log_rest_incoming_order(
                array(
                    'time_utc'   => gmdate( 'c' ),
                    'remote_ip'  => $remote_ip,
                    'result'     => 'error',
                    'error_code' => 'no_woocommerce',
                )
            );
            return new WP_Error(
                'oc_storeos_no_woocommerce',
                __( 'WooCommerce is not available.', 'oc-storeos-integration' ),
                array( 'status' => 500 )
            );
        }

        $data = $request->get_json_params();
        if ( empty( $data ) || ! is_array( $data ) ) {
            $this->log_rest_incoming_order(
                array(
                    'time_utc'  => gmdate( 'c' ),
                    'remote_ip' => $remote_ip,
                    'result'    => 'error',
                    'error'     => 'invalid_json_body',
                )
            );
            return new WP_Error(
                'oc_storeos_invalid_body',
                __( 'Invalid JSON payload.', 'oc-storeos-integration' ),
                array( 'status' => 400 )
            );
        }

        // גוף הבקשה הגולמי לדיבוג (אותו קובץ לוג כמו תוצאות העיבוד). כיבוי: `oc_storeos_log_rest_incoming_payload` => false; עריכה/הסתרה: `oc_storeos_rest_incoming_payload_for_log`.
        if ( apply_filters( 'oc_storeos_log_rest_incoming_payload', true, $data, $remote_ip ) ) {
            $payload_for_log = apply_filters( 'oc_storeos_rest_incoming_payload_for_log', $data, $remote_ip );
            if ( is_array( $payload_for_log ) ) {
                $this->log_rest_incoming_order(
                    array(
                        'time_utc'  => gmdate( 'c' ),
                        'remote_ip' => $remote_ip,
                        'result'    => 'incoming_payload',
                        'payload'   => $payload_for_log,
                    )
                );
            }
        }

        try {
            $order_args             = array();
            $order                  = null;
            $updating_existing      = false;
            $items_eligible         = 0;
            $items_added            = 0;
            $items_unresolved_keys  = array();
            $deferred_wc_status     = null;
            $existing_bundle_lines  = array(); // מארזים (OC Bundles): item id => שורת מארז קיימת שמתעדכנת במקום.

            // אם נשלח order_id / orderId / orderNumber – ננסה לעדכן הזמנה קיימת במקום ליצור חדשה.
            // (orderNumber — מפתח כמו ב-payload מול Giorgio; בפלגין היוצא orderNumber הוא get_id().)
            $incoming_order_id = 0;
            if ( ! empty( $data['order_id'] ) && is_numeric( $data['order_id'] ) ) {
                $incoming_order_id = (int) $data['order_id'];
            } elseif ( ! empty( $data['orderId'] ) && is_numeric( $data['orderId'] ) ) {
                $incoming_order_id = (int) $data['orderId'];
            } elseif ( ! empty( $data['orderNumber'] ) && is_numeric( $data['orderNumber'] ) ) {
                $incoming_order_id = (int) $data['orderNumber'];
            }

            if ( $incoming_order_id > 0 ) {
                $existing_order = wc_get_order( $incoming_order_id );
                if ( $existing_order instanceof WC_Order ) {
                    $order             = $existing_order;
                    $updating_existing = true;
                }
            }

            if ( ! $order instanceof WC_Order ) {
                if ( ! empty( $data['status'] ) && is_string( $data['status'] ) ) {
                    $incoming_st = sanitize_key( $data['status'] );
                    if ( $this->should_apply_incoming_rest_order_status( $incoming_st ) ) {
                        $order_args['status'] = $incoming_st;
                    }
                }

                $order = wc_create_order( $order_args );
            } else {
                // הזמנה קיימת — סטטוס נדחה לסוף (אחרי paymentMethod ופריטים) כדי ש־OrderPayment/פלאקארד יזהו את השער.
                if ( ! empty( $data['status'] ) && is_string( $data['status'] ) ) {
                    $incoming_st = sanitize_key( $data['status'] );
                    if ( $this->should_apply_incoming_rest_order_status( $incoming_st ) ) {
                        $deferred_wc_status = $incoming_st;
                    }
                }

                // ננקה פריטי מוצר קיימים לפני שנוסיף מה‑payload החדש.
                // מארזים (OC Bundles): שורת מארז ש-Giorgio מחזיר עם bundle.itemId תואם נשארת ומתעדכנת
                // במקום (שלב 3); שורות הפיצול שלה (רכיבים לחשבונית) כן נמחקות — העדכון מפצל מחדש.
                $existing_bundle_lines = $this->collect_storeos_rest_bundle_lines_to_update( $order, $data );
                foreach ( $order->get_items() as $item_id => $item ) {
                    if ( isset( $existing_bundle_lines[ (int) $item_id ] ) ) {
                        continue;
                    }
                    // שורת מארז שלא נשארת (אין itemId תואם / כמות 0): מחזירים למלאי הרכיבים את מה שלקחה
                    // לפני ההסרה — OC Bundles מנהל מלאי רכיבים בעצמו וה-hooks של WooCommerce לא רואים אותם.
                    if (
                        function_exists( 'oc_bundles_release_order_line' )
                        && function_exists( 'oc_bundles_is_bundle_order_item' )
                        && $item instanceof WC_Order_Item_Product
                        && oc_bundles_is_bundle_order_item( $item )
                    ) {
                        oc_bundles_release_order_line( $order, $item );
                        $this->persist_released_bundle_line( $item );
                    }
                    $order->remove_item( $item_id );
                }
                // ננקה גם שורות Fee שליליות (הנחות, למשל "5% הנחת לקוח מועדון"): Giorgio מחזיר את
                // מחירי השורות כשההנחה כבר מגולמת בהם (orderTotal מפוזר על הפריטים), ולכן השארת
                // ה-Fee המקורי מהצ'קאאוט מחילה את ההנחה פעמיים ומקטינה את סכום ההזמנה ב-Woo.
                // תוספת מסגרת למשקל ("תוספת משקל" של Giorgio / "הערכת משקל" של PayPlus) גם נמחקת: היא
                // קיימת רק כדי שתפיסת המסגרת בצ'קאאוט תכסה סטייה בשקילה. Giorgio מחזיר את השורות השקולות
                // ו-orderTotal בלי התוספת, וזה מה שהוא מחייב — השארתה הציגה ב-Woo ובמייל "הושלמה" סכום
                // גבוה מהחיוב בפועל (pepe 13840: נשקל 43.58, Woo הציג 48.96).
                // Fee חיובי אחר נשאר כמו שהוא.
                // הנחה ברמת ההזמנה (ValueCard: הטבת מועדון / מימוש נקודות) נשארת: היא נשלחה כ-orderDiscounts,
                // Giorgio מוריד אותה מ-orderTotal ולא מהשורות - מחיקתה הייתה מחייבת את הלקוח במחיר מלא.
                $removed_discount_fees = array();
                $removed_buffer_fees   = array();
                foreach ( $order->get_items( 'fee' ) as $fee_id => $fee_item ) {
                    if ( $this->is_order_level_discount_fee( $order, $fee_item ) ) {
                        continue;
                    }
                    if ( (float) $fee_item->get_total() < 0 ) {
                        $removed_discount_fees[] = sprintf( '%s (%s)', $fee_item->get_name(), $fee_item->get_total() );
                        $order->remove_item( $fee_id );
                    } elseif ( $this->is_weight_buffer_fee( $order, $fee_item ) ) {
                        $removed_buffer_fees[] = sprintf(
                            '%s (%s)',
                            $fee_item->get_name(),
                            wc_format_decimal( (float) $fee_item->get_total() + (float) $fee_item->get_total_tax(), 2 )
                        );
                        $order->remove_item( $fee_id );
                    }
                }
                if ( ! empty( $removed_buffer_fees ) ) {
                    $this->oc_storeos_wc_log(
                        'info',
                        sprintf(
                            'Incoming REST rebuild: removed weight buffer fee line(s) on order %d (hold-only, not part of the weighed total): %s',
                            (int) $order->get_id(),
                            implode( ', ', $removed_buffer_fees )
                        ),
                        array( 'order_id' => (int) $order->get_id() )
                    );
                    $order->add_order_note(
                        sprintf(
                            /* translators: %s: removed fee line(s), e.g. "הערכת משקל (5.38)" */
                            __( 'הוסרה שורת תוספת המסגרת: %s. התוספת שימשה רק לתפיסת המסגרת בתשלום; סכום ההזמנה מעודכן לפי השקילה מ-Giorgio.', 'oc-storeos-integration' ),
                            implode( ', ', $removed_buffer_fees )
                        ),
                        false,
                        false
                    );
                }
                if ( ! empty( $removed_discount_fees ) ) {
                    $this->oc_storeos_wc_log(
                        'info',
                        sprintf(
                            'Incoming REST rebuild: removed stale discount fee line(s) on order %d (already included in Giorgio line prices): %s',
                            (int) $order->get_id(),
                            implode( ', ', $removed_discount_fees )
                        ),
                        array( 'order_id' => (int) $order->get_id() )
                    );
                }
                // משלוח: בעדכון הזמנה קיימת לא מסירים שורות משלוח — סנכרון Giorgio לא יכול להשאיר הזמנה בלי שיטת משלוח.
            }

            // 1. פרטי לקוח וחיוב
            if ( isset( $data['customer'] ) && is_array( $data['customer'] ) ) {
                $customer = $data['customer'];
                if ( ! empty( $customer['email'] ) ) $order->set_billing_email( sanitize_email( $customer['email'] ) );
                if ( ! empty( $customer['phone'] ) ) $order->set_billing_phone( sanitize_text_field( $customer['phone'] ) );
                if ( ! empty( $customer['name'] ) ) {
                    $name_parts = explode( ' ', $customer['name'], 2 );
                    $order->set_billing_first_name( sanitize_text_field( $name_parts[0] ) );
                    if ( isset( $name_parts[1] ) ) $order->set_billing_last_name( sanitize_text_field( $name_parts[1] ) );
                }
            }

            // 2. כתובת משלוח וטיפול ב-Meta נתונים
            if ( isset( $data['shippingAddress'] ) && is_array( $data['shippingAddress'] ) ) {
                $shipping = $data['shippingAddress'];

                if ( ! empty( $shipping['city'] ) ) {
                    $city_value = sanitize_text_field( $shipping['city'] );
                    $order->set_shipping_city( $city_value );
                    if ( ! $order->get_billing_city() ) {
                        $order->set_billing_city( $city_value );
                    }
                }
                if ( ! empty( $shipping['zip'] ) ) {
                    $zip_value = sanitize_text_field( $shipping['zip'] );
                    $order->set_shipping_postcode( $zip_value );
                    if ( ! $order->get_billing_postcode() ) {
                        $order->set_billing_postcode( $zip_value );
                    }
                }

                // עיבוד רחוב ומספר בית
                $street_full = isset( $shipping['street'] ) ? sanitize_text_field( $shipping['street'] ) : '';
                $street_name = $street_full;
                $house_num   = '';

                if ( preg_match( '/^(.*)\s+(\d+[A-Za-z]?)$/u', $street_full, $matches ) ) {
                    $street_name = trim( $matches[1] );
                    $house_num   = $matches[2];
                }

                if ( '' !== $street_name ) {
                    $order->set_billing_address_1( $street_name );
                    $order->set_shipping_address_1( $street_name );
                    $order->update_meta_data( '_shipping_street', $street_name );
                    $order->update_meta_data( '_billing_street', $street_name );
                }

                if ( '' !== $house_num ) {
                    $order->set_billing_address_2( $house_num );
                    $order->set_shipping_address_2( $house_num );
                    $order->update_meta_data( '_shipping_house_num', $house_num );
                    $order->update_meta_data( '_billing_house_num', $house_num );
                }

                if ( ! empty( $shipping['city'] ) ) {
                    $city_name = sanitize_text_field( $shipping['city'] );
                    $order->update_meta_data( '_shipping_city_name', $city_name );
                    $order->update_meta_data( '_billing_city_name', $city_name );
                }

                // אינטגרציה עם OC Woo Shipping
                if ( function_exists( 'ocws_save_full_address_to_order' ) ) {
                    ocws_save_full_address_to_order( $order );
                    // במקרה ש-ocws משנה את ה-meta מאחורי הקלעים, נרענן את האובייקט במידת הצורך
                }
            }

            // 3. הוספת מוצרים (+ ספירה ללוג והערות)
            if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
                foreach ( $data['items'] as $item ) {
                    if ( ! is_array( $item ) ) {
                        continue;
                    }
                    $identifier = ! empty( $item['sku'] ) ? (string) $item['sku'] : (string) ( $item['productId'] ?? '' );
                    $quantity   = isset( $item['quantity'] ) ? (float) $item['quantity'] : 0;
                    if ( $quantity <= 0 ) {
                        continue;
                    }
                    ++$items_eligible;

                    // מארז (OC Bundles, BUNDLES_SYNC_SPEC §6): עדכון במקום / יצירה דרך oc_bundles_*.
                    // null = לא טופל כאן (לא מארז, OC Bundles לא פעיל, או כשל) → ממשיכים בנתיב הרגיל.
                    if ( true === $this->handle_storeos_rest_bundle_line_from_payload( $order, $item, $quantity, $existing_bundle_lines ) ) {
                        ++$items_added;
                        continue;
                    }

                    // Guard against productId "0"/empty: wc_get_product( 0 ) resolves to the global/current
                    // product, which would attach a wrong product's name + image to a "general product" line.
                    // Require a positive numeric id (and a non-empty SKU) before resolving. Bug #9.
                    $product = ( is_numeric( $identifier ) && (int) $identifier > 0 ) ? wc_get_product( (int) $identifier ) : null;
                    if ( ! $product && '' !== $identifier && function_exists( 'wc_get_product_id_by_sku' ) ) {
                        $pid = wc_get_product_id_by_sku( $identifier );
                        if ( $pid ) {
                            $product = wc_get_product( $pid );
                        }
                    }

                    if ( $product ) {
                        $line_id = $this->add_storeos_rest_order_line_from_payload( $order, $product, $quantity, $item );
                        if ( $line_id ) {
                            ++$items_added;
                        }
                    } else {
                        // No catalog product resolved. The line was picked + sent, so keep it in the order as a
                        // custom line (name + amount) instead of dropping it — applies to a "general product"
                        // (no sku/productId) AND to a catalog item whose sku/productId failed to resolve.
                        if ( $this->add_storeos_rest_custom_order_line_from_payload( $order, $quantity, $item ) ) {
                            ++$items_added;
                        }
                        // If a sku/productId WAS sent but didn't resolve, still flag it as unresolved so a real
                        // catalog/SKU mismatch is surfaced in the sync note/log (the line was kept above; the
                        // warning is informational and does not fail the totals reconciliation).
                        if ( '' !== $identifier ) {
                            $items_unresolved_keys[] = $identifier;
                        }
                    }
                }
            }

            // 4. דמי משלוח (אם נשלחו) ויצירת שורת משלוח
            $shipping_total = 0;
            if ( isset( $data['shippingTotal'] ) && is_numeric( $data['shippingTotal'] ) ) {
                $shipping_total = (float) $data['shippingTotal'];
            }

            if ( $shipping_total > 0 ) {
                // כותרת שורת המשלוח בהתאם לסוג המשלוח (משלוח / איסוף עצמי).
                $shipping_label     = __( 'משלוח עד הבית', 'oc-storeos-integration' );
                $shipping_method_id = 'storeos_shipping';

                if ( isset( $data['shippingInfo']['type'] ) && is_string( $data['shippingInfo']['type'] ) ) {
                    $shipping_type = sanitize_key( $data['shippingInfo']['type'] );

                    if ( 'pickup' === $shipping_type ) {
                        $shipping_label     = __( 'איסוף עצמי', 'oc-storeos-integration' );
                        $shipping_method_id = 'storeos_pickup';
                    }
                }

                if ( $updating_existing ) {
                    $shipping_lines = $order->get_items( 'shipping' );
                    if ( ! empty( $shipping_lines ) ) {
                        $first_kept = false;
                        foreach ( $shipping_lines as $ship_item_id => $ship_item ) {
                            if ( ! $ship_item instanceof WC_Order_Item_Shipping ) {
                                continue;
                            }
                            if ( ! $first_kept ) {
                                $ship_item->set_total( $shipping_total );
                                $first_kept = true;
                            } else {
                                $order->remove_item( $ship_item_id );
                            }
                        }
                    } else {
                        $shipping_item = new WC_Order_Item_Shipping();
                        $shipping_item->set_method_title( $shipping_label );
                        $shipping_item->set_method_id( $shipping_method_id );
                        $shipping_item->set_total( $shipping_total );
                        $order->add_item( $shipping_item );
                    }
                } else {
                    $shipping_item = new WC_Order_Item_Shipping();
                    $shipping_item->set_method_title( $shipping_label );
                    $shipping_item->set_method_id( $shipping_method_id );
                    $shipping_item->set_total( $shipping_total );
                    $order->add_item( $shipping_item );
                }
            }

            // 5. מידע משלוח (תאריך / שעה / איסוף מסניף) ששוגר מהמערכת החיצונית
            if ( isset( $data['shippingInfo'] ) && is_array( $data['shippingInfo'] ) ) {
                $this->apply_shipping_info_from_payload( $order, $data['shippingInfo'] );
            }

            // 5. סיום ועדכון Meta חיצוני 
            if ( ! empty( $data['customerNotes'] ) ) {
                $order->set_customer_note( wp_kses_post( $data['customerNotes'] ) );
            }

            if ( ! empty( $data['externalOrderId'] ) ) {
                $order->update_meta_data( '_oc_storeos_external_order_id', sanitize_text_field( (string) $data['externalOrderId'] ) );
            }

            // המבצעים שהוחלו סופית בצד Giorgio (אחרי ליקוט) — נשמרים על ההזמנה לתצוגה/חשבונית/audit.
            // Giorgio הוא מקור האמת למבצעים בהזמנה מנוהלת; לא מריצים כאן את מנוע המבצעים מחדש.
            $this->apply_applied_promotions_from_storeos_payload( $order, $data );

            // שיטת תשלום מ־Giorgio (חובה לפלאקארד/קארדקום לפני מעבר ל־completed): paymentMethod | paymentMethodId | wcPaymentMethod
            $this->apply_payment_method_from_storeos_payload( $order, $data );

            // תוצאת תשלום מ־Giorgio (כשהחיוב מתבצע שם): שולם / נכשל / זוכה — לפני שינוי הסטטוס והשמירה.
            $giorgio_payment_applied = $this->apply_giorgio_payment_result_to_order( $order, $data );

            if ( $updating_existing && null !== $deferred_wc_status && '' !== $deferred_wc_status ) {
                $order->set_status( $deferred_wc_status );
            }

            $order->calculate_totals();
            $order->save(); // כאן הכל נשמר ב-Database בפעם אחת

            if ( $giorgio_payment_applied ) {
                $this->apply_giorgio_refund_after_save( $order, $data );
            }

            // חיוב מסגרת של Cardcom רץ בתוך המעבר ל-completed, כלומר בתוך ה-save שלמעלה.
            // כישלון שלו הוא הערת הזמנה בלבד — בלי הבדיקה הזו הבקשה חוזרת 200/success ו-Giorgio רושם "חויב".
            $payment_capture           = $this->build_rest_payment_capture_summary( $order );
            $capture_failed            = ( is_array( $payment_capture ) && 'not_captured' === $payment_capture['status'] );
            $report_capture_as_failure = $capture_failed
                && (bool) apply_filters( 'oc_storeos_rest_fail_response_on_capture_failure', true, $order );

            if ( $capture_failed ) {
                $this->oc_storeos_wc_log(
                    'error',
                    sprintf(
                        'Cardcom capture not confirmed after incoming REST set status=completed. order_id=%d total=%s reported_to_giorgio_as_failure=%s',
                        (int) $order->get_id(),
                        (string) $order->get_total(),
                        $report_capture_as_failure ? 'yes' : 'no'
                    ),
                    array( 'order_id' => (int) $order->get_id() )
                );
                $order->add_order_note(
                    __( '⚠ חיוב מסגרת Cardcom לא אושר: ההזמנה עברה ל"הושלמה" אך הכסף לא נגבה (קיימת תפיסת מסגרת בלבד). לבדוק את יומן Cardcom לפני שחרור ההזמנה.', 'oc-storeos-integration' ),
                    false,
                    false
                );
            }

            // --- בדיקת התאמה: סכומים ופריטים -------------------------------------------
            // Giorgio שולח מחירים ברוטו (כולל מע"מ): orderTotal הוא הסכום שהלקוח משלם.
            // נשווה אותו מול הסכום ש-WooCommerce חישב אחרי השמירה. פער בדרך כלל אומר:
            // (א) הגדרת המע"מ של החנות הוסיפה/הורידה מע"מ מעל הסכומים שנשלחו, או
            // (ב) פריט נשמט בשקט כי ה-SKU/productId לא נפתר למוצר.
            // לא מתקנים אוטומטית את הסכום (זה היה מסתיר באג קונפיגורציה אמיתי) — רק חושפים בקול.
            $expected_total = ( isset( $data['orderTotal'] ) && is_numeric( $data['orderTotal'] ) ) ? round( (float) $data['orderTotal'], 2 ) : null;
            $actual_total   = round( (float) $order->get_total(), 2 );
            $totals_match   = ( null === $expected_total ) ? null : ( abs( $expected_total - $actual_total ) < 0.01 );

            // Item-count differences are normal business, NOT an error: the shop manager may remove an
            // unavailable item (after telling the customer) or add items that weren't in the original
            // order. Giorgio recomputes orderTotal to match, so the TOTAL is the source of truth — not
            // the item count. We therefore base "ok" purely on whether the totals reconcile; unresolved
            // items are reported for visibility but never raise an alert on their own.
            $reconciliation = array(
                'ok'              => ( false !== $totals_match ), // true unless the totals definitively diverge
                'expectedTotal'   => $expected_total,
                'actualTotal'     => $actual_total,
                'totalsMatch'     => $totals_match,
                'itemsExpected'   => $items_eligible,
                'itemsAdded'      => $items_added,
                'itemsUnresolved' => array_values( array_map( 'strval', $items_unresolved_keys ) ),
            );

            if ( ! $reconciliation['ok'] ) {
                $this->oc_storeos_wc_log(
                    'warning',
                    sprintf(
                        'Reconciliation mismatch on order %d: expectedTotal=%s actualTotal=%s itemsExpected=%d itemsAdded=%d unresolved=[%s]',
                        (int) $order->get_id(),
                        ( null === $expected_total ? 'n/a' : (string) $expected_total ),
                        (string) $actual_total,
                        (int) $items_eligible,
                        (int) $items_added,
                        implode( ',', array_map( 'strval', $items_unresolved_keys ) )
                    ),
                    array( 'order_id' => (int) $order->get_id() )
                );
                $order->add_order_note(
                    sprintf(
                        /* translators: 1: amount Giorgio sent, 2: amount WooCommerce computed, 3: unresolved skus. */
                        __( '⚠ אי-התאמה בסכום סנכרון Giorgio: סכום שנשלח %1$s ₪, סכום שחושב ב-Woo %2$s ₪. לבדוק הגדרת מע"מ בחנות%3$s.', 'oc-storeos-integration' ),
                        ( null === $expected_total ? '—' : number_format( (float) $expected_total, 2 ) ),
                        number_format( (float) $actual_total, 2 ),
                        ( empty( $items_unresolved_keys ) ? '' : sprintf( __( ' (פריטים שלא נמצאו בקטלוג: %s)', 'oc-storeos-integration' ), implode( ', ', array_map( 'strval', $items_unresolved_keys ) ) ) )
                    ),
                    false,
                    false
                );
            }

            // עדכון קיים שנדחף מ-Giorgio ל-Woo: לא לשגר שוב Order ל-Giorgio.
            // אחרת נוצר ping-pong (Woo → Giorgio → push שוב ל-Woo) והצפת הערות + שינויי סטטוס.
            if ( $updating_existing ) {
                $outgoing_sync = array(
                    'skipped' => true,
                    'reason'  => 'incoming_rest_update_no_outgoing_echo',
                );
            } else {
                $outgoing_sync = $this->send_outgoing_when_order_enters(
                    $order,
                    array( 'skip_status_gate' => true )
                );
            }

            // סיכום ללקוח API: נוצרה vs עודכנה, וסטטוס סנכרון ל-Giorgio (או דילוג/שגיאה).
            $storeos_sync_summary = array(
                'status' => 'skipped',
            );
            if ( is_array( $outgoing_sync ) ) {
                if ( ! empty( $outgoing_sync['skipped'] ) ) {
                    $storeos_sync_summary['status'] = 'skipped';
                    if ( ! empty( $outgoing_sync['reason'] ) ) {
                        $storeos_sync_summary['reason'] = $outgoing_sync['reason'];
                    }
                } elseif ( ! empty( $outgoing_sync['storeosHttpResponse'] ) && is_array( $outgoing_sync['storeosHttpResponse'] ) ) {
                    $r = $outgoing_sync['storeosHttpResponse'];
                    if ( ! empty( $r['success'] ) ) {
                        $storeos_sync_summary['status'] = 'ok';
                    } else {
                        $storeos_sync_summary['status'] = 'error';
                        if ( ! empty( $r['error'] ) ) {
                            $storeos_sync_summary['error'] = $r['error'];
                        } elseif ( is_array( $r['body'] ) && ! empty( $r['body']['errors'] ) && is_array( $r['body']['errors'] ) ) {
                            $storeos_sync_summary['error'] = $this->first_string_in_nested_lists( $r['body']['errors'] );
                        }
                        if ( empty( $storeos_sync_summary['error'] ) && isset( $r['http_status'] ) && $r['http_status'] > 0 ) {
                            /* translators: %d: HTTP status code. */
                            $storeos_sync_summary['error'] = sprintf( __( 'HTTP %d from Giorgio.', 'oc-storeos-integration' ), (int) $r['http_status'] );
                        }
                        if ( empty( $storeos_sync_summary['error'] ) ) {
                            $storeos_sync_summary['error'] = __( 'Giorgio request failed.', 'oc-storeos-integration' );
                        }
                    }
                }
            }

            $http_status = $updating_existing ? 200 : 201;

            // Never answer 2xx/success for an order whose charge did not go through — that response is
            // what Giorgio reads as "the transaction was captured". Filter above turns this off if the
            // Giorgio client must keep receiving 200 for the order-record update itself.
            if ( $report_capture_as_failure ) {
                $http_status = 409;
            }

            $line_items_after = count( $order->get_items() );

            if ( $updating_existing ) {
                if (
                    'skipped' === $storeos_sync_summary['status']
                    && ! empty( $storeos_sync_summary['reason'] )
                    && 'incoming_rest_update_no_outgoing_echo' === $storeos_sync_summary['reason']
                ) {
                    $sync_note = __( 'לא נשלח חוזר ל-Giorgio (מניעת לולאת סנכרון)', 'oc-storeos-integration' );
                } else {
                    $sync_note = (string) $storeos_sync_summary['status'];
                    if ( 'error' === $storeos_sync_summary['status'] && ! empty( $storeos_sync_summary['error'] ) ) {
                        $sync_note .= ' — ' . $storeos_sync_summary['error'];
                    }
                }
                $order_note_text = sprintf(
                /* translators: 1: items with qty>0 in payload, 2: products added as line items, 3: line items on order after save, 4: Giorgio sync summary. */
                    __( 'עודכן דרך OC Giorgio REST API. פריטים בבקשה (כמות>0): %1$d, נוספו כמוצר מהקטלוג: %2$d, שורות מוצר בהזמנה אחרי שמירה: %3$d. סנכרון Giorgio: %4$s', 'oc-storeos-integration' ),
                    $items_eligible,
                    $items_added,
                    $line_items_after,
                    $sync_note
                );
                if ( $items_added < $items_eligible ) {
                    $order_note_text .= ' ' . sprintf(
                        /* translators: %s: comma-separated SKU/product ids not resolved. */
                            __( 'לא נמצא מוצר עבור: %s', 'oc-storeos-integration' ),
                            implode( ', ', array_map( 'strval', $items_unresolved_keys ) )
                        );
                }
                $order->add_order_note( $order_note_text, false, false );
            }

            $this->log_rest_incoming_order(
                array(
                    'time_utc'              => gmdate( 'c' ),
                    'remote_ip'             => $remote_ip,
                    'result'                => 'ok',
                    'operation'             => $updating_existing ? 'updated' : 'created',
                    'order_id'              => $order->get_id(),
                    'wc_status'             => $order->get_status(),
                    'items_eligible'        => $items_eligible,
                    'items_added'           => $items_added,
                    'line_items_after_save' => $line_items_after,
                    'items_all_saved'       => ( 0 === $items_eligible ) ? null : ( $items_added === $items_eligible ),
                    'items_unresolved'      => $items_unresolved_keys,
                    'reconciliation'        => $reconciliation,
                    'storeos_sync'          => $storeos_sync_summary,
                    'payment_capture'       => $payment_capture,
                    'http_response'         => $http_status,
                )
            );

            $response_body = array(
                'success'         => ! $report_capture_as_failure,
                'orderOperation'  => $updating_existing ? 'updated' : 'created',
                'storeosSync'     => $storeos_sync_summary,
                'reconciliation'  => $reconciliation,
                'orderId'         => $order->get_id(),
                'orderKey'        => $order->get_order_key(),
                'status'          => $order->get_status(),
                'orderDate'       => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : null,
                'outgoingSync'    => $outgoing_sync,
            );

            if ( null !== $payment_capture ) {
                $response_body['paymentCapture'] = $payment_capture;
            }
            if ( $capture_failed ) {
                $response_body['error'] = __( 'ההזמנה עודכנה, אך חיוב מסגרת Cardcom לא אושר — הכסף לא נגבה.', 'oc-storeos-integration' );
            }

            return new WP_REST_Response( $response_body, $http_status );
        } catch ( Throwable $e ) {
            $this->log_rest_incoming_order(
                array(
                    'time_utc'  => gmdate( 'c' ),
                    'remote_ip' => $remote_ip,
                    'result'    => 'exception',
                    'message'   => $e->getMessage(),
                )
            );
            return new WP_Error( 'oc_storeos_order_error', $e->getMessage(), array( 'status' => 500 ) );
        }
    }

    /**
     * שמירת המבצעים שהוחלו סופית בצד Giorgio (אחרי ליקוט) על ההזמנה — לתצוגה/חשבונית/audit.
     * לא מריצים את מנוע המבצעים מחדש: Giorgio הוא מקור האמת בהזמנה מנוהלת. אם יש מבצעים, מסמנים
     * את ההזמנה כך שרשם השימוש של promotion-engine לא ידווח אותה שוב (מניעת ספירה כפולה הפוכה).
     * נכתב בכל סנכרון (idempotent — דורס, בלי note spam). מערך ריק מנקה סט קודם.
     *
     * @param WC_Order $order
     * @param array    $data
     */
    protected function apply_applied_promotions_from_storeos_payload( WC_Order $order, array $data ) {
        if ( ! isset( $data['appliedPromotions'] ) || ! is_array( $data['appliedPromotions'] ) ) {
            return;
        }

        $clean = array();
        foreach ( $data['appliedPromotions'] as $promo ) {
            if ( ! is_array( $promo ) ) {
                continue;
            }
            $clean[] = array(
                'externalId'     => isset( $promo['externalId'] ) ? sanitize_text_field( (string) $promo['externalId'] ) : null,
                'name'           => isset( $promo['name'] ) ? sanitize_text_field( (string) $promo['name'] ) : '',
                'type'           => isset( $promo['type'] ) ? sanitize_text_field( (string) $promo['type'] ) : null,
                'discountAmount' => isset( $promo['discountAmount'] ) ? (float) $promo['discountAmount'] : 0.0,
            );
        }

        $order->update_meta_data( '_oc_storeos_applied_promotions', $clean );

        if ( ! empty( $clean ) ) {
            $order->update_meta_data( '_promeng_usage_recorded', 1 );
        }
    }

    /**
     * Set WC payment method from Giorgio REST body when a registered gateway id is sent.
     *
     * @param WC_Order $order Order.
     * @param array    $data  JSON body.
     */
    protected function apply_payment_method_from_storeos_payload( WC_Order $order, array $data ) {
        if ( ! $order instanceof WC_Order ) {
            return;
        }

        $raw = null;
        if ( ! empty( $data['paymentMethod'] ) && is_string( $data['paymentMethod'] ) ) {
            $raw = $data['paymentMethod'];
        } elseif ( ! empty( $data['paymentMethodId'] ) && is_string( $data['paymentMethodId'] ) ) {
            $raw = $data['paymentMethodId'];
        } elseif ( ! empty( $data['wcPaymentMethod'] ) && is_string( $data['wcPaymentMethod'] ) ) {
            $raw = $data['wcPaymentMethod'];
        }

        if ( null === $raw || '' === $raw ) {
            return;
        }

        $gateway_id = sanitize_key( $raw );
        if ( '' === $gateway_id ) {
            return;
        }

        if ( ! $this->is_registered_wc_payment_gateway( $gateway_id ) ) {
            $this->oc_storeos_wc_log(
                'notice',
                sprintf(
                    'REST orders: unknown paymentMethod "%s" ignored (not a registered WC gateway). order_id=%d',
                    $gateway_id,
                    $order->get_id()
                ),
                array( 'order_id' => $order->get_id() )
            );
            return;
        }

        $order->set_payment_method( $gateway_id );

        if ( function_exists( 'WC' ) && WC()->payment_gateways() ) {
            $gateways = WC()->payment_gateways()->payment_gateways();
            if ( isset( $gateways[ $gateway_id ] ) && is_object( $gateways[ $gateway_id ] ) && ! empty( $gateways[ $gateway_id ]->title ) ) {
                $order->set_payment_method_title( (string) $gateways[ $gateway_id ]->title );
            }
        }

        $this->oc_storeos_wc_log(
            'info',
            sprintf( 'REST orders: set payment_method=%s order_id=%d', $gateway_id, $order->get_id() ),
            array( 'order_id' => $order->get_id() )
        );
    }

    /**
     * @param string $gateway_id WooCommerce gateway id.
     * @return bool
     */
    protected function is_registered_wc_payment_gateway( $gateway_id ) {
        if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
            return in_array( $gateway_id, array( self::GATEWAY_CARDCOM ), true );
        }

        $gateways = WC()->payment_gateways()->payment_gateways();

        return is_array( $gateways ) && isset( $gateways[ $gateway_id ] );
    }

    /**
     * Enrich OrderPayment v2 JSON with siteId, orderNumber, externalOrderId (Giorgio correlation).
     *
     * @param WC_Order             $order   Order.
     * @param array<string, mixed> $payload Partial payload.
     * @return array<string, mixed>
     */
    protected function apply_order_payment_webhook_v2_common_fields( WC_Order $order, array $payload ) {
        $options = $this->get_options();
        if ( ! empty( $options['site_id'] ) ) {
            $payload['siteId'] = (string) $options['site_id'];
        }

        $payload['orderNumber'] = (string) $order->get_order_number();

        $ext = trim( (string) $order->get_meta( '_oc_storeos_external_order_id', true ) );
        if ( '' !== $ext ) {
            $payload['externalOrderId'] = $ext;
        }

        return $payload;
    }

    /**
     * Absolute path to the incoming REST log file (uploads/oc-storeos-integration/ or wp-content fallback).
     *
     * @return string
     */
    protected function get_rest_incoming_log_path() {
        $upload = wp_upload_dir();
        if ( empty( $upload['error'] ) && ! empty( $upload['basedir'] ) ) {
            $dir = trailingslashit( $upload['basedir'] ) . self::REST_INCOMING_LOG_DIR;
            if ( ! is_dir( $dir ) ) {
                wp_mkdir_p( $dir );
            }
            return trailingslashit( $dir ) . self::REST_INCOMING_LOG_FILE;
        }

        return trailingslashit( WP_CONTENT_DIR ) . self::REST_INCOMING_LOG_FILE;
    }

    /**
     * Absolute path to the outgoing (WooCommerce → Giorgio) payload log file.
     *
     * @return string
     */
    protected function get_rest_outgoing_log_path() {
        $upload = wp_upload_dir();
        if ( empty( $upload['error'] ) && ! empty( $upload['basedir'] ) ) {
            $dir = trailingslashit( $upload['basedir'] ) . self::REST_INCOMING_LOG_DIR;
            if ( ! is_dir( $dir ) ) {
                wp_mkdir_p( $dir );
            }
            return trailingslashit( $dir ) . self::REST_OUTGOING_LOG_FILE;
        }

        return trailingslashit( WP_CONTENT_DIR ) . self::REST_OUTGOING_LOG_FILE;
    }

    /**
     * Append one JSON line to the outgoing payload log. Mirrors log_rest_incoming_order.
     * Enabled by default; disable via the `oc_storeos_log_rest_outgoing_payload` filter.
     *
     * @param array $fields Record to log.
     */
    protected function log_rest_outgoing_order( $fields ) {
        if ( ! apply_filters( 'oc_storeos_log_rest_outgoing_payload', true, $fields ) ) {
            return;
        }
        $path = $this->get_rest_outgoing_log_path();
        if ( ! $path ) {
            return;
        }
        $line = wp_json_encode( $this->redact_secrets_for_log( $fields ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( false === $line ) {
            $line = '{"time_utc":"' . gmdate( 'c' ) . '","result":"log_encode_error"}';
        }
        @file_put_contents( $path, $line . "\n", FILE_APPEND | LOCK_EX );
    }

    /**
     * Mask payment secrets anywhere in a log record before it is written to disk.
     *
     * In Giorgio-owns-capture mode the outgoing payload carries the Cardcom token, and a token plus
     * its expiry is enough to charge the customer. A log file is the wrong place for that even when
     * the directory is not public, so the value never reaches the disk in readable form.
     *
     * @param mixed $value Record, or any nested part of one.
     * @return mixed Same shape, with secret values replaced.
     */
    protected function redact_secrets_for_log( $value ) {
        if ( ! is_array( $value ) ) {
            return $value;
        }

        $secret_keys = array( 'token', 'CardcomToken', 'cardcom_token_val', 'api_token', 'github_token' );

        $out = array();
        foreach ( $value as $key => $item ) {
            if ( is_string( $key ) && in_array( $key, $secret_keys, true ) && ! is_array( $item ) ) {
                $out[ $key ] = ( '' === (string) $item ) ? '' : '***redacted***';
                continue;
            }
            $out[ $key ] = is_array( $item ) ? $this->redact_secrets_for_log( $item ) : $item;
        }

        return $out;
    }

    /**
     * Append one JSON line (or error text) to the incoming REST log.
     *
     * @param array $fields Key-value row to log.
     */
    protected function log_rest_incoming_order( $fields ) {
        $path = $this->get_rest_incoming_log_path();
        if ( ! $path ) {
            return;
        }
        $line = wp_json_encode( $this->redact_secrets_for_log( $fields ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( false === $line ) {
            $line = '{"time_utc":"' . gmdate( 'c' ) . '","result":"log_encode_error"}';
        }
        @file_put_contents( $path, $line . "\n", FILE_APPEND | LOCK_EX );
    }

    /**
     * Apply incoming shipping info (delivery / pickup) onto the order as OC Giorgio meta.
     *
     * Expected payload structure:
     *  'shippingInfo' => [
     *      'type'                 => 'delivery' | 'pickup',
     *      'date'                 => 'YYYY-MM-DD',
     *      'slotStart'            => 'HH:MM' (optional),
     *      'slotEnd'              => 'HH:MM' (optional),
     *      'pickupAffiliateId'    => 123 (optional, for pickup),
     *      'pickupAffiliateName'  => 'Branch name' (optional, for pickup),
     *  ]
     *
     * @param WC_Order $order Order object.
     * @param array    $info  Shipping info payload.
     */
    protected function apply_shipping_info_from_payload( $order, $info ) {
        if ( ! $order instanceof WC_Order || ! is_array( $info ) ) {
            return;
        }
        $type       = '';
        $raw_date   = '';
        $slot_start = '';
        $slot_end   = '';
        $pickup_id  = '';
        $pickup_name= '';

        if ( ! empty( $info['type'] ) && is_string( $info['type'] ) ) {
            $type = sanitize_key( $info['type'] );
            $order->update_meta_data( '_oc_storeos_shipping_type', $type );
        }

        if ( ! empty( $info['date'] ) ) {
            $raw_date = sanitize_text_field( $info['date'] );
            $order->update_meta_data(
                '_oc_storeos_delivery_date',
                $raw_date
            );
        }

        if ( ! empty( $info['slotStart'] ) ) {
            $slot_start = sanitize_text_field( $info['slotStart'] );
            $order->update_meta_data(
                '_oc_storeos_delivery_slot_start',
                $slot_start
            );
        }

        if ( ! empty( $info['slotEnd'] ) ) {
            $slot_end = sanitize_text_field( $info['slotEnd'] );
            $order->update_meta_data(
                '_oc_storeos_delivery_slot_end',
                $slot_end
            );
        }

        // נתוני איסוף מסניף (רלוונטי כש-type הוא pickup, אבל לא נכריח).
        if ( ! empty( $info['pickupAffiliateId'] ) ) {
            $pickup_id = sanitize_text_field( (string) $info['pickupAffiliateId'] );
            $order->update_meta_data(
                '_oc_storeos_pickup_aff_id',
                $pickup_id
            );
        }

        if ( ! empty( $info['pickupAffiliateName'] ) ) {
            $pickup_name = sanitize_text_field( $info['pickupAffiliateName'] );
            $order->update_meta_data(
                '_oc_storeos_pickup_aff_name',
                $pickup_name
            );
        }

        /**
         * OC Woo Shipping compatibility:
         * ממלא גם את מטא המשלוחים שתוסף OCWS משתמש בהם להצגה ולטבלאות באדמין,
         * כדי שהזמנות שנוצרו דרך ה‑API יראו כמו הזמנות מה‑checkout.
         */
        if ( ! empty( $raw_date ) ) {
            $timestamp = strtotime( $raw_date );

            if ( $timestamp ) {
                $ocws_display_date  = date_i18n( 'd/m/Y', $timestamp );
                $ocws_sortable_date = date_i18n( 'Y/m/d', $timestamp );
            } else {
                // אם הפורמט לא צפוי, נשמור כמו שהוא.
                $ocws_display_date  = $raw_date;
                $ocws_sortable_date = $raw_date;
            }

            $order->update_meta_data( 'ocws_shipping_info_date', $ocws_display_date );
            $order->update_meta_data( 'ocws_shipping_info_date_sortable', $ocws_sortable_date );

            // Tag לפי סוג המשלוח כדי שעמודות OCWS יזהו את ההזמנה.
            if ( 'pickup' === $type ) {
                if ( class_exists( 'OCWS_LP_Local_Pickup' ) && defined( 'OCWS_LP_Local_Pickup::PICKUP_METHOD_TAG' ) ) {
                    $order->update_meta_data( 'ocws_shipping_tag', OCWS_LP_Local_Pickup::PICKUP_METHOD_TAG );
                } else {
                    $order->update_meta_data( 'ocws_shipping_tag', 'pickup' );
                }
            } else {
                if ( class_exists( 'OCWS_Advanced_Shipping' ) && defined( 'OCWS_Advanced_Shipping::SHIPPING_METHOD_TAG' ) ) {
                    $order->update_meta_data( 'ocws_shipping_tag', OCWS_Advanced_Shipping::SHIPPING_METHOD_TAG );
                } else {
                    $order->update_meta_data( 'ocws_shipping_tag', 'shipping' );
                }
            }
        }

        if ( '' !== $slot_start ) {
            $order->update_meta_data( 'ocws_shipping_info_slot_start', $slot_start );
        }

        if ( '' !== $slot_end ) {
            $order->update_meta_data( 'ocws_shipping_info_slot_end', $slot_end );
        }
        // תאימות ל-meta הישן של OCWS: ocws_shipping_info נשמר כמערך מסוּריאלז.
        if ( '' !== $raw_date || '' !== $slot_start || '' !== $slot_end ) {
            $legacy_shipping_info = array(
                'date'       => $raw_date,
                'slot_start' => $slot_start,
                'slot_end'   => $slot_end,
            );

            $serialized = serialize( $legacy_shipping_info );

            // נשמור גם על ההזמנה וגם על פריטי המשלוח עצמם (OCWS קורא מה-items).
            $order->update_meta_data( 'ocws_shipping_info', $serialized );

            foreach ( $order->get_items( 'shipping' ) as $item ) {
                if ( $item instanceof WC_Order_Item_Shipping ) {
                    $item->update_meta_data( 'ocws_shipping_info', $serialized );
                }
            }
        }

        // במצב איסוף, נמלא גם חלק מה‑META הייעודי של OCWS לפיקאפ (למי שמשתמש במסכים האלו).
        if ( 'pickup' === $type ) {
            if ( '' !== $pickup_id ) {
                $order->update_meta_data( 'ocws_lp_pickup_aff_id', $pickup_id );
            }
            if ( '' !== $pickup_name ) {
                $order->update_meta_data( 'ocws_lp_pickup_aff_name', $pickup_name );
            }
        }
    }

    /**
     * Add a "Settings" link to the plugin row on the Plugins screen.
     *
     * @param array $links Existing action links.
     * @return array
     */
    public function add_settings_action_link( $links ) {
        $url           = admin_url( 'admin.php?page=oc-storeos-integration' );
        $settings_link = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'הגדרות', 'oc-storeos-integration' ) . '</a>';
        array_unshift( $links, $settings_link );
        return $links;
    }

    /**
     * Register settings page under WooCommerce menu.
     */
    public function register_settings_page() {
        add_submenu_page(
            'woocommerce',
            __( 'OC Giorgio Integration', 'oc-storeos-integration' ),
            __( 'OC Giorgio Integration', 'oc-storeos-integration' ),
            'manage_woocommerce',
            'oc-storeos-integration',
            array( $this, 'render_settings_page' )
        );
    }

    /**
     * Register plugin settings.
     */
    public function register_settings() {
        register_setting(
            self::OPTION_GROUP,
            self::OPTION_NAME,
            array( $this, 'sanitize_options' )
        );

        // Two tabs are rendered from two page slugs, but every field saves into the SAME option
        // group (register_setting above), so saving is unchanged.
        add_settings_section( 'oc_giorgio_conn', '', '__return_false', 'oc-giorgio-connection' );
        add_settings_section( 'oc_giorgio_conn_advanced', __( 'מתקדם', 'oc-storeos-integration' ), '__return_false', 'oc-giorgio-connection' );
        add_settings_section( 'oc_giorgio_orders', '', '__return_false', 'oc-giorgio-orders' );
        add_settings_section( 'oc_giorgio_orders_fee', __( 'תוספת עגלה', 'oc-storeos-integration' ), '__return_false', 'oc-giorgio-orders' );

        // Marketing consent sync with Giorgio (1.14.1): its own option, same form / Save button.
        register_setting( self::OPTION_GROUP, self::OPTION_CONSENT_PUSH, array(
            'sanitize_callback' => static function ( $v ) { return 'no' === $v ? 'no' : 'yes'; },
        ) );
        add_settings_section( 'oc_giorgio_orders_consent', __( 'הסכמה לדיוור', 'oc-storeos-integration' ), '__return_false', 'oc-giorgio-orders' );
        add_settings_field( 'oc_storeos_consent_push', __( 'סנכרון הסכמה לדיוור עם Giorgio', 'oc-storeos-integration' ), array( $this, 'render_field_consent_push' ), 'oc-giorgio-orders', 'oc_giorgio_orders_consent' );

        add_settings_field(
            'api_base_url',
            __( 'API Base URL', 'oc-storeos-integration' ),
            array( $this, 'render_field_api_base_url' ),
            'oc-giorgio-connection',
            'oc_giorgio_conn'
        );

        add_settings_field(
            'api_token',
            __( 'API Token / API Key', 'oc-storeos-integration' ),
            array( $this, 'render_field_api_token' ),
            'oc-giorgio-connection',
            'oc_giorgio_conn'
        );

        add_settings_field(
            'site_id',
            __( 'Site ID (optional)', 'oc-storeos-integration' ),
            array( $this, 'render_field_site_id' ),
            'oc-giorgio-connection',
            'oc_giorgio_conn'
        );

        add_settings_field(
            'github_token',
            __( 'GitHub Token (לעדכונים אוטומטיים מ-repo פרטי)', 'oc-storeos-integration' ),
            array( $this, 'render_field_github_token' ),
            'oc-giorgio-connection',
            'oc_giorgio_conn_advanced'
        );

        add_settings_field(
            'incoming_api_token',
            __( 'טוקן לאימות בקשות נכנסות (Giorgio → אתר)', 'oc-storeos-integration' ),
            array( $this, 'render_field_incoming_api_token' ),
            'oc-giorgio-connection',
            'oc_giorgio_conn'
        );

        add_settings_field(
            'incoming_auth_mode',
            __( 'מצב אכיפת אימות בכניסה', 'oc-storeos-integration' ),
            array( $this, 'render_field_incoming_auth_mode' ),
            'oc-giorgio-connection',
            'oc_giorgio_conn'
        );

        add_settings_field(
            'debug_logging',
            __( 'לוג דיבאג (PHP error log)', 'oc-storeos-integration' ),
            array( $this, 'render_field_debug_logging' ),
            'oc-giorgio-connection',
            'oc_giorgio_conn_advanced'
        );

        add_settings_field(
            'debug_outgoing_email',
            __( 'שליחת payload יוצא במייל (דיבאג)', 'oc-storeos-integration' ),
            array( $this, 'render_field_debug_outgoing_email' ),
            'oc-giorgio-connection',
            'oc_giorgio_conn_advanced'
        );

        add_settings_field(
            'send_order_to_storeos_status',
            __( 'ברירת מחדל: סטטוס לשליחת הזמנה ל־Giorgio', 'oc-storeos-integration' ),
            array( $this, 'render_field_send_order_to_storeos_status' ),
            'oc-giorgio-orders',
            'oc_giorgio_orders'
        );

        add_settings_field(
            'send_order_payment_webhook_on_charge',
            __( 'עדכון תשלום בעת חיוב', 'oc-storeos-integration' ),
            array( $this, 'render_field_send_order_payment_webhook_on_charge' ),
            'oc-giorgio-orders',
            'oc_giorgio_orders'
        );

        add_settings_field(
            'giorgio_owns_cardcom_capture',
            __( 'חיוב קארדקום מתבצע ב־Giorgio', 'oc-storeos-integration' ),
            array( $this, 'render_field_giorgio_owns_cardcom_capture' ),
            'oc-giorgio-orders',
            'oc_giorgio_orders'
        );

        add_settings_field(
            'giorgio_owns_payplus_capture',
            __( 'חיוב PayPlus מתבצע ב־Giorgio', 'oc-storeos-integration' ),
            array( $this, 'render_field_giorgio_owns_payplus_capture' ),
            'oc-giorgio-orders',
            'oc_giorgio_orders'
        );

        add_settings_field(
            'include_variation_in_line_title',
            __( 'הוסף שם הוריאציה לכותרת (בשליחה ל־Giorgio)', 'oc-storeos-integration' ),
            array( $this, 'render_field_include_variation_in_line_title' ),
            'oc-giorgio-orders',
            'oc_giorgio_orders'
        );

        add_settings_field(
            'order_total_fee_percent',
            __( 'תוספת באחוזים לסכום הזמנה', 'oc-storeos-integration' ),
            array( $this, 'render_field_order_total_fee_percent' ),
            'oc-giorgio-orders',
            'oc_giorgio_orders_fee'
        );

        add_settings_field(
            'order_total_fee_cart_text',
            __( 'טקסט לעגלה', 'oc-storeos-integration' ),
            array( $this, 'render_field_order_total_fee_cart_text' ),
            'oc-giorgio-orders',
            'oc_giorgio_orders_fee'
        );

        add_settings_field(
            'order_total_fee_tooltip',
            __( 'טקסט טולטיפ לתוספת', 'oc-storeos-integration' ),
            array( $this, 'render_field_order_total_fee_tooltip' ),
            'oc-giorgio-orders',
            'oc_giorgio_orders_fee'
        );

        add_settings_field(
            'shipping_method_label_map',
            __( 'מיפוי שיטות משלוח לשם חיצוני', 'oc-storeos-integration' ),
            array( $this, 'render_field_shipping_method_label_map' ),
            'oc-giorgio-orders',
            'oc_giorgio_orders'
        );

        add_settings_field(
            'payment_method_label_map',
            __( 'מיפוי שיטות תשלום (תווית + סטטוס לשליחת הזמנה)', 'oc-storeos-integration' ),
            array( $this, 'render_field_payment_method_label_map' ),
            'oc-giorgio-orders',
            'oc_giorgio_orders'
        );
    }

    /**
     * Sanitize options.
     *
     * @param array $input Raw input.
     *
     * @return array
     */
    public function sanitize_options( $input ) {
        $options = $this->get_options();

        if ( isset( $input['api_base_url'] ) ) {
            $options['api_base_url'] = trim( esc_url_raw( $input['api_base_url'] ) );
            $options['api_base_url'] = rtrim( $options['api_base_url'], '/' );
        }

        if ( isset( $input['api_token'] ) ) {
            $options['api_token'] = sanitize_text_field( $input['api_token'] );
        }

        if ( isset( $input['github_token'] ) ) {
            $options['github_token'] = sanitize_text_field( $input['github_token'] );
        }

        if ( isset( $input['site_id'] ) ) {
            $options['site_id'] = sanitize_text_field( $input['site_id'] );
        }

        if ( isset( $input['incoming_api_token'] ) ) {
            $options['incoming_api_token'] = sanitize_text_field( $input['incoming_api_token'] );
        }

        if ( isset( $input['incoming_auth_mode'] ) ) {
            $mode = sanitize_key( $input['incoming_auth_mode'] );
            $options['incoming_auth_mode'] = in_array(
                $mode,
                array( self::INCOMING_AUTH_MODE_OFF, self::INCOMING_AUTH_MODE_LOG, self::INCOMING_AUTH_MODE_ENFORCE ),
                true
            ) ? $mode : self::INCOMING_AUTH_MODE_OFF;
        }

        $options['debug_logging'] = isset( $input['debug_logging'] )
            && ( '1' === (string) $input['debug_logging'] );

        $options['debug_outgoing_email'] = isset( $input['debug_outgoing_email'] )
            && ( '1' === (string) $input['debug_outgoing_email'] );

        if ( isset( $input['debug_email_recipient'] ) ) {
            $email = sanitize_email( $input['debug_email_recipient'] );
            $options['debug_email_recipient'] = is_email( $email ) ? $email : '';
        }

        if ( isset( $input['send_order_to_storeos_status'] ) ) {
            $options['send_order_to_storeos_status'] = $this->sanitize_send_order_to_storeos_status_input( $input['send_order_to_storeos_status'] );
        }

        $options['send_order_payment_webhook_on_charge'] = isset( $input['send_order_payment_webhook_on_charge'] )
            && ( '1' === (string) $input['send_order_payment_webhook_on_charge'] );

        $giorgio_was_on = ! empty( $options['giorgio_owns_cardcom_capture'] );
        $options['giorgio_owns_cardcom_capture'] = isset( $input['giorgio_owns_cardcom_capture'] )
            && ( '1' === (string) $input['giorgio_owns_cardcom_capture'] );
        // Switched on: orders that already hold a Cardcom token must reach Giorgio too — the gateway
        // stops capturing for ALL orders the moment the option is on, so every open Cardcom order
        // needs its token handed over (see run_giorgio_handover_backfill).
        if ( $options['giorgio_owns_cardcom_capture'] && ! $giorgio_was_on ) {
            wp_schedule_single_event( time() + 10, 'oc_storeos_giorgio_handover_backfill', array( 1, 'cardcom' ) );
        }

        $payplus_was_on = ! empty( $options['giorgio_owns_payplus_capture'] );
        $options['giorgio_owns_payplus_capture'] = isset( $input['giorgio_owns_payplus_capture'] )
            && ( '1' === (string) $input['giorgio_owns_payplus_capture'] );
        if ( $options['giorgio_owns_payplus_capture'] && ! $payplus_was_on ) {
            wp_schedule_single_event( time() + 10, 'oc_storeos_giorgio_handover_backfill', array( 1, 'payplus' ) );
        }

        if ( $options['giorgio_owns_cardcom_capture'] && $options['giorgio_owns_payplus_capture'] ) {
            add_settings_error(
                self::OPTION_NAME,
                'oc_storeos_both_capture_toggles_on',
                __( 'שני המתגים (קארדקום ו־PayPlus) דלוקים יחד — יש לוודא שבאתר זה מוגדר שער תשלום פעיל אחד בלבד.', 'oc-storeos-integration' ),
                'warning'
            );
        }

        if ( isset( $input['order_total_fee_percent'] ) ) {
            $raw = is_string( $input['order_total_fee_percent'] ) || is_numeric( $input['order_total_fee_percent'] )
                ? (string) $input['order_total_fee_percent']
                : '';
            $raw = str_replace( ',', '.', $raw );
            $val = (float) $raw;
            if ( $val < 0 ) {
                $val = 0;
            }
            if ( $val > 100 ) {
                $val = 100;
            }
            $options['order_total_fee_percent'] = $val;
        }

        if ( isset( $input['order_total_fee_cart_text'] ) ) {
            $options['order_total_fee_cart_text'] = sanitize_text_field( $input['order_total_fee_cart_text'] );
        }

        if ( isset( $input['order_total_fee_tooltip'] ) ) {
            $options['order_total_fee_tooltip'] = sanitize_textarea_field( $input['order_total_fee_tooltip'] );
        }

        if ( isset( $input['shipping_method_label_map'] ) && is_array( $input['shipping_method_label_map'] ) ) {
            $raw = $input['shipping_method_label_map'];
            $map = array();

            foreach ( $raw as $method_id => $label ) {
                $method_id = sanitize_text_field( trim( (string) $method_id ) );
                $label     = sanitize_text_field( trim( (string) $label ) );

                if ( '' !== $method_id && '' !== $label ) {
                    $map[ $method_id ] = $label;
                }
            }

            $options['shipping_method_label_map'] = $map;
        } elseif ( isset( $input['shipping_method_label_map'] ) && is_string( $input['shipping_method_label_map'] ) ) {
            // Backward compatibility with old textarea format: method_id|label
            $raw_map = sanitize_textarea_field( $input['shipping_method_label_map'] );
            $lines   = preg_split( '/\r\n|\r|\n/', $raw_map );
            $map     = array();

            if ( is_array( $lines ) ) {
                foreach ( $lines as $line ) {
                    $line = trim( (string) $line );
                    if ( '' === $line ) {
                        continue;
                    }
                    $chunks = explode( '|', $line, 2 );
                    if ( count( $chunks ) < 2 ) {
                        continue;
                    }
                    $method_id = sanitize_text_field( trim( $chunks[0] ) );
                    $label     = sanitize_text_field( trim( $chunks[1] ) );
                    if ( '' !== $method_id && '' !== $label ) {
                        $map[ $method_id ] = $label;
                    }
                }
            }

            $options['shipping_method_label_map'] = $map;
        }

        if ( isset( $input['payment_method_send_order_status_map'] ) && is_array( $input['payment_method_send_order_status_map'] ) ) {
            $out = array();
            foreach ( $input['payment_method_send_order_status_map'] as $method_id => $raw ) {
                $method_id = sanitize_text_field( trim( (string) $method_id ) );
                if ( '' === $method_id ) {
                    continue;
                }
                $v = is_string( $raw ) ? trim( $raw ) : '';
                if ( '' === $v ) {
                    continue;
                }
                if ( self::PAYMENT_METHOD_SEND_ORDER_STATUS_OFF === $v ) {
                    $out[ $method_id ] = self::PAYMENT_METHOD_SEND_ORDER_STATUS_OFF;
                    continue;
                }
                $san = $this->sanitize_send_order_to_storeos_status_input( $v );
                if ( '' !== $san ) {
                    $out[ $method_id ] = $san;
                }
            }
            $options['payment_method_send_order_status_map'] = $out;
        }

        if ( isset( $input['payment_method_label_map'] ) && is_array( $input['payment_method_label_map'] ) ) {
            $raw = $input['payment_method_label_map'];
            $map = array();

            foreach ( $raw as $method_id => $label ) {
                $method_id = sanitize_text_field( trim( (string) $method_id ) );
                $label     = sanitize_text_field( trim( (string) $label ) );

                if ( '' !== $method_id && '' !== $label ) {
                    $map[ $method_id ] = $label;
                }
            }

            $options['payment_method_label_map'] = $map;
        } elseif ( isset( $input['payment_method_label_map'] ) && is_string( $input['payment_method_label_map'] ) ) {
            // Backward compatibility with old textarea format: method_id|label
            $raw_map = sanitize_textarea_field( $input['payment_method_label_map'] );
            $lines   = preg_split( '/\r\n|\r|\n/', $raw_map );
            $map     = array();

            if ( is_array( $lines ) ) {
                foreach ( $lines as $line ) {
                    $line = trim( (string) $line );
                    if ( '' === $line ) {
                        continue;
                    }
                    $chunks = explode( '|', $line, 2 );
                    if ( count( $chunks ) < 2 ) {
                        continue;
                    }
                    $method_id = sanitize_text_field( trim( $chunks[0] ) );
                    $label     = sanitize_text_field( trim( $chunks[1] ) );
                    if ( '' !== $method_id && '' !== $label ) {
                        $map[ $method_id ] = $label;
                    }
                }
            }

            $options['payment_method_label_map'] = $map;
        }

        if ( array_key_exists( 'include_variation_in_line_title', $input ) ) {
            // Store 0|1 — WordPress may drop boolean false from serialized options, breaking "unchecked".
            $options['include_variation_in_line_title'] = ( '1' === (string) $input['include_variation_in_line_title'] ) ? 1 : 0;
        }

        return $options;
    }

    /**
     * Get plugin options with defaults.
     *
     * @return array
     */
    public function get_options() {
        $defaults = array(
            'api_base_url'        => '',
            'api_token'           => '',
            'github_token'        => '',
            'site_id'             => '',
            'incoming_api_token'  => '',
            'incoming_auth_mode'  => self::INCOMING_AUTH_MODE_OFF,
            'debug_logging'         => false,
            'debug_outgoing_email'  => false,
            'debug_email_recipient' => '',
            'send_order_to_storeos_status' => 'processing',
            'send_order_payment_webhook_on_charge' => true,
            'giorgio_owns_cardcom_capture' => false,
            'giorgio_owns_payplus_capture' => false,
            'order_total_fee_percent' => 0,
            'order_total_fee_cart_text' => '',
            'order_total_fee_tooltip' => 'תוספת זו מוסיפה Fee באחוז מסכום ההזמנה (למשל שינויי משקל בפועל מול מה שהלקוח סימן).',
            'shipping_method_label_map' => array(),
            'payment_method_label_map'            => array(),
            'payment_method_send_order_status_map' => array(),
            'include_variation_in_line_title'     => 1,
        );

        $raw     = get_option( self::OPTION_NAME, array() );
        $options = ! is_array( $raw ) ? array() : $raw;

        $merged = wp_parse_args( $options, $defaults );

        // Former "on creation" mode removed — treat legacy value as processing so sync runs on status change.
        if ( isset( $merged['send_order_to_storeos_status'] ) && '__creation__' === $merged['send_order_to_storeos_status'] ) {
            $merged['send_order_to_storeos_status'] = 'processing';
        }

        // Legacy: boolean was saved then stripped by update_option(false) — normalize to 0|1.
        if ( array_key_exists( 'include_variation_in_line_title', $merged ) ) {
            $v = $merged['include_variation_in_line_title'];
            if ( false === $v ) {
                $merged['include_variation_in_line_title'] = 0;
            } elseif ( true === $v ) {
                $merged['include_variation_in_line_title'] = 1;
            }
        }

        // Migrate legacy checkbox (send_order_to_storeos) when status was never saved.
        if ( ! array_key_exists( 'send_order_to_storeos_status', $options ) ) {
            if ( isset( $options['send_order_to_storeos'] ) && ! $options['send_order_to_storeos'] ) {
                $merged['send_order_to_storeos_status'] = '';
            } elseif ( isset( $options['send_order_to_storeos'] ) && $options['send_order_to_storeos'] ) {
                $merged['send_order_to_storeos_status'] = 'processing';
            }
        }

        return $merged;
    }

    /**
     * Valid WooCommerce order status slugs (no wc- prefix), for settings + sanitization.
     *
     * @return string[]
     */
    protected function get_order_status_slugs_for_settings() {
        if ( ! function_exists( 'wc_get_order_statuses' ) ) {
            return array();
        }

        $slugs = array();
        foreach ( array_keys( wc_get_order_statuses() ) as $key ) {
            $slugs[] = str_replace( 'wc-', '', (string) $key );
        }

        return array_values( array_unique( $slugs ) );
    }

    /**
     * Sanitize the "send on status" setting value.
     *
     * @param mixed $value Raw input.
     * @return string '' | status slug.
     */
    protected function sanitize_send_order_to_storeos_status_input( $value ) {
        $value = sanitize_text_field( (string) $value );
        if ( '' === $value || '__creation__' === $value ) {
            return '';
        }
        $valid = $this->get_order_status_slugs_for_settings();
        if ( in_array( $value, $valid, true ) ) {
            return $value;
        }

        return '';
    }

    /**
     * Effective WooCommerce order status (slug, no wc- prefix) that triggers the first Giorgio Order sync, or
     * PAYMENT_METHOD_SEND_ORDER_STATUS_OFF to never sync for this order, for empty string when sync is off globally
     * and this method has no override.
     *
     * @param WC_Order|null $order Order.
     * @return string
     */
    protected function get_effective_send_order_to_storeos_status_for_order( $order ) {
        if ( ! $order instanceof WC_Order ) {
            return '';
        }

        $options = $this->get_options();
        $global  = isset( $options['send_order_to_storeos_status'] ) ? (string) $options['send_order_to_storeos_status'] : '';
        $map     = array();
        if ( isset( $options['payment_method_send_order_status_map'] ) && is_array( $options['payment_method_send_order_status_map'] ) ) {
            $map = $options['payment_method_send_order_status_map'];
        }

        $pm = trim( (string) $order->get_payment_method() );
        if ( '' === $pm ) {
            return $global;
        }

        if ( ! array_key_exists( $pm, $map ) ) {
            return $global;
        }

        $v = (string) $map[ $pm ];
        if ( self::PAYMENT_METHOD_SEND_ORDER_STATUS_OFF === $v ) {
            return self::PAYMENT_METHOD_SEND_ORDER_STATUS_OFF;
        }

        if ( '' === $v ) {
            return $global;
        }

        return $v;
    }

    /**
     * Render settings page.
     */
    public function render_settings_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }

        $options           = $this->get_options();
        $endpoint          = '';
        $incoming_endpoint = rest_url( self::REST_NAMESPACE . '/orders' );
        $wc_keys_url       = admin_url( 'admin.php?page=wc-settings&tab=advanced&section=keys' );

        if ( ! empty( $options['api_base_url'] ) ) {
            $endpoint = trailingslashit( $options['api_base_url'] ) . 'api/orders';
        }

        ?>
        <div class="wrap oc-giorgio-settings">
            <h1><?php esc_html_e( 'OC Giorgio Integration', 'oc-storeos-integration' ); ?></h1>
            <style>
                .oc-giorgio-settings code { font-family: Menlo, Monaco, Consolas, "Courier New", monospace; }
                .oc-giorgio-settings pre { background:#f6f7f7; border:1px solid #dcdcde; padding:8px; max-height:260px; overflow:auto; font-size:12px; }
                .oc-giorgio-settings .oc-giorgio-panel { background:#fff; border:1px solid #ccd0d4; border-top:none; padding:6px 20px 2px; max-width:1000px; }
                .oc-giorgio-settings .oc-giorgio-panel h2 { font-size:13px; text-transform:uppercase; letter-spacing:.04em; color:#646970; border-top:1px solid #e6e6e6; padding-top:16px; margin:22px 0 0; }
                .oc-giorgio-settings details.oc-giorgio-details { margin:16px 0; background:#fbfbfc; border:1px solid #dcdcde; border-radius:4px; padding:10px 14px; max-width:1000px; }
                .oc-giorgio-settings details.oc-giorgio-details > summary { cursor:pointer; font-weight:600; color:#2271b1; }
                .oc-giorgio-settings details.oc-giorgio-details > .oc-giorgio-ref { margin-top:12px; }
                /* on/off fields shown as toggle switches (the underlying input is still a checkbox, so saving is unchanged) */
                .oc-giorgio-settings input[type="checkbox"].oc-toggle { -webkit-appearance:none; appearance:none; width:42px; height:22px; border-radius:22px; background:#c3c4c7; position:relative; cursor:pointer; transition:background .2s; vertical-align:middle; margin:0 4px; }
                .oc-giorgio-settings input[type="checkbox"].oc-toggle:checked { background:#00A07A; }
                .oc-giorgio-settings input[type="checkbox"].oc-toggle::before { content:""; position:absolute; top:2px; left:2px; width:18px; height:18px; border-radius:50%; background:#fff; transition:left .2s, right .2s; box-shadow:0 1px 2px rgba(0,0,0,.25); }
                .oc-giorgio-settings input[type="checkbox"].oc-toggle:checked::before { left:22px; }
                body.rtl .oc-giorgio-settings input[type="checkbox"].oc-toggle::before { left:auto; right:2px; }
                body.rtl .oc-giorgio-settings input[type="checkbox"].oc-toggle:checked::before { right:22px; }
            </style>

            <h2 class="nav-tab-wrapper">
                <a href="#oc-giorgio-panel-connection" class="nav-tab nav-tab-active oc-giorgio-tab" data-panel="oc-giorgio-panel-connection"><?php esc_html_e( 'חיבור', 'oc-storeos-integration' ); ?></a>
                <a href="#oc-giorgio-panel-orders" class="nav-tab oc-giorgio-tab" data-panel="oc-giorgio-panel-orders"><?php esc_html_e( 'הזמנות', 'oc-storeos-integration' ); ?></a>
            </h2>

            <form method="post" action="options.php">
                <?php settings_fields( self::OPTION_GROUP ); ?>

                <div id="oc-giorgio-panel-connection" class="oc-giorgio-panel">
                    <?php do_settings_sections( 'oc-giorgio-connection' ); ?>

                    <details class="oc-giorgio-details">
                        <summary><?php esc_html_e( 'כתובות ודוגמאות JSON (למפתחים)', 'oc-storeos-integration' ); ?></summary>
                        <div class="oc-giorgio-ref">
                            <p>
                                <?php esc_html_e( 'To create orders in WooCommerce, the external system should POST to:', 'oc-storeos-integration' ); ?>
                                <br /><code><?php echo esc_html( $incoming_endpoint ); ?></code>
                            </p>
                            <?php if ( ! empty( $endpoint ) ) : ?>
                                <p><?php esc_html_e( 'Outgoing orders are sent to:', 'oc-storeos-integration' ); ?><br /><code><?php echo esc_html( $endpoint ); ?></code></p>
                                <p><?php esc_html_e( 'Example outgoing JSON payload:', 'oc-storeos-integration' ); ?></p>
                                <pre><code><?php echo esc_html( wp_json_encode( array(
                                    'externalOrderId' => 12345,
                                    'orderNumber'     => '12345',
                                    'source'          => 'WooCommerce',
                                    'siteId'          => 'site_001',
                                    'status'          => 'on-hold',
                                    'customer'        => array( 'name' => 'John Doe', 'phone' => '0501234567', 'email' => 'john@example.com' ),
                                    'items'           => array( array( 'productId' => 123, 'name' => 'Product Name', 'quantity' => 2, 'unitPrice' => 50, 'lineTotal' => 100 ) ),
                                    'shippingTotal'   => 20,
                                    'orderTotal'      => 120,
                                ), JSON_PRETTY_PRINT ) ); ?></code></pre>
                            <?php endif; ?>
                            <p><?php esc_html_e( 'Example incoming JSON payload:', 'oc-storeos-integration' ); ?></p>
                            <pre><code><?php echo esc_html( wp_json_encode( array(
                                'status'          => 'on-hold',
                                'externalOrderId' => 'EXT-12345',
                                'customer'        => array( 'name' => 'John Doe', 'phone' => '0501234567', 'email' => 'john@example.com' ),
                                'items'           => array( array( 'sku' => 'ABC-123', 'quantity' => 1 ) ),
                            ), JSON_PRETTY_PRINT ) ); ?></code></pre>
                        </div>
                    </details>
                </div>

                <div id="oc-giorgio-panel-orders" class="oc-giorgio-panel" style="display:none;">
                    <?php do_settings_sections( 'oc-giorgio-orders' ); ?>
                </div>

                <?php submit_button(); ?>
            </form>
        </div>
        <script>
        (function(){
            var tabs = document.querySelectorAll('.oc-giorgio-tab');
            tabs.forEach(function(tab){
                tab.addEventListener('click', function(e){
                    e.preventDefault();
                    tabs.forEach(function(t){ t.classList.remove('nav-tab-active'); });
                    document.querySelectorAll('.oc-giorgio-panel').forEach(function(p){ p.style.display='none'; });
                    tab.classList.add('nav-tab-active');
                    var panel = document.getElementById(tab.getAttribute('data-panel'));
                    if (panel) { panel.style.display=''; }
                });
            });
        })();
        </script>
        <?php
    }

    /**
     * Render API Base URL field.
     */
    public function render_field_api_base_url() {
        $options = $this->get_options();
        ?>
        <input type="text" class="regular-text" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[api_base_url]"
               value="<?php echo esc_attr( $options['api_base_url'] ); ?>"
               placeholder="https://example.com" />
        <p class="description">
            <?php esc_html_e( 'Base URL of the external API (without trailing slash).', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Render API Token field.
     */
    public function render_field_api_token() {
        $options = $this->get_options();
        ?>
        <input type="password" class="regular-text" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[api_token]"
               value="<?php echo esc_attr( $options['api_token'] ); ?>" autocomplete="off" />
        <p class="description">
            <?php esc_html_e( 'API token or key provided by the external system.', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Render GitHub Token field (used only for auto-updates from a private GitHub repo).
     */
    public function render_field_github_token() {
        $options    = $this->get_options();
        $via_const  = defined( 'OC_GIORGIO_GH_TOKEN' ) && OC_GIORGIO_GH_TOKEN;
        $value      = isset( $options['github_token'] ) ? (string) $options['github_token'] : '';
        ?>
        <input type="password" class="regular-text" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[github_token]"
               value="<?php echo esc_attr( $value ); ?>" autocomplete="off" <?php disabled( $via_const ); ?> />
        <p class="description">
            <?php
            if ( $via_const ) {
                esc_html_e( 'מוגדר דרך קבוע OC_GIORGIO_GH_TOKEN ב-wp-config (גובר על השדה הזה).', 'oc-storeos-integration' );
            } else {
                esc_html_e( 'טוקן GitHub לקריאה בלבד (fine-grained, הרשאת Contents: Read על ה-repo בלבד). נחוץ רק כשה-repo פרטי, כדי שעדכונים אוטומטיים יעבדו. לא קשור ל-API של Giorgio.', 'oc-storeos-integration' );
            }
            ?>
        </p>
        <?php
    }

    /**
     * Render Site ID field.
     */
    public function render_field_site_id() {
        $options = $this->get_options();
        ?>
        <input type="text" class="regular-text" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[site_id]"
               value="<?php echo esc_attr( $options['site_id'] ); ?>" />
        <p class="description">
            <?php esc_html_e( 'Optional site identifier in the external system.', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Render the inbound shared-secret field (used to authenticate Giorgio → site REST calls).
     */
    public function render_field_incoming_api_token() {
        $options = $this->get_options();
        $value   = isset( $options['incoming_api_token'] ) ? (string) $options['incoming_api_token'] : '';
        ?>
        <input type="password" class="regular-text" id="oc_storeos_incoming_api_token"
               name="<?php echo esc_attr( self::OPTION_NAME ); ?>[incoming_api_token]"
               value="<?php echo esc_attr( $value ); ?>" autocomplete="off" />
        <p class="description">
            <?php esc_html_e( 'סוד משותף ש-Giorgio חייב לשלוח בכל בקשה נכנסת, באחת מהכותרות: X-OC-Giorgio-Token, או X-Api-Key, או Authorization: Bearer <token>. השתמש במחרוזת אקראית ארוכה (32+ תווים). זהו טוקן נפרד מ-API Token היוצא.', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Render the inbound auth enforcement-mode selector (off / log / enforce).
     */
    public function render_field_incoming_auth_mode() {
        $options = $this->get_options();
        $current = isset( $options['incoming_auth_mode'] ) ? (string) $options['incoming_auth_mode'] : self::INCOMING_AUTH_MODE_OFF;
        $name    = self::OPTION_NAME . '[incoming_auth_mode]';
        $choices = array(
            self::INCOMING_AUTH_MODE_OFF     => __( 'כבוי — ללא בדיקה (התנהגות נוכחית)', 'oc-storeos-integration' ),
            self::INCOMING_AUTH_MODE_LOG     => __( 'לוג בלבד — בודק ומתעד, מעביר הכל (לבדיקה)', 'oc-storeos-integration' ),
            self::INCOMING_AUTH_MODE_ENFORCE => __( 'אכיפה — חוסם בקשות עם טוקן חסר/שגוי (401)', 'oc-storeos-integration' ),
        );
        ?>
        <select name="<?php echo esc_attr( $name ); ?>" id="oc_storeos_incoming_auth_mode">
            <?php foreach ( $choices as $val => $label ) : ?>
                <option value="<?php echo esc_attr( $val ); ?>" <?php selected( $current, $val ); ?>>
                    <?php echo esc_html( $label ); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <p class="description">
            <?php esc_html_e( 'סדר הטמעה מומלץ: (1) הזן טוקן למעלה. (2) תאם עם המפתח של Giorgio שיתחיל לשלוח את הכותרת. (3) עבור ל״לוג בלבד״ ובדוק ביומן (WooCommerce → סטטוס → יומנים, מקור oc-storeos-integration) ש-matched=yes. (4) רק אז עבור ל״אכיפה״. הערה: ב״אכיפה״ ללא טוקן מוגדר — הבקשות עדיין יעברו, כדי שלא ננעל בטעות.', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Render checkbox: verbose debug logging to the PHP error log.
     */
    public function render_field_debug_logging() {
        $options = $this->get_options();
        $on      = ! empty( $options['debug_logging'] );
        $name    = self::OPTION_NAME . '[debug_logging]';
        ?>
        <input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0" />
        <label>
            <input type="checkbox" class="oc-toggle" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $on ); ?> />
            <?php esc_html_e( 'כתוב שורות דיבאג מפורטות ל-PHP error log. כבוי בפרודקשן. (נדלק אוטומטית גם כש-WP_DEBUG פעיל.)', 'oc-storeos-integration' ); ?>
        </label>
        <?php
    }

    /**
     * Render checkbox + recipient: email a copy of the outgoing payload for debugging.
     */
    public function render_field_debug_outgoing_email() {
        $options   = $this->get_options();
        $on        = ! empty( $options['debug_outgoing_email'] );
        $recipient = isset( $options['debug_email_recipient'] ) ? (string) $options['debug_email_recipient'] : '';
        $name      = self::OPTION_NAME . '[debug_outgoing_email]';
        $rcpt_name = self::OPTION_NAME . '[debug_email_recipient]';
        ?>
        <input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0" />
        <label>
            <input type="checkbox" class="oc-toggle" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $on ); ?> />
            <?php esc_html_e( 'שלח עותק של ה-payload היוצא במייל (לצרכי דיבאג בלבד). נשלחים שני מיילים להזמנת אשראי: AUTHORIZATION (הרשאה/J5) כשההזמנה נכנסת, ו-CAPTURE (תפיסה/חיוב) — כולל תשובת Giorgio — כשההזמנה מחויבת.', 'oc-storeos-integration' ); ?>
        </label>
        <br /><br />
        <input type="email" class="regular-text" name="<?php echo esc_attr( $rcpt_name ); ?>"
               value="<?php echo esc_attr( $recipient ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" />
        <p class="description">
            <?php esc_html_e( 'כתובת לקבלת עותקי הדיבאג. אם ריק — נשלח לכתובת מנהל האתר. שים לב: ה-payload כולל פרטי לקוח (שם, טלפון, מייל, כתובת), אז להשאיר כבוי בפרודקשן.', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Render select: which WooCommerce order status triggers outgoing Order sync to Giorgio.
     */
    public function render_field_send_order_to_storeos_status() {
        $options  = $this->get_options();
        $current  = isset( $options['send_order_to_storeos_status'] ) ? (string) $options['send_order_to_storeos_status'] : '';
        $name     = self::OPTION_NAME . '[send_order_to_storeos_status]';
        $statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
        ?>
        <select name="<?php echo esc_attr( $name ); ?>" id="oc_storeos_send_order_to_storeos_status">
            <option value="" <?php selected( $current, '' ); ?>><?php esc_html_e( 'לא לשלוח', 'oc-storeos-integration' ); ?></option>
            <?php foreach ( $statuses as $wc_key => $label ) : ?>
                <?php
                $slug = str_replace( 'wc-', '', (string) $wc_key );
                ?>
                <option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $current, $slug ); ?>>
                    <?php echo esc_html( $label . ' (' . $slug . ')' ); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <p class="description">
            <?php esc_html_e( 'בחירת סטטוס ברירת מחדל: ההזמנה תישלח ל־Giorgio בפעם הראשונה שההזמנה עוברת לסטטוס הזה (בהתאם לשיטת התשלום — ר׳ הטבלה ״מיפוי שיטות תשלום״, עמודת סטטוס). אם לשיטה אין עקיפה בטבלה, משתמשים בערך כאן. לא נשלח מיד ביצירת ההזמנה. עדכון תשלום (OrderPayment) נשאר בהגדרה נפרדת למטה.', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Render checkbox: Giorgio charges the Cardcom token itself (the gateway plugin only places the
     * checkout hold). See giorgio_owns_cardcom_capture().
     */
    public function render_field_giorgio_owns_cardcom_capture() {
        $options = $this->get_options();
        $on      = ! empty( $options['giorgio_owns_cardcom_capture'] );
        $name    = self::OPTION_NAME . '[giorgio_owns_cardcom_capture]';
        ?>
        <input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0" />
        <label>
            <input type="checkbox" class="oc-toggle" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $on ); ?> />
            <?php esc_html_e( 'תוסף קארדקום רק תופס מסגרת בצ׳קאאוט; הטוקן נשלח ל־Giorgio, ו־Giorgio מבצע את החיוב בסיום הליקוט ומעדכן את ההזמנה כאן.', 'oc-storeos-integration' ); ?>
        </label>
        <p class="description">
            <?php esc_html_e( 'כשדולק: תוסף קארדקום לא יחייב בשינוי סטטוס ל״הושלמה״/״בטיפול״ (מניעת חיוב כפול), ולא יישלח עדכון תשלום (OrderPayment) על תפיסה — Giorgio הוא מקור האמת לתשלום. חל על הזמנות שנוצרו אחרי ההפעלה.', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * True when Giorgio charges Cardcom tokens for this store (option giorgio_owns_cardcom_capture).
     *
     * @return bool
     */
    public function giorgio_owns_cardcom_capture() {
        $options = $this->get_options();
        return ! empty( $options['giorgio_owns_cardcom_capture'] );
    }

    /**
     * Render checkbox: Giorgio charges PayPlus transactions itself (the vendor plugin only ever places
     * the checkout hold, and — unlike Cardcom's plugin — never auto-captures on any status change, so
     * this checkbox does not detach any hooks; it only controls what Giorgio does with the handed-over
     * transaction). See giorgio_owns_payplus_capture().
     */
    public function render_field_giorgio_owns_payplus_capture() {
        $options = $this->get_options();
        $on      = ! empty( $options['giorgio_owns_payplus_capture'] );
        $name    = self::OPTION_NAME . '[giorgio_owns_payplus_capture]';
        ?>
        <input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0" />
        <label>
            <input type="checkbox" class="oc-toggle" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $on ); ?> />
            <?php esc_html_e( 'ה-transaction_uid נשלח ל־Giorgio, ו־Giorgio מבצע את החיוב בסיום הליקוט ומעדכן את ההזמנה כאן.', 'oc-storeos-integration' ); ?>
        </label>
        <p class="description">
            <?php esc_html_e( 'יש להגדיר בתוסף PayPlus עצמו סוג עסקה "Authorization" (לא "Charge") כדי שהצ׳קאאוט רק יתפוס מסגרת. בשונה ממתג קארדקום, מתג זה לא מנתק hooks של התוסף — לתוסף PayPlus אין חיוב אוטומטי בשינוי סטטוס; יש לוודא שאיש צוות לא לוחץ "Make Payment" בהזמנות אלו.', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * True when Giorgio charges PayPlus transactions for this store (option giorgio_owns_payplus_capture).
     *
     * @return bool
     */
    public function giorgio_owns_payplus_capture() {
        $options = $this->get_options();
        return ! empty( $options['giorgio_owns_payplus_capture'] );
    }

    /**
     * Render checkbox: send OrderPayment webhook when WooCommerce marks payment complete.
     */
    public function render_field_send_order_payment_webhook_on_charge() {
        $options = $this->get_options();
        $on      = ! empty( $options['send_order_payment_webhook_on_charge'] );
        $name    = self::OPTION_NAME . '[send_order_payment_webhook_on_charge]';
        ?>
        <input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0" />
        <label>
            <input type="checkbox" class="oc-toggle" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $on ); ?> />
            <?php esc_html_e( 'שלח ל־Giorgio עדכון תשלום (OrderPayment) מיד כשהחיוב ב־Woo עובר (Payment complete).', 'oc-storeos-integration' ); ?>
        </label>
        <p class="description">
            <?php esc_html_e( 'כבוי = לא יישלח בעת החיוב בלבד. שינוי סטטוס ההזמנה ל״הושלמה״ עדיין ישלח עדכון תשלום ל־Giorgio.', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Render checkbox: include variation text in line item "name" sent to Giorgio.
     */
    public function render_field_include_variation_in_line_title() {
        $options = $this->get_options();
        // Do not use empty() — empty(false) is true and would show unchecked even when we mean "include".
        $on      = (int) $options['include_variation_in_line_title'] === 1;
        $name    = self::OPTION_NAME . '[include_variation_in_line_title]';
        ?>
        <input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0" />
        <label>
            <input type="checkbox" class="oc-toggle" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $on ); ?> />
            <?php esc_html_e( 'מסומן: שם השורה כמו ב־WooCommerce (כולל וריאציה בכותרת). לא מסומן: רק שם מוצר הבסיס (להוריאציה — שם המוצר ההורה). פרטי הוריאציה נשארים בשדה variation.', 'oc-storeos-integration' ); ?>
        </label>
        <?php
    }

    /**
     * Render "order total percentage fee" field (adds a WooCommerce Fee).
     */
    public function render_field_order_total_fee_percent() {
        $options = $this->get_options();
        $percent = isset( $options['order_total_fee_percent'] ) ? (float) $options['order_total_fee_percent'] : 0;
        $tooltip = isset( $options['order_total_fee_tooltip'] ) ? (string) $options['order_total_fee_tooltip'] : '';
        $tooltip = '' !== $tooltip ? $tooltip : __( 'תוספת זו מוסיפה Fee באחוז מסכום ההזמנה.', 'oc-storeos-integration' );
        ?>
        <span class="oc-storeos-tooltip dashicons dashicons-info-outline" title="<?php echo esc_attr( $tooltip ); ?>"></span>
        <input
                type="number"
                step="0.01"
                min="0"
                max="100"
                class="small-text"
                name="<?php echo esc_attr( self::OPTION_NAME ); ?>[order_total_fee_percent]"
                value="<?php echo esc_attr( $percent ); ?>"
        />
        <span>%</span>
        <p class="description">
            <?php esc_html_e( 'האחוז יחושב מסכום ההזמנה ויוסף כ‑Fee בעגלה/צ׳קאאוט. 0 = כבוי.', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    protected function get_order_line_sale_units_parts( $item ) {
        $empty = array(
            'saleUnits'       => '',
            'saleTotalWeight' => '',
        );

        if ( ! $item instanceof WC_Order_Item_Product ) {
            return $empty;
        }

        if ( function_exists( 'ocwsu_order_item_quantity_summary' ) ) {
            $data = ocwsu_order_item_quantity_summary( $item );
            if ( ! is_array( $data ) || empty( $data['weighable'] ) ) {
                return $empty;
            }

            $units  = '';
            $weight = '';

            if ( isset( $data['units'] ) && '' !== trim( (string) $data['units'] ) ) {
                $units = trim( (string) $data['units'] ) . ' ' . __( 'units', 'ocwsu' );
            }
            if ( isset( $data['unit_weight'], $data['unit_weight_label'] ) && '' !== trim( (string) $data['unit_weight'] ) ) {
                $weight = trim( (string) $data['unit_weight'] ) . ' ' . (string) $data['unit_weight_label'];
            }

            return array(
                'saleUnits'       => $units,
                'saleTotalWeight' => $weight,
            );
        }

        return $this->get_order_line_sale_units_parts_fallback( $item );
    }

    /**
     * Fallback when oc-woo-sale-units helpers are unavailable.
     *
     * @param WC_Order_Item_Product|mixed $item Order line item.
     * @return array{saleUnits: string, saleTotalWeight: string}
     */
    protected function get_order_line_sale_units_parts_fallback( $item ) {
        return array(
            'saleUnits'       => '',
            'saleTotalWeight' => '',
        );
    }

    /**
     * Giorgio quantity semantics: quantityType (kg vs unit), optional unit count + unit weight for weighable sold-by-units.
     *
     * @param WC_Order_Item_Product|mixed $item Order line item.
     * @return array{quantityType: string, unit: float|null, unitWeight: float|null}
     */
    protected function get_order_line_storeos_quantity_fields( $item ) {
        $defaults = array(
            'quantityType' => 'unit',
            'unit'         => null,
            'unitWeight'   => null,
        );

        if ( ! $item instanceof WC_Order_Item_Product ) {
            return $defaults;
        }

        if ( ! function_exists( 'ocwsu_is_item_weighable' ) || ! ocwsu_is_item_weighable( $item ) ) {
            return $defaults;
        }

        $out = array(
            'quantityType' => 'kg',
            'unit'         => null,
            'unitWeight'   => null,
        );

        if ( ! $this->ocwsu_is_product_sold_by_units_for_item( $item ) ) {
            return $out;
        }

        $qty_units = wc_get_order_item_meta( $item->get_id(), '_ocwsu_quantity_in_units', true );
        $unit_w    = wc_get_order_item_meta( $item->get_id(), '_ocwsu_unit_weight', true );

        if ( '' !== (string) $qty_units && null !== $qty_units && false !== $qty_units ) {
            $out['unit'] = (float) $qty_units;
        }
        if ( '' !== (string) $unit_w && null !== $unit_w && false !== $unit_w ) {
            $out['unitWeight'] = $this->normalize_storeos_unit_weight_for_api( (float) $unit_w );
        }

        return $out;
    }

    /**
     * Order meta may store per-unit weight in grams (e.g. 500); Giorgio expects kg (0.5).
     * Values greater than 10 are treated as grams and divided by 1000; otherwise left as kg.
     *
     * @param float $raw Raw value from _ocwsu_unit_weight.
     * @return float
     */
    protected function normalize_storeos_unit_weight_for_api( $raw ) {
        $n = (float) $raw;
        if ( $n > 10.0 ) {
            $n = $n / 1000.0;
        }

        return round( $n, 6 );
    }

    /**
     * Whether product is sold by units (parent meta for variations), per oc-woo-sale-units.
     *
     * @param WC_Order_Item_Product|mixed $item Order line item.
     */
    protected function ocwsu_is_product_sold_by_units_for_item( $item ) {
        if ( ! $item instanceof WC_Order_Item_Product ) {
            return false;
        }
        $product = $item->get_product();
        if ( ! $product instanceof WC_Product ) {
            return false;
        }
        $product_id = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : (int) $product->get_id();

        return 'yes' === get_post_meta( $product_id, '_ocwsu_sold_by_units', true );
    }

    /**
     * Render cart line label for the percentage fee (appears in cart as fee name).
     */
    public function render_field_order_total_fee_cart_text() {
        $options   = $this->get_options();
        $cart_text = isset( $options['order_total_fee_cart_text'] ) ? (string) $options['order_total_fee_cart_text'] : '';
        ?>
        <input
                type="text"
                class="regular-text"
                name="<?php echo esc_attr( self::OPTION_NAME ); ?>[order_total_fee_cart_text]"
                value="<?php echo esc_attr( $cart_text ); ?>"
                placeholder="<?php echo esc_attr( __( 'תוספת משקל', 'oc-storeos-integration' ) ); ?>"
        />
        <p class="description">
            <?php esc_html_e( 'הטקסט שיוצג בשורת העמלה בעגלה ובצ׳קאאוט. אם תשאירו ריק — יוצג "תוספת משקל".', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Render editable tooltip text for the percentage fee field.
     */
    public function render_field_order_total_fee_tooltip() {
        $options = $this->get_options();
        $tooltip = isset( $options['order_total_fee_tooltip'] ) ? (string) $options['order_total_fee_tooltip'] : '';
        ?>
        <textarea
                class="large-text"
                rows="3"
                name="<?php echo esc_attr( self::OPTION_NAME ); ?>[order_total_fee_tooltip]"
        ><?php echo esc_textarea( $tooltip ); ?></textarea>
        <p class="description">
            <?php esc_html_e( 'הטקסט שיופיע בטולטיפ ליד שדה האחוזים (ניתן לעריכה).', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Render shipping method -> external shipping label map.
     * Left column: current label on site, right column: override label to send.
     */
    public function render_field_shipping_method_label_map() {
        $options = $this->get_options();
        $map     = isset( $options['shipping_method_label_map'] ) ? $options['shipping_method_label_map'] : array();
        if ( is_string( $map ) ) {
            // Backward compatibility with older saved format.
            $parsed = array();
            $lines  = preg_split( '/\r\n|\r|\n/', $map );
            if ( is_array( $lines ) ) {
                foreach ( $lines as $line ) {
                    $line = trim( (string) $line );
                    if ( '' === $line ) {
                        continue;
                    }
                    $chunks = explode( '|', $line, 2 );
                    if ( count( $chunks ) < 2 ) {
                        continue;
                    }
                    $method_id = trim( $chunks[0] );
                    $label     = trim( $chunks[1] );
                    if ( '' !== $method_id && '' !== $label ) {
                        $parsed[ $method_id ] = $label;
                    }
                }
            }
            $map = $parsed;
        }
        if ( ! is_array( $map ) ) {
            $map = array();
        }

        $available_methods = $this->get_available_shipping_methods_for_mapping();

        // Keep any manually saved mappings that are not currently detected on site.
        foreach ( $map as $saved_method_id => $saved_label ) {
            if ( ! isset( $available_methods[ $saved_method_id ] ) ) {
                $available_methods[ $saved_method_id ] = __( '(Method not currently detected on site)', 'oc-storeos-integration' );
            }
        }
        ?>
        <table class="widefat striped" style="max-width: 920px;">
            <thead>
            <tr>
                <th style="width:28%;"><?php esc_html_e( 'Method ID', 'oc-storeos-integration' ); ?></th>
                <th style="width:32%;"><?php esc_html_e( 'שם נוכחי באתר', 'oc-storeos-integration' ); ?></th>
                <th style="width:40%;"><?php esc_html_e( 'Label לשליחה למערכת (shippinglabel)', 'oc-storeos-integration' ); ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ( $available_methods as $method_id => $current_label ) : ?>
                <tr>
                    <td>
                        <code><?php echo esc_html( $method_id ); ?></code>
                    </td>
                    <td>
                        <?php echo esc_html( $current_label ); ?>
                    </td>
                    <td>
                        <input
                                type="text"
                                class="regular-text"
                                style="width:100%;"
                                name="<?php echo esc_attr( self::OPTION_NAME ); ?>[shipping_method_label_map][<?php echo esc_attr( $method_id ); ?>]"
                                value="<?php echo esc_attr( isset( $map[ $method_id ] ) ? (string) $map[ $method_id ] : '' ); ?>"
                                placeholder="<?php esc_attr_e( 'אם ריק - יישלח השם הנוכחי', 'oc-storeos-integration' ); ?>"
                        />
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="description">
            <?php esc_html_e( 'המערכת מזהה אוטומטית את שיטות המשלוח מהאתר. בכל שורה אפשר להגדיר תווית חלופית שתישלח ל-API. לדוגמה: flat_rate:5 עם שם נוכחי "משלוח עד הבית" אפשר למפות לתווית אחרת לשליחה.', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Render payment method -> external payment label map.
     * Left column: current label on site, right column: override label to send.
     */
    public function render_field_payment_method_label_map() {
        $options   = $this->get_options();
        $map       = isset( $options['payment_method_label_map'] ) ? $options['payment_method_label_map'] : array();
        $status_map = isset( $options['payment_method_send_order_status_map'] ) && is_array( $options['payment_method_send_order_status_map'] )
            ? $options['payment_method_send_order_status_map'] : array();

        if ( is_string( $map ) ) {
            $parsed = array();
            $lines  = preg_split( '/\r\n|\r|\n/', $map );
            if ( is_array( $lines ) ) {
                foreach ( $lines as $line ) {
                    $line = trim( (string) $line );
                    if ( '' === $line ) {
                        continue;
                    }
                    $chunks = explode( '|', $line, 2 );
                    if ( count( $chunks ) < 2 ) {
                        continue;
                    }
                    $method_id = trim( $chunks[0] );
                    $label     = trim( $chunks[1] );
                    if ( '' !== $method_id && '' !== $label ) {
                        $parsed[ $method_id ] = $label;
                    }
                }
            }
            $map = $parsed;
        }

        if ( ! is_array( $map ) ) {
            $map = array();
        }

        $available_methods = $this->get_available_payment_methods_for_mapping();

        foreach ( $map as $saved_method_id => $saved_label ) {
            if ( ! isset( $available_methods[ $saved_method_id ] ) ) {
                $available_methods[ $saved_method_id ] = __( '(Method not currently detected on site)', 'oc-storeos-integration' );
            }
        }
        foreach ( $status_map as $saved_method_id => $saved_st ) {
            if ( ! isset( $available_methods[ $saved_method_id ] ) ) {
                $available_methods[ $saved_method_id ] = __( '(Method not currently detected on site)', 'oc-storeos-integration' );
            }
        }
        $wc_statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
        ?>
        <table class="widefat striped" style="max-width: 1100px;">
            <thead>
            <tr>
                <th style="width:22%;"><?php esc_html_e( 'Payment Method ID', 'oc-storeos-integration' ); ?></th>
                <th style="width:24%;"><?php esc_html_e( 'שם נוכחי באתר', 'oc-storeos-integration' ); ?></th>
                <th style="width:28%;"><?php esc_html_e( 'Label לשליחה למערכת (paymentlabel)', 'oc-storeos-integration' ); ?></th>
                <th style="width:26%;"><?php esc_html_e( 'סטטוס Woo לשליחת הזמנה ל־Giorgio (פעם ראשונה)', 'oc-storeos-integration' ); ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ( $available_methods as $method_id => $current_label ) : ?>
                <?php
                $st_sel = isset( $status_map[ $method_id ] ) ? (string) $status_map[ $method_id ] : '';
                ?>
                <tr>
                    <td><code><?php echo esc_html( $method_id ); ?></code></td>
                    <td><?php echo esc_html( $current_label ); ?></td>
                    <td>
                        <input
                                type="text"
                                class="regular-text"
                                style="width:100%;"
                                name="<?php echo esc_attr( self::OPTION_NAME ); ?>[payment_method_label_map][<?php echo esc_attr( $method_id ); ?>]"
                                value="<?php echo esc_attr( isset( $map[ $method_id ] ) ? (string) $map[ $method_id ] : '' ); ?>"
                                placeholder="<?php esc_attr_e( 'אם ריק - יישלח השם הנוכחי', 'oc-storeos-integration' ); ?>"
                        />
                    </td>
                    <td>
                        <select name="<?php echo esc_attr( self::OPTION_NAME ); ?>[payment_method_send_order_status_map][<?php echo esc_attr( $method_id ); ?>]" style="max-width:100%;">
                            <option value="" <?php selected( $st_sel, '' ); ?>><?php esc_html_e( 'ברירת מחדל (מההגדרה למעלה)', 'oc-storeos-integration' ); ?></option>
                            <option value="<?php echo esc_attr( self::PAYMENT_METHOD_SEND_ORDER_STATUS_OFF ); ?>" <?php selected( $st_sel, self::PAYMENT_METHOD_SEND_ORDER_STATUS_OFF ); ?>><?php esc_html_e( 'לא לשלוח הזמנה (שיטה זו)', 'oc-storeos-integration' ); ?></option>
                            <?php foreach ( $wc_statuses as $wc_key => $st_label ) : ?>
                                <?php
                                $slug = str_replace( 'wc-', '', (string) $wc_key );
                                ?>
                                <option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $st_sel, $slug ); ?>>
                                    <?php echo esc_html( $st_label . ' (' . $slug . ')' ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="description">
            <?php esc_html_e( 'מוצגות רק שיטות תשלום שמסומנות כפעילות ב־WooCommerce (הגדרות → תשלומים). בכל שורה: תווית לשדה paymentlabel, ואיזה סטטוס Woo יגרום לשליחת הזמנה מלאה ל־Giorgio בפעם הראשונה. אם מבחרים ״ברירת מחדל״ — נעשה שימוש בהגדרת ״ברירת מחדל: סטטוס לשליחת הזמנה״ למעלה.', 'oc-storeos-integration' ); ?>
        </p>
        <?php
    }

    /**
     * Collect available shipping methods (instance ids from zones + generic methods).
     *
     * @return array method_id => current_label
     */
    protected function get_available_shipping_methods_for_mapping() {
        $methods = array();

        if ( class_exists( 'WC_Shipping_Zones' ) ) {
            $zones = WC_Shipping_Zones::get_zones();
            if ( is_array( $zones ) ) {
                foreach ( $zones as $zone_data ) {
                    if ( empty( $zone_data['shipping_methods'] ) || ! is_array( $zone_data['shipping_methods'] ) ) {
                        continue;
                    }
                    foreach ( $zone_data['shipping_methods'] as $method ) {
                        if ( ! is_object( $method ) || ! isset( $method->id ) ) {
                            continue;
                        }
                        $method_id   = (string) $method->id;
                        $instance_id = isset( $method->instance_id ) ? (string) $method->instance_id : '';
                        $full_id     = $method_id . ( '' !== $instance_id ? ':' . $instance_id : '' );
                        $title       = method_exists( $method, 'get_title' ) ? (string) $method->get_title() : '';
                        if ( '' === $title && isset( $method->method_title ) ) {
                            $title = (string) $method->method_title;
                        }
                        if ( '' === $title ) {
                            $title = $full_id;
                        }
                        $methods[ $full_id ] = $title;
                    }
                }
            }
        }

        // Fallback generic methods list.
        if ( function_exists( 'WC' ) && isset( WC()->shipping ) && method_exists( WC()->shipping, 'get_shipping_methods' ) ) {
            $generic = WC()->shipping->get_shipping_methods();
            if ( is_array( $generic ) ) {
                foreach ( $generic as $id => $method ) {
                    $id = (string) $id;
                    if ( isset( $methods[ $id ] ) ) {
                        continue;
                    }
                    $title = is_object( $method ) && isset( $method->method_title ) ? (string) $method->method_title : $id;
                    $methods[ $id ] = $title;
                }
            }
        }

        // Extra fallback: collect real method ids/titles from recent orders.
        $recent_orders = wc_get_orders(
            array(
                'limit'   => 200,
                'orderby' => 'date',
                'order'   => 'DESC',
                'return'  => 'objects',
            )
        );

        if ( is_array( $recent_orders ) ) {
            foreach ( $recent_orders as $order ) {
                if ( ! $order instanceof WC_Order ) {
                    continue;
                }

                foreach ( $order->get_shipping_methods() as $shipping_item ) {
                    if ( ! $shipping_item instanceof WC_Order_Item_Shipping ) {
                        continue;
                    }

                    $method_id   = (string) $shipping_item->get_method_id();
                    $instance_id = (string) $shipping_item->get_instance_id();
                    $full_id     = $method_id . ( '' !== $instance_id ? ':' . $instance_id : '' );

                    $title = trim( (string) $shipping_item->get_method_title() );
                    if ( '' === $title ) {
                        $title = trim( (string) $shipping_item->get_name() );
                    }
                    if ( '' === $title ) {
                        $title = $full_id;
                    }

                    if ( '' !== $full_id && ! isset( $methods[ $full_id ] ) ) {
                        $methods[ $full_id ] = $title;
                    }
                    if ( '' !== $method_id && ! isset( $methods[ $method_id ] ) ) {
                        $methods[ $method_id ] = $title;
                    }
                }
            }
        }

        ksort( $methods );

        return $methods;
    }

    /**
     * Whether a WC payment gateway is enabled in WooCommerce → Settings → Payments.
     *
     * @param object $gateway Payment gateway object.
     * @return bool
     */
    protected function is_wc_payment_gateway_enabled( $gateway ) {
        if ( ! is_object( $gateway ) || ! property_exists( $gateway, 'enabled' ) ) {
            return false;
        }
        if ( function_exists( 'wc_string_to_bool' ) ) {
            return wc_string_to_bool( $gateway->enabled );
        }
        $e = (string) $gateway->enabled;
        return in_array( $e, array( 'yes', '1', 'true' ), true );
    }

    /**
     * Collect available payment methods (enabled gateways only) for the mapping table.
     *
     * @return array payment_method_id => current_label
     */
    protected function get_available_payment_methods_for_mapping() {
        $methods = array();

        if ( function_exists( 'WC' ) && WC()->payment_gateways() ) {
            $pg = WC()->payment_gateways();
            if ( is_object( $pg ) && method_exists( $pg, 'payment_gateways' ) ) {
                $gateways = $pg->payment_gateways();
                if ( is_array( $gateways ) ) {
                    foreach ( $gateways as $g_key => $gateway ) {
                        if ( ! is_object( $gateway ) ) {
                            continue;
                        }
                        if ( ! $this->is_wc_payment_gateway_enabled( $gateway ) ) {
                            continue;
                        }
                        if ( ! isset( $gateway->id ) || '' === (string) $gateway->id ) {
                            if ( is_string( $g_key ) && '' !== $g_key && ! is_numeric( $g_key ) ) {
                                $id = (string) $g_key;
                            } else {
                                continue;
                            }
                        } else {
                            $id = (string) $gateway->id;
                        }
                        $title = isset( $gateway->title ) ? (string) $gateway->title : $id;
                        $methods[ $id ] = $title;
                        if ( (string) $g_key !== $id && '' !== (string) $g_key ) {
                            $methods[ (string) $g_key ] = $title;
                        }
                    }
                }
            }
        }

        ksort( $methods );

        return apply_filters( 'oc_storeos_available_payment_methods_for_mapping', $methods, $this );
    }

    /**
     * Add a percentage Fee to cart/checkout totals (for weight adjustments).
     *
     * @param WC_Cart $cart WooCommerce cart.
     */
    public function add_order_percentage_fee( $cart ) {
        if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
            return;
        }
        if ( ! $cart || ! method_exists( $cart, 'add_fee' ) ) {
            return;
        }

        $options = $this->get_options();
        $percent = isset( $options['order_total_fee_percent'] ) ? (float) $options['order_total_fee_percent'] : 0;
        if ( $percent <= 0 ) {
            return;
        }

        // Base: cart contents + shipping (if already calculated). Fees are calculated before final totals.
        $base = 0.0;
        if ( method_exists( $cart, 'get_cart_contents_total' ) ) {
            $base += (float) $cart->get_cart_contents_total();
        }
        if ( method_exists( $cart, 'get_shipping_total' ) ) {
            $base += (float) $cart->get_shipping_total();
        }

        if ( $base <= 0 ) {
            return;
        }

        $amount = ( $base * $percent ) / 100;
        if ( function_exists( 'wc_get_price_decimals' ) ) {
            $amount = round( $amount, wc_get_price_decimals() );
        }

        if ( $amount <= 0 ) {
            return;
        }

        $label = $this->get_order_total_fee_cart_label();
        $cart->add_fee( $label, $amount, false );
    }

    /**
     * Label shown in cart/checkout for the configurable percentage fee (default: תוספת משקל).
     *
     * @return string
     */
    protected function get_order_total_fee_cart_label() {
        $options   = $this->get_options();
        $cart_text = isset( $options['order_total_fee_cart_text'] ) ? trim( (string) $options['order_total_fee_cart_text'] ) : '';

        return '' !== $cart_text ? $cart_text : __( 'תוספת משקל', 'oc-storeos-integration' );
    }

    /**
     * Info icon HTML for the weight fee, to print after the fee label (not next to the amount).
     *
     * @param object $fee WC_Cart_Fee or compatible (has get_name() or name).
     *
     * @return string Safe HTML fragment or empty string.
     */
    public function get_weight_fee_tooltip_icon_html( $fee ) {
        if ( empty( $fee ) || ! is_object( $fee ) ) {
            return '';
        }

        $our_label = $this->get_order_total_fee_cart_label();

        $name = '';
        if ( method_exists( $fee, 'get_name' ) ) {
            $name = (string) $fee->get_name();
        } elseif ( isset( $fee->name ) ) {
            $name = (string) $fee->name;
        }

        if ( $name !== $our_label ) {
            return '';
        }

        $options = $this->get_options();
        $tooltip = isset( $options['order_total_fee_tooltip'] ) ? (string) $options['order_total_fee_tooltip'] : '';
        $tooltip = '' !== $tooltip ? $tooltip : __( 'תוספת זו מוסיפה Fee באחוז מסכום ההזמנה (למשל שינויי משקל בפועל מול מה שהלקוח סימן).', 'oc-storeos-integration' );

        $html = '<span class="oc-storeos-fee-tooltip" tabindex="0" role="img" aria-label="' . esc_attr( $tooltip ) . '" data-tooltip="' . esc_attr( $tooltip ) . '">i</span>';

        return wp_kses(
            $html,
            array(
                'span' => array(
                    'class'        => true,
                    'tabindex'     => true,
                    'role'         => true,
                    'aria-label'   => true,
                    'data-tooltip' => true,
                ),
            )
        );
    }

    /**
     * Render frontend styles for the custom fee tooltip (cart, checkout, and mini/float cart on other pages).
     */
    public function render_fee_tooltip_styles() {
        if ( is_admin() ) {
            return;
        }
        if ( ! function_exists( 'WC' ) || ! WC() ) {
            return;
        }
        ?>
        <style id="oc-storeos-fee-tooltip-style">
            .oc-storeos-fee-tooltip {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                width: 18px;
                height: 18px;
                margin-inline-start: 6px;
                border-radius: 999px;
                border: 1px solid #c7ced4;
                background: #f8fafc;
                color: #2f3f4a;
                font-size: 12px;
                font-weight: 700;
                line-height: 1;
                cursor: help;
                position: relative;
                vertical-align: middle;
            }
            .oc-storeos-fee-tooltip::after {
                content: attr(data-tooltip);
                position: absolute;
                left: 50%;
                bottom: calc(100% + 10px);
                transform: translateX(-50%) translateY(4px);
                min-width: 220px;
                max-width: 320px;
                padding: 8px 10px;
                border-radius: 8px;
                background: #111827;
                color: #fff;
                font-size: 12px;
                font-weight: 400;
                line-height: 1.45;
                text-align: start;
                box-shadow: 0 8px 24px rgba(0, 0, 0, 0.2);
                opacity: 0;
                visibility: hidden;
                pointer-events: none;
                transition: opacity .15s ease, transform .15s ease, visibility .15s ease;
                z-index: 9999;
                white-space: normal;
            }
            .oc-storeos-fee-tooltip::before {
                content: '';
                position: absolute;
                left: 50%;
                bottom: calc(100% + 4px);
                transform: translateX(-50%);
                border: 6px solid transparent;
                border-top-color: #111827;
                opacity: 0;
                visibility: hidden;
                transition: opacity .15s ease, visibility .15s ease;
                z-index: 10000;
            }
            .oc-storeos-fee-tooltip:hover::after,
            .oc-storeos-fee-tooltip:hover::before,
            .oc-storeos-fee-tooltip:focus::after,
            .oc-storeos-fee-tooltip:focus::before {
                opacity: 1;
                visibility: visible;
                transform: translateX(-50%) translateY(0);
            }
        </style>
        <?php
    }


    /**
     * When the order reaches the configured WooCommerce status, try outgoing sync (status-based mode).
     *
     * @param int            $order_id   Order ID.
     * @param string         $old_status Previous status (no wc- prefix).
     * @param string         $new_status New status (no wc- prefix).
     * @param WC_Order|mixed $order      Order instance when available.
     */
    public function handle_order_status_for_storeos_outgoing( $order_id, $old_status, $new_status, $order ) {
        if ( ! $order instanceof WC_Order ) {
            $order = wc_get_order( $order_id );
        }
        if ( ! $order instanceof WC_Order ) {
            return;
        }
        $trigger = $this->get_effective_send_order_to_storeos_status_for_order( $order );
        if ( self::PAYMENT_METHOD_SEND_ORDER_STATUS_OFF === $trigger ) {
            return;
        }
        if ( '' === $trigger ) {
            return;
        }
        if ( (string) $new_status !== $trigger ) {
            return;
        }

        $this->send_outgoing_when_order_enters( $order );
    }

    /**
     * Claim a named lock that holds ACROSS PHP processes, not just within one request.
     *
     * Why this exists: order 18347 (delinka, 2026-08-14 11:19:54) was POSTed to Giorgio twice, four
     * seconds apart, and both POSTs passed every guard we had. All of them are check-then-act —
     * META_SYNCED is read, the payload is built (4s on that order), the payload-hash transient is
     * checked, the POST runs, and only then are META_SYNCED and the transient written. Two requests
     * that enter that window both see "not synced yet". The static per-request flags cannot help:
     * they live in one process. Same signature on zano-dagim (order 43130, senders 2s apart).
     *
     * Implementation is WP core's lock pattern ({@see WP_Upgrader::create_lock}): INSERT IGNORE against
     * the UNIQUE option_name index, which is atomic in MySQL — exactly one caller gets rows_affected=1.
     * Goes through $wpdb on purpose: add_option()/get_option() read through the object cache, and a
     * persistent cache (Redis) would happily serve a stale "no lock here" to the second process.
     *
     * @param string $key Lock name, unique per resource (e.g. "out_order_18347").
     * @param int    $ttl Seconds before an existing lock counts as abandoned.
     * @return bool True when the caller owns the lock and must release it.
     */
    protected function acquire_lock( $key, $ttl = self::LOCK_TTL ) {
        global $wpdb;

        $option = self::LOCK_OPTION_PREFIX . $key;
        $now    = time();

        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $option,
                (string) $now
            )
        );
        if ( 1 === (int) $inserted ) {
            return true;
        }

        // Row already there. Take it over only when it is older than the TTL, i.e. the owning request
        // died before its finally-block ran. CAST so this compares as a number, not as text.
        $stolen = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s
                 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
                (string) $now,
                $option,
                $now - (int) $ttl
            )
        );

        return ( 1 === (int) $stolen );
    }

    /**
     * Release a lock taken by {@see acquire_lock}. Always call from a finally block.
     *
     * @param string $key Lock name.
     */
    protected function release_lock( $key ) {
        global $wpdb;

        $option = self::LOCK_OPTION_PREFIX . $key;
        $wpdb->delete( $wpdb->options, array( 'option_name' => $option ), array( '%s' ) );
        wp_cache_delete( $option, 'options' );
    }

    /**
     * Read one order meta value straight from the database, bypassing the order object and every cache.
     *
     * Used inside a lock: the point of re-reading there is to catch a sibling request that finished
     * while we were queued, and a cached order object is exactly what would hide that.
     *
     * @param int    $order_id Order ID.
     * @param string $meta_key Meta key.
     * @return string|null Null when the row does not exist.
     */
    protected function get_order_meta_uncached( $order_id, $meta_key ) {
        global $wpdb;

        $order_id = (int) $order_id;
        if ( $order_id < 1 ) {
            return null;
        }

        $value = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",
                $order_id,
                (string) $meta_key
            )
        );

        // HPOS: order meta lives in its own table, so the postmeta read above finds nothing.
        if ( null === $value ) {
            $table = $wpdb->prefix . 'wc_orders_meta';
            if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
                $value = $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT meta_value FROM {$table} WHERE order_id = %d AND meta_key = %s LIMIT 1",
                        $order_id,
                        (string) $meta_key
                    )
                );
            }
        }

        return null === $value ? null : (string) $value;
    }

    /**
     * Every value stored under one order meta key, oldest row first, straight from the database.
     *
     * WooCommerce meta is not unique per key: a gateway that writes the same key on a second payment
     * attempt adds a ROW rather than replacing the first one. Order 18326 on delinka carries two
     * `cardcom_charge_captured` rows, two `cardcom_token_val` rows, and two `cardcom_CardOwnerID` rows
     * — two attempts, from two different cards, on one order. `get_meta()` and a `LIMIT 1` read both
     * answer with the OLDEST row, which for a payment flag is the stale one.
     *
     * Ordered by the auto-increment id, so the last entry is the most recent write.
     *
     * @param int    $order_id Order ID.
     * @param string $meta_key Meta key.
     * @return array<int, string> Values in write order; empty when the key is not stored.
     */
    protected function get_order_meta_values_uncached( $order_id, $meta_key ) {
        global $wpdb;

        $order_id = (int) $order_id;
        if ( $order_id < 1 ) {
            return array();
        }

        $values = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC",
                $order_id,
                (string) $meta_key
            )
        );

        // HPOS: order meta lives in its own table, keyed by its own auto-increment id.
        if ( empty( $values ) ) {
            $table = $wpdb->prefix . 'wc_orders_meta';
            if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
                $values = $wpdb->get_col(
                    $wpdb->prepare(
                        "SELECT meta_value FROM {$table} WHERE order_id = %d AND meta_key = %s ORDER BY id ASC",
                        $order_id,
                        (string) $meta_key
                    )
                );
            }
        }

        return is_array( $values ) ? array_map( 'strval', $values ) : array();
    }

    /**
     * Whether the order is already marked as synced, read uncached. {@see get_order_meta_uncached}.
     *
     * @param int $order_id Order ID.
     * @return bool
     */
    protected function is_order_synced_uncached( $order_id ) {
        return 1 === (int) $this->get_order_meta_uncached( $order_id, self::META_SYNCED );
    }

    /**
     * One POST per order, across requests: gates, then the cross-process lock, then send.
     *
     * @param WC_Order|null $order   Order.
     * @param array         $context Optional. `skip_status_gate` — for incoming REST echo (ignore WC status trigger).
     *
     * @return array|null Skipped flags, or outgoingPayload + storeosHttpResponse from Giorgio.
     */
    protected function send_outgoing_when_order_enters( $order, $context = array() ) {
        if ( ! $order instanceof WC_Order ) {
            return null;
        }

        $context = wp_parse_args(
            $context,
            array(
                'skip_status_gate' => false,
            )
        );

        $order_id = $order->get_id();
        if ( ! $order_id ) {
            return null;
        }

        if ( ! empty( self::$outgoing_sync_after_creation_done[ $order_id ] ) ) {
            $this->maybe_debug_log( sprintf( '[OC Giorgio] Outgoing Order: skipped, already_synced_this_request. order_id=%d', (int) $order_id ) );
            return array(
                'skipped' => true,
                'reason'  => 'already_synced_this_request',
            );
        }

        $refreshed = wc_get_order( $order_id );
        if ( $refreshed instanceof WC_Order ) {
            $order = $refreshed;
        }
        $trigger = $this->get_effective_send_order_to_storeos_status_for_order( $order );

        if ( self::PAYMENT_METHOD_SEND_ORDER_STATUS_OFF === $trigger ) {
            return array(
                'skipped' => true,
                'reason'  => 'payment_method_send_order_storeos_off',
            );
        }

        if ( '' === $trigger ) {
            return array(
                'skipped' => true,
                'reason'  => 'send_order_to_storeos_disabled',
            );
        }

        if ( empty( $context['skip_status_gate'] ) ) {
            if ( '__creation__' === $trigger ) {
                return array(
                    'skipped' => true,
                    'reason'  => 'send_order_to_storeos_disabled_or_legacy_creation_mode',
                );
            }
            if ( $order->get_status() !== $trigger ) {
                return array(
                    'skipped' => true,
                    'reason'  => 'order_status_not_matching_trigger',
                );
            }
        }

        if ( count( $order->get_items() ) < 1 ) {
            return array(
                'skipped' => true,
                'reason'  => 'no_line_items',
            );
        }

        // Armed before the call, because send_order_to_storeos() saves the order (sync meta on success,
        // error meta on failure) and that save re-enters here through woocommerce_update_order.
        self::$outgoing_sync_after_creation_done[ $order_id ] = true;

        // The real duplicate guard: held from before the payload is built until after META_SYNCED is
        // written, so a sibling request cannot slip through that window. See acquire_lock().
        $lock_key = 'out_order_' . $order_id;

        if ( ! $this->acquire_lock( $lock_key ) ) {
            unset( self::$outgoing_sync_after_creation_done[ $order_id ] );
            $this->oc_storeos_wc_log(
                'info',
                sprintf( 'Outgoing Order: skipped — another request holds the lock for this order. order_id=%d', (int) $order_id ),
                array( 'order_id' => (int) $order_id )
            );

            return array(
                'skipped' => true,
                'reason'  => 'locked_by_another_request',
            );
        }

        try {
            // Re-read from the DB now that we own the lock: the request we waited for may have synced.
            if ( $this->is_order_synced_uncached( $order_id ) ) {
                $this->oc_storeos_wc_log(
                    'info',
                    sprintf( 'Outgoing Order: skipped — order was synced by another request while waiting. order_id=%d', (int) $order_id ),
                    array( 'order_id' => (int) $order_id )
                );
                $result = array(
                    'skipped' => true,
                    'reason'  => 'already_synced_to_storeos',
                );
            } else {
                $result = $this->send_order_to_storeos( $order );
            }
        } finally {
            $this->release_lock( $lock_key );
        }

        // Nothing was POSTed, so release the guard: it means "one POST per order per request", and
        // holding it after a skip locked the order out of its own safety nets. An on-hold Cardcom order
        // bails out with `waiting_for_cardcom_transaction`, the gateway saves the deal number moments
        // later in that SAME request, and the `added_post_meta` / `woocommerce_update_order` hooks
        // re-enter here to send — only to hit `already_synced_this_request` and do nothing. The order
        // then had to wait for the WP-Cron retry, which on a quiet site runs only on the next page load
        // (order #19414: entered on-hold 10:11:10, deal number 10:11:11, actually sent 10:19:46).
        //
        // Re-entering after a skip is cheap and safe: every gate above re-runs, and a duplicate POST is
        // still blocked by META_SYNCED plus the payload-hash transient inside send_order_to_storeos().
        if ( is_array( $result ) && ! empty( $result['skipped'] ) ) {
            unset( self::$outgoing_sync_after_creation_done[ $order_id ] );
        }

        return $result;
    }

    /**
     * POST order JSON to Giorgio when the "send order" option is enabled.
     *
     * @param WC_Order $order Order object.
     * 
     * @return array|null See send_outgoing_when_order_enters().
     */
    protected function send_order_to_storeos( $order ) {
        if ( ! $order instanceof WC_Order ) {
            return null;
        }
        $options = $this->get_options();

        $trigger = $this->get_effective_send_order_to_storeos_status_for_order( $order );
        if ( self::PAYMENT_METHOD_SEND_ORDER_STATUS_OFF === $trigger ) {
            return array(
                'skipped' => true,
                'reason'  => 'payment_method_send_order_storeos_off',
            );
        }
        if ( '' === $trigger ) {
            return array(
                'skipped' => true,
                'reason'  => 'send_order_to_storeos_disabled',
            );
        }

        if ( (int) $order->get_meta( self::META_SYNCED, true ) === 1 ) {
            return array(
                'skipped' => true,
                'reason'  => 'already_synced_to_storeos',
            );
        }

        if ( empty( $options['api_base_url'] ) || empty( $options['api_token'] ) ) {
            return array(
                'skipped' => true,
                'reason'  => 'missing_api_credentials',
            );
        } 

        // Cardcom: do not send the order before transaction id exists (deal number saved by IPN).
        if ( self::GATEWAY_CARDCOM === (string) $order->get_payment_method() ) {
            $tx = trim( (string) $order->get_meta( self::META_CARDCOM_PAYMENT_ID, true ) );
            if ( '' === $tx ) {
                $tx = trim( (string) $order->get_meta( self::META_CARDCOM_INTERNAL_DEAL_NUMBER, true ) );
            }
            if ( '' === $tx || '0' === $tx ) {
                $this->maybe_debug_log( sprintf( '[OC Giorgio] Outgoing Order: waiting_for_cardcom_transaction. order_id=%d status=%s trigger=%s', (int) $order->get_id(), (string) $order->get_status(), (string) $trigger ) );
                // Don't block the current request; schedule a short retry to give Cardcom IPN time to persist meta.
                if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) ) {
                    $hook = 'oc_storeos_retry_outgoing_order_after_cardcom_tx';
                    if ( ! wp_next_scheduled( $hook, array( (int) $order->get_id() ) ) ) {
                        wp_schedule_single_event( time() + 15, $hook, array( (int) $order->get_id() ) );
                    }
                }
                return array(
                    'skipped' => true,
                    'reason'  => 'waiting_for_cardcom_transaction',
                );
            }
        }
        $this->maybe_debug_log( sprintf( '[OC Giorgio] Outgoing Order: build_order_payload start. order_id=%d status=%s', (int) $order->get_id(), (string) $order->get_status() ) );
        $payload = $this->build_order_payload( $order, $options );
        $payload_json = wp_json_encode( $payload ); 
        $this->oc_storeos_wc_log(
            'info',
            sprintf(
                'Outgoing Order: sending order to Giorgio. order_id=%d payload_keys=%s',
                (int) $order->get_id(),
                implode(',', array_keys($payload))
            ),
            array(
                'order_id' => (int) $order->get_id(),
                'payload'  => $payload,
            )
        );
   
        if ( false === $payload_json ) {
            $payload_json = '';
        }
        $payload_hash = md5( $payload_json );
        $dedup_key    = self::TRANSIENT_OUT_ORDER_HASH_PREFIX . (int) $order->get_id();

        // אותה בקשת עדכון פעמיים (Polly, שני handlers, ריטרי מול WAF) → לא לשגר שוב אותו גוף ל-Giorgio.
        if ( get_transient( $dedup_key ) === $payload_hash ) {
            return array(
                'skipped' => true,
                'reason'  => 'duplicate_order_payload_recent',
            );
        }

        $api_result = $this->send_order_to_api( $order, $payload, $options );
        $this->maybe_debug_log(
            sprintf(
                '[OC Giorgio] Outgoing Order: send_order_to_api done. order_id=%d success=%s http=%s err_prefix=%s',
                (int) $order->get_id(),
                ! empty( $api_result['success'] ) ? 'yes' : 'no',
                isset( $api_result['http_status'] ) ? (string) $api_result['http_status'] : '',
                isset( $api_result['error'] ) ? substr( (string) $api_result['error'], 0, 200 ) : ''
            )
        );

        if ( ! empty( $api_result['success'] ) ) {
            set_transient( $dedup_key, $payload_hash, self::OUT_ORDER_DEDUP_TTL );
        }

        return array(
            'outgoingPayload'     => $payload,
            'storeosHttpResponse' => $api_result,
        );
    }

    /**
     * Line item title for Giorgio "name" field, per settings.
     *
     * @param WC_Order_Item_Product $item    Order line item.
     * @param array                 $options Plugin options.
     *
     * @return string
     */
    protected function get_storeos_line_item_display_name( $item, $options ) {
        // 1 = full line name (default); 0 = parent/base title only. Persist 0|1 in DB — bool false was dropped by update_option().
        $include = (int) ( $options['include_variation_in_line_title'] ?? 1 ) === 1;
        if ( $include ) {
            return $item->get_name();
        }

        $product = $item->get_product();
        if ( ! $product instanceof WC_Product ) {
            return $item->get_name();
        }

        if ( $product instanceof WC_Product_Variation ) {
            $parent = wc_get_product( $product->get_parent_id() );
            if ( $parent instanceof WC_Product ) {
                return $parent->get_name();
            }
        }

        return $product->get_name();
    }

    /**
     * Whether a string looks like an OC Woo Shipping / Google location code, not a display city name.
     *
     * @param mixed $value Value to test.
     * @return bool
     */
    protected function is_ocws_raw_location_code( $value ) {
        if ( ! is_string( $value ) || '' === $value ) {
            return false;
        }
        // Google Maps place_id (typical prefix).
        if ( 0 === strpos( $value, 'ChIJ' ) ) {
            return true;
        }
        if ( function_exists( 'ocws_is_hash' ) && ocws_is_hash( $value ) ) {
            return true;
        }
        return is_numeric( $value );
    }

    /**
     * Resolve shipping city for Giorgio: WC city may hold a place_id; prefer name meta and billing fallback.
     *
     * @param WC_Order $order Order.
     * @return string
     */
    protected function resolve_shipping_city_for_storeos_payload( $order ) {
        if ( ! $order instanceof WC_Order ) {
            return '';
        }

        $city = '';
        if ( function_exists( 'ocws_get_order_shipping_city_name' ) ) {
            $city = ocws_get_order_shipping_city_name( $order );
        }
        if ( '' === (string) $city ) {
            $city = (string) $order->get_shipping_city();
        }

        if ( ! $this->is_ocws_raw_location_code( $city ) ) {
            return $city;
        }

        $shipping_name = $order->get_meta( '_shipping_city_name', true );
        if ( is_string( $shipping_name ) && '' !== $shipping_name && ! $this->is_ocws_raw_location_code( $shipping_name ) ) {
            return $shipping_name;
        }

        $billing_name = $order->get_meta( '_billing_city_name', true );
        if ( is_string( $billing_name ) && '' !== $billing_name && ! $this->is_ocws_raw_location_code( $billing_name ) ) {
            return $billing_name;
        }

        if ( function_exists( 'ocws_get_order_billing_city_name' ) ) {
            $billing = ocws_get_order_billing_city_name( $order );
            if ( is_string( $billing ) && '' !== $billing && ! $this->is_ocws_raw_location_code( $billing ) ) {
                return $billing;
            }
        }

        if ( function_exists( 'ocws_get_city_title' ) ) {
            $resolved = ocws_get_city_title( $city );
            if ( is_string( $resolved ) && '' !== $resolved ) {
                return $resolved;
            }
        }

        return $city;
    }

    /**
     * Floor / apartment / entrance code: prefer shipping meta when present, else billing (OC Woo Shipping).
     *
     * @param WC_Order $order Order.
     * @param string   $shipping_meta_key Meta key with leading underscore, e.g. _shipping_floor.
     * @param string   $billing_meta_key  Meta key with leading underscore, e.g. _billing_floor.
     * @return string
     */
    protected function resolve_shipping_or_billing_meta( $order, $shipping_meta_key, $billing_meta_key ) {
        if ( ! $order instanceof WC_Order ) {
            return '';
        }
        $v = $order->get_meta( $shipping_meta_key, true );
        if ( is_string( $v ) && '' !== $v ) {
            return sanitize_text_field( $v );
        }
        $v = $order->get_meta( $billing_meta_key, true );
        return is_string( $v ) ? sanitize_text_field( $v ) : '';
    }

    /**
     * נמען המשלוח בפועל — "שליחה למישהו אחר" של OC Woo Shipping.
     *
     * כשלקוח מזמין עבור אדם אחר, פרטי המזמין נשארים ב-billing ופרטי הנמען נשמרים ב-
     * `ocws_recipient_*` (ובשדות המשלוח הסטנדרטיים של WooCommerce). בלי לשלוח אותם ל-Giorgio
     * ההזמנה נראית שם על שם המזמין והמשלוח יוצא אליו במקום אל הנמען.
     *
     * סדר מקורות: `ocws_recipient_firstname|lastname|phone` → `_shipping_first_name|_shipping_last_name` /
     * `get_shipping_phone()` → `_shipping_phone`.
     *
     * `isOther` נקבע לפי `ocws_other_recipient`, ואם הוא ריק — לפי השוואת שם/טלפון מול ה-billing
     * (צ׳קאאוט ישן/הזמנה שנערכה ידנית לא תמיד מסמן את הדגל). פילטר: `oc_storeos_order_has_other_recipient`.
     *
     * @param WC_Order $order Order.
     * @return array name (string), phone (string), isOther (bool).
     */
    protected function get_delivery_recipient_for_payload( $order ) {
        $empty = array(
            'name'    => '',
            'phone'   => '',
            'isOther' => false,
        );

        if ( ! $order instanceof WC_Order ) {
            return $empty;
        }

        $first = trim( (string) $order->get_meta( 'ocws_recipient_firstname', true ) );
        $last  = trim( (string) $order->get_meta( 'ocws_recipient_lastname', true ) );
        $phone = trim( (string) $order->get_meta( 'ocws_recipient_phone', true ) );

        if ( '' === $first && '' === $last ) {
            $first = trim( (string) $order->get_shipping_first_name() );
            $last  = trim( (string) $order->get_shipping_last_name() );
        }

        if ( '' === $phone && method_exists( $order, 'get_shipping_phone' ) ) {
            $phone = trim( (string) $order->get_shipping_phone() );
        }
        if ( '' === $phone ) {
            $phone = trim( (string) $order->get_meta( '_shipping_phone', true ) );
        }

        $name = trim( $first . ' ' . $last );
        if ( '' === $name && '' === $phone ) {
            return $empty;
        }

        $flag     = $order->get_meta( 'ocws_other_recipient', true );
        $is_other = ! empty( $flag ) && '0' !== (string) $flag;

        if ( ! $is_other ) {
            $billing_name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
            $billing_phone = (string) $order->get_billing_phone();

            $name_differs  = ( '' !== $name && $this->normalize_text_for_compare( $name ) !== $this->normalize_text_for_compare( $billing_name ) );
            $phone_differs = ( '' !== $phone && '' !== $billing_phone && $this->normalize_phone_for_compare( $phone ) !== $this->normalize_phone_for_compare( $billing_phone ) );

            $is_other = $name_differs || $phone_differs;
        }

        return array(
            'name'    => sanitize_text_field( $name ),
            'phone'   => sanitize_text_field( $phone ),
            'isOther' => (bool) apply_filters( 'oc_storeos_order_has_other_recipient', $is_other, $order ),
        );
    }

    /**
     * השוואת שמות: רווחים כפולים/רווחים נסתרים לא הופכים שם זהה לשונה.
     *
     * @param string $value Value.
     * @return string
     */
    protected function normalize_text_for_compare( $value ) {
        return trim( preg_replace( '/\s+/u', ' ', (string) $value ) );
    }

    /**
     * השוואת טלפונים: רק ספרות (050-434-2012 ו-0504342012 הם אותו מספר).
     *
     * @param string $value Value.
     * @return string
     */
    protected function normalize_phone_for_compare( $value ) {
        return preg_replace( '/\D+/', '', (string) $value );
    }

    /**
     * Whether the order uses pickup (איסוף) — Woo local_pickup or OC Woo local pickup.
     *
     * @param WC_Order $order Order.
     * @return bool
     */
    protected function order_is_pickup_for_storeos( $order ) {
        if ( ! $order instanceof WC_Order ) {
            return false;
        }
        $tag = $order->get_meta( 'ocws_shipping_tag', true );
        if ( 'pickup' === (string) $tag ) {
            return true;
        }
        foreach ( $order->get_shipping_methods() as $shipping_method ) {
            if ( ! $shipping_method instanceof WC_Order_Item_Shipping ) {
                continue;
            }
            $method_id = (string) $shipping_method->get_method_id();
            if ( 'local_pickup' === $method_id || 0 === strpos( $method_id, 'local_pickup' ) ) {
                return true;
            }
            if ( function_exists( 'ocws_is_method_id_pickup' ) && ocws_is_method_id_pickup( $method_id ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Raw branch name as OC Woo Shipping stores it (meta + ocws_lp_pickup_info on shipping line + affiliates DB).
     *
     * @param WC_Order $order Order.
     * @return string
     */
    protected function resolve_pickup_affiliate_branch_name( $order ) {
        if ( ! $order instanceof WC_Order ) {
            return '';
        }
        $name = $order->get_meta( 'ocws_lp_pickup_aff_name', true );
        if ( is_string( $name ) && '' !== $name ) {
            return $name;
        }
        $name = $order->get_meta( '_oc_storeos_pickup_aff_name', true );
        if ( is_string( $name ) && '' !== $name ) {
            return $name;
        }
        if ( class_exists( 'OCWS_LP_Pickup_Info' ) ) {
            $shipping_item = OCWS_LP_Pickup_Info::get_shipping_item( $order );
            if ( $shipping_item instanceof WC_Order_Item_Shipping ) {
                $pickup_raw = $shipping_item->get_meta( 'ocws_lp_pickup_info', true );
                if ( $pickup_raw ) {
                    $pickup_info = maybe_unserialize( $pickup_raw );
                    if ( is_array( $pickup_info ) ) {
                        $aff_name = isset( $pickup_info['aff_name'] ) ? $pickup_info['aff_name'] : '';
                        if ( is_string( $aff_name ) && '' !== $aff_name ) {
                            return $aff_name;
                        }
                        $aff_id = isset( $pickup_info['aff_id'] ) ? absint( $pickup_info['aff_id'] ) : 0;
                        if ( $aff_id && class_exists( 'OCWS_LP_Affiliates' ) ) {
                            $affs_ds = new OCWS_LP_Affiliates();
                            if ( method_exists( $affs_ds, 'get_affiliate_name' ) ) {
                                $resolved = $affs_ds->get_affiliate_name( $aff_id );
                                if ( is_string( $resolved ) && '' !== $resolved ) {
                                    return $resolved;
                                }
                            }
                        }
                    }
                }
            }
        }
        $aff_id = $order->get_meta( 'ocws_lp_pickup_aff_id', true );
        if ( $aff_id && class_exists( 'OCWS_LP_Affiliates' ) ) {
            $affs_ds = new OCWS_LP_Affiliates();
            if ( method_exists( $affs_ds, 'get_affiliate_name' ) ) {
                $resolved = $affs_ds->get_affiliate_name( absint( $aff_id ) );
                if ( is_string( $resolved ) && '' !== $resolved ) {
                    return $resolved;
                }
            }
        }
        return '';
    }

    /**
     * Branch display name only (no "Pickup branch" / סניף איסוף prefix).
     *
     * @param WC_Order $order Order.
     * @return string
     */
    protected function resolve_pickup_store_name_for_storeos( $order ) {
        if ( ! $order instanceof WC_Order ) {
            return '';
        }
        $aff_name = $this->resolve_pickup_affiliate_branch_name( $order );
        return '' === $aff_name ? '' : sanitize_text_field( $aff_name );
    }

    /**
     * Line item "baker" / product note for outgoing Giorgio payload.
     * Theme saves cart `product_note` as order item meta with label {@see __('הערות לקצב', 'woocommerce')},
     * so the stored meta key is the translated string (not literal `product_note`).
     *
     * @param WC_Order_Item_Product $item Order line item.
     * @return string Plain text; empty if none.
     */
    protected function get_order_line_item_product_note_for_storeos( $item ) {
        if ( ! $item instanceof WC_Order_Item_Product ) {
            return '';
        }
        $keys = array(
            'product_note',
            __( 'הערות לקצב', 'woocommerce' ),
            __( 'הערות לקצב', 'deliz-short' ),
            'הערות לקצב',
            'הערות לקוח אודות ההזמנה:',
            'הערות לקוח אודות ההזמנה',
            __( 'הערות לקוח אודות ההזמנה:', 'woocommerce'),
            __( 'הערות לקוח אודות ההזמנה', 'woocommerce'),
            __( 'הערות לקוח אודות ההזמנה', 'deliz-short' ),
            __( 'הערות לקוח אודות ההזמנה:', 'deliz-short' ),
        );
        foreach ( array_unique( array_filter( $keys ) ) as $meta_key ) {
            $raw = $item->get_meta( $meta_key, true );
            if ( $raw === '' || $raw === null ) {
                continue;
            }
            $text = is_string( $raw ) ? $raw : '';
            if ( '' === trim( $text ) ) {
                continue;
            }
            return sanitize_textarea_field( wp_strip_all_tags( $text ) );
        }
        return '';
    }

    /**
     * Whether this line is considered "on promotion" for Giorgio: paid less than pre-discount line and/or below product regular price.
     *
     * @param WC_Order_Item_Product $item Order line item.
     * @return bool
     */
    protected function order_line_item_is_on_promotion( WC_Order_Item_Product $item ) {
        $line_total    = (float) $item->get_total();
        $line_subtotal = (float) $item->get_subtotal();
        $qty           = max( 0.0, (float) $item->get_quantity() );
        $eps           = 0.02;

        $reason = '';
        $on     = false;

        // Coupons / line discounts: line total below line subtotal (Woo baseline before those reductions).
        if ( $line_subtotal > $eps && $line_total + $eps < $line_subtotal ) {
            $on     = true;
            $reason = 'line_discount';
        }

        if ( ! $on && $qty > $eps ) {
            $product = $item->get_product();
            if ( $product instanceof WC_Product ) {
                $regular_raw = $product->get_regular_price();
                if ( $regular_raw !== '' && null !== $regular_raw ) {
                    $regular_unit = (float) wc_format_decimal( (string) $regular_raw );
                    if ( $regular_unit > $eps ) {
                        $subtotal_unit = $line_subtotal / $qty;
                        // Catalog sale / sale price: subtotal reflects what was charged before extra line discounts.
                        if ( $subtotal_unit + $eps < $regular_unit ) {
                            $on     = true;
                            $reason = 'below_regular_price';
                        }
                    }
                }
            }
        }

        return (bool) apply_filters( 'oc_storeos_order_line_on_promotion', $on, $item, $reason );
    }

    protected function detect_order_source( $order ) {
        $user_agent = $order->get_meta( '_customer_user_agent', true );

        if ( ! empty( $user_agent ) && false !== stripos( $user_agent, 'originalconcepts/1.0' ) ) {
            return 'OriginalConceptsApp';
        }

        return 'WooCommerce';
    }

    /**
     * Promotions actually applied on the order, read from the Promotion Engine's `_promeng_applied`
     * order meta (written at checkout by PromoEngine\Cart::store_applied_on_order). Mapped to the
     * Giorgio appliedPromotions shape (spec §1.2). external_id is `george-{id}` for Giorgio-sourced
     * promotions, null for promotions authored locally in WooCommerce.
     *
     * Per-line breakdown (`lines[]`): derived from what WooCommerce actually charged — each order line's
     * `subtotal` (pre-discount) minus `total` (charged). This is the source of truth for Giorgio's per-line
     * stamping. Promotion Engine >= 0.9.30 tags each discounted order line with the owning promotion
     * (`_promeng_promo_discounts` item meta), so `lines[]` is attributed per promotion even when several
     * promotions applied. With an older engine the attribution is only possible for a single applied
     * promotion; for multiple promotions we then send the order-level `discountAmount` only and let Giorgio
     * distribute it. The order-level `discountAmount` stays the engine's reported `saved`.
     *
     * @param WC_Order $order Order object.
     * @return array
     */
    protected function build_applied_promotions_for_payload( $order ) {
        $out     = array();
        $applied = $order->get_meta( '_promeng_applied' );
        if ( ! is_array( $applied ) ) {
            return $out;
        }

        // Per-line discounts WooCommerce actually applied on this order (spec §1.2 lines[]).
        $order_line_discounts = array();
        foreach ( $order->get_items() as $item ) {
            if ( ! $item instanceof WC_Order_Item_Product ) {
                continue;
            }
            $discount = round( (float) $item->get_subtotal() - (float) $item->get_total(), 2 );
            if ( $discount <= 0.0 ) {
                continue;
            }
            $product = $item->get_product();
            $order_line_discounts[] = array(
                'productId'        => (int) $item->get_product_id(), // parent product id — matches Giorgio WooCommerceProductId
                'sku'              => $product instanceof WC_Product ? (string) $product->get_sku() : '',
                'quantityAffected' => (float) $item->get_quantity(),
                'discountAmount'   => $discount,
            );
        }
        $single_promo = ( 1 === count( $applied ) );

        // Promotion Engine >= 0.9.30 stamps each discounted line with the promotion that produced its
        // discount (hidden item meta `_promeng_promo_discounts` = [ promotion_id => amount ]). With it,
        // lines[] can be attributed per promotion on multi-promotion orders as well; without it Giorgio
        // had to spread each promotion over every line and overcharged non-promo lines at picking
        // (הקצב בעיר #3386).
        $lines_by_promotion = array();
        foreach ( $order->get_items() as $item ) {
            if ( ! $item instanceof WC_Order_Item_Product ) {
                continue;
            }
            $owners = $item->get_meta( '_promeng_promo_discounts', true );
            if ( ! is_array( $owners ) || empty( $owners ) ) {
                continue;
            }
            $product = $item->get_product();
            foreach ( $owners as $owner_promotion_id => $amount ) {
                $amount = round( (float) $amount, 2 );
                if ( $amount <= 0.0 ) {
                    continue;
                }
                $lines_by_promotion[ (int) $owner_promotion_id ][] = array(
                    'productId'        => (int) $item->get_product_id(),
                    'sku'              => $product instanceof WC_Product ? (string) $product->get_sku() : '',
                    'quantityAffected' => (float) $item->get_quantity(),
                    'discountAmount'   => $amount,
                );
            }
        }

        foreach ( $applied as $promotion_id => $info ) {
            if ( ! is_array( $info ) ) {
                continue;
            }
            $external_id = isset( $info['external_id'] ) ? (string) $info['external_id'] : '';
            $coupon_code = isset( $info['coupon_code'] ) ? (string) $info['coupon_code'] : '';
            $entry = array(
                'externalId'     => '' !== $external_id ? $external_id : null,
                'wooPromotionId' => (int) $promotion_id,
                'name'           => isset( $info['name'] ) ? (string) $info['name'] : '',
                'type'           => isset( $info['type'] ) ? (string) $info['type'] : null,
                'couponCode'     => '' !== $coupon_code ? $coupon_code : null,
                'discountAmount' => isset( $info['saved'] ) ? (float) $info['saved'] : 0.0,
                'lines'          => array(),
            );
            if ( ! empty( $lines_by_promotion[ (int) $promotion_id ] ) ) {
                // Per-promotion attribution stamped at checkout (Promotion Engine >= 0.9.30).
                $entry['lines'] = $lines_by_promotion[ (int) $promotion_id ];
            } elseif ( $single_promo && ! empty( $order_line_discounts ) ) {
                // Older engine: subtotal − total per line can only be attributed when one promotion applied.
                $entry['lines'] = $order_line_discounts;
            }
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * Whether a fee line is an ORDER-LEVEL discount that Giorgio must subtract from the order total itself
     * (it is not part of any line price) - today the ValueCard club benefit / points redemption.
     *
     * Promotion Engine discount fees are NOT order-level here: they travel in appliedPromotions and Giorgio
     * bakes them into the line prices it sends back.
     *
     * @param WC_Order           $order Order object.
     * @param WC_Order_Item_Fee  $fee   Fee line.
     * @return bool
     */
    protected function is_order_level_discount_fee( $order, $fee ) {
        $is_discount = false;
        if ( $fee instanceof WC_Order_Item_Fee && (float) $fee->get_total() < 0 && $order->get_meta( '_ocvc_card' ) ) {
            $names = array( 'Club benefit', 'Points redemption', 'הטבת מועדון', 'מימוש נקודות' );
            // The fee is stored under the label translated at checkout; match the current locale's label too.
            // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
            $names[] = __( 'Club benefit', 'oc-valuecard' );
            // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
            $names[] = __( 'Points redemption', 'oc-valuecard' );
            $is_discount = in_array( trim( (string) $fee->get_name() ), array_map( 'trim', $names ), true );
        }
        return (bool) apply_filters( 'oc_storeos_is_order_level_discount_fee', $is_discount, $fee, $order );
    }

    /**
     * Whether a fee line is a weight buffer added at checkout only to enlarge the card hold: Giorgio's own
     * percentage fee (order_total_fee_percent, label "תוספת משקל" or the configured text) or PayPlus's
     * J5 "Weight Estimate" fee (payplus-payment-gateway, j5_weight_estimate_*). Giorgio never charges it —
     * it charges the weighed lines — so the incoming rebuild drops it.
     *
     * @param WC_Order          $order Order object.
     * @param WC_Order_Item_Fee $fee   Fee line.
     * @return bool
     */
    protected function is_weight_buffer_fee( $order, $fee ) {
        $is_buffer = false;
        if ( $fee instanceof WC_Order_Item_Fee && (float) $fee->get_total() > 0 ) {
            $names = array(
                $this->get_order_total_fee_cart_label(),
                'תוספת משקל',
                'Weight Estimate',
                'הערכת משקל',
                // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
                __( 'Weight Estimate', 'payplus-payment-gateway' ),
            );
            $payplus = get_option( 'woocommerce_payplus-payment-gateway_settings', array() );
            if ( is_array( $payplus ) && ! empty( $payplus['j5_weight_estimate_name'] ) ) {
                $names[] = (string) $payplus['j5_weight_estimate_name'];
            }
            $names     = array_filter( array_map( 'trim', $names ), 'strlen' );
            $is_buffer = in_array( trim( (string) $fee->get_name() ), $names, true );
        }
        return (bool) apply_filters( 'oc_storeos_is_weight_buffer_fee', $is_buffer, $fee, $order );
    }

    /**
     * Order-level discounts (see is_order_level_discount_fee) for the outbound payload. Giorgio stores them as
     * the order's amount discount so the total it charges after picking keeps them (ValueCard points were
     * already redeemed at checkout - dropping them charged the customer full price).
     *
     * @param WC_Order $order Order object.
     * @return array
     */
    protected function build_order_discounts_for_payload( $order ) {
        $out = array();
        foreach ( $order->get_items( 'fee' ) as $fee ) {
            if ( ! $this->is_order_level_discount_fee( $order, $fee ) ) {
                continue;
            }
            $amount = round( -1 * ( (float) $fee->get_total() + (float) $fee->get_total_tax() ), 2 );
            if ( $amount <= 0.0 ) {
                continue;
            }
            $out[] = array(
                'name'   => (string) $fee->get_name(),
                'amount' => $amount,
                'source' => 'valuecard',
            );
        }
        return $out;
    }

    /**
     * Build order payload as JSON-ready array.
     *
     * @param WC_Order $order   Order object.
     * @param array    $options Plugin options.
     *
     * @return array
     */
    /**
     * Marketing consent the customer gave at checkout (deliz theme: order meta _dcc_marketing_consent 'yes'/'no').
     * true / false, or null when the site did not ask (the box is off, or another theme).
     */
    protected function get_marketing_consent_for_payload( $order ) {
        $v = (string) $order->get_meta( '_dcc_marketing_consent' );
        if ( 'yes' === $v ) {
            return true;
        }
        if ( 'no' === $v ) {
            return false;
        }
        return null;
    }

    /** Per-channel consent (order meta _dcc_consent_email / _dcc_consent_sms); falls back to the overall answer. */
    protected function get_marketing_consent_channel_for_payload( $order, $channel ) {
        $v = (string) $order->get_meta( '_dcc_consent_' . $channel );
        if ( 'yes' === $v ) {
            return true;
        }
        if ( 'no' === $v ) {
            return false;
        }
        return $this->get_marketing_consent_for_payload( $order );
    }

    /* ------------------------------------------------------------------
     * Two-way marketing consent sync (deliz theme).
     *  Site → Giorgio: the theme fires deliz_marketing_consent_changed( $user_id, $channel, $value, $source )
     *    whenever a customer subscribes / unsubscribes (checkout, account page). We send the customer's current
     *    state to POST {api_base_url}/WooCommerce/CustomerConsent from WP-Cron (the customer never waits).
     *    On by default (1.14.1); switch "סנכרון הסכמה לדיוור" on the Orders tab = option oc_storeos_consent_push 'yes' / 'no'
     *    (filter oc_storeos_consent_push).
     *  Giorgio → site: POST /wp-json/giorgio/v1/customer-consent (the incoming token or the plugin's API token).
     * ------------------------------------------------------------------ */

    const OPTION_CONSENT_PUSH = 'oc_storeos_consent_push';

    public static function consent_push_enabled() {
        return 'no' !== get_option( self::OPTION_CONSENT_PUSH, 'yes' );
    }

    public function render_field_consent_push() {
        $name = self::OPTION_CONSENT_PUSH;
        ?>
        <input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="no" />
        <label>
            <input type="checkbox" class="oc-toggle" name="<?php echo esc_attr( $name ); ?>" value="yes" <?php checked( self::consent_push_enabled() ); ?> />
            <?php esc_html_e( 'לקוח שמאשר או מבטל דיוור באתר - מתעדכן ב-Giorgio, ומי שמבטל ב-Giorgio - מתעדכן באתר.', 'oc-storeos-integration' ); ?>
        </label>
        <?php
    }

    public function on_marketing_consent_changed( $user_id, $channel = '', $value = '', $source = '' ) {
        if ( 'giorgio' === $source ) {
            return; // came from Giorgio — do not echo it back
        }
        if ( ! apply_filters( 'oc_storeos_consent_push', self::consent_push_enabled(), $user_id ) ) {
            return;
        }
        $args = array( (int) $user_id, (string) $source );
        if ( ! wp_next_scheduled( 'oc_storeos_push_consent', $args ) ) {
            wp_schedule_single_event( time(), 'oc_storeos_push_consent', $args );
        }
    }

    public function push_customer_consent( $user_id, $source = '' ) {
        $options = $this->get_options();
        if ( empty( $options['api_base_url'] ) || empty( $options['api_token'] ) || ! function_exists( 'dcc_consent_get' ) ) {
            return;
        }
        $user = get_userdata( (int) $user_id );
        if ( ! $user ) {
            return;
        }
        $c    = dcc_consent_get( $user->ID );
        $t    = (string) get_user_meta( $user->ID, '_dcc_marketing_consent_time', true );
        $d    = '' !== $t ? date_create( $t, wp_timezone() ) : false;
        $body = array(
            'siteId'                => ! empty( $options['site_id'] ) ? (string) $options['site_id'] : null,
            'phone'                 => (string) get_user_meta( $user->ID, 'billing_phone', true ),
            'email'                 => (string) $user->user_email,
            'marketingConsent'      => 'yes' === $c['email'] || 'yes' === $c['sms'],
            'marketingConsentEmail' => 'yes' === $c['email'],
            'marketingConsentSms'   => 'yes' === $c['sms'],
            'marketingConsentAt'    => $d ? $d->format( 'c' ) : current_time( 'c' ),
            'source'                => (string) $source,
        );
        $response = wp_remote_post(
            trailingslashit( $options['api_base_url'] ) . 'WooCommerce/CustomerConsent',
            array(
                'timeout'     => 15,
                'headers'     => array(
                    'X-Api-Key'     => $options['api_token'],
                    'Authorization' => 'Bearer ' . $options['api_token'],
                    'Content-Type'  => 'application/json',
                ),
                'body'        => wp_json_encode( $body ),
                'data_format' => 'body',
            )
        );
        $code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
        if ( $code < 200 || $code >= 300 ) {
            $this->maybe_debug_log( sprintf( '[OC Giorgio] CustomerConsent push failed. user=%d http=%d err=%s', (int) $user->ID, $code, is_wp_error( $response ) ? $response->get_error_message() : substr( (string) wp_remote_retrieve_body( $response ), 0, 200 ) ) );
        }
    }

    /**
     * POST /giorgio/v1/customer-consent — Giorgio tells the site a customer subscribed / unsubscribed
     * (e.g. replied STOP to an SMS). Body: phone and/or email, channel (email|sms|all), marketingConsent (bool).
     */
    public function rest_customer_consent( $request ) {
        if ( ! function_exists( 'dcc_consent_set' ) ) {
            return new WP_REST_Response( array( 'ok' => false, 'error' => 'consent_not_supported_by_theme' ), 501 );
        }
        $data    = (array) $request->get_json_params();
        $channel = isset( $data['channel'] ) ? strtolower( (string) $data['channel'] ) : 'all';
        if ( ! in_array( $channel, array( 'email', 'sms', 'all' ), true ) || ! array_key_exists( 'marketingConsent', $data ) ) {
            return new WP_REST_Response( array( 'ok' => false, 'error' => 'channel (email|sms|all) and marketingConsent are required' ), 400 );
        }
        $value = filter_var( $data['marketingConsent'], FILTER_VALIDATE_BOOLEAN ) ? 'yes' : 'no';
        $ids   = array();
        $email = isset( $data['email'] ) ? sanitize_email( (string) $data['email'] ) : '';
        if ( '' !== $email ) {
            $u = get_user_by( 'email', $email );
            if ( $u ) {
                $ids[] = (int) $u->ID;
            }
        }
        $digits = isset( $data['phone'] ) ? preg_replace( '/\D+/', '', (string) $data['phone'] ) : '';
        if ( '' !== $digits ) {
            $local = 0 === strpos( $digits, '972' ) ? '0' . substr( $digits, 3 ) : $digits;
            $intl  = 0 === strpos( $local, '0' ) ? '972' . substr( $local, 1 ) : $local;
            $forms = array_unique( array( $local, $intl, '+' . $intl, substr( $local, 0, 3 ) . '-' . substr( $local, 3 ) ) );
            $q     = array( 'relation' => 'OR' );
            foreach ( $forms as $f ) {
                $q[] = array( 'key' => 'billing_phone', 'value' => $f );
            }
            $ids = array_merge( $ids, get_users( array( 'meta_query' => $q, 'fields' => 'ID', 'number' => 20 ) ) );
        }
        $ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
        if ( ! $ids ) {
            return new WP_REST_Response( array( 'ok' => true, 'updated' => 0, 'matched' => 0 ), 200 );
        }
        $ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
        $updated = 0;
        foreach ( $ids as $uid ) {
            foreach ( 'all' === $channel ? array( 'email', 'sms' ) : array( $channel ) as $ch ) {
                if ( dcc_consent_set( $uid, $ch, $value, 'giorgio', 0, array( 'ip' => $ip, 'ua' => 'Giorgio' ) ) ) {
                    $updated++;
                }
            }
        }
        return new WP_REST_Response( array( 'ok' => true, 'matched' => count( $ids ), 'updated' => $updated ), 200 );
    }

    protected function get_marketing_consent_time_for_payload( $order ) {
        if ( null === $this->get_marketing_consent_for_payload( $order ) ) {
            return null;
        }
        $t = (string) $order->get_meta( '_dcc_marketing_consent_time' );
        if ( '' === $t ) {
            return null;
        }
        // current_time( 'mysql' ) = site-local time; read it in the site's timezone (strtotime would treat it as UTC)
        $d = date_create( $t, wp_timezone() );
        return $d ? $d->format( 'c' ) : null;
    }

    protected function build_order_payload( $order, $options ) {
        $order_id     = $order->get_id();
        $order_number = (string) $order->get_id(); // Use internal ID as orderNumber for stable external key.
        $status       = $order->get_status();
        $date_created = $order->get_date_created();

        $customer_name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
        $customer_phone = $order->get_billing_phone();
        $customer_email = $order->get_billing_email();

        // נמען המשלוח כשההזמנה בוצעה עבור מישהו אחר — נשלח בנפרד מהמזמין (billing).
        $recipient = $this->get_delivery_recipient_for_payload( $order );

        // ברירת המחדל: `customer` = המזמין/המשלם (חיוב, CRM, חשבונית).
        // אתר שמעדיף שההזמנה תופיע ב-Giorgio על שם הנמען יפעיל את הפילטר הזה.
        if ( $recipient['isOther'] && apply_filters( 'oc_storeos_send_recipient_as_customer', false, $order, $recipient ) ) {
            if ( '' !== $recipient['name'] ) {
                $customer_name = $recipient['name'];
            }
            if ( '' !== $recipient['phone'] ) {
                $customer_phone = $recipient['phone'];
            }
        }

        // הערות ללקוח: שורת נמען בראש ההערות, כדי שהליקוט/הנהג יראו את הנמען הנכון גם לפני
        // ש-Giorgio יתמכו בשדות `recipient*` הייעודיים. כיבוי: `oc_storeos_prepend_recipient_to_customer_notes`.
        $customer_notes = (string) $order->get_meta( '_billing_notes' );

        if ( $recipient['isOther']
            && ( '' !== $recipient['name'] || '' !== $recipient['phone'] )
            && apply_filters( 'oc_storeos_prepend_recipient_to_customer_notes', true, $order, $recipient )
        ) {
            $recipient_line = __( 'משלוח עבור:', 'oc-storeos-integration' );
            if ( '' !== $recipient['name'] ) {
                $recipient_line .= ' ' . $recipient['name'];
            }
            if ( '' !== $recipient['phone'] ) {
                $recipient_line .= ' | ' . __( 'טלפון:', 'oc-storeos-integration' ) . ' ' . $recipient['phone'];
            }

            $customer_notes = '' !== trim( $customer_notes )
                ? $recipient_line . "\n" . $customer_notes
                : $recipient_line;
        }

        // "אני חבר מועדון" (OC_Giorgio_Club_Member) is always the first line, above the recipient line.
        // Orders from the earlier theme version already carry the text at the start of _billing_notes: strip it first.
        $club_line = class_exists( 'OC_Giorgio_Club_Member' ) ? OC_Giorgio_Club_Member::order_club_text( $order ) : '';
        if ( '' !== $club_line ) {
            $rest = $customer_notes;
            if ( $recipient['isOther'] && isset( $recipient_line ) && 0 === strpos( $rest, $recipient_line ) ) {
                $after = ltrim( substr( $rest, strlen( $recipient_line ) ), "\r\n" );
                if ( 0 === strpos( $after, $club_line ) ) {
                    $after = ltrim( substr( $after, strlen( $club_line ) ), "\r\n" );
                }
                $rest = $recipient_line . ( '' !== trim( $after ) ? "\n" . $after : '' );
            } elseif ( 0 === strpos( $rest, $club_line ) ) {
                $rest = ltrim( substr( $rest, strlen( $club_line ) ), "\r\n" );
            }
            $customer_notes = $club_line . ( '' !== trim( $rest ) ? "\n" . $rest : '' );
        }

        // Prefer OC Woo Shipping human-readable city (not Google place_id in WC city field).
        $shipping_city = $this->resolve_shipping_city_for_storeos_payload( $order );

        $shipping_street_meta  = $order->get_meta( '_shipping_street', true );
        $shipping_house_meta   = $order->get_meta( '_shipping_house_num', true );
        $billing_street_meta   = $order->get_meta( '_billing_street', true );
        $billing_house_meta    = $order->get_meta( '_billing_house_num', true );

        $street_parts = array();

        if ( ! empty( $shipping_street_meta ) || ! empty( $shipping_house_meta ) ) {
            if ( ! empty( $shipping_street_meta ) ) {
                $street_parts[] = $shipping_street_meta;
            }
            if ( ! empty( $shipping_house_meta ) ) {
                $street_parts[] = $shipping_house_meta;
            }
        } elseif ( ! empty( $billing_street_meta ) || ! empty( $billing_house_meta ) ) {
            if ( ! empty( $billing_street_meta ) ) {
                $street_parts[] = $billing_street_meta;
            }
            if ( ! empty( $billing_house_meta ) ) {
                $street_parts[] = $billing_house_meta;
            }
        }

        $shipping_street = trim( implode( ' ', $street_parts ) );

        // Fallback to standard WooCommerce fields if OC Woo Shipping meta is not present.
        if ( '' === $shipping_street ) {
            $shipping_street = trim( $order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2() );
        }

        $shipping_zip = $order->get_shipping_postcode();

        $shipping_floor      = $this->resolve_shipping_or_billing_meta( $order, '_shipping_floor', '_billing_floor' );
        $shipping_apartment  = $this->resolve_shipping_or_billing_meta( $order, '_shipping_apartment', '_billing_apartment' );
        $shipping_enter_code = $this->resolve_shipping_or_billing_meta( $order, '_shipping_enter_code', '_billing_enter_code' );

        // מארזים (OC Bundles): הכסף שהפיצול לחשבונית העביר לשורות הרכיבים חוזר לשורת המארז (ראה helper).
        $bundle_split_totals = $this->get_bundle_split_line_totals_by_parent( $order );

        $items_payload = array();
        foreach ( $order->get_items() as $item ) {
            if ( ! $item instanceof WC_Order_Item_Product ) {
                continue;
            }

            // מארזים (OC Bundles): שורות הפיצול של רכיבי המארז (_oc_bundle_component_of) הן פנימיות
            // לשורת המארז ולא נשלחות כפריטים — Giorgio מקבל את הרכיבים בתוך `bundle` (BUNDLES_SYNC_SPEC §6).
            if ( function_exists( 'oc_bundles_is_component_line' ) && oc_bundles_is_component_line( $item ) ) {
                continue;
            }

            $product_id = $item->get_product_id();
            $line_name    = $this->get_storeos_line_item_display_name( $item, $options );
            $quantity   = (float) $item->get_quantity();
            $line_total = (float) $item->get_total();

            if ( isset( $bundle_split_totals[ (int) $item->get_id() ] ) ) {
                $line_total += (float) $bundle_split_totals[ (int) $item->get_id() ];
            }

            $unit_price = $quantity > 0 ? $line_total / $quantity : 0;

            $sku = '';
            $product = $item->get_product();
            if ( $product instanceof WC_Product ) {
                $sku = $product->get_sku();
            }

            // Variation attributes (selected properties) + extra item meta.
            // This is used for variable products (e.g. size/color).
            $variation_id = 0;
            if ( method_exists( $item, 'get_variation_id' ) ) {
                $variation_id = (int) $item->get_variation_id();
            }

            $variation_attributes = array();
            $item_meta_payload    = array();

            // Best source for variation attributes on WC_Order_Item_Product.
            if ( method_exists( $item, 'get_variation_attributes' ) ) {
                $raw_attrs = $item->get_variation_attributes();
                if ( is_array( $raw_attrs ) ) {
                    foreach ( $raw_attrs as $key => $value ) {
                        if ( ! is_string( $key ) ) {
                            continue;
                        }
                        if ( $value === '' || $value === null ) {
                            continue;
                        }

                        $attr_key = $key;
                        // Typically: attribute_pa_color => color
                        if ( 0 === strpos( $attr_key, 'attribute_' ) ) {
                            $attr_key = substr( $attr_key, strlen( 'attribute_' ) ); // pa_color
                        }
                        if ( 0 === strpos( $attr_key, 'pa_' ) ) {
                            $attr_key = substr( $attr_key, 3 ); // color
                        }

                        $variation_attributes[ $attr_key ] = is_scalar( $value ) ? (string) $value : $value;
                    }
                }
            }

            // Fallback + extra meta.
            // בתוך הלולאה של foreach ( $order->get_items() as $item )

            $variation_id = (int) $item->get_variation_id();
            $variation_attributes = array();

// 1. שליפת וריאציות בצורה נקייה (עברית וסלאגים)
            if ( $variation_id > 0 ) {
                $product_variation = $item->get_product();
                if ( $product_variation instanceof WC_Product_Variation ) {
                    $selection = $product_variation->get_attributes();
                    foreach ( $selection as $taxonomy => $slug ) {
                        $label = wc_attribute_label( $taxonomy, $product_variation );
                        $display_value = $slug;

                        if ( taxonomy_exists( $taxonomy ) ) {
                            $term = get_term_by( 'slug', $slug, $taxonomy );
                            if ( $term && ! is_wp_error( $term ) ) {
                                $display_value = $term->name;
                            }
                        } else {
                            $display_value = urldecode( $slug );
                        }
                        $variation_attributes[ $label ] = $display_value;
                    }
                }
            }

// 2. הערה לקצב (מטא שורה: product_note או תווית deliz/WC "הערות לקצב")
            $product_note = $this->get_order_line_item_product_note_for_storeos( $item );

// 3. בניית ה-Payload
            // Giorgio מצפה ל-Dictionary (JSON object); מערך PHP ריק נהפך ל-[] וגורם ל-400 ב-.NET.
            $variation_attrs_for_json = empty( $variation_attributes )
                ? new \stdClass()
                : $variation_attributes;


            $sale_units_parts = $this->get_order_line_sale_units_parts( $item );
            $sale_units_line  = implode(
                ', ',
                array_filter(
                    array( $sale_units_parts['saleUnits'], $sale_units_parts['saleTotalWeight'] ),
                    static function ( $v ) {
                        return '' !== trim( (string) $v );
                    }
                )
            );

            $storeos_qty = $this->get_order_line_storeos_quantity_fields( $item );

            $line_payload = array(
                'productId'   => $item->get_product_id(),
                'name'        => $line_name,
                'sku'         => $sku,
                'quantity'    => $quantity,
                'unitPrice'   => $unit_price,
                'lineTotal'   => $line_total,
                'onPromotion' => $this->order_line_item_is_on_promotion( $item ),
                'productNote' => $product_note,
                'quantityType'    => $storeos_qty['quantityType'],
                'unit'            => $storeos_qty['unit'],
                'unitWeight'      => $storeos_qty['unitWeight'],
                'saleUnits'       => $sale_units_parts['saleUnits'],
                'saleTotalWeight' => $sale_units_parts['saleTotalWeight'],
                'saleUnitsLine'   => $sale_units_line,
                'variation'  => array(
                    'variationId' => $variation_id ?: null,
                    'attributes'  => $variation_attrs_for_json,
                ),
                // מזהה שורת ההזמנה ב-WC: Giorgio מחזיר אותו כ-bundle.itemId כדי לעדכן שורת מארז במקום (§6).
                'itemId'      => (int) $item->get_id(),
            );

            // מארז (OC Bundles): אובייקט `bundle` ברמת השורה (BUNDLES_SYNC_SPEC §6).
            $bundle_payload = $this->build_order_line_bundle_payload( $item );
            if ( null !== $bundle_payload ) {
                $line_payload['bundle'] = $bundle_payload;
            }

            $items_payload[] = $line_payload;
        }

        // Map WooCommerce status to external API expectations.
        $external_status = 'on-hold';
        switch ( $status ) {
            case 'completed':
                $external_status = 'completed';
                break;
            case 'cancelled':
            case 'canceled':
                $external_status = 'cancelled';
                break;
            default:
                $external_status = 'on-hold';
                break;
        }

        $payload = array(
            'externalOrderId' => (int) $order_id,
            'orderNumber'     => $order_number,
            // Token of the Giorgio SMS link the customer came from (1.15.0) - Giorgio's exact marketing attribution; null otherwise.
            'marketingToken'  => class_exists( 'OC_Giorgio_SMS_Attribution' ) ? OC_Giorgio_SMS_Attribution::order_token( $order ) : null,
            'source'          => $this->detect_order_source( $order ),
            'siteId'          => ! empty( $options['site_id'] ) ? (string) $options['site_id'] : null,
            'status'          => $external_status,
            'orderDate'       => $date_created ? $date_created->date( 'c' ) : current_time( 'c' ),
            'customer'        => array(
                'name'  => $customer_name,
                'phone' => $customer_phone,
                'email' => $customer_email,
                // Marketing consent from the checkout box (deliz theme, order meta _dcc_marketing_consent):
                // true = the customer agreed, false = asked and did not agree, null = not asked on this site.
                // marketingConsentAt = when it was given / changed (site time, ISO 8601), null when not asked.
                'marketingConsent'   => $this->get_marketing_consent_for_payload( $order ),
                'marketingConsentAt' => $this->get_marketing_consent_time_for_payload( $order ),
                // Per channel (deliz theme 1.6.49+: one checkout box = both; the account page has a toggle per channel).
                'marketingConsentEmail' => $this->get_marketing_consent_channel_for_payload( $order, 'email' ),
                'marketingConsentSms'   => $this->get_marketing_consent_channel_for_payload( $order, 'sms' ),
                // "I'm a club member" toggle at checkout (OC_Giorgio_Club_Member; the text is also the first line of customerNotes).
                'clubMember'            => class_exists( 'OC_Giorgio_Club_Member' ) && OC_Giorgio_Club_Member::order_is_club_member( $order ),
            ),
            'shippingAddress' => array(
                'street'    => $shipping_street,
                'city'      => $shipping_city,
                'zip'       => $shipping_zip,
                'floor'     => $shipping_floor,
                'apartment' => $shipping_apartment,
                'enterCode' => $shipping_enter_code,
            ),
            'items'           => $items_payload,
            'shippingTotal'   => (float) $order->get_shipping_total(),
            'orderTotal'      => (float) $order->get_total(),
            'customerNotes'   => $customer_notes,
            // Promotions actually applied by the Promotion Engine on this order, so Giorgio records the
            // real promotion (not a re-evaluation) and avoids the /redemptions double-count. Always present
            // ([] = no promotions) so the consumer can tell "none" from "not sent".
            'appliedPromotions' => $this->build_applied_promotions_for_payload( $order ),
            // Order-level discounts that are not in any line price (ValueCard club benefit / points), so
            // Giorgio subtracts them from the total it charges after picking. Always present ([] = none).
            'orderDiscounts'    => $this->build_order_discounts_for_payload( $order ),
        );

        // שדות הנמען. תמיד נשלחים (isOther=false בהזמנה רגילה) כדי ש-Giorgio יבדיל בין
        // "אין נמען אחר" לבין "לא נשלח". כיבוי מהיר בלי שינוי קוד אם ה-API יסרב שדות לא מוכרים:
        // add_filter( 'oc_storeos_send_recipient_fields', '__return_false' );
        if ( apply_filters( 'oc_storeos_send_recipient_fields', true, $order, $recipient ) ) {
            $recipient_name  = '' !== $recipient['name'] ? $recipient['name'] : $customer_name;
            $recipient_phone = '' !== $recipient['phone'] ? $recipient['phone'] : $customer_phone;

            $payload['shippingAddress']['recipientName']  = $recipient_name;
            $payload['shippingAddress']['recipientPhone'] = $recipient_phone;

            $payload['recipient'] = array(
                'name'    => $recipient_name,
                'phone'   => $recipient_phone,
                'isOther' => $recipient['isOther'],
            );
        }

        $shipping_label = $this->resolve_shipping_label_for_payload( $order, $options );
        if ( '' !== $shipping_label ) {
            $payload['shippinglabel'] = $shipping_label;
        }
        if ( $this->order_is_pickup_for_storeos( $order ) ) {
            $store_name = $this->resolve_pickup_store_name_for_storeos( $order );
            if ( '' !== $store_name ) {
                $payload['shippingstorename'] = $store_name;
            }
        }

        $payment_label = $this->resolve_payment_label_for_payload( $order, $options );
        if ( '' !== $payment_label ) {
            $payload['paymentlabel'] = $payment_label;
        }

        // Outgoing order: payment object (OrderPayment model) with required key names + stable key order.
        $payment_gateway_id = (string) $order->get_payment_method();
        $transaction_id     = $this->resolve_cardcom_transaction_id_for_payload( $order );
        $invoice_no   = $this->get_cardcom_invoice_number_for_order_payment( $order );
        $cc_last_four = $this->get_cardcom_cc_last_four_for_payload( $order );
        if ( '' === $cc_last_four ) {
            $cc_last_four = trim( (string) $order->get_meta( self::META_PAYPLUS_FOUR_DIGITS, true ) );
        }
        $total_amount = (float) $order->get_total();

        $payment_block = array(
            'transactionId'     => ( '' !== $transaction_id && '0' !== $transaction_id ) ? $transaction_id : null,
            'paymentGateway'    => '' !== $payment_gateway_id ? $payment_gateway_id : null,
            'authorizedAmount'  => $total_amount,
            'amount'            => $total_amount,
            'invoiceNumber'     => '' !== $invoice_no ? $invoice_no : null,
            'last4Digits'       => '' !== $cc_last_four ? $cc_last_four : null,
            'cardLast4'         => '' !== $cc_last_four ? $cc_last_four : null,
            'cardBrand'         => null,
            'approvalNumber'    => null,
        );

        // Giorgio-owns-capture: hand the checkout token/transaction over so Giorgio charges at picking.
        // Both helpers are self-gating (empty unless their own gateway+toggle match), safe to merge together.
        $payment_block = array_merge(
            $payment_block,
            $this->get_giorgio_capture_handover_fields( $order ),
            $this->get_giorgio_payplus_capture_handover_fields( $order )
        );

        // Remove nulls while keeping insertion order for existing keys.
        foreach ( $payment_block as $k => $v ) {
            if ( null === $v ) {
                unset( $payment_block[ $k ] );
            }
        }
        if ( ! empty( $payment_block ) ) {
            $payload['payment'] = $payment_block;
        }

        $cardcom_fields = $this->get_cardcom_outgoing_order_fields_for_payload( $order );
        if ( ! empty( $cardcom_fields ) ) {
            $payload = array_merge( $payload, $cardcom_fields );
        }

        // הוספת מידע משלוח (אם קיים ב-Meta של ההזמנה).
        $shipping_info = $this->get_order_shipping_info_meta( $order );
        if ( ! empty( $shipping_info ) ) {
            $payload['shippingInfo'] = $shipping_info;
        }
        
        return $payload;
    }

    /**
     * מארזים (OC Bundles) עם invoice_display=components: הפיצול לחשבונית מעביר כסף משורת המארז לשורות
     * רכיבים סינתטיות (_oc_bundle_component_of). ב-payload ל-Giorgio שורות הפיצול לא נשלחות ושורת
     * המארז היא הכסף (BUNDLES_SYNC_SPEC §2/§6), לכן הסכום שעבר חוזר אליה.
     *
     * התאמה לפי _oc_bundle_parent_item (מזהה שורת האב), ואחריו לפי ה-uid של שורת המארז
     * (_oc_bundle_component_parent == _oc_bundle_line_uid, OC Bundles 1.4.7+). שורות פיצול ישנות בלי שני אלה
     * משויכות לפי מזהה מוצר המארז; כשיש כמה שורות של אותו מארז הסכום מתחלק ביניהן לפי הכמות - כסף שלא
     * שויך היה נופל מהדיווח ל-Giorgio, וסכום ההזמנה שם יצא נמוך ממה שנגבה.
     *
     * @param WC_Order $order Order.
     * @return array parent item id => float (סכום שורות הפיצול של אותה שורת מארז). ריק כש-OC Bundles לא פעיל.
     */
    protected function get_bundle_split_line_totals_by_parent( WC_Order $order ) {
        if ( ! function_exists( 'oc_bundles_is_component_line' ) || ! function_exists( 'oc_bundles_is_bundle_order_item' ) ) {
            return array();
        }

        $totals              = array();
        $legacy_by_product   = array();
        $by_uid              = array();
        $bundle_lines_by_pid = array();
        $bundle_line_by_uid  = array();
        $bundle_line_qty     = array();

        foreach ( $order->get_items() as $item_id => $item ) {
            if ( ! $item instanceof WC_Order_Item_Product ) {
                continue;
            }

            if ( oc_bundles_is_component_line( $item ) ) {
                $amount    = (float) $item->get_total();
                $parent_id = (int) $item->get_meta( '_oc_bundle_parent_item', true );
                $pid       = (int) $item->get_meta( '_oc_bundle_component_of', true );
                $uid       = (string) $item->get_meta( '_oc_bundle_component_parent', true );
                if ( $parent_id > 0 ) {
                    $totals[ $parent_id ] = ( isset( $totals[ $parent_id ] ) ? $totals[ $parent_id ] : 0.0 ) + $amount;
                } elseif ( '' !== $uid ) {
                    $by_uid[] = array( 'uid' => $uid, 'pid' => $pid, 'amount' => $amount );
                } elseif ( $pid > 0 ) {
                    $legacy_by_product[ $pid ] = ( isset( $legacy_by_product[ $pid ] ) ? $legacy_by_product[ $pid ] : 0.0 ) + $amount;
                }
                continue;
            }

            if ( oc_bundles_is_bundle_order_item( $item ) ) {
                $bundle_lines_by_pid[ (int) $item->get_product_id() ][] = (int) $item_id;
                $bundle_line_qty[ (int) $item_id ]                      = max( 1.0, (float) $item->get_quantity() );
                $line_uid = (string) $item->get_meta( '_oc_bundle_line_uid', true );
                if ( '' !== $line_uid ) {
                    $bundle_line_by_uid[ $line_uid ] = (int) $item_id;
                }
            }
        }

        // uid: שורת הפיצול מצביעה על ה-uid של שורת המארז. uid שאין לו שורה (נדיר) יורד לשיוך לפי מוצר.
        foreach ( $by_uid as $row ) {
            if ( isset( $bundle_line_by_uid[ $row['uid'] ] ) ) {
                $parent_id            = $bundle_line_by_uid[ $row['uid'] ];
                $totals[ $parent_id ] = ( isset( $totals[ $parent_id ] ) ? $totals[ $parent_id ] : 0.0 ) + $row['amount'];
            } elseif ( $row['pid'] > 0 ) {
                $legacy_by_product[ $row['pid'] ] = ( isset( $legacy_by_product[ $row['pid'] ] ) ? $legacy_by_product[ $row['pid'] ] : 0.0 ) + $row['amount'];
            }
        }

        foreach ( $legacy_by_product as $pid => $amount ) {
            if ( empty( $bundle_lines_by_pid[ $pid ] ) ) {
                continue;
            }
            $parents = $bundle_lines_by_pid[ $pid ];
            if ( 1 === count( $parents ) ) {
                $totals[ $parents[0] ] = ( isset( $totals[ $parents[0] ] ) ? $totals[ $parents[0] ] : 0.0 ) + $amount;
                continue;
            }
            // כמה שורות של אותו מארז בלי קישור: מחלקים לפי הכמות; השארית לשורה האחרונה כדי שהסכום יישמר לאגורה.
            $qty_sum   = 0.0;
            foreach ( $parents as $parent_id ) {
                $qty_sum += $bundle_line_qty[ $parent_id ];
            }
            $decimals  = wc_get_price_decimals();
            $allocated = 0.0;
            $last      = count( $parents ) - 1;
            foreach ( $parents as $i => $parent_id ) {
                $share      = ( $i === $last ) ? $amount - $allocated : round( $amount * $bundle_line_qty[ $parent_id ] / $qty_sum, $decimals );
                $allocated += $share;
                $totals[ $parent_id ] = ( isset( $totals[ $parent_id ] ) ? $totals[ $parent_id ] : 0.0 ) + $share;
            }
        }

        return $totals;
    }

    /**
     * אובייקט `bundle` לשורת מארז ב-payload היוצא (BUNDLES_SYNC_SPEC §6): המרה ממערך ה-snake_case של
     * oc_bundles_get_order_item_bundle_data() לצורת ה-camelCase ש-Giorgio מצפה לה.
     * מספרים כ-float/int, null נשאר null.
     *
     * @param WC_Order_Item_Product $item שורת הזמנה.
     * @return array|null null כש-OC Bundles לא פעיל או כשהשורה אינה שורת מארז.
     */
    protected function build_order_line_bundle_payload( WC_Order_Item_Product $item ) {
        if ( ! function_exists( 'oc_bundles_get_order_item_bundle_data' ) ) {
            return null;
        }

        $data = oc_bundles_get_order_item_bundle_data( $item );
        if ( ! is_array( $data ) ) {
            return null;
        }

        $components = array();
        if ( isset( $data['components'] ) && is_array( $data['components'] ) ) {
            foreach ( $data['components'] as $index => $c ) {
                if ( ! is_array( $c ) ) {
                    continue;
                }
                $components[] = array(
                    'index'                  => ( isset( $c['index'] ) && is_numeric( $c['index'] ) ) ? (int) $c['index'] : (int) $index,
                    'key'                    => isset( $c['key'] ) ? (string) $c['key'] : '',
                    'productId'              => isset( $c['product_id'] ) ? (int) $c['product_id'] : 0,
                    'variationId'            => isset( $c['variation_id'] ) ? (int) $c['variation_id'] : 0,
                    'sku'                    => isset( $c['sku'] ) ? (string) $c['sku'] : '',
                    'name'                   => isset( $c['name'] ) ? (string) $c['name'] : '',
                    'qty'                    => ( isset( $c['qty'] ) && is_numeric( $c['qty'] ) ) ? (float) $c['qty'] : 0.0,
                    'unit'                   => isset( $c['unit'] ) ? (string) $c['unit'] : null,
                    'mode'                   => isset( $c['mode'] ) ? (string) $c['mode'] : null,
                    'unitWeight'             => $this->bundle_payload_float_or_null( $c, 'unit_weight' ),
                    'swappedFromProductId'   => $this->bundle_payload_id_or_null( $c, 'swapped_from_product_id' ),
                    'swappedFromVariationId' => $this->bundle_payload_id_or_null( $c, 'swapped_from_variation_id' ),
                    'surcharge'              => ( isset( $c['surcharge'] ) && is_numeric( $c['surcharge'] ) ) ? (float) $c['surcharge'] : 0.0,
                    'actualQty'              => $this->bundle_payload_float_or_null( $c, 'actual_qty' ),
                    'description'            => isset( $c['description'] ) ? (string) $c['description'] : '',
                );
            }
        }

        $external_id = ( isset( $data['external_id'] ) && '' !== (string) $data['external_id'] ) ? (string) $data['external_id'] : null;
        $item_id     = ( isset( $data['item_id'] ) && (int) $data['item_id'] > 0 ) ? (int) $data['item_id'] : (int) $item->get_id();
        $woo_pid     = ( isset( $data['woo_product_id'] ) && (int) $data['woo_product_id'] > 0 ) ? (int) $data['woo_product_id'] : (int) $item->get_product_id();

        return array(
            'externalId'     => $external_id,
            'wooProductId'   => $woo_pid,
            'itemId'         => $item_id,
            'pricingMode'    => isset( $data['pricing_mode'] ) ? (string) $data['pricing_mode'] : 'fixed',
            'reweighPrice'   => ! empty( $data['reweigh_price'] ),
            'invoiceDisplay' => isset( $data['invoice_display'] ) ? (string) $data['invoice_display'] : 'bundle',
            'basePrice'      => ( isset( $data['base_price'] ) && is_numeric( $data['base_price'] ) ) ? (float) $data['base_price'] : 0.0,
            'components'     => $components,
        );
    }

    /**
     * מזהה חיובי מתוך מערך, או null (0 / ריק / לא מספרי = null).
     *
     * @param array  $row מערך מקור.
     * @param string $key מפתח.
     * @return int|null
     */
    protected function bundle_payload_id_or_null( array $row, $key ) {
        return ( isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) && (int) $row[ $key ] > 0 ) ? (int) $row[ $key ] : null;
    }

    /**
     * ערך מספרי מתוך מערך כ-float, או null כשאינו מספרי / חסר.
     *
     * @param array  $row מערך מקור.
     * @param string $key מפתח.
     * @return float|null
     */
    protected function bundle_payload_float_or_null( array $row, $key ) {
        return ( isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) ) ? (float) $row[ $key ] : null;
    }

    /**
     * Cardcom fields for outgoing Order payload (first sync to Giorgio).
     *
     * @param WC_Order $order Order.
     * @return array Keys: internalNumber, exp_mo, exp_year, numOfPayments, cc_number (only when meta is non-empty).
     */
    protected function get_cardcom_outgoing_order_fields_for_payload( WC_Order $order ) {
        if ( ! $order instanceof WC_Order ) {
            return array();
        }

        $fields = array();

        $internal_number = trim( (string) $order->get_meta( self::META_CARDCOM_INTERNAL_DEAL_NUMBER, true ) );
        if ( '' !== $internal_number && '0' !== $internal_number ) {
            $fields['internalNumber'] = $internal_number;
        }

        $exp_mo = trim( (string) $order->get_meta( self::META_CARDCOM_TOKEN_EXPIRY_MONTH, true ) );
        if ( '' !== $exp_mo ) {
            $fields['exp_mo'] = $exp_mo;
        }

        $exp_year = trim( (string) $order->get_meta( self::META_CARDCOM_TOKEN_EXPIRY_YEAR, true ) );
        if ( '' !== $exp_year ) {
            $fields['exp_year'] = $exp_year;
        }

        $num_of_payments = trim( (string) $order->get_meta( self::META_CARDCOM_NUM_OF_PAYMENTS, true ) );
        if ( '' !== $num_of_payments && '0' !== $num_of_payments ) {
            $fields['numOfPayments'] = is_numeric( $num_of_payments ) ? (int) $num_of_payments : $num_of_payments;
        }

        $cc_last_four = $this->get_cardcom_cc_last_four_for_payload( $order );
        if ( '' !== $cc_last_four ) {
            $fields['cc_number'] = $cc_last_four;
        }

        return (array) apply_filters( 'oc_storeos_cardcom_outgoing_order_fields', $fields, $order );
    }

    /**
     * Giorgio-owns-capture handover for the `payment` block (outgoing order + OrderPayment v2).
     *
     * The Cardcom gateway writes these at checkout with add_meta_data — a second payment attempt
     * APPENDS rows, and get_meta() answers with the OLDEST one (the declined card's token), so every
     * value is read as the newest DB row ({@see get_order_meta_values_uncached}). Keys are the
     * gateway's own (woo-cardcom-payment-gateway/cardcom.php:2262-2277):
     *   cardcom_token_val (token UUID), cardcom_Tokef (MMYY), cardcom_Approval_Num (J5 approval),
     *   cardcom_NumOfPayments (installments the customer chose).
     *
     * @param WC_Order $order Order.
     * @return array Empty unless the option is on, the order is a Cardcom order and a token exists.
     */
    protected function get_giorgio_capture_handover_fields( WC_Order $order ) {
        if ( ! $this->giorgio_owns_cardcom_capture() ) {
            return array();
        }
        if ( self::GATEWAY_CARDCOM !== (string) $order->get_payment_method() ) {
            return array();
        }

        $token = $this->get_newest_order_meta_value( $order, 'cardcom_token_val' );
        if ( '' === $token ) {
            return array();
        }

        $fields = array(
            'captureOwner' => 'giorgio',
            'token'        => $token,
        );

        $tokef = $this->get_newest_order_meta_value( $order, 'cardcom_Tokef' );
        if ( '' === $tokef ) {
            $mo = $this->get_newest_order_meta_value( $order, self::META_CARDCOM_TOKEN_EXPIRY_MONTH );
            $yr = $this->get_newest_order_meta_value( $order, self::META_CARDCOM_TOKEN_EXPIRY_YEAR );
            if ( '' !== $mo && '' !== $yr ) {
                $tokef = str_pad( $mo, 2, '0', STR_PAD_LEFT ) . substr( $yr, -2 );
            }
        }
        if ( '' !== $tokef ) {
            $fields['tokenExpiry'] = $tokef;
        }

        $approval = $this->get_newest_order_meta_value( $order, 'cardcom_Approval_Num' );
        if ( '' !== $approval && '0' !== $approval ) {
            $fields['approvalNumber'] = $approval;
        }

        $payments = $this->get_newest_order_meta_value( $order, self::META_CARDCOM_NUM_OF_PAYMENTS );
        if ( is_numeric( $payments ) && (int) $payments > 1 ) {
            $fields['numOfPayments'] = (int) $payments;
        }

        return (array) apply_filters( 'oc_storeos_giorgio_capture_handover_fields', $fields, $order );
    }

    /**
     * Giorgio-owns-capture handover for PayPlus — mirrors get_giorgio_capture_handover_fields() above,
     * but simpler: PayPlus captures/refunds/voids using the SAME transaction_uid the checkout
     * authorization returned, so there is no separate token/expiry/approval-number to hand over.
     *
     * @param WC_Order $order Order.
     * @return array Empty unless the option is on, the order is a PayPlus order and a transaction_uid exists.
     */
    protected function get_giorgio_payplus_capture_handover_fields( WC_Order $order ) {
        if ( ! $this->giorgio_owns_payplus_capture() ) {
            return array();
        }
        if ( ! self::is_payplus_card_gateway( $order->get_payment_method() ) ) {
            return array();
        }

        $transaction_uid = $this->get_newest_order_meta_value( $order, self::META_PAYPLUS_TRANSACTION_UID );
        if ( '' === $transaction_uid ) {
            return array();
        }

        $fields = array(
            'captureOwner'   => 'giorgio',
            'transactionUid' => $transaction_uid,
        );

        $payments = $this->get_newest_order_meta_value( $order, self::META_PAYPLUS_NUMBER_OF_PAYMENTS );
        if ( is_numeric( $payments ) && (int) $payments > 1 ) {
            $fields['numOfPayments'] = (int) $payments;
        }

        // 1.13.1: the checkout token and the terminal the hold sits on. PayPlus refuses to capture a hold for
        // more than it was placed for, so a picked total above the hold is charged on the token (Giorgio's
        // no-CVV terminal) and the hold is then cancelled on its own (website) terminal.
        $token_uid = $this->get_newest_order_meta_value( $order, self::META_PAYPLUS_TOKEN_UID );
        $response  = $this->get_payplus_response_fields( $order );
        if ( '' !== $token_uid && '' !== $response['customer_uid'] ) {
            $fields['token']       = $token_uid;
            $fields['customerUid'] = $response['customer_uid'];
        }
        if ( '' !== $response['terminal_uid'] ) {
            $fields['holdTerminalUid'] = $response['terminal_uid'];
        }
        if ( '' !== $response['cashier_uid'] ) {
            $fields['holdCashierUid'] = $response['cashier_uid'];
        }
        $four_digits = $this->get_newest_order_meta_value( $order, self::META_PAYPLUS_FOUR_DIGITS );
        if ( preg_match( '/^\d{4}$/', $four_digits ) ) {
            $fields['last4Digits'] = $four_digits;
        }
        $brand = $this->get_newest_order_meta_value( $order, self::META_PAYPLUS_BRAND_NAME );
        if ( '' !== $brand ) {
            $fields['cardBrand'] = $brand;
        }

        return (array) apply_filters( 'oc_storeos_giorgio_payplus_capture_handover_fields', $fields, $order );
    }

    /**
     * customer_uid / terminal_uid / cashier_uid from the PayPlus checkout response the vendor plugin stores
     * on the order (payplus_response, flat; payplus_callback_response keeps them under data).
     *
     * @param WC_Order $order Order.
     * @return array{customer_uid:string,terminal_uid:string,cashier_uid:string}
     */
    protected function get_payplus_response_fields( WC_Order $order ) {
        $out = array(
            'customer_uid' => '',
            'terminal_uid' => '',
            'cashier_uid'  => '',
        );
        foreach ( array( self::META_PAYPLUS_RESPONSE, self::META_PAYPLUS_CALLBACK_RESPONSE ) as $meta_key ) {
            $raw = $this->get_newest_order_meta_value( $order, $meta_key );
            if ( '' === $raw ) {
                continue;
            }
            $decoded = json_decode( $raw, true );
            if ( ! is_array( $decoded ) ) {
                continue;
            }
            $source = ( isset( $decoded['data'] ) && is_array( $decoded['data'] ) ) ? $decoded['data'] : $decoded;
            foreach ( array_keys( $out ) as $key ) {
                if ( '' === $out[ $key ] && isset( $source[ $key ] ) && is_scalar( $source[ $key ] ) ) {
                    $out[ $key ] = trim( (string) $source[ $key ] );
                }
            }
        }
        return $out;
    }

    /**
     * Newest stored value of an order meta key (uncached DB read, see get_order_meta_values_uncached),
     * falling back to the in-memory instance when nothing is persisted yet.
     *
     * @param WC_Order $order    Order.
     * @param string   $meta_key Meta key.
     * @return string Trimmed value or ''.
     */
    protected function get_newest_order_meta_value( WC_Order $order, $meta_key ) {
        $values = $this->get_order_meta_values_uncached( $order->get_id(), $meta_key );
        if ( ! empty( $values ) ) {
            $newest = trim( (string) end( $values ) );
            if ( '' !== $newest ) {
                return $newest;
            }
        }
        return trim( (string) $order->get_meta( $meta_key, true ) );
    }

    /**
     * Last 4 card digits from Cardcom order meta (ExtShvaParams_CardNumber5 or masked cc_number).
     *
     * @param WC_Order $order Order.
     * @return string Four digits, or ''.
     */
    protected function get_cardcom_cc_last_four_for_payload( WC_Order $order ) {
        if ( ! $order instanceof WC_Order ) {
            return '';
        }

        $raw = trim( (string) $order->get_meta( self::META_CARDCOM_CC_NUMBER, true ) );
        if ( '' === $raw ) {
            return '';
        }

        if ( preg_match( '/^\d{4}$/', $raw ) ) {
            return $raw;
        }

        if ( preg_match( '/(\d{4})\D*$/', $raw, $matches ) ) {
            return $matches[1];
        }

        $digits = preg_replace( '/\D/', '', $raw );
        if ( strlen( $digits ) >= 4 ) {
            return substr( $digits, -4 );
        }

        return '';
    }

    /**
     * Normalize a delivery/pickup date string for Giorgio API (YYYY-MM-DD).
     * OC Woo Shipping stores display dates as d/m/Y and sortable as Y/m/d.
     *
     * @param string $date Raw date from order meta or OCWS.
     * @return string Normalized date or original string if parsing fails.
     */
    protected function normalize_shipping_info_date_for_storeos_api( $date ) {
        $date = trim( (string) $date );
        if ( '' === $date ) {
            return '';
        }
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return $date;
        }
        if ( preg_match( '/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $date, $m ) ) {
            return sprintf( '%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1] );
        }
        if ( preg_match( '/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $date, $m ) ) {
            return sprintf( '%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3] );
        }
        $ts = strtotime( $date );
        if ( $ts ) {
            return gmdate( 'Y-m-d', $ts );
        }

        return $date;
    }

    /**
     * Read OC Woo Shipping slot / pickup data saved only on shipping line items (serialized blobs).
     *
     * @param WC_Order $order Order object.
     * @return array{has_pickup:bool,has_delivery:bool,date:string,slot_start:string,slot_end:string,pickup_id:string,pickup_name:string}
     */
    protected function extract_ocws_shipping_info_from_order_line_items( $order ) {
        $result = array(
            'has_pickup'   => false,
            'has_delivery' => false,
            'date'         => '',
            'slot_start'   => '',
            'slot_end'     => '',
            'pickup_id'    => '',
            'pickup_name'  => '',
        );
        if ( ! $order instanceof WC_Order ) {
            return $result;
        }
        foreach ( $order->get_items( 'shipping' ) as $item ) {
            if ( ! $item instanceof WC_Order_Item_Shipping ) {
                continue;
            }
            $pickup_raw = $item->get_meta( 'ocws_lp_pickup_info', true );
            if ( $pickup_raw ) {
                $pickup = is_array( $pickup_raw ) ? $pickup_raw : maybe_unserialize( (string) $pickup_raw );
                if ( is_array( $pickup ) ) {
                    $result['has_pickup'] = true;
                    if ( '' === $result['date'] && ! empty( $pickup['date'] ) ) {
                        $result['date'] = sanitize_text_field( (string) $pickup['date'] );
                    }
                    if ( '' === $result['slot_start'] && isset( $pickup['slot_start'] ) && '' !== (string) $pickup['slot_start'] ) {
                        $result['slot_start'] = sanitize_text_field( (string) $pickup['slot_start'] );
                    }
                    if ( '' === $result['slot_end'] && isset( $pickup['slot_end'] ) && '' !== (string) $pickup['slot_end'] ) {
                        $result['slot_end'] = sanitize_text_field( (string) $pickup['slot_end'] );
                    }
                    if ( '' === $result['pickup_id'] && isset( $pickup['aff_id'] ) && '' !== (string) $pickup['aff_id'] ) {
                        $result['pickup_id'] = sanitize_text_field( (string) $pickup['aff_id'] );
                    }
                    if ( '' === $result['pickup_name'] && ! empty( $pickup['aff_name'] ) ) {
                        $result['pickup_name'] = sanitize_text_field( (string) $pickup['aff_name'] );
                    }
                }
            }
            $ship_raw = $item->get_meta( 'ocws_shipping_info', true );
            if ( $ship_raw ) {
                $ship = is_array( $ship_raw ) ? $ship_raw : maybe_unserialize( (string) $ship_raw );
                if ( is_array( $ship ) && ! empty( $ship['date'] ) ) {
                    $result['has_delivery'] = true;
                    if ( '' === $result['date'] ) {
                        $result['date'] = sanitize_text_field( (string) $ship['date'] );
                    }
                    if ( '' === $result['slot_start'] && isset( $ship['slot_start'] ) && '' !== (string) $ship['slot_start'] ) {
                        $result['slot_start'] = sanitize_text_field( (string) $ship['slot_start'] );
                    }
                    if ( '' === $result['slot_end'] && isset( $ship['slot_end'] ) && '' !== (string) $ship['slot_end'] ) {
                        $result['slot_end'] = sanitize_text_field( (string) $ship['slot_end'] );
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Extract normalized shipping info from OC Giorgio meta on the order.
     *
     * @param WC_Order $order Order object.
     * @return array
     */
    protected function get_order_shipping_info_meta( $order ) {
        if ( ! $order instanceof WC_Order ) {
            return array();
        }
        $type         = $order->get_meta( '_oc_storeos_shipping_type', true );
        $date         = $order->get_meta( '_oc_storeos_delivery_date', true );
        $slot_start   = $order->get_meta( '_oc_storeos_delivery_slot_start', true );
        $slot_end     = $order->get_meta( '_oc_storeos_delivery_slot_end', true );
        $pickup_id    = $order->get_meta( '_oc_storeos_pickup_aff_id', true );
        $pickup_name  = $order->get_meta( '_oc_storeos_pickup_aff_name', true );
        // Fallback for regular site orders: use OC Woo Shipping meta.
        if ( '' === (string) $date ) {
            $date = $order->get_meta( 'ocws_shipping_info_date', true );
        }
        if ( '' === (string) $date ) {
            $date = $order->get_meta( 'ocws_lp_pickup_date', true );
        }
        if ( '' === (string) $slot_start ) {
            $slot_start = $order->get_meta( 'ocws_shipping_info_slot_start', true );
        }
        if ( '' === (string) $slot_start ) {
            $slot_start = $order->get_meta( 'ocws_lp_pickup_slot_start', true );
        }
        if ( '' === (string) $slot_end ) {
            $slot_end = $order->get_meta( 'ocws_shipping_info_slot_end', true );
        }
        if ( '' === (string) $slot_end ) {
            $slot_end = $order->get_meta( 'ocws_lp_pickup_slot_end', true );
        }

        if ( '' === (string) $type ) {
            $tag = $order->get_meta( 'ocws_shipping_tag', true );
            if ( class_exists( 'OCWS_LP_Local_Pickup' ) && defined( 'OCWS_LP_Local_Pickup::PICKUP_METHOD_TAG' ) && (string) $tag === OCWS_LP_Local_Pickup::PICKUP_METHOD_TAG ) {
                $type = 'pickup';
            } elseif ( class_exists( 'OCWS_Advanced_Shipping' ) && defined( 'OCWS_Advanced_Shipping::SHIPPING_METHOD_TAG' ) && (string) $tag === OCWS_Advanced_Shipping::SHIPPING_METHOD_TAG ) {
                $type = 'delivery';
            } elseif ( 'pickup' === (string) $tag ) {
                $type = 'pickup';
            } elseif ( 'shipping' === (string) $tag ) {
                $type = 'delivery';
            }
        }

        if ( '' === (string) $pickup_id ) {
            $pickup_id = $order->get_meta( 'ocws_lp_pickup_aff_id', true );
        }
        if ( '' === (string) $pickup_name ) {
            $pickup_name = $order->get_meta( 'ocws_lp_pickup_aff_name', true );
        }

        $from_lines = $this->extract_ocws_shipping_info_from_order_line_items( $order );
        if ( '' === (string) $date && '' !== (string) $from_lines['date'] ) {
            $date = $from_lines['date'];
        }
        if ( '' === (string) $slot_start && '' !== (string) $from_lines['slot_start'] ) {
            $slot_start = $from_lines['slot_start'];
        }
        if ( '' === (string) $slot_end && '' !== (string) $from_lines['slot_end'] ) {
            $slot_end = $from_lines['slot_end'];
        }
        if ( '' === (string) $pickup_id && '' !== (string) $from_lines['pickup_id'] ) {
            $pickup_id = $from_lines['pickup_id'];
        }
        if ( '' === (string) $pickup_name && '' !== (string) $from_lines['pickup_name'] ) {
            $pickup_name = $from_lines['pickup_name'];
        }
        if ( '' === (string) $type ) {
            if ( ! empty( $from_lines['has_pickup'] ) ) {
                $type = 'pickup';
            } elseif ( ! empty( $from_lines['has_delivery'] ) ) {
                $type = 'delivery';
            }
        }

        if (
            '' === (string) $type &&
            '' === (string) $date &&
            '' === (string) $slot_start &&
            '' === (string) $slot_end &&
            '' === (string) $pickup_id &&
            '' === (string) $pickup_name
        ) {
            return array();
        }

        $info = array();

        if ( '' !== (string) $type ) {
            $info['type'] = $type;
        }
        if ( '' !== (string) $date ) {
            $info['date'] = $this->normalize_shipping_info_date_for_storeos_api( $date );
        }

        if ( '' !== (string) $slot_start ) {
            $info['slotStart'] = $slot_start;
        }
        if ( '' !== (string) $slot_end ) {
            $info['slotEnd'] = $slot_end;
        }
        if ( '' !== (string) $pickup_id ) {
            $info['pickupAffiliateId'] = $pickup_id;
        }
        if ( '' !== (string) $pickup_name ) {
            $info['pickupAffiliateName'] = $pickup_name;
        }
        return $info;
    }

    /**
     * Resolve shipping label from admin mapping by shipping method ID.
     *
     * @param WC_Order $order   Order object.
     * @param array    $options Plugin options.
     *
     * @return string
     */
    protected function resolve_shipping_label_for_payload( $order, $options ) {
        if ( ! $order instanceof WC_Order ) {
            return '';
        }

        $raw_map = isset( $options['shipping_method_label_map'] ) ? $options['shipping_method_label_map'] : array();
        $map     = array();

        if ( is_array( $raw_map ) ) {
            foreach ( $raw_map as $method_id => $label ) {
                $method_id = trim( (string) $method_id );
                $label     = trim( (string) $label );
                if ( '' !== $method_id && '' !== $label ) {
                    $map[ $method_id ] = $label;
                }
            }
        } elseif ( is_string( $raw_map ) ) {
            // Backward compatibility for old text format.
            $lines = preg_split( '/\r\n|\r|\n/', $raw_map );
            if ( is_array( $lines ) ) {
                foreach ( $lines as $line ) {
                    $line = trim( (string) $line );
                    if ( '' === $line ) {
                        continue;
                    }
                    $chunks = explode( '|', $line, 2 );
                    if ( count( $chunks ) < 2 ) {
                        continue;
                    }
                    $method_id = trim( $chunks[0] );
                    $label     = trim( $chunks[1] );
                    if ( '' !== $method_id && '' !== $label ) {
                        $map[ $method_id ] = $label;
                    }
                }
            }
        }

        foreach ( $order->get_shipping_methods() as $shipping_item ) {
            if ( ! $shipping_item instanceof WC_Order_Item_Shipping ) {
                continue;
            }

            // Woo usually stores method_id + instance_id (e.g. flat_rate + 5).
            $method_id  = (string) $shipping_item->get_method_id();
            $instance_id = (string) $shipping_item->get_instance_id();
            $full_id    = $method_id . ( '' !== $instance_id ? ':' . $instance_id : '' );

            if ( isset( $map[ $full_id ] ) ) {
                return $map[ $full_id ];
            }
            if ( isset( $map[ $method_id ] ) ) {
                return $map[ $method_id ];
            }

            // Fallback: send the current shipping label from the order itself.
            $current_label = '';
            if ( method_exists( $shipping_item, 'get_method_title' ) ) {
                $current_label = trim( (string) $shipping_item->get_method_title() );
            }
            if ( '' === $current_label ) {
                $current_label = trim( (string) $shipping_item->get_name() );
            }
            if ( '' !== $current_label ) {
                return $current_label;
            }
        }

        return '';
    }

    /**
     * Resolve payment label from admin mapping by payment method ID.
     *
     * @param WC_Order $order   Order object.
     * @param array    $options Plugin options.
     *
     * @return string
     */
    protected function resolve_payment_label_for_payload( $order, $options ) {
        if ( ! $order instanceof WC_Order ) {
            return '';
        }

        $raw_map = isset( $options['payment_method_label_map'] ) ? $options['payment_method_label_map'] : array();
        $map     = array();

        if ( is_array( $raw_map ) ) {
            foreach ( $raw_map as $method_id => $label ) {
                $method_id = trim( (string) $method_id );
                $label     = trim( (string) $label );
                if ( '' !== $method_id && '' !== $label ) {
                    $map[ $method_id ] = $label;
                }
            }
        } elseif ( is_string( $raw_map ) ) {
            $lines = preg_split( '/\r\n|\r|\n/', $raw_map );
            if ( is_array( $lines ) ) {
                foreach ( $lines as $line ) {
                    $line = trim( (string) $line );
                    if ( '' === $line ) {
                        continue;
                    }
                    $chunks = explode( '|', $line, 2 );
                    if ( count( $chunks ) < 2 ) {
                        continue;
                    }
                    $method_id = trim( $chunks[0] );
                    $label     = trim( $chunks[1] );
                    if ( '' !== $method_id && '' !== $label ) {
                        $map[ $method_id ] = $label;
                    }
                }
            }
        }

        $method_id = trim( (string) $order->get_payment_method() );
        if ( '' !== $method_id && isset( $map[ $method_id ] ) ) {
            return $map[ $method_id ];
        }

        $current_label = trim( (string) $order->get_payment_method_title() );
        if ( '' !== $current_label ) {
            return $current_label;
        }

        return $method_id;
    }

    /**
     * Send order payload to external API (create/update order).
     *
     * @param WC_Order $order   Order object.
     * @param array    $payload Payload array.
     * @param array    $options Plugin options.
     *
     * @return array Keys: success, http_status, body, error.
     */
    protected function send_order_to_api( $order, $payload, $options ) {
        $endpoint = trailingslashit( $options['api_base_url'] ) . 'WooCommerce/Order';

        $this->maybe_debug_log( sprintf( '[OC Giorgio] Outgoing Order: send_order_to_api start. order_id=%d endpoint=%s', (int) $order->get_id(), $endpoint ) );

        // Log outgoing payload (trimmed) for debugging.
        $payload_json_for_log = wp_json_encode( $payload );
        if ( false === $payload_json_for_log ) {
            $payload_json_for_log = '';
        }
        $this->oc_storeos_wc_log(
            'info',
            sprintf(
                'Outgoing Order: POST %s order_id=%d payload_bytes=%d',
                $endpoint,
                (int) $order->get_id(),
                strlen( (string) $payload_json_for_log )
            ),
            array(
                'order_id'     => (int) $order->get_id(),
                'payload_json' => substr( (string) $payload_json_for_log, 0, 20000 ),
            )
        );

        // Full outgoing payload to the dedicated outgoing log (mirrors the incoming payload log).
        $this->log_rest_outgoing_order(
            array(
                'time_utc' => gmdate( 'c' ),
                'result'   => 'outgoing_payload',
                'endpoint' => $endpoint,
                'order_id' => (int) $order->get_id(),
                'payload'  => $payload,
            )
        );

        // Optional debug copy of the outgoing payload by email (OFF by default). This is the first of
        // two emails per credit order: AUTHORIZATION (J5 hold, sent here) and CAPTURE (the OrderPayment
        // call, sent from send_order_payment_webhook_v2_request).
        $this->send_outgoing_debug_email(
            sprintf( 'Giorgio — AUTHORIZATION (order %d)', (int) $order->get_id() ),
            "=== STAGE: AUTHORIZATION (J5 hold) — POST /WooCommerce/Order ===\n\n"
                . "PAYLOAD SENT:\n" . (string) $payload_json_for_log
        );

        $args = array(
            'method'      => 'POST',
            'timeout'     => 20,
            'headers'     => array(
                // Either header is accepted by the external API. We prefer X-Api-Key as per docs.
                'X-Api-Key'     => $options['api_token'],
                'Authorization' => 'Bearer ' . $options['api_token'],
                'Content-Type'  => 'application/json',
                // Stable per ORDER, not per attempt: the same order retried tomorrow still carries the
                // same key, so Giorgio can return the existing order instead of opening a second one.
                // Belt and braces next to our own lock — it also covers sites still on older plugin builds.
                'X-Idempotency-Key' => sprintf( '%s-%d', (string) ( $options['site_id'] ?? '' ), (int) $order->get_id() ),
            ),
            'body'        => wp_json_encode( $payload ),
            'data_format' => 'body',
        );

        $this->maybe_debug_log( sprintf( '[OC Giorgio] Outgoing Order: wp_remote_post start. order_id=%d', (int) $order->get_id() ) );
        $response = wp_remote_post( $endpoint, $args );
        if ( is_wp_error( $response ) ) {
            $this->maybe_debug_log( sprintf( '[OC Giorgio] Outgoing Order: wp_remote_post WP_Error. order_id=%d err=%s', (int) $order->get_id(), $response->get_error_message() ) );
            $this->log_order_error( $order->get_id(), $response->get_error_message() );
            return array(
                'success'     => false,
                'http_status' => null,
                'body'        => null,
                'error'       => $response->get_error_message(),
            );
        }

        $code     = (int) wp_remote_retrieve_response_code( $response );
        $body_raw = wp_remote_retrieve_body( $response );
        $this->maybe_debug_log( sprintf( '[OC Giorgio] Outgoing Order: wp_remote_post response. order_id=%d http=%d body_prefix=%s', (int) $order->get_id(), (int) $code, substr( (string) $body_raw, 0, 250 ) ) );
        $decoded  = json_decode( $body_raw, true );
        $body     = ( JSON_ERROR_NONE === json_last_error() && null !== $decoded ) ? $decoded : $body_raw;

        $this->log_rest_outgoing_order(
            array(
                'time_utc'  => gmdate( 'c' ),
                'result'    => 'outgoing_response',
                'order_id'  => (int) $order->get_id(),
                'http'      => (int) $code,
                'response'  => is_array( $decoded ) ? $decoded : substr( (string) $body_raw, 0, 4000 ),
            )
        );

        $http_ok = ( $code >= 200 && $code < 300 );
        $success = $http_ok;

        // Prefer Giorgio logical success when the API returns it (common response shape: { isSuccessful, data: { id } }).
        if ( $http_ok && is_array( $decoded ) ) {
            if ( array_key_exists( 'isSuccessful', $decoded ) ) {
                $success = ( true === $decoded['isSuccessful'] );
            }

            // If Giorgio returned a data.id, treat missing/invalid id as not-synced.
            if ( $success && isset( $decoded['data'] ) && is_array( $decoded['data'] ) ) {
                if ( array_key_exists( 'id', $decoded['data'] ) ) {
                    $success = ( is_numeric( $decoded['data']['id'] ) && (int) $decoded['data']['id'] > 0 );
                }
            }
        }

        if ( $success ) {
            $this->mark_order_synced( $order->get_id(), $code, $body_raw );
        } else {
            $err_msg = 'HTTP ' . $code . ' - ' . $body_raw;
            if ( is_array( $decoded ) ) {
                if ( isset( $decoded['statusMessage'] ) && is_string( $decoded['statusMessage'] ) && '' !== trim( $decoded['statusMessage'] ) ) {
                    $err_msg = 'HTTP ' . $code . ' - ' . trim( $decoded['statusMessage'] );
                } elseif ( isset( $decoded['displayMessage'] ) && is_string( $decoded['displayMessage'] ) && '' !== trim( $decoded['displayMessage'] ) ) {
                    $err_msg = 'HTTP ' . $code . ' - ' . trim( $decoded['displayMessage'] );
                }
            }
            $this->log_order_error( $order->get_id(), $err_msg );
        }

        return array(
            'success'     => $success,
            'http_status' => $code,
            'body'        => $body,
            'error'       => null,
        );
    }

    /**
     * First non-empty string from ASP.NET-style validation errors (arrays of messages per field).
     *
     * @param array $errors Associative array of string lists.
     * @return string
     */
    protected function first_string_in_nested_lists( $errors ) {
        if ( ! is_array( $errors ) ) {
            return '';
        }
        foreach ( $errors as $messages ) {
            if ( ! is_array( $messages ) ) {
                continue;
            }
            foreach ( $messages as $msg ) {
                if ( is_string( $msg ) && '' !== $msg ) {
                    return $msg;
                }
            }
        }
        return '';
    }

    /**
     * Write to WooCommerce logger (wp-content/uploads/wc-logs/ when logging enabled).
     *
     * @param string               $level   WC_Log_Levels value, e.g. info, notice, warning, error, debug.
     * @param string               $message Human-readable message (no API secrets).
     * @param array<string, mixed> $context Extra fields merged into log context.
     */
    protected function oc_storeos_wc_log( $level, $message, array $context = array() ) {
        if ( ! function_exists( 'wc_get_logger' ) ) {
            return;
        }

        $logger = wc_get_logger();
        $ctx    = array_merge(
            array( 'source' => self::WC_LOG_SOURCE ),
            $context
        );
        $logger->log( $level, '[OC Giorgio] ' . $message, $ctx );
    }

    /**
     * Verbose debug line to the PHP error log — only when debugging is on.
     * Enabled by the `debug_logging` option, by WP_DEBUG, or via the
     * `oc_storeos_debug_logging` filter. Keeps production logs quiet by default.
     *
     * @param string $message Message to log.
     */
    protected function maybe_debug_log( $message ) {
        $options = $this->get_options();
        $on      = ! empty( $options['debug_logging'] )
            || ( defined( 'WP_DEBUG' ) && WP_DEBUG );
        $on      = (bool) apply_filters( 'oc_storeos_debug_logging', $on );
        if ( ! $on ) {
            return;
        }
        \error_log( (string) $message );
    }

    /**
     * Send a debug copy of an outgoing payload/response by email, if enabled.
     * OFF by default (option `debug_outgoing_email`); recipient is configurable and defaults to the
     * site admin email — never hardcoded. Body is plain text and size-capped.
     *
     * @param string $subject Email subject.
     * @param string $body    Plain-text body (payload and/or response).
     */
    protected function send_outgoing_debug_email( $subject, $body ) {
        $opts = $this->get_options();
        if ( empty( $opts['debug_outgoing_email'] ) || ! function_exists( 'wp_mail' ) ) {
            return;
        }
        $recipient = ( ! empty( $opts['debug_email_recipient'] ) && is_email( $opts['debug_email_recipient'] ) )
            ? (string) $opts['debug_email_recipient']
            : (string) get_option( 'admin_email' );
        if ( '' === $recipient || ! is_email( $recipient ) ) {
            return;
        }
        $headers = array( 'Content-Type: text/plain; charset=UTF-8' );
        $ok      = wp_mail( $recipient, (string) $subject, substr( (string) $body, 0, 40000 ), $headers );
        $this->maybe_debug_log( sprintf( '[OC Giorgio] debug email "%s" sent=%s', (string) $subject, $ok ? 'yes' : 'no' ) );
    }

    /**
     * WooCommerce: after payment is completed — send OrderPayment webhook (v2) to Giorgio.
     *
     * @param int $order_id Order ID.
     */
    public function handle_payment_complete_webhook_v2( $order_id ) {
        $options = $this->get_options();
        if ( empty( $options['send_order_payment_webhook_on_charge'] ) ) {
            $this->oc_storeos_wc_log(
                'info',
                sprintf( 'OrderPayment v2: skipped (payment_complete) — option send_order_payment_webhook_on_charge is off. order_id=%d', (int) $order_id ),
                array( 'order_id' => (int) $order_id )
            );
            return;
        }

        $this->oc_storeos_wc_log(
            'info',
            sprintf( 'OrderPayment v2: hook payment_complete, order_id=%d', (int) $order_id ),
            array( 'order_id' => (int) $order_id )
        );

        $order = wc_get_order( $order_id );
        $this->maybe_send_order_payment_webhook_v2( $order );
    }

    /**
     * WooCommerce: when order becomes completed — send OrderPayment webhook (v2) to Giorgio.
     *
     * @param int        $order_id   Order ID.
     * @param string     $old_status Previous status.
     * @param string     $new_status New status.
     * @param WC_Order|mixed $order  Order instance when available.
     */
    public function handle_order_completed_payment_webhook_v2( $order_id, $old_status, $new_status, $order ) {
        if ( 'completed' !== $new_status ) {
            return;
        }

        if ( ! $order instanceof WC_Order ) {
            $order = wc_get_order( $order_id );
        }

        // Giorgio-owns-capture: "completed" is pushed by Giorgio itself after it charged; echoing a
        // payment report back would only add a stale hold event on its side. The hold (with the token)
        // already went out with the order / on payment_complete.
        if ( $order instanceof WC_Order
            && self::GATEWAY_CARDCOM === (string) $order->get_payment_method()
            && $this->giorgio_owns_cardcom_capture() ) {
            $this->oc_storeos_wc_log(
                'info',
                sprintf( 'OrderPayment v2: skipped on completed — Giorgio owns Cardcom capture. order_id=%d', (int) $order_id ),
                array( 'order_id' => (int) $order_id )
            );
            return;
        }

        if ( $order instanceof WC_Order
            && self::is_payplus_card_gateway( $order->get_payment_method() )
            && $this->giorgio_owns_payplus_capture() ) {
            $this->oc_storeos_wc_log(
                'info',
                sprintf( 'OrderPayment v2: skipped on completed — Giorgio owns PayPlus capture. order_id=%d', (int) $order_id ),
                array( 'order_id' => (int) $order_id )
            );
            return;
        }

        $this->oc_storeos_wc_log(
            'info',
            sprintf(
                'OrderPayment v2: hook order_status_changed → completed. order_id=%d old=%s new=%s payment_method=%s needs_payment=%s',
                (int) $order_id,
                (string) $old_status,
                (string) $new_status,
                $order instanceof WC_Order ? (string) $order->get_payment_method() : '',
                $order instanceof WC_Order && method_exists( $order, 'needs_payment' ) ? ( $order->needs_payment() ? 'yes' : 'no' ) : ''
            ),
            array(
                'order_id' => (int) $order_id,
                'old_status' => (string) $old_status,
                'new_status' => (string) $new_status,
            )
        );

        $this->maybe_send_order_payment_webhook_v2( $order );
    }

    /**
     * Build payload and POST to WooCommerce/OrderPayment (new format).
     *
     * @param WC_Order|null $order Order.
     */
    protected function maybe_send_order_payment_webhook_v2( $order ) {
        if ( ! $order instanceof WC_Order ) {
            $this->oc_storeos_wc_log(
                'notice',
                'OrderPayment v2: aborted — invalid order object.',
                array()
            );
            return;
        }

        $order_id = $order->get_id();

        if ( ! empty( self::$payment_webhook_v2_dispatching[ $order_id ] ) ) {
            $this->oc_storeos_wc_log(
                'info',
                sprintf( 'OrderPayment v2: nested call skipped (re-entrancy guard). order_id=%d', (int) $order_id ),
                array( 'order_id' => (int) $order_id )
            );
            return;
        }

        self::$payment_webhook_v2_dispatching[ $order_id ] = true;

        // Same race as the outgoing Order: order 18347 sent three OrderPayment calls from three
        // different requests within two seconds. The static flag above only covers one process.
        $lock_key = 'payment_wh_' . $order_id;

        if ( ! $this->acquire_lock( $lock_key ) ) {
            unset( self::$payment_webhook_v2_dispatching[ $order_id ] );
            $this->oc_storeos_wc_log(
                'info',
                sprintf( 'OrderPayment v2: skipped — another request holds the lock for this order. order_id=%d', (int) $order_id ),
                array( 'order_id' => (int) $order_id )
            );
            return;
        }

        try {
            // Read persisted state: the capture flag is written by the Cardcom gateway earlier in this
            // same request (status_completed, priority 10), and a cached order object would hand us the
            // pre-capture meta — exactly the stale read that made a failed capture look like a payment.
            wp_cache_delete( 'order-' . $order_id, 'orders' );

            $order = wc_get_order( $order_id );
            if ( ! $order instanceof WC_Order ) {
                $this->oc_storeos_wc_log(
                    'warning',
                    sprintf( 'OrderPayment v2: aborted — wc_get_order returned empty. order_id=%d', (int) $order_id ),
                    array( 'order_id' => (int) $order_id )
                );
                return;
            }

            $options = $this->get_options();
            if ( empty( $options['api_base_url'] ) || empty( $options['api_token'] ) ) {
                $this->oc_storeos_wc_log(
                    'warning',
                    sprintf(
                        'OrderPayment v2: not sending — missing api_base_url or api_token. order_id=%d has_base=%s has_token=%s',
                        (int) $order_id,
                        ! empty( $options['api_base_url'] ) ? 'yes' : 'no',
                        ! empty( $options['api_token'] ) ? 'yes' : 'no'
                    ),
                    array( 'order_id' => (int) $order_id )
                );
                return;
            }
            $profile = $this->resolve_storeos_payment_gateway_profile( $order );

            // Don't report a Cardcom payment before Cardcom saved its deal number: order 18347 sent two
            // OrderPayment calls with an empty transactionId (13:03:41) and Giorgio accepted both with
            // HTTP 200. Nothing is lost by waiting — the hooks fire again once the meta lands, which is
            // exactly what produced the correct call two seconds later.
            if ( 'cardcom' === $profile ) {
                $txn = $this->resolve_cardcom_transaction_id_for_payload( $order );
                if ( '' === $txn || '0' === $txn ) {
                    $this->oc_storeos_wc_log(
                        'notice',
                        sprintf( 'OrderPayment v2: not sending — Cardcom transaction id not saved yet. order_id=%d', (int) $order_id ),
                        array( 'order_id' => (int) $order_id )
                    );
                    return;
                }
            }

            $payload      = $this->build_order_payment_webhook_v2_payload( $order );
            $payload_hash = md5( wp_json_encode( $payload ) );

            $this->oc_storeos_wc_log(
                'info',
                sprintf(
                    'OrderPayment v2: ready to send. order_id=%d profile=%s payment=%s wc_txn=%s cardcom_meta=%s capture=%s payload_status=%s',
                    (int) $order_id,
                    $profile,
                    $order->get_payment_method_title() . ' / ' . $order->get_payment_method(),
                    (string) $order->get_transaction_id(),
                    (string) $order->get_meta( self::META_CARDCOM_PAYMENT_ID, true ),
                    $this->get_cardcom_capture_state( $order ),
                    isset( $payload['status'] ) ? (string) $payload['status'] : ''
                ),
                array(
                    'order_id' => (int) $order_id,
                    'profile' => $profile,
                    'payload_keys' => implode( ',', array_keys( $payload ) ),
                )
            );

            if ( isset( self::$payment_webhook_v2_ok_payload_hash[ $order_id ] )
                && self::$payment_webhook_v2_ok_payload_hash[ $order_id ] === $payload_hash ) {
                $this->oc_storeos_wc_log(
                    'info',
                    sprintf( 'OrderPayment v2: skip duplicate payload hash (already sent OK this request). order_id=%d', (int) $order_id ),
                    array( 'order_id' => (int) $order_id )
                );
                return;
            }

            // Same check, but surviving the request: the static array above is rebuilt per process, so
            // an identical payload sent from the next request went out again (three times on 18347).
            // Escape hatch, since this skip has no expiry: delete the meta key on the order to force a
            // resend, or turn the check off for a site with
            // add_filter( 'oc_storeos_skip_identical_payment_webhook', '__return_false' ).
            $skip_identical = (bool) apply_filters( 'oc_storeos_skip_identical_payment_webhook', true, $order, $payload );
            $sent_hash      = (string) $this->get_order_meta_uncached( $order_id, self::META_PAYMENT_WEBHOOK_V2_HASH );

            if ( $skip_identical && '' !== $sent_hash && $sent_hash === $payload_hash ) {
                $this->oc_storeos_wc_log(
                    'info',
                    sprintf( 'OrderPayment v2: skip duplicate payload hash (identical payload already accepted). order_id=%d', (int) $order_id ),
                    array( 'order_id' => (int) $order_id )
                );
                return;
            }

            $this->send_order_payment_webhook_v2_request( $order, $payload, $options );
        } finally {
            $this->release_lock( $lock_key );
            unset( self::$payment_webhook_v2_dispatching[ $order_id ] );
        }
    }

    /**
     * Cardcom payment profile for Giorgio OrderPayment (gateway id and/or Cardcom deal meta on the order).
     *
     * @param WC_Order $order Order.
     * @return string 'cardcom'|'unknown'
     */
    protected function resolve_storeos_payment_gateway_profile( WC_Order $order ) {
        $method            = (string) $order->get_payment_method();
        $cardcom_deal      = trim( (string) $order->get_meta( self::META_CARDCOM_PAYMENT_ID, true ) );
        $cardcom_ready     = class_exists( 'WC_Gateway_Cardcom' );
        $payplus_tx_uid    = trim( (string) $order->get_meta( self::META_PAYPLUS_TRANSACTION_UID, true ) );
        $payplus_ready     = class_exists( 'WC_PayPlus_Gateway' );

        if ( self::GATEWAY_CARDCOM === $method && $cardcom_ready ) {
            $profile = 'cardcom';
        } elseif ( '' !== $cardcom_deal ) {
            // Deal meta (label "Cardcom Payment ID") even if gateway class loads later or slug differs.
            $profile = 'cardcom';
        } elseif ( self::is_payplus_card_gateway( $method ) && $payplus_ready ) {
            $profile = 'payplus';
        } elseif ( '' !== $payplus_tx_uid ) {
            // transaction_uid even if the gateway class loads later or the id string differs.
            $profile = 'payplus';
        } else {
            $profile = 'unknown';
        }

        return (string) apply_filters( 'oc_storeos_payment_gateway_profile', $profile, $order );
    }

    /**
     * Cardcom invoice / document number from order meta (woo-cardcom-payment-gateway).
     *
     * @param WC_Order $order Order.
     * @return string Trimmed non-empty string, or ''.
     */
    protected function get_cardcom_invoice_number_for_order_payment( WC_Order $order ) {
        if ( ! $order instanceof WC_Order ) {
            return '';
        }
        $keys = array( 'initial_document_no', 'InvoiceNumber', '_invoice_number' );
        foreach ( $keys as $key ) {
            $raw = $order->get_meta( $key, true );
            if ( '' === $raw || null === $raw ) {
                continue;
            }
            $value = trim( (string) $raw );
            if ( '' === $value || '0' === $value ) {
                continue;
            }
            return $value;
        }
        return '';
    }

    /**
     * Cardcom transaction id for outgoing payloads (Order + OrderPayment v2), newest DB row first.
     *
     * After a Capture Charge the gateway rewrites {@see META_CARDCOM_PAYMENT_ID} /
     * {@see META_CARDCOM_INTERNAL_DEAL_NUMBER} (and the order transaction id) with the capture's NEW
     * deal number — the original J5/suspended deal keeps answering as a "hold" at Cardcom forever.
     * Payloads built from a cached order instance in the same request as the capture still carried
     * the pre-capture deal number, so Giorgio's charge verification queried the hold and raised false
     * "charged ₪0" mismatch alarms on paid orders (Zano-Dagim). Reading the NEWEST database row,
     * uncached ({@see get_order_meta_values_uncached}), returns the capture's id once it exists and
     * the hold's id (the only one there is) before the capture — same duplicate-row rule as
     * {@see get_cardcom_capture_state}.
     *
     * @param WC_Order $order Order.
     * @return string Transaction id, or '' when none is known.
     */
    protected function resolve_cardcom_transaction_id_for_payload( WC_Order $order ) {
        $order_id = $order->get_id();

        foreach ( array( self::META_CARDCOM_PAYMENT_ID, self::META_CARDCOM_INTERNAL_DEAL_NUMBER ) as $meta_key ) {
            $values = $this->get_order_meta_values_uncached( $order_id, $meta_key );
            if ( ! empty( $values ) ) {
                $newest = trim( (string) end( $values ) );
                if ( '' !== $newest && '0' !== $newest ) {
                    return $newest;
                }
            }
        }

        // Cached fallback — keeps the previous behaviour when the uncached query finds nothing
        // (e.g. the meta only exists on the in-memory instance and was not saved yet).
        $transaction_id = trim( (string) $order->get_meta( self::META_CARDCOM_PAYMENT_ID, true ) );
        if ( '' === $transaction_id ) {
            $transaction_id = trim( (string) $order->get_meta( self::META_CARDCOM_INTERNAL_DEAL_NUMBER, true ) );
        }
        return $transaction_id;
    }

    /**
     * OrderPayment v2 body: Cardcom transaction id via {@see resolve_cardcom_transaction_id_for_payload};
     * optional {@see get_cardcom_invoice_number_for_order_payment} inside payment;
     * {@see resolve_payment_label_for_payload} as payment.paymentGateway (same as outgoing order paymentlabel).
     *
     * `status` is driven by {@see get_cardcom_capture_state}, NOT by the presence of the deal number:
     * the deal number is written when the J5 hold is placed and survives a failed capture, so reading
     * it as proof of payment reported orders to Giorgio as charged when only the hold existed.
     * A hold whose capture did not go through is reported as `failed` + `gatewayPaymentStatus:
     * authorized`, so Giorgio can tell "money never moved" apart from "no card details at all".
     *
     * @param WC_Order $order Order.
     *
     * @return array
     */
    protected function build_order_payment_webhook_v2_payload( WC_Order $order ) {
        $profile         = $this->resolve_storeos_payment_gateway_profile( $order );
        $options         = $this->get_options();
        $payment_gateway = $this->resolve_payment_label_for_payload( $order, $options );

        if ( 'cardcom' === $profile ) {
            $transaction_id = $this->resolve_cardcom_transaction_id_for_payload( $order );

            $capture_state = $this->get_cardcom_capture_state( $order );

            // Giorgio-owns-capture: the gateway never captures here, so `not_captured` is the normal,
            // permanent state of a live hold — not a failed charge. Report the hold (with the token
            // handover) and never claim a final charge; Giorgio charges and pushes the result back.
            if ( $this->giorgio_owns_cardcom_capture() ) {
                $handover = $this->get_giorgio_capture_handover_fields( $order );
                $payload  = array(
                    'orderId' => (int) $order->get_id(),
                    'status'  => ( '' !== $transaction_id ) ? 'success' : 'failed',
                );
                $payment_block = array_merge(
                    array(
                        'transactionId'    => '' !== $transaction_id ? $transaction_id : null,
                        'paymentGateway'   => 'cardcom',
                        'authorizedAmount' => (float) $order->get_total(),
                    ),
                    $handover
                );
                foreach ( $payment_block as $k => $v ) {
                    if ( null === $v ) {
                        unset( $payment_block[ $k ] );
                    }
                }
                $payload['payment']              = $payment_block;
                $payload['gatewayPaymentStatus'] = 'authorized';
                $payload['gatewayIsFinished']    = 'false';
                $payload['isFinished']           = 'false';
                return $this->apply_order_payment_webhook_v2_common_fields( $order, $payload );
            }

            if ( 'not_captured' === $capture_state ) {
                // Hold placed, charge did not go through. Never report this as paid.
                $status = 'failed';
            } else {
                // 'captured', or 'unknown' for flows that never write the flag (direct/token charge) —
                // those keep the previous deal-number behaviour.
                $status = ( '' !== $transaction_id ) ? 'success' : 'failed';
            }

            $payload = array(
                'orderId' => (int) $order->get_id(),
                'status'  => $status,
            );

            if ( 'success' === $status ) {
                $total_amount = (float) $order->get_total();
                $invoice_no   = $this->get_cardcom_invoice_number_for_order_payment( $order );

                $payment_block = array(
                    'transactionId'    => $transaction_id,
                    'paymentGateway'   => 'cardcom',
                    'amount'           => $total_amount,
                    'invoiceNumber'    => '' !== $invoice_no ? $invoice_no : null,
                );

                foreach ( $payment_block as $k => $v ) {
                    if ( null === $v ) {
                        unset( $payment_block[ $k ] );
                    }
                }

                $payload['payment'] = $payment_block;
                $payload['gatewayPaymentStatus'] = 'authorized';
                $payload['gatewayIsFinished']    = 'false';
                // Giorgio: mark final charge (likiut) as finished outside the payment object.
                // Driven by the capture flag; the WC status alone is not proof — Giorgio itself pushes
                // `completed` over REST, which would otherwise self-confirm an uncharged order.
                if ( 'captured' === $capture_state ) {
                    $payload['isFinished'] = 'true';
                } else {
                    $payload['isFinished'] = ( 'completed' === (string) $order->get_status() ) ? 'true' : 'false';
                }
            } else {
                $payload['payment'] = array(
                    'paymentGateway' => 'cardcom',
                );
                $payload['gatewayIsFinished'] = 'false';
                $payload['isFinished']        = 'false';

                if ( 'not_captured' === $capture_state ) {
                    // There IS a valid hold on the card — the capture is what failed.
                    $payload['gatewayPaymentStatus'] = 'authorized';
                    $payload['failureReason']        = 'cardcom_capture_not_confirmed';
                }
            }

            return $this->apply_order_payment_webhook_v2_common_fields( $order, $payload );
        }

        // PayPlus: Giorgio always owns capture for this gateway (no legacy "vendor plugin captures"
        // mode exists, unlike Cardcom) — a hold is the normal, permanent state until Giorgio charges
        // and pushes the result back. Mirrors the Cardcom giorgio-owns-capture branch above exactly,
        // swapping token+tokenExpiry+approvalNumber for the single transactionUid.
        if ( 'payplus' === $profile && $this->giorgio_owns_payplus_capture() ) {
            $transaction_uid = $this->get_newest_order_meta_value( $order, self::META_PAYPLUS_TRANSACTION_UID );
            $handover         = $this->get_giorgio_payplus_capture_handover_fields( $order );

            $payload = array(
                'orderId' => (int) $order->get_id(),
                'status'  => ( '' !== $transaction_uid ) ? 'success' : 'failed',
            );
            $payment_block = array_merge(
                array(
                    'transactionId'    => '' !== $transaction_uid ? $transaction_uid : null,
                    // The order's own id (…-applepay / …-googlepay for a wallet) so Giorgio can show the wallet.
                    'paymentGateway'   => self::is_payplus_card_gateway( $order->get_payment_method() ) ? (string) $order->get_payment_method() : self::GATEWAY_PAYPLUS,
                    'authorizedAmount' => (float) $order->get_total(),
                ),
                $handover
            );
            foreach ( $payment_block as $k => $v ) {
                if ( null === $v ) {
                    unset( $payment_block[ $k ] );
                }
            }
            $payload['payment']              = $payment_block;
            $payload['gatewayPaymentStatus'] = 'authorized';
            $payload['gatewayIsFinished']    = 'false';
            $payload['isFinished']           = 'false';
            return $this->apply_order_payment_webhook_v2_common_fields( $order, $payload );
        }

        $payload = array(
            'orderId' => (int) $order->get_id(),
            'status'  => 'failed',
        );
        if ( '' !== $payment_gateway ) {
            $payload['payment'] = array(
                'paymentGateway' => $payment_gateway,
            );
        }
        return $this->apply_order_payment_webhook_v2_common_fields( $order, $payload );
    }

    /**
     * POST payment webhook v2 to Giorgio (does not use order sync meta / notes).
     *
     * @param WC_Order $order   Order.
     * @param array    $payload JSON body.
     * @param array    $options Plugin options.
     */
    protected function send_order_payment_webhook_v2_request( WC_Order $order, array $payload, array $options ) {
        $endpoint = trailingslashit( $options['api_base_url'] ) . 'WooCommerce/OrderPayment';
        $oid      = (int) $order->get_id();

        $payload_json = wp_json_encode( $payload ); 
        if ( false === $payload_json ) {
            $payload_json = ''; 
        }

        $this->oc_storeos_wc_log(
            'info',
            sprintf(
                'OrderPayment v2: POST %s order_id=%d payload_status=%s',
                $endpoint,
                $oid,
                isset( $payload['status'] ) ? (string) $payload['status'] : ''
            ),
            array(
                'orderId'     => $oid,
                'payloadJson' => $payload_json,
            )
        );

        // Full OrderPayment (capture-stage) payload to the dedicated outgoing log.
        $this->log_rest_outgoing_order(
            array(
                'time_utc' => gmdate( 'c' ),
                'result'   => 'outgoing_payment_payload',
                'endpoint' => $endpoint,
                'order_id' => $oid,
                'payload'  => $payload,
            )
        );

        $args = array(
            'method'      => 'POST',
            'timeout'     => 20,
            'headers'     => array(
                'Content-Type' => 'application/json',
                'X-Api-Key'    => $options['api_token'],
                // Some Giorgio endpoints require Bearer auth in addition to X-Api-Key.
            ),
            'body'        => $payload_json,
            'data_format' => 'body',
        );

        // Debug logs (plain PHP error_log): show request details with redacted API key.
        $headers_for_log = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array();
        if ( isset( $headers_for_log['X-Api-Key'] ) ) {
            $headers_for_log['X-Api-Key'] = '***redacted***';
        }
        if ( isset( $headers_for_log['Authorization'] ) ) {
            $headers_for_log['Authorization'] = '***redacted***';
        }
        $this->maybe_debug_log(
            sprintf(
                '[OC Giorgio] OrderPayment v2 request: order_id=%d endpoint=%s headers=%s body_prefix=%s',
                $oid,
                $endpoint,
                wp_json_encode( $headers_for_log ),
                substr( (string) $payload_json, 0, 2000 )
            )
        );

        $response = wp_remote_post( $endpoint, $args );

        if ( is_wp_error( $response ) ) {
            $this->maybe_debug_log( sprintf( '[OC Giorgio] OrderPayment v2 response: WP_Error. order_id=%d err=%s', $oid, $response->get_error_message() ) );
            $this->oc_storeos_wc_log(
                'error',
                sprintf( 'OrderPayment v2: HTTP transport error. order_id=%d err=%s', $oid, $response->get_error_message() ),
                array( 'order_id' => $oid )
            );
            $this->send_outgoing_debug_email(
                sprintf( 'Giorgio — CAPTURE (order %d) — TRANSPORT ERROR', $oid ),
                "=== STAGE: CAPTURE — POST /WooCommerce/OrderPayment ===\n\n"
                    . "PAYLOAD SENT:\n" . (string) $payload_json . "\n\n"
                    . "TRANSPORT ERROR:\n" . $response->get_error_message()
            );
            $this->log_payment_webhook_v2_error( $order->get_id(), $response->get_error_message() );
            return;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $resp_body = wp_remote_retrieve_body( $response );
        $resp_decoded = json_decode( (string) $resp_body, true );
        $this->log_rest_outgoing_order(
            array(
                'time_utc' => gmdate( 'c' ),
                'result'   => 'outgoing_payment_response',
                'order_id' => $oid,
                'http'     => $code,
                'response' => is_array( $resp_decoded ) ? $resp_decoded : substr( (string) $resp_body, 0, 4000 ),
            )
        );
        // Second of the two debug emails per credit order: CAPTURE (payload + Giorgio's response).
        $this->send_outgoing_debug_email(
            sprintf( 'Giorgio — CAPTURE (order %d) — HTTP %d', $oid, $code ),
            "=== STAGE: CAPTURE — POST /WooCommerce/OrderPayment ===\n\n"
                . "PAYLOAD SENT:\n" . (string) $payload_json . "\n\n"
                . "GIORGIO RESPONSE (HTTP " . $code . "):\n" . (string) $resp_body
        );
        $resp_headers = function_exists( 'wp_remote_retrieve_headers' ) ? wp_remote_retrieve_headers( $response ) : null;
        $resp_headers_arr = is_object( $resp_headers ) && method_exists( $resp_headers, 'getAll' ) ? $resp_headers->getAll() : ( is_array( $resp_headers ) ? $resp_headers : array() );
        $this->maybe_debug_log(
            sprintf(
                '[OC Giorgio] OrderPayment v2 response: order_id=%d http=%d headers=%s body_prefix=%s',
                $oid,
                $code,
                wp_json_encode( $resp_headers_arr ),
                substr( (string) $resp_body, 0, 2000 )
            )
        );
        if ( $code >= 200 && $code < 300 ) {
            $this->oc_storeos_wc_log(
                'info',
                sprintf( 'OrderPayment v2: remote OK HTTP %d. order_id=%d', $code, $oid ),
                array( 'order_id' => $oid )
            );
            $accepted_hash = md5( (string) wp_json_encode( $payload ) );
            $this->mark_payment_webhook_v2_ok( $order->get_id(), $accepted_hash );
            self::$payment_webhook_v2_ok_payload_hash[ $order->get_id() ] = $accepted_hash;

            $order_note = wc_get_order( $oid );
            if ( $order_note instanceof WC_Order ) {
                $reported = isset( $payload['status'] ) ? (string) $payload['status'] : '';
                $order_note->add_order_note(
                    sprintf(
                    /* translators: 1: HTTP status code, 2: payload status (e.g. success/failed). */
                        __( 'Giorgio: עדכון תשלום (OrderPayment) נשלח חזרה למערכת והתקבל בהצלחה (HTTP %1$d, סטטוס בדיווח: %2$s).', 'oc-storeos-integration' ),                        $code,
                        '' !== $reported ? $reported : '—'
                    ),
                    false,
                    false
                );
            }

            return;
        }

        $body = $resp_body;
        $this->oc_storeos_wc_log(
            'error',
            sprintf( 'OrderPayment v2: remote error HTTP %d. order_id=%d body=%s', $code, $oid, substr( $body, 0, 500 ) ),
            array( 'order_id' => $oid )
        );
        $this->log_payment_webhook_v2_error( $order->get_id(), 'HTTP ' . $code . ' — ' . $body );
    }

    /**
     * @param int    $order_id Order ID.
     * @param string $message  Error message.
     */
    protected function log_payment_webhook_v2_error( $order_id, $message ) {
        $this->set_order_meta_safe( $order_id, array(
            '_oc_storeos_payment_webhook_v2_error' => $message,
            '_oc_storeos_payment_webhook_v2_at'    => current_time( 'mysql' ),
        ) );

        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            $this->maybe_debug_log( sprintf( 'OC Giorgio OrderPayment v2 webhook error (order %d): %s', $order_id, $message ) );
        }
    }

    /**
     * @param int    $order_id     Order ID.
     * @param string $payload_hash Hash of the payload Giorgio accepted, persisted so the next request
     *                             can recognise an identical resend. {@see META_PAYMENT_WEBHOOK_V2_HASH}.
     */
    protected function mark_payment_webhook_v2_ok( $order_id, $payload_hash = '' ) {
        $meta = array(
            '_oc_storeos_payment_webhook_v2_error' => '',
            '_oc_storeos_payment_webhook_v2_at'    => current_time( 'mysql' ),
        );

        if ( '' !== (string) $payload_hash ) {
            $meta[ self::META_PAYMENT_WEBHOOK_V2_HASH ] = (string) $payload_hash;
        }

        $this->set_order_meta_safe( $order_id, $meta );
    }

    /**
     * HPOS-safe order meta write. Persists meta via the order object so it works under both legacy
     * post storage and custom order tables. Uses save_meta_data() (not save()) so it does not re-fire
     * order-save hooks — important to avoid recursion with the woocommerce_update_order trigger.
     *
     * @param int                  $order_id Order ID.
     * @param array<string, mixed> $meta     key => value pairs.
     * @return bool True when saved.
     */
    protected function set_order_meta_safe( $order_id, array $meta ) {
        $order = wc_get_order( (int) $order_id );
        if ( ! $order instanceof WC_Order ) {
            return false;
        }
        foreach ( $meta as $key => $value ) {
            $order->update_meta_data( (string) $key, $value );
        }
        $order->save_meta_data();
        return true;
    }

    /**
     * Handle payment complete event (API 2: OrderPayment).
     *
     * @param int $order_id Order ID.
     */
    public function handle_payment_complete( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        $options = $this->get_options();
        if ( empty( $options['api_base_url'] ) || empty( $options['api_token'] ) ) {
            return;
        }

        $this->send_order_payment_to_api( $order, $options );
    }

    /**
     * Build and send payment payload to external API (OrderPayment).
     *
     * @param WC_Order $order   Order object.
     * @param array    $options Plugin options.
     */
    protected function send_order_payment_to_api( $order, $options ) {
        if ( ! $order instanceof WC_Order ) {
            return;
        }

        $order_number = (string) $order->get_id();

        // Try to infer amount and paidAt from order data.
        $amount  = (float) $order->get_total();
        $paid_at = $order->get_date_paid();

        $payload = array(
            'orderNumber'     => $order_number,
            'siteId'          => ! empty( $options['site_id'] ) ? (string) $options['site_id'] : null,
            'invoiceNumber'   => $order->get_meta( '_invoice_number', true ),
            'paymentReference'=> $order->get_transaction_id(),
            'clearanceNumber' => $order->get_meta( '_payment_clearance_number', true ),
            'amount'          => $amount,
            'paidAt'          => $paid_at ? $paid_at->date( 'c' ) : current_time( 'c' ),
        );

        $endpoint = trailingslashit( $options['api_base_url'] ) . 'WooCommerce/OrderPayment';

        $args = array(
            'method'      => 'POST',
            'timeout'     => 20,
            'headers'     => array(
                'X-Api-Key'     => $options['api_token'],
                'Authorization' => 'Bearer ' . $options['api_token'],
                'Content-Type'  => 'application/json',
            ),
            'body'        => wp_json_encode( $payload ),
            'data_format' => 'body',
        );

        $response = wp_remote_post( $endpoint, $args );

        if ( is_wp_error( $response ) ) {
            $this->log_order_error( $order->get_id(), 'Payment sync error: ' . $response->get_error_message() );
            return;
        }

        $code = wp_remote_retrieve_response_code( $response );
        if ( $code < 200 || $code >= 300 ) {
            $body = wp_remote_retrieve_body( $response );
            $this->log_order_error( $order->get_id(), 'Payment sync HTTP ' . $code . ' - ' . $body );
        }
    }

    /**
     * Mark order as synced.
     *
     * @param int $order_id Order ID.
     */
    protected function mark_order_synced( $order_id, $http_status = null, $response_body_raw = null ) {
        $synced_at = current_time( 'mysql' );
        $this->set_order_meta_safe( $order_id, array(
            self::META_SYNCED    => 1,
            self::META_LAST_ERR  => '',
            self::META_LAST_SYNC => $synced_at,
        ) );

        // Add an internal order note as a visible indicator in admin.
        $order = wc_get_order( $order_id );
        if ( $order instanceof WC_Order ) {
            $order->add_order_note(
                sprintf(
                /* translators: %s is a datetime in mysql format */
                    __( 'ההזמנה סונכרנה ל‑Giorgio בהצלחה (%s).', 'oc-storeos-integration' ),
                    $synced_at
                ),
                false,
                false
            );

            if ( null !== $http_status && null !== $response_body_raw ) {
                $resp = is_string( $response_body_raw ) ? $response_body_raw : wp_json_encode( $response_body_raw, JSON_UNESCAPED_UNICODE );
                $resp = trim( (string) $resp );
                if ( '' !== $resp ) {
                    // Keep order note bounded to avoid bloating wp_comments.
                    $max_len = 2000;
                    if ( strlen( $resp ) > $max_len ) {
                        $resp = substr( $resp, 0, $max_len ) . '…';
                    }

//                    $order->add_order_note(
//                        sprintf(
//                            /* translators: 1: HTTP status code, 2: response body (truncated). */
//                            __( 'Giorgio response (HTTP %1$d): %2$s', 'oc-storeos-integration' ),
//                            (int) $http_status,
//                            $resp
//                        ),
//                        false,
//                        false
//                    );
                }
            }
        }
    }

    /**
     * Log order sync error.
     *
     * @param int    $order_id Order ID.
     * @param string $message  Error message.
     */
    protected function log_order_error( $order_id, $message ) {
        $this->set_order_meta_safe( $order_id, array(
            self::META_SYNCED    => 0,
            self::META_LAST_ERR  => $message,
            self::META_LAST_SYNC => current_time( 'mysql' ),
        ) );

        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            $this->maybe_debug_log( sprintf( 'OC Giorgio Integration error for order %d: %s', $order_id, $message ) );
        }
    }

}

/**
 * Info icon HTML after the configurable percentage-fee cart label (empty for other fees).
 *
 * @param object $fee WC_Cart_Fee or compatible.
 *
 * @return string
 */
function oc_storeos_get_weight_fee_tooltip_icon_html( $fee ) {
    if ( ! class_exists( 'OC_StoreOS_Integration' ) ) {
        return '';
    }

    return OC_StoreOS_Integration::get_instance()->get_weight_fee_tooltip_icon_html( $fee );
}
