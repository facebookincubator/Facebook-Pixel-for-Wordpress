<?php
/**
 * Facebook Pixel Plugin FacebookWordpressPixelInjection class.
 *
 * This file contains the main logic for FacebookWordpressPixelInjection.
 *
 * @package FacebookPixelPlugin
 */

/**
 * Define FacebookWordpressPixelInjection class.
 *
 * @return void
 */

/*
* Copyright (C) 2017-present, Meta, Inc.
*
* This program is free software; you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation; version 2 of the License.
* This program is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
* GNU General Public License for more details.
*/

namespace FacebookPixelPlugin\Core;

defined( 'ABSPATH' ) || die( 'Direct access not allowed' );

use FacebookPixelPlugin\Utils\WordPressUtils;

/**
 * Class FacebookWordpressPixelInjection
 */
class FacebookWordpressPixelInjection {
    /**
     * Cache for rendered pixels.
     *
     * @var array
     */
    public static $render_cache = array();

    /**
     * Constructor for the FacebookWordpressPixelInjection class.
     */
    public function __construct() {
    }

    /**
     * Injects Facebook Pixel code into WordPress.
     *
     * This method injects the necessary Facebook Pixel code into WordPress by
     * using the `wp_head` and `wp_footer` actions.
     * It also injects the necessary code for the no-JavaScript
     * version of the Facebook Pixel.
     *
     * @return void
     */
    public function inject() {
        $pixel_id = FacebookWordpressOptions::get_active_pixel_id();
        if ( FacebookPluginUtils::is_positive_integer( $pixel_id ) ) {
            add_action(
                'wp_enqueue_scripts',
                array( $this, 'enqueue_signal_script' )
            );
            add_action(
                'wp_head',
                array( $this, 'inject_pixel_code' )
            );
            add_action(
                'wp_body_open',
                array( $this, 'inject_pixel_noscript_code' )
            );
        }
    }

    /**
     * Injects the Facebook pixel base code, Open Bridge configuration code
     * if CAI is enabled, Facebook pixel initialization code and Facebook
     * pixel page view code.
     *
     * This method is hooked into the `wp_head` action and is responsible
     * for injecting the necessary code to enable the Facebook pixel for
     * the current page. It uses the `FacebookPixel` class to generate
     * the necessary code and injects it into the page.
     *
     * @return void
     */
    public function inject_pixel_code() {
        $pixel_id = FacebookPixel::get_pixel_id();
        if (
            ( isset(
                self::$render_cache[ FacebookPluginConfig::IS_PIXEL_RENDERED ]
            ) &&
            true === self::$render_cache[ FacebookPluginConfig::IS_PIXEL_RENDERED ] )
            ||
            empty( $pixel_id )
            ) {
            return;
        }

        self::$render_cache[ FacebookPluginConfig::IS_PIXEL_RENDERED ] = true;
        echo FacebookPixel::get_pixel_base_code(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo $this->get_facebook_signal_init_code(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo FacebookPixel::get_pixel_page_view_code(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    /**
     * Injects the Facebook Pixel noscript code.
     *
     * This method is responsible for adding the noscript version of the
     * Facebook Pixel code to the page. It uses the `get_pixel_noscript_code`
     * method from the `FacebookPixel` class to generate the necessary code.
     *
     * @return void
     */
    public function inject_pixel_noscript_code() {
        // A noscript image cannot check the visitor's browser consent. Do not
        // embed one in HTML a consent bridge can serve to a held visitor.
        if ( Signals::requires_browser_consent() || FacebookSignalState::is_held() || WordPressUtils::is_cache_preload_request() ) {
            return;
        }
        echo FacebookPixel::get_pixel_noscript_code(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    /**
     * Enqueue FacebookSignal helper script.
     *
     * @return void
     */
    public function enqueue_signal_script() {
        wp_enqueue_script(
            'facebook-signal',
            plugins_url( '../js/facebook_signal.js', __FILE__ ),
            array(),
            FacebookPluginConfig::PLUGIN_VERSION,
            false
        );

        wp_localize_script(
            'facebook-signal',
            'facebookSignalConfig',
            array(
                'cookieName'    => Signals::COOKIE_NAME,
                'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
                'signalsAction' => Signals::AJAX_ACTION,
                'signalsNonce'  => wp_create_nonce( Signals::NONCE_ACTION ),
                'nonceAction'   => Signals::NONCE_REFRESH_ACTION,
            )
        );
    }

    /**
     * Initialize FacebookSignal with current config.
     *
     * @return string
     */
    private function get_facebook_signal_init_code() {
        $pixel_id  = FacebookPixel::get_pixel_id();
        $user_info = FacebookPluginUtils::is_internal_user()
            ? array()
            : FacebookWordpressOptions::get_user_info();
        $options   = array(
            'agent'                  => FacebookWordpressOptions::get_agent_string(),
            'includeCapiIntegration' => '1' === FacebookWordpressOptions::get_capi_integration_status(),
        );

        $config = array(
            'held'            => false,
            'requiresConsent' => Signals::requires_browser_consent(),
            'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
            'releaseAction'   => ReleaseSignalsAjax::ACTION,
            'pixelId'         => $pixel_id,
            'attribution'     => (object) array(),
            'capig'           => FacebookWordpressOptions::get_capig(),
        );

        // Only a response a page cache may store carries its generation time.
        // It lets the browser tell a cached copy from the page it requested
        // itself. Responses no cache stores carry none, so every check on them
        // reports fresh and the event ids rendered into them are always kept.
        if ( WordPressUtils::is_cacheable_response() ) {
            $config['generatedAt'] = time();
            $config['staleAfter']  = Pixel::get_cache_threshold();
            $config['cacheWarmup'] = WordPressUtils::is_cache_preload_request();
        }

        if ( FacebookSignalState::is_held() ) {
            $attribution = array_filter(
                array(
                    'fbp'       => FacebookSignalState::get_attribution_data( 'fbp' ),
                    'fbc'       => FacebookSignalState::get_attribution_data( 'fbc' ),
                    'fbpDomain' => FacebookSignalState::get_attribution_data( 'fbp_domain' ),
                    'fbcDomain' => FacebookSignalState::get_attribution_data( 'fbc_domain' ),
                )
            );
            if ( ! empty( $attribution ) ) {
                $config['attribution'] = $attribution;
            }
        }

        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

        return "<script type='text/javascript'>" .
            'FacebookSignal.init(' . wp_json_encode( $config, $flags ) . ');' .
            'FacebookSignal.initPixel(' .
                wp_json_encode( $pixel_id, $flags ) . ',' .
                wp_json_encode( (object) $user_info, $flags ) . ',' .
                wp_json_encode( $options, $flags ) .
            ');' .
            '</script>';
    }
}
