<?php
/**
 * Copyright (C) 2017-present, Meta, Inc.
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; version 2 of the License.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * @package FacebookPixelPlugin
 */

namespace FacebookPixelPlugin\Core;

defined( 'ABSPATH' ) || die( 'Direct access not allowed' );

/**
 * Cookie-backed signals state for frontend event gating.
 *
 * Mirrors WooCommerce\Facebook\Signals in the facebook-for-woocommerce plugin
 * and the frontend FacebookSignal JS API. These implementations share the
 * cookie name, state values and hold/release semantics. This plugin’s AJAX
 * actions and nonce are scoped to Meta pixel for WordPress.
 *
 * @see https://github.com/woocommerce/facebook-for-woocommerce/blob/trunk/includes/Signals.php
 * @see ../../js/facebook_signal.js
 */
class Signals {
    const COOKIE_NAME          = 'wc_facebook_signals_state';
    const AJAX_ACTION          = 'fbpix_set_pixel_signals';
    const NONCE_ACTION         = 'fbpix_signals_state_nonce';
    const NONCE_REFRESH_ACTION = 'fbpix_refresh_signals_nonce';
    const INVALID_NONCE_CODE   = 'invalid_nonce';
    const STATE_ACTIVE         = 'active';
    const STATE_HELD           = 'held';

    /**
     * Register AJAX handlers.
     */
    public function __construct() {
        add_action(
            'wp_ajax_' . self::AJAX_ACTION,
            array( $this, 'handle_update_state' )
        );
        add_action(
            'wp_ajax_nopriv_' . self::AJAX_ACTION,
            array( $this, 'handle_update_state' )
        );
        add_action( 'wp_ajax_' . self::NONCE_REFRESH_ACTION, array( $this, 'handle_refresh_nonce' ) );
        add_action( 'wp_ajax_nopriv_' . self::NONCE_REFRESH_ACTION, array( $this, 'handle_refresh_nonce' ) );
    }

    /**
     * Whether this site requires a browser consent provider before Pixel fires.
     * This is a site setting, unlike the PHP renderer's per-visitor state.
     *
     * @return bool
     */
    public static function requires_browser_consent() {
        return (bool) apply_filters( 'facebook_signals_require_browser_consent', false );
    }

    /**
     * Provide a nonce for this browser session, without reading or changing
     * any event or consent state. Custom headers cannot be sent by a cross-site
     * form, and a browser from another origin must not be able to read this.
     *
     * @return void
     */
    public function handle_refresh_nonce() {
        nocache_headers();
        header( 'Cache-Control: private, no-store, max-age=0' );

        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
        $header = isset( $_SERVER['HTTP_X_FBPIX_NONCE_REFRESH'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FBPIX_NONCE_REFRESH'] ) ) : '';
        $site   = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) : '';
        $origin = get_http_origin();

        if ( 'POST' !== $method || '1' !== $header || ( '' !== $site && 'same-origin' !== $site )
            || ( $origin && ! is_allowed_http_origin( $origin ) ) ) {
            wp_send_json_error( array( 'code' => 'forbidden' ), 403 );
            return;
        }

        wp_send_json_success( array( 'nonce' => wp_create_nonce( self::NONCE_ACTION ) ) );
    }

    /**
     * Get current signals state.
     *
     * @return string|null 'active', 'held', or null when unset.
     */
    public static function get_signal_state() {
        if ( ! isset( $_COOKIE[ self::COOKIE_NAME ] ) ) {
            return null;
        }

        $state = sanitize_text_field(
            wp_unslash( $_COOKIE[ self::COOKIE_NAME ] )
        );

        if ( in_array( $state, array( self::STATE_ACTIVE, self::STATE_HELD ), true ) ) {
            return $state;
        }

        return null;
    }

    /**
     * Whether signals are currently active.
     *
     * @return bool
     */
    public static function is_signals_active() {
        return self::STATE_ACTIVE === self::get_signal_state();
    }

    /**
     * Whether signals should be held.
     *
     * @return bool
     */
    public static function should_hold_signals() {
        return self::STATE_HELD === self::get_signal_state();
    }

    /**
     * Persist the signal state via AJAX.
     *
     * Expected POST params:
     *  - security : nonce
     *  - state    : 'active' or 'held'
     *
     * @return void
     */
    public function handle_update_state() {
        if ( false === check_ajax_referer( self::NONCE_ACTION, 'security', false ) ) {
            wp_send_json_error( array( 'code' => self::INVALID_NONCE_CODE ), 403 );
            return;
        }

        $state = self::normalize_state(
            isset( $_POST['state'] )
                ? sanitize_text_field( wp_unslash( $_POST['state'] ) )
                : null
        );

        if ( self::STATE_HELD === $state ) {
            FacebookSignalState::hold();
        } else {
            FacebookSignalState::release();
        }

        wp_send_json_success(
            array(
                'state' => $state,
            )
        );
    }

    /**
     * Normalize an incoming state value to a canonical STATE_ACTIVE / STATE_HELD.
     *
     * Anything that is not exactly 'active' (case-insensitive) becomes 'held'.
     *
     * @param string|null $raw Raw input value.
     *
     * @return string
     */
    private static function normalize_state( $raw ) {
        if ( null === $raw ) {
            return self::STATE_HELD;
        }

        $candidate = strtolower( $raw );

        return self::STATE_ACTIVE === $candidate ? self::STATE_ACTIVE : self::STATE_HELD;
    }
}
