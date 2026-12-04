<?php
/**
 * Bassfit Perú - Pasarela de Pago Multi-Proveedor Autoadministrable (WooCommerce)
 *
 * Pre-conectada para Perú (PEN + IGV 18% sin doble descuento de stock):
 * 1. Izipay Perú (MiCuentaWeb REST API V4 + Krypton Embedded + HMAC-SHA256)
 * 2. Mercado Pago Perú (Checkout Pro API v1 + Verificación Server-to-Server)
 * 3. Culqi Perú (Orders & Charges API v2 + Culqi Checkout v4)
 * 4. Pay-me (Alignet) / Niubiz / EasyPay (Adaptador estándar REST + HMAC-SHA256)
 * 5. Yape, Plin y Transferencia Bancaria (automático vía pasarela o manual on-hold)
 *
 * Estado por defecto: DESACTIVADO (`online_payments_enabled = false`) y modo `sandbox`.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! interface_exists( 'Bassfit_Payment_Gateway_Adapter' ) ) :
interface Bassfit_Payment_Gateway_Adapter {
    public function get_id();
    public function is_configured( array $settings );
    public function create_payment_session( WC_Order $order, array $settings, $method_id );
    public function verify_webhook_signature( $raw_body, array $headers, array $settings );
    public function parse_webhook_event( $raw_body );
}
endif;

if ( ! class_exists( 'Bassfit_Izipay_Adapter' ) ) :
class Bassfit_Izipay_Adapter implements Bassfit_Payment_Gateway_Adapter {

    const SANDBOX_API_BASE = 'https://api.micuentaweb.pe';
    const STATIC_JS_URL    = 'https://static.micuentaweb.pe/static/js/krypton-client/V4.0/stable/kr-payment-form.min.js';
    const STATIC_CSS_URL   = 'https://static.micuentaweb.pe/static/js/krypton-client/V4.0/ext/classic.css';
    const STATIC_EXT_JS    = 'https://static.micuentaweb.pe/static/js/krypton-client/V4.0/ext/classic.js';

    public function get_id() {
        return 'izipay';
    }

    public function is_configured( array $settings ) {
        return ! empty( $settings['merchant_id'] )
            && ! empty( $settings['public_key'] )
            && ! empty( $settings['secret_key'] )
            && ! empty( $settings['webhook_secret'] );
    }

    public function create_payment_session( WC_Order $order, array $settings, $method_id ) {
        if ( ! $this->is_configured( $settings ) ) {
            return new WP_Error(
                'bassfit_gateway_unconfigured',
                'La pasarela Izipay no tiene todas las credenciales configuradas (Código de Comercio, Public Key, Secret Key y Clave HMAC-SHA256) en WordPress > Pasarela de pago.',
                array( 'status' => 503 )
            );
        }

        $mode     = ( isset( $settings['mode'] ) && 'production' === $settings['mode'] ) ? 'production' : 'sandbox';
        $api_base = ! empty( $settings['api_base_url'] ) ? untrailingslashit( $settings['api_base_url'] ) : self::SANDBOX_API_BASE;
        $endpoint = $api_base . '/api-payment/V4/Charge/CreatePayment';

        $amount_cents = (int) round( (float) $order->get_total() * 100 );
        if ( $amount_cents <= 0 ) {
            return new WP_Error( 'bassfit_invalid_amount', 'El monto del pedido debe ser mayor a cero.', array( 'status' => 400 ) );
        }

        $email   = $order->get_billing_email() ?: 'cliente@bassfitperu.com';
        $payload = array(
            'amount'   => $amount_cents,
            'currency' => 'PEN',
            'orderId'  => 'PED-' . $order->get_id(),
            'customer' => array(
                'email'          => $email,
                'billingDetails' => array(
                    'firstName'   => $order->get_billing_first_name() ?: 'Cliente',
                    'lastName'    => $order->get_billing_last_name() ?: 'Bassfit',
                    'phoneNumber' => $order->get_billing_phone() ?: '+51999999999',
                    'address'     => $order->get_billing_address_1() ?: 'Lima',
                    'country'     => 'PE',
                    'city'        => $order->get_billing_city() ?: 'Lima',
                ),
            ),
        );

        $resp = wp_remote_post( $endpoint, array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode( $settings['merchant_id'] . ':' . $settings['secret_key'] ),
                'Content-Type'  => 'application/json',
            ),
            'body'    => wp_json_encode( $payload ),
        ) );

        if ( is_wp_error( $resp ) ) {
            return new WP_Error( 'bassfit_gateway_connection_error', 'Error conectando con Izipay: ' . $resp->get_error_message(), array( 'status' => 502 ) );
        }

        $code = wp_remote_retrieve_response_code( $resp );
        $body = json_decode( wp_remote_retrieve_body( $resp ), true );

        if ( $code < 200 || $code >= 300 || ! is_array( $body ) || 'SUCCESS' !== ( $body['status'] ?? '' ) || empty( $body['answer']['formToken'] ) ) {
            $err_msg = $body['answer']['errorMessage'] ?? ( $body['answer']['detailedErrorMessage'] ?? 'Credenciales rechazadas o error al iniciar sesión en Izipay.' );
            return new WP_Error( 'bassfit_gateway_session_failed', 'Error Izipay: ' . $err_msg, array( 'status' => 502 ) );
        }

        return array(
            'provider'   => 'izipay',
            'flow'       => 'izipay_embedded',
            'mode'       => $mode,
            'method'     => $method_id,
            'orderId'    => $order->get_id(),
            'orderKey'   => $order->get_order_key(),
            'currency'   => 'PEN',
            'total'      => (float) $order->get_total(),
            'formToken'  => $body['answer']['formToken'],
            'publicKey'  => $settings['public_key'],
            'krJsUrl'    => self::STATIC_JS_URL,
            'krCssUrl'   => self::STATIC_CSS_URL,
            'krExtJsUrl' => self::STATIC_EXT_JS,
            'webhookUrl' => rest_url( 'bassfit/v1/webhooks/payments' ),
            'verifyUrl'  => '/api/payments/verify-izipay',
        );
    }

    public static function verify_kr_hash( $kr_answer, $kr_hash, $hmac_key ) {
        if ( '' === (string) $kr_answer || '' === (string) $kr_hash || '' === (string) $hmac_key ) {
            return false;
        }
        $normalized = str_replace( '\\/', '/', (string) $kr_answer );
        $expected   = hash_hmac( 'sha256', $normalized, (string) $hmac_key );
        return hash_equals( strtolower( $expected ), strtolower( trim( (string) $kr_hash ) ) );
    }

    public function verify_webhook_signature( $raw_body, array $headers, array $settings ) {
        $secret = (string) ( $settings['webhook_secret'] ?? '' );
        if ( '' === $secret ) {
            return false;
        }
        $parsed = array();
        parse_str( (string) $raw_body, $parsed );
        if ( ! empty( $parsed['kr-answer'] ) && ! empty( $parsed['kr-hash'] ) ) {
            return self::verify_kr_hash( $parsed['kr-answer'], $parsed['kr-hash'], $secret );
        }
        return false;
    }

    public function parse_webhook_event( $raw_body ) {
        $parsed = array();
        parse_str( (string) $raw_body, $parsed );
        if ( ! empty( $parsed['kr-answer'] ) ) {
            $ans = json_decode( str_replace( '\\/', '/', $parsed['kr-answer'] ), true );
            return is_array( $ans ) ? $ans : array();
        }
        return array();
    }
}
endif;

if ( ! class_exists( 'Bassfit_MercadoPago_Adapter' ) ) :
/**
 * Adaptador oficial para Mercado Pago Perú (Checkout Pro + Verificación API v1).
 */
class Bassfit_MercadoPago_Adapter implements Bassfit_Payment_Gateway_Adapter {

    const API_BASE = 'https://api.mercadopago.com';

    public function get_id() {
        return 'mercadopago';
    }

    public function is_configured( array $settings ) {
        return ! empty( $settings['secret_key'] ); // Access Token de Mercado Pago
    }

    public function create_payment_session( WC_Order $order, array $settings, $method_id ) {
        if ( ! $this->is_configured( $settings ) ) {
            return new WP_Error(
                'bassfit_mp_unconfigured',
                'Mercado Pago no tiene el Access Token (Secret Key) configurado en WordPress > Pasarela de pago.',
                array( 'status' => 503 )
            );
        }

        $mode  = ( isset( $settings['mode'] ) && 'production' === $settings['mode'] ) ? 'production' : 'sandbox';
        $items = array();
        $running_sum = 0.0;
        foreach ( $order->get_items() as $item ) {
            $qty = max( 1, (int) $item->get_quantity() );
            $unit_price = round( (float) $item->get_total() / $qty, 2 );
            $items[] = array(
                'title'       => $item->get_name(),
                'quantity'    => $qty,
                'currency_id' => 'PEN',
                'unit_price'  => $unit_price,
            );
            $running_sum += $unit_price * $qty;
        }
        foreach ( $order->get_fees() as $fee ) {
            $fee_amt = round( (float) $fee->get_total(), 2 );
            if ( $fee_amt > 0 ) {
                $items[] = array(
                    'title'       => $fee->get_name() ?: 'Cargo adicional',
                    'quantity'    => 1,
                    'currency_id' => 'PEN',
                    'unit_price'  => $fee_amt,
                );
                $running_sum += $fee_amt;
            }
        }
        $tax_total = round( (float) $order->get_total_tax(), 2 );
        if ( $tax_total > 0 ) {
            $items[] = array(
                'title'       => 'IGV (18% Perú)',
                'quantity'    => 1,
                'currency_id' => 'PEN',
                'unit_price'  => $tax_total,
            );
            $running_sum += $tax_total;
        }
        $ship_total = round( (float) $order->get_shipping_total(), 2 );
        if ( $ship_total > 0 ) {
            $items[] = array(
                'title'       => 'Envío',
                'quantity'    => 1,
                'currency_id' => 'PEN',
                'unit_price'  => $ship_total,
            );
            $running_sum += $ship_total;
        }
        $order_total = round( (float) $order->get_total(), 2 );
        $delta = round( $order_total - $running_sum, 2 );
        if ( abs( $delta ) > 0.001 && abs( $delta ) <= 1.00 && ! empty( $items ) ) {
            if ( $delta > 0 ) {
                $items[] = array(
                    'title'       => 'Ajuste por redondeo',
                    'quantity'    => 1,
                    'currency_id' => 'PEN',
                    'unit_price'  => $delta,
                );
            } else {
                $items = array(
                    array(
                        'title'       => 'Pedido Bassfit #PED-' . $order->get_id(),
                        'quantity'    => 1,
                        'currency_id' => 'PEN',
                        'unit_price'  => $order_total,
                    ),
                );
            }
        }

        $return_base = home_url( '/' );
        $payload     = array(
            'items'              => $items,
            'external_reference' => 'PED-' . $order->get_id(),
            'payer'              => array(
                'email' => $order->get_billing_email() ?: 'cliente@bassfitperu.com',
                'name'  => $order->get_billing_first_name() ?: 'Cliente',
            ),
            'back_urls'          => array(
                'success' => add_query_arg( array( 'bf_pay_return' => 'mercadopago', 'orderId' => $order->get_id(), 'orderKey' => $order->get_order_key() ), $return_base ),
                'pending' => add_query_arg( array( 'bf_pay_return' => 'mercadopago', 'orderId' => $order->get_id(), 'orderKey' => $order->get_order_key() ), $return_base ),
                'failure' => add_query_arg( array( 'bf_pay_return' => 'mercadopago', 'orderId' => $order->get_id(), 'orderKey' => $order->get_order_key() ), $return_base ),
            ),
            'auto_return'        => 'approved',
            'notification_url'   => add_query_arg( 'provider', 'mercadopago', rest_url( 'bassfit/v1/webhooks/payments' ) ),
        );

        $resp = wp_remote_post( self::API_BASE . '/checkout/preferences', array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $settings['secret_key'],
                'Content-Type'  => 'application/json',
            ),
            'body'    => wp_json_encode( $payload ),
        ) );

        if ( is_wp_error( $resp ) ) {
            return new WP_Error( 'bassfit_mp_conn_err', 'Error conectando con Mercado Pago: ' . $resp->get_error_message(), array( 'status' => 502 ) );
        }

        $code = wp_remote_retrieve_response_code( $resp );
        $body = json_decode( wp_remote_retrieve_body( $resp ), true );
        $url  = ( 'sandbox' === $mode && ! empty( $body['sandbox_init_point'] ) ) ? $body['sandbox_init_point'] : ( $body['init_point'] ?? '' );

        if ( $code < 200 || $code >= 300 || empty( $url ) ) {
            return new WP_Error( 'bassfit_mp_session_err', 'Error Mercado Pago: ' . ( $body['message'] ?? 'No se pudo generar la preferencia de pago.' ), array( 'status' => 502 ) );
        }

        if ( ! empty( $body['id'] ) ) {
            $order->update_meta_data( '_bassfit_mp_preference_id', sanitize_text_field( (string) $body['id'] ) );
            $order->save();
        }

        return array(
            'provider'    => 'mercadopago',
            'flow'        => 'redirect_url',
            'mode'        => $mode,
            'method'      => $method_id,
            'orderId'     => $order->get_id(),
            'orderKey'    => $order->get_order_key(),
            'currency'    => 'PEN',
            'total'       => (float) $order->get_total(),
            'redirectUrl' => $url,
            'webhookUrl'  => add_query_arg( 'provider', 'mercadopago', rest_url( 'bassfit/v1/webhooks/payments' ) ),
        );
    }

    public function verify_webhook_signature( $raw_body, array $headers, array $settings ) {
        return ! empty( $settings['secret_key'] ); // Se verifica consultando /v1/payments/{id} directo a Mercado Pago
    }

    public function parse_webhook_event( $raw_body ) {
        $data = json_decode( (string) $raw_body, true );
        return is_array( $data ) ? $data : array();
    }
}
endif;

if ( ! class_exists( 'Bassfit_Culqi_Adapter' ) ) :
/**
 * Adaptador oficial para Culqi Perú (Orders API v2 + Culqi Checkout v4).
 */
class Bassfit_Culqi_Adapter implements Bassfit_Payment_Gateway_Adapter {

    const API_BASE   = 'https://api.culqi.com/v2';
    const CHECKOUT_JS = 'https://checkout.culqi.com/js/v4';

    public function get_id() {
        return 'culqi';
    }

    public function is_configured( array $settings ) {
        return ! empty( $settings['public_key'] ) && ! empty( $settings['secret_key'] );
    }

    public function create_payment_session( WC_Order $order, array $settings, $method_id ) {
        if ( ! $this->is_configured( $settings ) ) {
            return new WP_Error(
                'bassfit_culqi_unconfigured',
                'Culqi no tiene Public Key y Secret Key configuradas en WordPress > Pasarela de pago.',
                array( 'status' => 503 )
            );
        }

        $mode         = ( isset( $settings['mode'] ) && 'production' === $settings['mode'] ) ? 'production' : 'sandbox';
        $amount_cents = (int) round( (float) $order->get_total() * 100 );

        $order_payload = array(
            'amount'          => $amount_cents,
            'currency_code'   => 'PEN',
            'description'     => 'Pedido Bassfit #PED-' . $order->get_id(),
            'order_number'    => 'PED-' . $order->get_id() . '-' . time(),
            'client_details'  => array(
                'first_name'   => $order->get_billing_first_name() ?: 'Cliente',
                'last_name'    => $order->get_billing_last_name() ?: 'Bassfit',
                'email'        => $order->get_billing_email() ?: 'cliente@bassfitperu.com',
                'phone_number' => preg_replace( '/[^0-9]/', '', $order->get_billing_phone() ?: '999999999' ),
            ),
            'expiration_date' => time() + 1200,
            'confirm'         => false,
        );

        $resp = wp_remote_post( self::API_BASE . '/orders', array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $settings['secret_key'],
                'Content-Type'  => 'application/json',
            ),
            'body'    => wp_json_encode( $order_payload ),
        ) );

        if ( is_wp_error( $resp ) ) {
            return new WP_Error( 'bassfit_culqi_conn_err', 'Error conectando con Culqi: ' . $resp->get_error_message(), array( 'status' => 502 ) );
        }

        $code = wp_remote_retrieve_response_code( $resp );
        $body = json_decode( wp_remote_retrieve_body( $resp ), true );

        if ( $code < 200 || $code >= 300 || empty( $body['id'] ) ) {
            return new WP_Error( 'bassfit_culqi_err', 'Error Culqi: ' . ( $body['user_message'] ?? ( $body['merchant_message'] ?? 'No se pudo iniciar la orden en Culqi.' ) ), array( 'status' => 502 ) );
        }

        $order->update_meta_data( '_bassfit_culqi_order_id', sanitize_text_field( (string) $body['id'] ) );
        $order->update_meta_data( '_bassfit_culqi_order_number', $order_payload['order_number'] );
        $order->save();

        return array(
            'provider'     => 'culqi',
            'flow'         => 'culqi_checkout',
            'mode'         => $mode,
            'method'       => $method_id,
            'orderId'      => $order->get_id(),
            'orderKey'     => $order->get_order_key(),
            'currency'     => 'PEN',
            'total'        => (float) $order->get_total(),
            'amountCents'  => $amount_cents,
            'publicKey'    => $settings['public_key'],
            'culqiOrderId' => $body['id'],
            'culqiJsUrl'   => self::CHECKOUT_JS,
            'verifyUrl'    => '/api/payments/verify-culqi',
            'webhookUrl'   => add_query_arg( 'provider', 'culqi', rest_url( 'bassfit/v1/webhooks/payments' ) ),
        );
    }

    public function verify_webhook_signature( $raw_body, array $headers, array $settings ) {
        return ! empty( $settings['secret_key'] );
    }

    public function parse_webhook_event( $raw_body ) {
        $data = json_decode( (string) $raw_body, true );
        return is_array( $data ) ? $data : array();
    }
}
endif;

if ( ! class_exists( 'Bassfit_Generic_Gateway_Adapter' ) ) :
/**
 * Adaptador estándar HMAC-SHA256 para Pay-me (Alignet), Niubiz o EasyPay.
 */
class Bassfit_Generic_Gateway_Adapter implements Bassfit_Payment_Gateway_Adapter {

    private $provider_id;

    public function __construct( $provider_id ) {
        $this->provider_id = sanitize_key( $provider_id );
    }

    public function get_id() {
        return $this->provider_id;
    }

    public function is_configured( array $settings ) {
        return ! empty( $settings['merchant_id'] )
            && ! empty( $settings['public_key'] )
            && ! empty( $settings['secret_key'] )
            && ! empty( $settings['api_base_url'] );
    }

    public function create_payment_session( WC_Order $order, array $settings, $method_id ) {
        if ( ! $this->is_configured( $settings ) ) {
            return new WP_Error(
                'bassfit_generic_unconfigured',
                sprintf( 'La pasarela %s requiere Código de Comercio, Public Key, Secret Key y URL Base API en WordPress > Pasarela de pago.', strtoupper( $this->provider_id ) ),
                array( 'status' => 503 )
            );
        }

        $mode     = ( isset( $settings['mode'] ) && 'production' === $settings['mode'] ) ? 'production' : 'sandbox';
        $endpoint = untrailingslashit( $settings['api_base_url'] ) . '/sessions';

        $resp = wp_remote_post( $endpoint, array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $settings['secret_key'],
                'Content-Type'  => 'application/json',
            ),
            'body'    => wp_json_encode( array(
                'merchantId'  => $settings['merchant_id'],
                'orderId'     => $order->get_id(),
                'orderNumber' => 'PED-' . $order->get_id(),
                'amount'      => round( (float) $order->get_total(), 2 ),
                'currency'    => 'PEN',
                'method'      => $method_id,
                'mode'        => $mode,
                'webhookUrl'  => add_query_arg( 'provider', $this->provider_id, rest_url( 'bassfit/v1/webhooks/payments' ) ),
            ) ),
        ) );

        if ( is_wp_error( $resp ) ) {
            return new WP_Error( 'bassfit_generic_conn_err', 'Error conectando con la pasarela: ' . $resp->get_error_message(), array( 'status' => 502 ) );
        }

        $code = wp_remote_retrieve_response_code( $resp );
        $body = json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( $code < 200 || $code >= 300 || empty( $body['checkoutUrl'] ) ) {
            return new WP_Error( 'bassfit_generic_session_err', $body['error'] ?? 'No se pudo iniciar sesión en la pasarela.', array( 'status' => 502 ) );
        }

        return array(
            'provider'    => $this->provider_id,
            'flow'        => 'redirect_url',
            'mode'        => $mode,
            'method'      => $method_id,
            'orderId'     => $order->get_id(),
            'orderKey'    => $order->get_order_key(),
            'currency'    => 'PEN',
            'total'       => (float) $order->get_total(),
            'redirectUrl' => $body['checkoutUrl'],
            'webhookUrl'  => add_query_arg( 'provider', $this->provider_id, rest_url( 'bassfit/v1/webhooks/payments' ) ),
        );
    }

    public function verify_webhook_signature( $raw_body, array $headers, array $settings ) {
        $secret = (string) ( $settings['webhook_secret'] ?? '' );
        if ( '' === $secret ) {
            return false;
        }
        $signature = '';
        foreach ( $headers as $k => $v ) {
            $lk = strtolower( (string) $k );
            if ( in_array( $lk, array( 'x-signature', 'x-easypay-signature', 'x-bassfit-signature' ), true ) ) {
                $signature = is_array( $v ) ? (string) reset( $v ) : (string) $v;
                break;
            }
        }
        if ( '' === $signature ) {
            return false;
        }
        return hash_equals( strtolower( hash_hmac( 'sha256', (string) $raw_body, $secret ) ), strtolower( trim( $signature ) ) );
    }

    public function parse_webhook_event( $raw_body ) {
        $data = json_decode( (string) $raw_body, true );
        return is_array( $data ) ? $data : array();
    }
}
endif;

if ( ! class_exists( 'Bassfit_Payments_Manager' ) ) :
class Bassfit_Payments_Manager {

    const OPTION_KEY = 'bassfit_online_payments_settings';

    /** @var array<string, Bassfit_Payment_Gateway_Adapter> */
    private $adapters = array();

    public function __construct() {
        $this->register_adapter( new Bassfit_Izipay_Adapter() );
        $this->register_adapter( new Bassfit_MercadoPago_Adapter() );
        $this->register_adapter( new Bassfit_Culqi_Adapter() );
        $this->register_adapter( new Bassfit_Generic_Gateway_Adapter( 'payme' ) );
        $this->register_adapter( new Bassfit_Generic_Gateway_Adapter( 'niubiz' ) );
        $this->register_adapter( new Bassfit_Generic_Gateway_Adapter( 'easypay' ) );

        add_action( 'admin_menu', array( $this, 'register_admin_menu' ), 60 );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
        add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
        add_action( 'add_meta_boxes', array( $this, 'register_order_payment_metabox' ) );
        add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_order_tracking_metabox' ), 20, 1 );
    }

    public function register_adapter( Bassfit_Payment_Gateway_Adapter $adapter ) {
        $this->adapters[ $adapter->get_id() ] = $adapter;
    }

    public static function get_default_settings() {
        return array(
            'online_payments_enabled' => false, // DESACTIVADO POR DEFECTO
            'mode'                    => 'sandbox', // sandbox | production
            'primary_provider'        => 'izipay', // izipay | mercadopago | culqi | payme | niubiz | easypay
            'api_base_url'            => '',
            'merchant_id'             => '',
            'public_key'              => '',
            'secret_key'              => '',
            'webhook_secret'          => '',
            'auto_wallets_via_gateway'=> false,
            'methods'                 => array(
                'cards'         => false,
                'bank_transfer' => false,
                'yape'          => false,
                'plin'          => false,
            ),
            'manual_instructions'     => array(
                'bank_name'      => '',
                'account_number' => '',
                'cci'            => '',
                'account_holder' => '',
                'ruc'            => '',
                'yape_number'    => '',
                'yape_holder'    => '',
                'yape_qr_url'    => '',
                'plin_number'    => '',
                'plin_holder'    => '',
                'plin_qr_url'    => '',
            ),
        );
    }

    public static function get_settings() {
        $saved = get_option( self::OPTION_KEY, array() );
        if ( ! is_array( $saved ) ) {
            $saved = array();
        }
        $defaults = self::get_default_settings();
        $merged   = array_merge( $defaults, $saved );
        $merged['methods']             = array_merge( $defaults['methods'], is_array( $merged['methods'] ?? null ) ? $merged['methods'] : array() );
        $merged['manual_instructions'] = array_merge( $defaults['manual_instructions'], is_array( $merged['manual_instructions'] ?? null ) ? $merged['manual_instructions'] : array() );
        return $merged;
    }

    public static function is_online_payments_enabled() {
        $s = self::get_settings();
        return ! empty( $s['online_payments_enabled'] );
    }

    public function get_public_methods_payload() {
        $s = self::get_settings();
        if ( empty( $s['online_payments_enabled'] ) ) {
            return array(
                'enabled'  => false,
                'mode'     => $s['mode'],
                'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'PEN',
                'igvRate'  => 0.18,
                'methods'  => array(),
            );
        }

        $m        = $s['manual_instructions'];
        $provider = $s['primary_provider'];
        $adapter  = $this->adapters[ $provider ] ?? null;
        $gw_ready = $adapter ? $adapter->is_configured( $s ) : false;
        $auto_gw  = ! empty( $s['auto_wallets_via_gateway'] ) && $gw_ready;
        $active   = array();

        if ( ! empty( $s['methods']['cards'] ) ) {
            $active[] = array(
                'id'       => 'cards',
                'label'    => 'Tarjetas de Crédito / Débito',
                'provider' => $provider,
                'flow'     => 'gateway_auto',
                'details'  => array(
                    'provider'   => $provider,
                    'mode'       => $s['mode'],
                    'configured' => $gw_ready,
                ),
            );
        }

        if ( ! empty( $s['methods']['yape'] ) ) {
            $active[] = array(
                'id'       => 'yape',
                'label'    => 'Yape',
                'provider' => $auto_gw ? $provider : 'yape',
                'flow'     => $auto_gw ? 'gateway_auto' : 'manual_on_hold',
                'details'  => array(
                    'autoGateway' => $auto_gw,
                    'provider'    => $provider,
                    'number'      => $m['yape_number'],
                    'holder'      => $m['yape_holder'],
                    'qrUrl'       => $m['yape_qr_url'],
                ),
            );
        }

        if ( ! empty( $s['methods']['plin'] ) ) {
            $active[] = array(
                'id'       => 'plin',
                'label'    => 'Plin',
                'provider' => $auto_gw ? $provider : 'plin',
                'flow'     => $auto_gw ? 'gateway_auto' : 'manual_on_hold',
                'details'  => array(
                    'autoGateway' => $auto_gw,
                    'provider'    => $provider,
                    'number'      => $m['plin_number'],
                    'holder'      => $m['plin_holder'],
                    'qrUrl'       => $m['plin_qr_url'],
                ),
            );
        }

        if ( ! empty( $s['methods']['bank_transfer'] ) ) {
            $active[] = array(
                'id'       => 'bank_transfer',
                'label'    => 'Transferencia Bancaria',
                'provider' => $auto_gw ? $provider : 'woocommerce_bacs',
                'flow'     => $auto_gw ? 'gateway_auto' : 'manual_on_hold',
                'details'  => array(
                    'autoGateway'   => $auto_gw,
                    'provider'      => $provider,
                    'bankName'      => $m['bank_name'],
                    'accountHolder' => $m['account_holder'],
                    'accountNumber' => $m['account_number'],
                    'cci'           => $m['cci'],
                    'ruc'           => $m['ruc'],
                ),
            );
        }

        return array(
            'enabled'  => ! empty( $active ),
            'mode'     => $s['mode'],
            'provider' => $provider,
            'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'PEN',
            'igvRate'  => 0.18,
            'methods'  => $active,
        );
    }

    public function register_rest_routes() {
        register_rest_route( 'bassfit/v1', '/payment-methods', array(
            'methods'             => 'GET',
            'callback'            => array( $this, 'rest_get_payment_methods' ),
            'permission_callback' => '__return_true',
        ) );

        register_rest_route( 'bassfit/v1', '/payments/verify-izipay', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'rest_verify_izipay' ),
            'permission_callback' => '__return_true',
        ) );

        register_rest_route( 'bassfit/v1', '/payments/verify-culqi', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'rest_verify_culqi' ),
            'permission_callback' => '__return_true',
        ) );

        register_rest_route( 'bassfit/v1', '/webhooks/payments', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'rest_handle_webhook' ),
            'permission_callback' => '__return_true',
        ) );

        register_rest_route( 'bassfit/v1', '/orders/status', array(
            'methods'             => 'GET',
            'callback'            => array( $this, 'rest_get_order_status' ),
            'permission_callback' => '__return_true',
        ) );
    }

    public function rest_get_payment_methods() {
        return new WP_REST_Response( $this->get_public_methods_payload(), 200 );
    }

    public static function build_order_summary( WC_Order $order ) {
        $items = array();
        foreach ( $order->get_items() as $item ) {
            $qty = (int) $item->get_quantity();
            $items[] = array(
                'name'      => $item->get_name(),
                'quantity'  => $qty,
                'unitPrice' => $qty > 0 ? round( (float) $item->get_total() / $qty, 2 ) : 0,
                'lineTotal' => round( (float) $item->get_total(), 2 ),
            );
        }

        $wc_status = $order->get_status();
        $stage     = (string) $order->get_meta( '_bassfit_tracking_stage' );
        $is_paid   = in_array( $wc_status, array( 'processing', 'completed' ), true );

        if ( '' === $stage ) {
            if ( 'completed' === $wc_status ) {
                $stage = 'shipped';
            } elseif ( 'processing' === $wc_status ) {
                $stage = 'payment_confirmed';
            } else {
                $stage = 'received';
            }
        }

        $payment_status_labels = array(
            'pending'    => 'Pendiente de pago',
            'on-hold'    => 'Pendiente de verificación',
            'processing' => 'Pago confirmado',
            'completed'  => 'Pago confirmado y entregado',
            'failed'     => 'Pago rechazado',
            'cancelled'  => 'Pedido cancelado',
            'refunded'   => 'Reembolsado',
        );

        $order_stages = array( 'received', 'payment_confirmed', 'preparing', 'shipped' );
        $active_idx   = array_search( $stage, $order_stages, true );
        if ( false === $active_idx ) {
            $active_idx = 0;
        }

        return array(
            'orderId'            => $order->get_id(),
            'orderNumber'        => '#PED-' . $order->get_id(),
            'orderKey'           => $order->get_order_key(),
            'wcStatus'           => $wc_status,
            'paymentStatusLabel' => $payment_status_labels[ $wc_status ] ?? ucfirst( $wc_status ),
            'isPaid'             => $is_paid,
            'paymentMethod'      => $order->get_payment_method_title() ?: 'Pendiente',
            'paymentChannel'     => (string) $order->get_meta( '_bassfit_payment_channel' ),
            'transactionId'      => $order->get_transaction_id(),
            'currency'           => $order->get_currency(),
            'total'              => round( (float) $order->get_total(), 2 ),
            'items'              => $items,
            'trackingStage'      => $stage,
            'trackingSteps'      => array(
                array( 'key' => 'received',          'label' => 'Recibido',          'done' => ! in_array( $wc_status, array( 'failed', 'cancelled' ), true ) ),
                array( 'key' => 'payment_confirmed', 'label' => 'Pago confirmado',   'done' => $is_paid && $active_idx >= 1 ),
                array( 'key' => 'preparing',         'label' => 'Preparando pedido', 'done' => $is_paid && $active_idx >= 2 ),
                array( 'key' => 'shipped',           'label' => 'Enviado',           'done' => $is_paid && $active_idx >= 3 ),
            ),
        );
    }

    public function attach_payment_to_order( WC_Order $order, $payment_method ) {
        $s = self::get_settings();

        if ( 'PEN' !== $order->get_currency() ) {
            $order->set_currency( 'PEN' );
        }

        if ( empty( $payment_method ) || 'whatsapp' === $payment_method ) {
            $order->update_meta_data( '_bassfit_payment_channel', 'whatsapp' );
            $order->update_meta_data( '_bassfit_tracking_stage', 'received' );
            $order->save();
            return array(
                'channel' => 'whatsapp',
                'status'  => $order->get_status(),
                'summary' => self::build_order_summary( $order ),
            );
        }

        if ( empty( $s['online_payments_enabled'] ) ) {
            return new WP_Error( 'bassfit_payments_disabled', 'Los pagos online se encuentran desactivados.', array( 'status' => 503 ) );
        }

        if ( empty( $s['methods'][ $payment_method ] ) ) {
            return new WP_Error( 'bassfit_payment_method_disabled', 'El método de pago seleccionado no está activo.', array( 'status' => 400 ) );
        }

        $order->update_meta_data( '_bassfit_payment_channel', sanitize_key( $payment_method ) );
        $order->update_meta_data( '_bassfit_payment_mode', $s['mode'] );
        $order->update_meta_data( '_bassfit_tracking_stage', 'received' );

        $provider = $s['primary_provider'];
        $adapter  = $this->adapters[ $provider ] ?? null;
        $use_gw   = ( 'cards' === $payment_method ) || ( ! empty( $s['auto_wallets_via_gateway'] ) && $adapter && $adapter->is_configured( $s ) );

        if ( $use_gw ) {
            if ( ! $adapter ) {
                return new WP_Error( 'bassfit_adapter_missing', 'Adaptador de pasarela no disponible.', array( 'status' => 503 ) );
            }
            $session = $adapter->create_payment_session( $order, $s, $payment_method );
            if ( is_wp_error( $session ) ) {
                return $session;
            }
            $order->set_payment_method( $provider . '_' . sanitize_key( $payment_method ) );
            $order->set_payment_method_title( strtoupper( $provider ) . ' - ' . ucfirst( str_replace( '_', ' ', $payment_method ) ) );
            $order->update_status( 'pending', sprintf( 'Sesión %s iniciada. Esperando confirmación automática del proveedor.', strtoupper( $provider ) ) );
            $order->save();

            return array(
                'channel' => $payment_method,
                'status'  => 'pending',
                'session' => $session,
                'summary' => self::build_order_summary( $order ),
            );
        }

        $m = $s['manual_instructions'];
        if ( 'bank_transfer' === $payment_method ) {
            $order->set_payment_method( 'bacs' );
            $order->set_payment_method_title( 'Transferencia Bancaria' );
            $order->update_status( 'on-hold', 'Pedido registrado en espera de verificación de transferencia bancaria.' );
            $order->save();
            return array(
                'channel'      => 'bank_transfer',
                'status'       => 'on-hold',
                'instructions' => array(
                    'bankName'      => $m['bank_name'],
                    'accountHolder' => $m['account_holder'],
                    'accountNumber' => $m['account_number'],
                    'cci'           => $m['cci'],
                    'ruc'           => $m['ruc'],
                ),
                'summary'      => self::build_order_summary( $order ),
            );
        }

        $label = 'yape' === $payment_method ? 'Yape' : 'Plin';
        $order->set_payment_method( 'bassfit_' . $payment_method );
        $order->set_payment_method_title( $label );
        $order->update_status( 'on-hold', sprintf( 'Pedido registrado en espera de verificación de %s.', $label ) );
        $order->save();
        return array(
            'channel'      => $payment_method,
            'status'       => 'on-hold',
            'instructions' => array(
                'number' => 'yape' === $payment_method ? $m['yape_number'] : $m['plin_number'],
                'holder' => 'yape' === $payment_method ? $m['yape_holder'] : $m['plin_holder'],
                'qrUrl'  => 'yape' === $payment_method ? $m['yape_qr_url'] : $m['plin_qr_url'],
            ),
            'summary'      => self::build_order_summary( $order ),
        );
    }

    /**
     * Aplica transición de estado segura e idempotente tras verificación auténtica del proveedor.
     */
    private function apply_verified_payment_state( WC_Order $order, $state, $tx_id, $provider_label, $reason = '' ) {
        $current_status = $order->get_status();
        if ( in_array( $current_status, array( 'processing', 'completed', 'refunded' ), true ) ) {
            if ( 'approved' === $state ) {
                return array(
                    'status' => 200,
                    'body'   => array(
                        'approved'   => true,
                        'idempotent' => true,
                        'summary'    => self::build_order_summary( $order ),
                    ),
                );
            }
            $order->add_order_note( sprintf( 'Webhook %s (%s / TX: %s) ignorado porque el pedido ya está en estado %s.', $provider_label, $state, $tx_id, $current_status ) );
            $order->save();
            return array(
                'status' => 200,
                'body'   => array(
                    'approved'          => true,
                    'ignoredOutOfOrder' => true,
                    'summary'           => self::build_order_summary( $order ),
                ),
            );
        }

        if ( '' !== $tx_id ) {
            $order->set_transaction_id( $tx_id );
            $order->update_meta_data( '_bassfit_last_tx_id', $tx_id );
        }

        if ( 'approved' === $state ) {
            $order->update_meta_data( '_bassfit_tracking_stage', 'payment_confirmed' );
            $order->payment_complete( $tx_id );
            $order->add_order_note( sprintf( 'Pago aprobado y verificado por %s. TX: %s', $provider_label, $tx_id ) );
            $order->save();
            return array(
                'status' => 200,
                'body'   => array(
                    'approved' => true,
                    'summary'  => self::build_order_summary( $order ),
                ),
            );
        }

        if ( 'pending' === $state ) {
            $order->update_status( 'on-hold', sprintf( 'Pago pendiente de confirmación en %s. TX: %s', $provider_label, $tx_id ) );
            $order->save();
            return array(
                'status' => 200,
                'body'   => array(
                    'approved' => false,
                    'pending'  => true,
                    'message'  => 'Tu pago está pendiente de confirmación.',
                    'summary'  => self::build_order_summary( $order ),
                ),
            );
        }

        if ( 'cancelled' === $state ) {
            $order->update_status( 'cancelled', sprintf( 'Pago cancelado en %s. %s', $provider_label, $reason ) );
            $order->save();
            return array(
                'status' => 402,
                'body'   => array(
                    'approved' => false,
                    'error'    => 'El pago fue cancelado.',
                    'summary'  => self::build_order_summary( $order ),
                ),
            );
        }

        $order->update_status( 'failed', sprintf( 'Pago rechazado por %s. %s', $provider_label, $reason ) );
        $order->save();
        return array(
            'status' => 402,
            'body'   => array(
                'approved' => false,
                'error'    => $reason ? 'Pago rechazado: ' . $reason : 'El pago fue rechazado o no autorizado.',
                'summary'  => self::build_order_summary( $order ),
            ),
        );
    }

    public function process_izipay_answer( $kr_answer, $kr_hash ) {
        $s = self::get_settings();
        if ( empty( $s['online_payments_enabled'] ) ) {
            return array( 'status' => 503, 'body' => array( 'error' => 'Pagos online desactivados.' ) );
        }
        if ( ! Bassfit_Izipay_Adapter::verify_kr_hash( $kr_answer, $kr_hash, (string) ( $s['webhook_secret'] ?? '' ) ) ) {
            return array( 'status' => 401, 'body' => array( 'error' => 'Firma criptográfica inválida (kr-hash).' ) );
        }

        $ans = json_decode( str_replace( '\\/', '/', (string) $kr_answer ), true );
        if ( ! is_array( $ans ) ) {
            return array( 'status' => 400, 'body' => array( 'error' => 'Formato kr-answer inválido.' ) );
        }

        $order_id = (int) preg_replace( '/[^0-9]/', '', (string) ( $ans['orderDetails']['orderId'] ?? '' ) );
        $order    = wc_get_order( $order_id );
        if ( ! $order ) {
            return array( 'status' => 404, 'body' => array( 'error' => 'Pedido no encontrado.' ) );
        }

        $currency     = strtoupper( (string) ( $ans['orderDetails']['orderCurrency'] ?? '' ) );
        $amount_cents = (int) ( $ans['orderDetails']['orderTotalAmount'] ?? 0 );
        $expected_cts = (int) round( (float) $order->get_total() * 100 );
        if ( 'PEN' !== $currency || abs( $amount_cents - $expected_cts ) > 5 ) {
            return array( 'status' => 400, 'body' => array( 'error' => 'El monto o moneda no coincide con el pedido.' ) );
        }

        $tx            = is_array( $ans['transactions'][0] ?? null ) ? $ans['transactions'][0] : array();
        $tx_id         = sanitize_text_field( (string) ( $tx['uuid'] ?? '' ) );
        $izipay_status = strtoupper( (string) ( $ans['orderStatus'] ?? '' ) );
        $err_msg       = sanitize_text_field( (string) ( $tx['detailedErrorMessage'] ?? ( $tx['errorMessage'] ?? '' ) ) );

        $map = array( 'PAID' => 'approved', 'RUNNING' => 'pending', 'ABANDONED' => 'cancelled' );
        return $this->apply_verified_payment_state( $order, $map[ $izipay_status ] ?? 'failed', $tx_id, 'Izipay', $err_msg );
    }

    public function rest_verify_izipay( WP_REST_Request $request ) {
        $data = $request->get_json_params();
        $res  = $this->process_izipay_answer(
            is_array( $data ) ? (string) ( $data['krAnswer'] ?? ( $data['kr-answer'] ?? '' ) ) : '',
            is_array( $data ) ? (string) ( $data['krHash'] ?? ( $data['kr-hash'] ?? '' ) ) : ''
        );
        return new WP_REST_Response( $res['body'], $res['status'] );
    }

    /**
     * Procesa cargo o verificación de orden directamente con Culqi API v2 (Server-to-Server).
     */
    public function process_culqi_verification( array $data ) {
        $s = self::get_settings();
        if ( empty( $s['online_payments_enabled'] ) || empty( $s['secret_key'] ) ) {
            return array( 'status' => 503, 'body' => array( 'error' => 'Culqi no está activo o configurado.' ) );
        }

        $order_id  = absint( $data['orderId'] ?? 0 );
        $order_key = sanitize_text_field( (string) ( $data['orderKey'] ?? '' ) );
        $token_id  = sanitize_text_field( (string) ( $data['tokenId'] ?? '' ) );
        $culqi_oid = sanitize_text_field( (string) ( $data['culqiOrderId'] ?? '' ) );

        $order = wc_get_order( $order_id );
        if ( ! $order || '' === $order_key || ! hash_equals( $order->get_order_key(), $order_key ) ) {
            return array( 'status' => 404, 'body' => array( 'error' => 'Pedido no encontrado.' ) );
        }

        $amount_cents = (int) round( (float) $order->get_total() * 100 );

        if ( '' !== $token_id ) {
            $resp = wp_remote_post( Bassfit_Culqi_Adapter::API_BASE . '/charges', array(
                'timeout' => 20,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $s['secret_key'],
                    'Content-Type'  => 'application/json',
                ),
                'body'    => wp_json_encode( array(
                    'amount'        => $amount_cents,
                    'currency_code' => 'PEN',
                    'email'         => $order->get_billing_email() ?: 'cliente@bassfitperu.com',
                    'source_id'     => $token_id,
                    'metadata'      => array( 'wc_order_id' => (string) $order->get_id() ),
                ) ),
            ) );
            if ( is_wp_error( $resp ) ) {
                return array( 'status' => 502, 'body' => array( 'error' => 'Error conectando con Culqi.' ) );
            }
            $code = wp_remote_retrieve_response_code( $resp );
            $body = json_decode( wp_remote_retrieve_body( $resp ), true );
            $tx   = sanitize_text_field( (string) ( $body['id'] ?? '' ) );
            if ( $code >= 200 && $code < 300 && 'venta_exitosa' === ( $body['outcome']['type'] ?? '' ) ) {
                return $this->apply_verified_payment_state( $order, 'approved', $tx, 'Culqi' );
            }
            $reason = sanitize_text_field( (string) ( $body['user_message'] ?? ( $body['outcome']['user_message'] ?? 'Cargo rechazado por el banco.' ) ) );
            return $this->apply_verified_payment_state( $order, 'failed', $tx, 'Culqi', $reason );
        }

        if ( '' !== $culqi_oid ) {
            $expected_culqi_oid = (string) $order->get_meta( '_bassfit_culqi_order_id', true );
            if ( '' === $expected_culqi_oid || ! hash_equals( $expected_culqi_oid, $culqi_oid ) ) {
                return array( 'status' => 403, 'body' => array( 'error' => 'La orden de Culqi no pertenece a este pedido.' ) );
            }

            $resp = wp_remote_get( Bassfit_Culqi_Adapter::API_BASE . '/orders/' . rawurlencode( $culqi_oid ), array(
                'timeout' => 20,
                'headers' => array( 'Authorization' => 'Bearer ' . $s['secret_key'] ),
            ) );
            if ( is_wp_error( $resp ) ) {
                return array( 'status' => 502, 'body' => array( 'error' => 'Error consultando la orden en Culqi.' ) );
            }

            $http_code = wp_remote_retrieve_response_code( $resp );
            $body      = json_decode( wp_remote_retrieve_body( $resp ), true );
            if ( $http_code < 200 || $http_code >= 300 || ! is_array( $body ) ) {
                return array( 'status' => 502, 'body' => array( 'error' => 'Respuesta inválida al consultar orden en Culqi.' ) );
            }

            $culqi_currency = strtoupper( (string) ( $body['currency_code'] ?? '' ) );
            $culqi_amount   = (int) ( $body['amount'] ?? 0 );
            $culqi_onum     = (string) ( $body['order_number'] ?? '' );
            $expected_onum  = (string) $order->get_meta( '_bassfit_culqi_order_number', true );

            if ( 'PEN' !== $culqi_currency || abs( $culqi_amount - $amount_cents ) > 5 ) {
                return array( 'status' => 400, 'body' => array( 'error' => 'El monto o moneda de Culqi no coincide con el pedido.' ) );
            }
            if ( '' !== $expected_onum && '' !== $culqi_onum && ! hash_equals( $expected_onum, $culqi_onum ) ) {
                return array( 'status' => 403, 'body' => array( 'error' => 'El número de orden de Culqi no coincide con el pedido.' ) );
            }
            if ( '' === $expected_onum && 0 !== strpos( $culqi_onum, 'PED-' . $order->get_id() . '-' ) ) {
                return array( 'status' => 403, 'body' => array( 'error' => 'El número de orden de Culqi no pertenece al pedido.' ) );
            }

            $st = strtolower( (string) ( $body['state'] ?? '' ) );
            if ( 'paid' === $st ) {
                return $this->apply_verified_payment_state( $order, 'approved', $culqi_oid, 'Culqi' );
            }
            if ( 'expired' === $st || 'deleted' === $st ) {
                return $this->apply_verified_payment_state( $order, 'cancelled', $culqi_oid, 'Culqi' );
            }
            return $this->apply_verified_payment_state( $order, 'pending', $culqi_oid, 'Culqi' );
        }

        return array( 'status' => 400, 'body' => array( 'error' => 'Falta tokenId o culqiOrderId.' ) );
    }

    public function rest_verify_culqi( WP_REST_Request $request ) {
        $data = $request->get_json_params();
        $res  = $this->process_culqi_verification( is_array( $data ) ? $data : array() );
        return new WP_REST_Response( $res['body'], $res['status'] );
    }

    /**
     * Verifica pago directamente en Mercado Pago API v1 (Server-to-Server, nunca confía en el payload suelto).
     */
    private function verify_mercadopago_payment( $mp_payment_id ) {
        $s = self::get_settings();
        if ( empty( $s['online_payments_enabled'] ) || empty( $s['secret_key'] ) ) {
            return array( 'status' => 503, 'body' => array( 'error' => 'Mercado Pago no está activo o configurado.' ) );
        }

        $resp = wp_remote_get( Bassfit_MercadoPago_Adapter::API_BASE . '/v1/payments/' . rawurlencode( (string) $mp_payment_id ), array(
            'timeout' => 20,
            'headers' => array( 'Authorization' => 'Bearer ' . $s['secret_key'] ),
        ) );

        if ( is_wp_error( $resp ) ) {
            return array( 'status' => 502, 'body' => array( 'error' => 'Error consultando Mercado Pago.' ) );
        }

        $body = json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( ! is_array( $body ) || empty( $body['external_reference'] ) ) {
            return array( 'status' => 404, 'body' => array( 'error' => 'Pago no encontrado en Mercado Pago.' ) );
        }

        $order_id = (int) preg_replace( '/[^0-9]/', '', (string) $body['external_reference'] );
        $order    = wc_get_order( $order_id );
        if ( ! $order ) {
            return array( 'status' => 404, 'body' => array( 'error' => 'Pedido no encontrado.' ) );
        }

        if ( 'PEN' !== strtoupper( (string) ( $body['currency_id'] ?? '' ) ) || abs( (float) ( $body['transaction_amount'] ?? 0 ) - (float) $order->get_total() ) > 0.05 ) {
            return array( 'status' => 400, 'body' => array( 'error' => 'Monto o moneda inválida.' ) );
        }

        $mp_status = strtolower( (string) ( $body['status'] ?? '' ) );
        $map       = array(
            'approved'   => 'approved',
            'in_process' => 'pending',
            'pending'    => 'pending',
            'rejected'   => 'failed',
            'cancelled'  => 'cancelled',
        );
        return $this->apply_verified_payment_state( $order, $map[ $mp_status ] ?? 'failed', (string) $mp_payment_id, 'Mercado Pago', (string) ( $body['status_detail'] ?? '' ) );
    }

    public function rest_handle_webhook( WP_REST_Request $request ) {
        $s = self::get_settings();
        if ( empty( $s['online_payments_enabled'] ) ) {
            return new WP_REST_Response( array( 'error' => 'Pagos online desactivados.' ), 503 );
        }

        $provider = sanitize_key( (string) ( $request->get_param( 'provider' ) ?: $s['primary_provider'] ) );
        $raw_body = $request->get_body();

        if ( 'mercadopago' === $provider ) {
            $json  = json_decode( $raw_body, true );
            $mp_id = $json['data']['id'] ?? ( $request->get_param( 'data.id' ) ?? $request->get_param( 'id' ) );
            if ( empty( $mp_id ) ) {
                return new WP_REST_Response( array( 'error' => 'ID de pago Mercado Pago faltante.' ), 400 );
            }
            $res = $this->verify_mercadopago_payment( $mp_id );
            return new WP_REST_Response( $res['body'], $res['status'] );
        }

        if ( 'culqi' === $provider ) {
            $json  = json_decode( $raw_body, true );
            $data  = json_decode( (string) ( $json['data'] ?? '' ), true );
            if ( ! is_array( $data ) ) {
                $data = is_array( $json['data'] ?? null ) ? $json['data'] : array();
            }
            $oid = (int) preg_replace( '/[^0-9]/', '', (string) ( $data['order_number'] ?? ( $data['metadata']['wc_order_id'] ?? '' ) ) );
            $cid = sanitize_text_field( (string) ( $data['id'] ?? '' ) );
            if ( $oid > 0 && '' !== $cid ) {
                $order = wc_get_order( $oid );
                if ( $order ) {
                    $res = $this->process_culqi_verification( array(
                        'orderId'      => $oid,
                        'orderKey'     => $order->get_order_key(),
                        'culqiOrderId' => ( strpos( $cid, 'ord_' ) === 0 ) ? $cid : '',
                    ) );
                    return new WP_REST_Response( $res['body'], $res['status'] );
                }
            }
            return new WP_REST_Response( array( 'error' => 'Evento Culqi no reconocido.' ), 400 );
        }

        // Izipay IPN (kr-answer + kr-hash)
        $parsed = array();
        parse_str( (string) $raw_body, $parsed );
        if ( ! empty( $parsed['kr-answer'] ) && ! empty( $parsed['kr-hash'] ) ) {
            $res = $this->process_izipay_answer( $parsed['kr-answer'], $parsed['kr-hash'] );
            return new WP_REST_Response( $res['body'], $res['status'] );
        }

        // Adaptador genérico (Pay-me / Niubiz / EasyPay) con firma HMAC-SHA256
        $adapter = $this->adapters[ $provider ] ?? null;
        if ( $adapter && $adapter->verify_webhook_signature( $raw_body, $request->get_headers(), $s ) ) {
            $ev     = $adapter->parse_webhook_event( $raw_body );
            $oid    = absint( $ev['wcOrderId'] ?? 0 );
            $order  = wc_get_order( $oid );
            if ( $order ) {
                $map = array(
                    'payment.succeeded' => 'approved',
                    'payment.pending'   => 'pending',
                    'payment.failed'    => 'failed',
                    'payment.cancelled' => 'cancelled',
                );
                $st  = $map[ sanitize_text_field( $ev['eventType'] ?? '' ) ] ?? 'failed';
                if ( 'approved' === $st ) {
                    if ( isset( $ev['currency'] ) && 'PEN' !== strtoupper( (string) $ev['currency'] ) ) {
                        return new WP_REST_Response( array( 'error' => 'Moneda inválida en webhook.' ), 400 );
                    }
                    if ( isset( $ev['amount'] ) && abs( (float) $ev['amount'] - (float) $order->get_total() ) > 0.05 ) {
                        return new WP_REST_Response( array( 'error' => 'Monto inválido en webhook.' ), 400 );
                    }
                }
                $res = $this->apply_verified_payment_state( $order, $st, sanitize_text_field( $ev['transactionId'] ?? '' ), strtoupper( $provider ) );
                return new WP_REST_Response( $res['body'], $res['status'] );
            }
        }

        return new WP_REST_Response( array( 'error' => 'Firma inválida o payload de webhook no reconocido.' ), 401 );
    }

    public function rest_get_order_status( WP_REST_Request $request ) {
        $order_id  = absint( $request->get_param( 'orderId' ) );
        $order_key = sanitize_text_field( (string) $request->get_param( 'orderKey' ) );

        $order = wc_get_order( $order_id );
        if ( ! $order || '' === $order_key || ! hash_equals( $order->get_order_key(), $order_key ) ) {
            return new WP_REST_Response( array( 'error' => 'Pedido no encontrado o clave inválida.' ), 404 );
        }

        // Si el cliente vuelve desde Mercado Pago con payment_id en URL, verificar directo con Mercado Pago
        $mp_pid = sanitize_text_field( (string) ( $request->get_param( 'payment_id' ) ?: $request->get_param( 'collection_id' ) ) );
        if ( '' !== $mp_pid && 'pending' === $order->get_status() ) {
            $this->verify_mercadopago_payment( $mp_pid );
            $order = wc_get_order( $order_id );
        }

        return new WP_REST_Response( array(
            'success' => true,
            'summary' => self::build_order_summary( $order ),
        ), 200 );
    }

    public function register_order_payment_metabox() {
        add_meta_box(
            'bassfit_order_tracking_box',
            'Transacción y Seguimiento Bassfit',
            array( $this, 'render_order_payment_metabox' ),
            array( 'shop_order', 'woocommerce_page_wc-orders' ),
            'side',
            'high'
        );
    }

    public function render_order_payment_metabox( $post_or_order ) {
        $order = ( $post_or_order instanceof WC_Order ) ? $post_or_order : wc_get_order( $post_or_order->ID );
        if ( ! $order ) {
            return;
        }
        $stage = (string) $order->get_meta( '_bassfit_tracking_stage' ) ?: 'received';
        $tx    = $order->get_transaction_id();
        $mode  = (string) $order->get_meta( '_bassfit_payment_mode' );
        wp_nonce_field( 'bassfit_save_tracking', 'bassfit_tracking_nonce' );
        ?>
        <p><strong>Canal:</strong> <?php echo esc_html( $order->get_payment_method_title() ?: 'WhatsApp' ); ?></p>
        <p><strong>Entorno:</strong> <?php echo esc_html( $mode ? strtoupper( $mode ) : 'N/A' ); ?></p>
        <p><strong>ID Transacción:</strong> <?php echo esc_html( $tx ?: 'Sin transacción' ); ?></p>
        <p>
            <label for="bassfit_tracking_stage"><strong>Estado de Seguimiento:</strong></label><br />
            <select name="bassfit_tracking_stage" id="bassfit_tracking_stage" style="width:100%;margin-top:4px;">
                <option value="received" <?php selected( $stage, 'received' ); ?>>1. Recibido</option>
                <option value="payment_confirmed" <?php selected( $stage, 'payment_confirmed' ); ?>>2. Pago confirmado</option>
                <option value="preparing" <?php selected( $stage, 'preparing' ); ?>>3. Preparando pedido</option>
                <option value="shipped" <?php selected( $stage, 'shipped' ); ?>>4. Enviado</option>
            </select>
        </p>
        <?php
    }

    public function save_order_tracking_metabox( $order_id ) {
        if ( empty( $_POST['bassfit_tracking_nonce'] ) || ! wp_verify_nonce( $_POST['bassfit_tracking_nonce'], 'bassfit_save_tracking' ) ) {
            return;
        }
        if ( isset( $_POST['bassfit_tracking_stage'] ) ) {
            $order = wc_get_order( $order_id );
            if ( $order ) {
                $allowed = array( 'received', 'payment_confirmed', 'preparing', 'shipped' );
                $val     = sanitize_key( $_POST['bassfit_tracking_stage'] );
                if ( in_array( $val, $allowed, true ) ) {
                    $order->update_meta_data( '_bassfit_tracking_stage', $val );
                    $order->save();
                }
            }
        }
    }

    public function register_admin_menu() {
        add_menu_page(
            'Pasarela de pago',
            'Pasarela de pago',
            'manage_options',
            'bassfit-pasarela',
            array( $this, 'render_admin_page' ),
            'dashicons-money-alt',
            28
        );
    }

    public function enqueue_admin_assets( $hook ) {
        if ( 'toplevel_page_bassfit-pasarela' !== $hook ) {
            return;
        }
        wp_enqueue_media();
    }

    public function register_settings() {
        register_setting( 'bassfit_payments_group', self::OPTION_KEY, array( $this, 'sanitize_settings' ) );
    }

    public function sanitize_settings( $input ) {
        $in = is_array( $input ) ? $input : array();
        $d  = self::get_default_settings();
        $m  = is_array( $in['manual_instructions'] ?? null ) ? $in['manual_instructions'] : array();

        return array(
            'online_payments_enabled'  => ! empty( $in['online_payments_enabled'] ),
            'mode'                     => ( isset( $in['mode'] ) && 'production' === $in['mode'] ) ? 'production' : 'sandbox',
            'primary_provider'         => sanitize_key( $in['primary_provider'] ?? $d['primary_provider'] ),
            'api_base_url'             => esc_url_raw( $in['api_base_url'] ?? '' ),
            'merchant_id'              => sanitize_text_field( $in['merchant_id'] ?? '' ),
            'public_key'               => sanitize_text_field( $in['public_key'] ?? '' ),
            'secret_key'               => sanitize_text_field( $in['secret_key'] ?? '' ),
            'webhook_secret'           => sanitize_text_field( $in['webhook_secret'] ?? '' ),
            'auto_wallets_via_gateway' => ! empty( $in['auto_wallets_via_gateway'] ),
            'methods'                  => array(
                'cards'         => ! empty( $in['methods']['cards'] ),
                'bank_transfer' => ! empty( $in['methods']['bank_transfer'] ),
                'yape'          => ! empty( $in['methods']['yape'] ),
                'plin'          => ! empty( $in['methods']['plin'] ),
            ),
            'manual_instructions'      => array(
                'bank_name'      => sanitize_text_field( $m['bank_name'] ?? '' ),
                'account_number' => sanitize_text_field( $m['account_number'] ?? '' ),
                'cci'            => sanitize_text_field( $m['cci'] ?? '' ),
                'account_holder' => sanitize_text_field( $m['account_holder'] ?? '' ),
                'ruc'            => sanitize_text_field( $m['ruc'] ?? '' ),
                'yape_number'    => sanitize_text_field( $m['yape_number'] ?? '' ),
                'yape_holder'    => sanitize_text_field( $m['yape_holder'] ?? '' ),
                'yape_qr_url'    => esc_url_raw( $m['yape_qr_url'] ?? '' ),
                'plin_number'    => sanitize_text_field( $m['plin_number'] ?? '' ),
                'plin_holder'    => sanitize_text_field( $m['plin_holder'] ?? '' ),
                'plin_qr_url'    => esc_url_raw( $m['plin_qr_url'] ?? '' ),
            ),
        );
    }

    public function render_admin_page() {
        if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }
        $s   = self::get_settings();
        $m   = $s['manual_instructions'];
        $key = self::OPTION_KEY;
        ?>
        <div class="wrap" style="max-width:960px;">
            <h1 style="font-weight:800;margin-bottom:6px;">Pasarela de pago — Bassfit Perú</h1>
            <p style="font-size:14px;color:#475569;">Todas las pasarelas de Perú (<strong>Izipay, Mercado Pago, Culqi, Pay-me, Niubiz y EasyPay</strong>) ya están pre-conectadas. El cliente solo elige la que contrató, pega sus claves y marca qué métodos desea activar.</p>

            <div style="padding:14px 18px;border-radius:10px;margin:16px 0;background:<?php echo ! empty( $s['online_payments_enabled'] ) ? '#ecfdf5;border:1px solid #10b981' : '#fffbeb;border:1px solid #f59e0b'; ?>;">
                <strong>Estado actual en la web:</strong>
                <?php echo ! empty( $s['online_payments_enabled'] )
                    ? '<span style="color:#047857;font-weight:700;">ACTIVO</span>'
                    : '<span style="color:#b45309;font-weight:700;">DESACTIVADO (Solo WhatsApp activo)</span>'; ?>
                · <strong>Proveedor:</strong> <?php echo esc_html( strtoupper( $s['primary_provider'] ) ); ?>
                · <strong>Entorno:</strong> <?php echo 'production' === $s['mode'] ? 'Producción' : 'Sandbox (Pruebas)'; ?><br />
                <strong>URL Webhook IPN:</strong> <code><?php echo esc_html( add_query_arg( 'provider', $s['primary_provider'], rest_url( 'bassfit/v1/webhooks/payments' ) ) ); ?></code>
            </div>

            <form method="post" action="options.php">
                <?php settings_fields( 'bassfit_payments_group' ); ?>

                <div style="background:#fff;border:1px solid #cbd5e1;border-radius:12px;padding:18px 22px;margin-bottom:18px;">
                    <h2 style="margin-top:0;">1. Interruptor General</h2>
                    <label style="font-size:15px;font-weight:600;display:flex;align-items:center;gap:8px;">
                        <input type="checkbox" name="<?php echo esc_attr( $key ); ?>[online_payments_enabled]" value="1" <?php checked( ! empty( $s['online_payments_enabled'] ) ); ?> />
                        Activar pagos online en la página web de Bassfit
                    </label>
                </div>

                <div style="background:#fff;border:1px solid #cbd5e1;border-radius:12px;padding:18px 22px;margin-bottom:18px;">
                    <h2 style="margin-top:0;">2. Pasarela Automática (Tarjetas, Yape, Plin, Transferencias)</h2>
                    <p><label style="font-weight:600;"><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[methods][cards]" value="1" <?php checked( ! empty( $s['methods']['cards'] ) ); ?> /> Activar pago con Tarjetas</label></p>
                    <p><label style="font-weight:600;"><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[auto_wallets_via_gateway]" value="1" <?php checked( ! empty( $s['auto_wallets_via_gateway'] ) ); ?> /> Verificar también Yape / Plin / Transferencias automáticamente mediante la pasarela seleccionada (requiere que la pasarela contratada los incluya)</label></p>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th>Proveedor Contratado</th>
                            <td>
                                <select name="<?php echo esc_attr( $key ); ?>[primary_provider]">
                                    <option value="izipay" <?php selected( $s['primary_provider'], 'izipay' ); ?>>Izipay Perú (Tarjetas + Yape)</option>
                                    <option value="mercadopago" <?php selected( $s['primary_provider'], 'mercadopago' ); ?>>Mercado Pago Perú (Tarjetas + Yape + PagoEfectivo)</option>
                                    <option value="culqi" <?php selected( $s['primary_provider'], 'culqi' ); ?>>Culqi Perú (Tarjetas + Yape + PagoEfectivo)</option>
                                    <option value="payme" <?php selected( $s['primary_provider'], 'payme' ); ?>>Pay-me / Alignet (Tarjetas + Yape + Plin)</option>
                                    <option value="niubiz" <?php selected( $s['primary_provider'], 'niubiz' ); ?>>Niubiz Perú</option>
                                    <option value="easypay" <?php selected( $s['primary_provider'], 'easypay' ); ?>>EasyPay</option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th>Modo</th>
                            <td>
                                <select name="<?php echo esc_attr( $key ); ?>[mode]">
                                    <option value="sandbox" <?php selected( $s['mode'], 'sandbox' ); ?>>Pruebas (Sandbox)</option>
                                    <option value="production" <?php selected( $s['mode'], 'production' ); ?>>Producción (Cobros reales)</option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th>Código de Comercio / Merchant ID</th>
                            <td><input type="text" class="regular-text" name="<?php echo esc_attr( $key ); ?>[merchant_id]" value="<?php echo esc_attr( $s['merchant_id'] ); ?>" placeholder="Requerido para Izipay / Pay-me / Niubiz" /></td>
                        </tr>
                        <tr>
                            <th>Public Key</th>
                            <td><input type="text" class="regular-text" name="<?php echo esc_attr( $key ); ?>[public_key]" value="<?php echo esc_attr( $s['public_key'] ); ?>" placeholder="Requerido para Izipay / Culqi" /></td>
                        </tr>
                        <tr>
                            <th>Secret Key / Access Token / Password API</th>
                            <td><input type="password" class="regular-text" name="<?php echo esc_attr( $key ); ?>[secret_key]" value="<?php echo esc_attr( $s['secret_key'] ); ?>" placeholder="Requerido para todas las pasarelas" /></td>
                        </tr>
                        <tr>
                            <th>Clave Webhook HMAC-SHA256</th>
                            <td><input type="password" class="regular-text" name="<?php echo esc_attr( $key ); ?>[webhook_secret]" value="<?php echo esc_attr( $s['webhook_secret'] ); ?>" placeholder="Requerido para Izipay / Pay-me / EasyPay" /></td>
                        </tr>
                        <tr>
                            <th>URL Base API (Opcional)</th>
                            <td><input type="url" class="regular-text" name="<?php echo esc_attr( $key ); ?>[api_base_url]" value="<?php echo esc_attr( $s['api_base_url'] ); ?>" placeholder="Solo si tu pasarela usa URL propia" /></td>
                        </tr>
                    </table>
                </div>

                <div style="background:#fff;border:1px solid #cbd5e1;border-radius:12px;padding:18px 22px;margin-bottom:18px;">
                    <h2 style="margin-top:0;">3. Yape (Modo directo / respaldo si no va por pasarela)</h2>
                    <p><label style="font-weight:600;"><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[methods][yape]" value="1" <?php checked( ! empty( $s['methods']['yape'] ) ); ?> /> Activar Yape en la web</label></p>
                    <table class="form-table" role="presentation">
                        <tr><th>Número de Yape</th><td><input type="text" class="regular-text" name="<?php echo esc_attr( $key ); ?>[manual_instructions][yape_number]" value="<?php echo esc_attr( $m['yape_number'] ); ?>" /></td></tr>
                        <tr><th>Nombre del Titular</th><td><input type="text" class="regular-text" name="<?php echo esc_attr( $key ); ?>[manual_instructions][yape_holder]" value="<?php echo esc_attr( $m['yape_holder'] ); ?>" /></td></tr>
                        <tr><th>Código QR de Yape</th><td><input type="url" id="bf_yape_qr_url" class="regular-text" name="<?php echo esc_attr( $key ); ?>[manual_instructions][yape_qr_url]" value="<?php echo esc_attr( $m['yape_qr_url'] ); ?>" /> <button type="button" class="button bf-upload-qr" data-target="bf_yape_qr_url">Subir / Elegir QR</button></td></tr>
                    </table>
                </div>

                <div style="background:#fff;border:1px solid #cbd5e1;border-radius:12px;padding:18px 22px;margin-bottom:18px;">
                    <h2 style="margin-top:0;">4. Plin (Modo directo / respaldo si no va por pasarela)</h2>
                    <p><label style="font-weight:600;"><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[methods][plin]" value="1" <?php checked( ! empty( $s['methods']['plin'] ) ); ?> /> Activar Plin en la web</label></p>
                    <table class="form-table" role="presentation">
                        <tr><th>Número de Plin</th><td><input type="text" class="regular-text" name="<?php echo esc_attr( $key ); ?>[manual_instructions][plin_number]" value="<?php echo esc_attr( $m['plin_number'] ); ?>" /></td></tr>
                        <tr><th>Nombre del Titular</th><td><input type="text" class="regular-text" name="<?php echo esc_attr( $key ); ?>[manual_instructions][plin_holder]" value="<?php echo esc_attr( $m['plin_holder'] ); ?>" /></td></tr>
                        <tr><th>Código QR de Plin</th><td><input type="url" id="bf_plin_qr_url" class="regular-text" name="<?php echo esc_attr( $key ); ?>[manual_instructions][plin_qr_url]" value="<?php echo esc_attr( $m['plin_qr_url'] ); ?>" /> <button type="button" class="button bf-upload-qr" data-target="bf_plin_qr_url">Subir / Elegir QR</button></td></tr>
                    </table>
                </div>

                <div style="background:#fff;border:1px solid #cbd5e1;border-radius:12px;padding:18px 22px;margin-bottom:18px;">
                    <h2 style="margin-top:0;">5. Transferencia Bancaria</h2>
                    <p><label style="font-weight:600;"><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[methods][bank_transfer]" value="1" <?php checked( ! empty( $s['methods']['bank_transfer'] ) ); ?> /> Activar Transferencia Bancaria en la web</label></p>
                    <table class="form-table" role="presentation">
                        <tr><th>Banco</th><td><input type="text" class="regular-text" name="<?php echo esc_attr( $key ); ?>[manual_instructions][bank_name]" value="<?php echo esc_attr( $m['bank_name'] ); ?>" /></td></tr>
                        <tr><th>Titular / Razón Social</th><td><input type="text" class="regular-text" name="<?php echo esc_attr( $key ); ?>[manual_instructions][account_holder]" value="<?php echo esc_attr( $m['account_holder'] ); ?>" /></td></tr>
                        <tr><th>Número de Cuenta</th><td><input type="text" class="regular-text" name="<?php echo esc_attr( $key ); ?>[manual_instructions][account_number]" value="<?php echo esc_attr( $m['account_number'] ); ?>" /></td></tr>
                        <tr><th>CCI (20 dígitos)</th><td><input type="text" class="regular-text" name="<?php echo esc_attr( $key ); ?>[manual_instructions][cci]" value="<?php echo esc_attr( $m['cci'] ); ?>" /></td></tr>
                        <tr><th>RUC / DNI (Opcional)</th><td><input type="text" class="regular-text" name="<?php echo esc_attr( $key ); ?>[manual_instructions][ruc]" value="<?php echo esc_attr( $m['ruc'] ); ?>" /></td></tr>
                    </table>
                </div>

                <?php submit_button( 'Guardar Pasarela de Pago', 'primary large' ); ?>
            </form>
        </div>
        <script>
        jQuery(function($){
            $('.bf-upload-qr').on('click', function(e){
                e.preventDefault();
                var targetId = $(this).data('target');
                var frame = wp.media({ title: 'Seleccionar Código QR', button: { text: 'Usar este QR' }, multiple: false });
                frame.on('select', function(){
                    var att = frame.state().get('selection').first().toJSON();
                    $('#' + targetId).val(att.url);
                });
                frame.open();
            });
        });
        </script>
        <?php
    }
}
endif;
