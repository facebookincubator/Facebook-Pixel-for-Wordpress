<?php
// phpcs:ignoreFile
/**
 * Plugin Name: Meta pixel for WordPress
 * Plugin URI: https://www.facebook.com/business/help/881403525362441
 * Description: <strong><em>***ATTENTION: After upgrade the plugin may be deactivated due to a known issue, to workaround please refresh this page and activate plugin.***</em></strong> The Facebook pixel is an analytics tool that helps you measure the effectiveness of your advertising. You can use the Facebook pixel to understand the actions people are taking on your website and reach audiences you care about.
 * Author: Facebook
 * Author URI: https://www.facebook.com/
 * Version: {*VERSION_NUMBER*}
 * License: GPLv2
 * License URI: http://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: official-facebook-pixel
 *
 * @package FacebookPixelPlugin
 */

/*
* Copyright (C) 2017-present, Facebook, Inc.
*
* This program is free software; you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation; version 2 of the License.
* This program is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
* GNU General Public License for more details.
*/

namespace FacebookPixelPlugin;

defined( 'ABSPATH' ) || die( 'Direct access not allowed' );

// Load local dev overrides (gitignored) for staging/development environments
$local_config = plugin_dir_path( __FILE__ ) . 'local-config.php';
if ( file_exists( $local_config ) ) {
    require_once $local_config;
}

require_once plugin_dir_path( __FILE__ ) . 'vendor/autoload.php';
require_once plugin_dir_path( __FILE__ ) . 'core/class-signals.php';
require_once plugin_dir_path( __FILE__ ) . 'core/class-facebooksignalstate.php';
require_once plugin_dir_path( __FILE__ ) . 'core/class-releasesignalsajax.php';

use FacebookPixelPlugin\Core\FacebookPixel;
use FacebookPixelPlugin\Core\Signals;
use FacebookPixelPlugin\Core\FacebookPluginConfig;
use FacebookPixelPlugin\Core\FacebookPluginUtils;
use FacebookPixelPlugin\Core\FacebookSignalState;
use FacebookPixelPlugin\Core\FacebookWordpressOpenBridge;
use FacebookPixelPlugin\Core\FacebookWordpressOptions;
use FacebookPixelPlugin\Core\FacebookWordpressPixelInjection;
use FacebookPixelPlugin\Core\FacebookWordpressSettingsPage;
use FacebookPixelPlugin\Core\FacebookWordpressSettingsRecorder;
use FacebookPixelPlugin\Core\FormFieldMappingReview;
use FacebookPixelPlugin\Core\ReleaseSignalsAjax;
use FacebookPixelPlugin\Core\FacebookParamBuilder;
use FacebookPixelPlugin\Core\CapiRetryQueue;
use FacebookPixelPlugin\Core\FacebookTrackingFacade;
use FacebookPixelPlugin\Core\ServerEventAsyncTask;
use FacebookPixelPlugin\Integration\TrackableLeadFormIntegrationBase;

/**
 * FacebookForWordpress root class.
 */
class FacebookForWordpress {
    private $tracking_facade;

    /**
     * The initialized third-party integrations.
     *
     * @var object[]
     */
    private $integrations = array();

    /**
     * Plugin constructor. Initializes the plugin options, loads the translation files,
     * sets up the Facebook pixel, sets up the pixel injection, and sets up the settings
     * page. Also starts the server event async task.
     */
    public function __construct() {
    FacebookWordpressOptions::initialize();

    load_plugin_textdomain(
        FacebookPluginConfig::TEXT_DOMAIN,
        false,
        dirname( plugin_basename( __FILE__ ) ) . '/languages/'
    );

    $options = FacebookWordpressOptions::get_options();

    $this->tracking_facade = new FacebookTrackingFacade(
        FacebookWordpressOptions::get_agent_string(),
        FacebookWordpressOptions::get_active_pixel_id()
    );

    $this->tracking_facade->initialize();
    CapiRetryQueue::create()->register();
    $tracking_facade = $this->tracking_facade;

    // Initialize the third-party plugin integrations.
    add_action( 'init', function(...$args) use($tracking_facade) {
        $this->initialize_integrations( $tracking_facade );
    }, 0 );

    // Once the integrations exist, clear the cached field mapping review
    // whenever a form plugin changes a form.
    add_action( 'init', function () {
        FormFieldMappingReview::register_invalidation_hooks( array( $this, 'get_field_mapping_integrations' ) );
    }, 1 );

    add_action( 'parse_request', array( $this, 'handle_events_request' ), 0 );

    $this->register_settings_page();
    add_action( 'admin_init', array( $this, 'maybe_reset_upgrade_notice' ) );

    self::update_db_for_wpcom();
    }

    public function get_tracking_facade() {
        return $this->tracking_facade;
    }

    /**
     * Resets the FBL4B upgrade notice dismiss flag when the plugin is updated,
     * so MBE users see the upgrade prompt again after each plugin update.
     */
    public function maybe_reset_upgrade_notice() {
        if ( 'mbe' !== FacebookWordpressOptions::get_connection_type() ) {
            return;
        }
        $stored_version = get_option( 'fb_pixel_plugin_version', '0' );
        $current_version = FacebookPluginConfig::PLUGIN_VERSION;
        if ( version_compare( $stored_version, $current_version, '<' ) ) {
            delete_metadata(
                'user',
                0,
                FacebookPluginConfig::ADMIN_IGNORE_FBL4B_UPGRADE_NOTICE,
                '',
                true
            );
            update_option( 'fb_pixel_plugin_version', $current_version );
        }
    }

    private static function update_db_for_wpcom() {
        if ( false !== get_transient( 'facebook_wpcom_check' ) ) {
            return;
        }

        $is_wp_com_hosted = FacebookWordpressOptions::is_wordpress_com_hosted();

        update_option( 'is_wordpress_com_hosted', $is_wp_com_hosted );
        set_transient( 'facebook_wpcom_check', 1, WEEK_IN_SECONDS );
    }


    /**
     * The third-party plugin integrations to wire up. Each is a
     * TrackableIntegrationBase whose initialize() self-gates on whether its
     * target plugin is installed, so listing it here is safe regardless of which
     * plugins are actually active.
     *
     * @var string[]
     */
    const INTEGRATIONS = array(
        Integration\FacebookWordpressContactForm7::class,
        Integration\FacebookWordpressEasyDigitalDownloads::class,
        Integration\FacebookWordpressFormidableForm::class,
        Integration\FacebookWordpressMailchimpForWp::class,
        Integration\FacebookWordpressNinjaForms::class,
        Integration\FacebookWordpressWooCommerce::class,
        Integration\FacebookWordpressWPForms::class,
    );

    /**
     * Initializes the third-party plugin integrations.
     *
     * Replaces the removed FacebookPluginConfig::integration_config() and the
     * legacy integration loop in FacebookWordpressPixelInjection::inject().
     * Instantiates each integration with the shared tracking facade and calls
     * initialize(); each integration decides for itself whether its target
     * plugin is present.
     *
     * @param FacebookTrackingFacade $tracking_facade The shared tracking facade.
     * @return void
     */
    public function initialize_integrations( FacebookTrackingFacade $tracking_facade ) {
        /**
         * Filters the list of third-party integration classes to initialize.
         *
         * Allows add-ons to register additional integrations. Each class must be
         * constructible with the shared tracking facade and expose an
         * initialize() method -- i.e. a TrackableIntegrationBase, or the
         * deprecated FacebookWordpressIntegrationBase shim.
         *
         * @param string[] $integrations Fully-qualified integration class names.
         */
        $integrations = apply_filters(
            'facebook_for_wordpress_integrations',
            self::INTEGRATIONS
        );
        $has_pixel = ! empty( $tracking_facade->pixel_id );
        foreach ( $integrations as $integration_class ) {
            $integration = new $integration_class( $tracking_facade );
            // Keep field-mapping settings available, but do not install public
            // tracking hooks or AJAX listeners without the Pixel base code.
            if ( $has_pixel ) {
                $integration->initialize();
            }
            $this->integrations[] = $integration;
        }
    }

    /**
     * The lead-form integrations that support form field mapping, keyed by
     * INTEGRATION_NAME, whether or not their plugin is active (see
     * is_field_mapping_available()). Only meaningful once the integrations
     * are initialized on init.
     *
     * @return TrackableLeadFormIntegrationBase[]
     */
    public function get_field_mapping_integrations() {
        $supported = array();
        foreach ( $this->integrations as $integration ) {
            if ( $integration instanceof TrackableLeadFormIntegrationBase
                && $integration->supports_field_mapping() ) {
                $supported[ $integration::INTEGRATION_NAME ] = $integration;
            }
        }
        return $supported;
    }


    /**
     * Registers the settings page for the Facebook for WordPress plugin. This method
     * instantiates the FacebookWordpressSettingsPage and FacebookWordpressSettingsRecorder
     * objects. The settings page object is responsible for adding the necessary hooks
     * and rendering the settings page. The settings recorder object is responsible for
     * recording data about the user's settings and sending it to Meta.
     */
    public function register_settings_page() {
    if ( is_admin() ) {
        $plugin_name = plugin_basename( __FILE__ );
        $field_mapping_integrations = array( $this, 'get_field_mapping_integrations' );
        new FacebookWordpressSettingsPage( $plugin_name, $field_mapping_integrations );
        ( new FacebookWordpressSettingsRecorder( $field_mapping_integrations ) )->init();
    }
    }


    /**
     * Handles incoming events requests by checking if the request URI
     * ends with the configured open bridge path and if the request
     * method is POST. If both conditions are met, it decodes the JSON
     * payload from the request body and forwards it to the open bridge
     * request handler. Additionally, it sets CORS headers to allow
     * cross-origin requests if the origin is specified in the request
     * headers.
     */
    public function handle_events_request() {
    if ( isset( $_SERVER['REQUEST_URI'] ) ) {
        $request_uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );

        if (
        FacebookPluginUtils::ends_with(
            $request_uri,
            FacebookPluginConfig::OPEN_BRIDGE_PATH
        ) &&
        isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD']
        ) {
        $data = json_decode( file_get_contents( 'php://input' ), true );
        if ( ! is_null( $data ) ) {
            FacebookWordpressOpenBridge::get_instance()->handle_open_bridge_req(
                $data
            );
        }
        if ( isset( $_SERVER['HTTP_ORIGIN'] ) ) {
            $origin = wp_kses( wp_unslash( $_SERVER['HTTP_ORIGIN'] ), array() );
            header( "Access-Control-Allow-Origin: $origin" );
            header( 'Access-Control-Allow-Credentials: true' );
            header( 'Access-Control-Max-Age: 86400' );
        }
        exit();
        }
    }
    }

    /**
     * Declare WooCommerce HPOS (custom order tables) compatibility.
     *
     * @return void
     */
    public static function declare_hpos_compatibility() {
        if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                'custom_order_tables',
                plugin_basename( __FILE__ ),
                true
            );
        }
    }
}

// HPOS compatibility declaration. Registered at plugin-load time (before the
// plugins_loaded phase, where WooCommerce fires before_woocommerce_init at
// priority -1) so the declaration is not missed.
add_action(
    'before_woocommerce_init',
    array( '\\FacebookPixelPlugin\\FacebookForWordpress', 'declare_hpos_compatibility' )
);

register_deactivation_hook( __FILE__, array( CapiRetryQueue::class, 'deactivate' ) );

new FacebookForWordpress();
