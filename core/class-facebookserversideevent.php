<?php
/**
 * Facebook Pixel Plugin FacebookServerSideEvent class.
 *
 * This file contains the main logic for FacebookServerSideEvent.
 *
 * @package FacebookPixelPlugin
 */

/**
 * Define FacebookServerSideEvent class.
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

/**
 * Class FacebookServerSideEvent
 */
class FacebookServerSideEvent {
    /**
     * The instance of the FacebookServerSideEvent class.
     *
     * @var FacebookServerSideEvent
     */
    private static $instance = null;

    /**
     * Contains all the events triggered during the request.
     *
     * @var FacebookServerSideEvent
     */
    private $tracked_events = array();

    /**
     * Contains all Conversions API events that have not been sent.
     *
     * @var FacebookServerSideEvent
     */
    private $pending_events = array();

    /**
     * Maps a callback name with a Conversions API event
     * that hasn't been rendered as pixel event.
     *
     * @var FacebookServerSideEvent
     */
    private $pending_pixel_events = array();

    /**
     * Retrieves the instance of FacebookServerSideEvent class.
     *
     * @return FacebookServerSideEvent The instance of
     * FacebookServerSideEvent class.
     */
    public static function get_instance() {
    if ( null === self::$instance ) {
        self::$instance = new FacebookServerSideEvent();
    }
        return self::$instance;
    }

    /**
     * Tracks a given event and optionally sends it immediately.
     *
     * @param object|array $event    Event or flat batch to be tracked.
     * @param bool         $send_now Whether to dispatch now rather than storing
     *                               the events in the pending queue.
     */
    public function track( $event, $send_now = true ) {
        $events               = is_array( $event ) ? array_values( $event ) : array( $event );
        $this->tracked_events = array_merge( $this->tracked_events, $events );
        if ( ! $send_now ) {
            $this->pending_events = array_merge( $this->pending_events, $events );
            return;
        }
        if ( empty( $events ) ) {
            return;
        }

        try {
            if ( FacebookSignalState::should_suppress_frontend_send() ) {
                foreach ( $events as $queued_event ) {
                    FacebookSignalState::queue_event( $queued_event );
                }
            } else {
                do_action( 'send_server_events', $events, count( $events ) );
            }
        } catch ( \Throwable $error ) {
            ( new Logger() )->error( 'Meta Pixel: Could not schedule the CAPI event postback.' );
        }
    }

    /**
     * Retrieves all the events tracked during the current request.
     *
     * @return array An array of tracked events.
     */
    public function get_tracked_events() {
        return $this->tracked_events;
    }

    /**
     * Retrieves the number of events tracked during the current request.
     *
     * @return int The number of tracked events.
     */
    public function get_num_tracked_events() {
        return count( $this->tracked_events );
    }

    /**
     * Retrieves all the events that have not been sent yet.
     *
     * @return array An array of events that have not been sent yet.
     */
    public function get_pending_events() {
        return $this->pending_events;
    }

    /**
     * Stores a server event that should be sent when a specific
     * callback is fired.
     *
     * @param string      $callback_name The name of the callback
     * to listen for.
     * @param ServerEvent $event The server event to send when the
     *  callback is fired.
     */
    public function set_pending_pixel_event( $callback_name, $event ) {
        $this->pending_pixel_events[ $callback_name ] = $event;
    }

    /**
     * Retrieves a server event that should be sent when a specific
     * callback is fired.
     *
     * @param string $callback_name The name of the callback to listen for.
     * @return ServerEvent|null The server event to send when the callback
     * is fired, or null if no event was stored for the callback.
     */
    public function get_pending_pixel_event( $callback_name ) {
    if ( isset( $this->pending_pixel_events[ $callback_name ] ) ) {
        return $this->pending_pixel_events[ $callback_name ];
    }
        return null;
    }

    /**
     * Sends a list of events to the Conversions API.
     *
     * Uses the same bounded sender as the tracking facade.
     *
     * @param ServerEvent[] $events          The events to send.
     * @param string|null   $test_event_code Optional test event code.
     * @return array|null Result array with 'success' key, or null if skipped.
     */
    public static function send( $events, $test_event_code = null ) {
        try {
            $events = apply_filters( 'before_conversions_api_event_sent', $events );
            if ( empty( $events ) ) {
                return null;
            }

            if ( FacebookSignalState::should_suppress_frontend_send() ) {
                foreach ( $events as $queued_event ) {
                    FacebookSignalState::queue_event( $queued_event );
                }
                return null;
            }

            if ( empty( FacebookWordpressOptions::get_active_pixel_id() ) ||
                empty( FacebookWordpressOptions::get_active_access_token() ) ) {
                return null;
            }

            $retry_queue = empty( $test_event_code ) ? CapiRetryQueue::create() : null;
            $sender      = new CircuitBreakerAwareSyncCapiSender( new Logger(), $test_event_code, $retry_queue );
            $result      = $sender->send( array_values( $events ), true );
            unset( $result['sent_event_ids'] );
            return $result;
        } catch ( \Throwable $error ) {
            ( new Logger() )->error( '[Facebook Pixel for WordPress] CAPI batch dropped: send preparation failed.' );
            return array(
                'success' => false,
                'error'   => array(
                    'message' => 'Conversions API send failed',
                    'code'    => 0,
                ),
            );
        }
    }

    /**
     * Records successfully-sent CAPI events to disk for E2E tests.
     *
     * This is instrumentation for the Playwright E2E suite (see
     * tests/e2e/helpers/php/event-logger.php) and is a strict no-op outside of it.
     * It is gated three ways so it can never run in production:
     *
     *  1. A non-production environment is required (WP_DEBUG on, and
     *     wp_get_environment_type() is not 'production').
     *  2. Both the FB_E2E_TEST_COOKIE_NAME and FB_E2E_LOGGER_PATH values must be
     *     configured (as wp-config constants — set via .wp-env.json — or process
     *     environment variables).
     *  3. The per-test cookie named by FB_E2E_TEST_COOKIE_NAME must be present on
     *     the current request; its value is the test id used to name the log file.
     *
     * The logger path is confined to within this plugin's directory to avoid any
     * arbitrary file inclusion, and the whole method is wrapped so it can never
     * throw into the live CAPI send path.
     *
     * Public so the CAPI senders in core/signals (the choke point that actually
     * calls EventRequest::execute()) can reuse the same gated logger.
     *
     * @param array $events The transformed ServerSide\Event objects that were sent.
     * @return void
     */
    public static function maybe_log_events_for_tests( $events ) {
        try {
            // 1. Non-production only.
            $is_debug = defined( 'WP_DEBUG' ) && WP_DEBUG;
            $env_type = function_exists( 'wp_get_environment_type' )
                ? wp_get_environment_type()
                : 'production';
            if ( ! $is_debug || 'production' === $env_type ) {
                return;
            }

            // 2. E2E configuration (wp-config constants preferred, env fallback).
            $cookie_name = defined( 'FB_E2E_TEST_COOKIE_NAME' )
                ? FB_E2E_TEST_COOKIE_NAME
                : getenv( 'FB_E2E_TEST_COOKIE_NAME' );
            $logger_rel  = defined( 'FB_E2E_LOGGER_PATH' )
                ? FB_E2E_LOGGER_PATH
                : getenv( 'FB_E2E_LOGGER_PATH' );
            if ( empty( $cookie_name ) || empty( $logger_rel ) ) {
                return;
            }

            // 3. Per-test cookie carries the test id.
            if ( empty( $_COOKIE[ $cookie_name ] ) ) {
                return;
            }
            $test_id = sanitize_text_field( wp_unslash( $_COOKIE[ $cookie_name ] ) );
            if ( '' === $test_id ) {
                return;
            }

            // Resolve and confine the logger path within the plugin directory.
            // This class lives in <plugin>/core, so the plugin root is dirname(__DIR__).
            $plugin_root = dirname( __DIR__ );
            $logger_file = realpath( $plugin_root . '/' . ltrim( $logger_rel, '/' ) );
            if ( false === $logger_file
                || 0 !== strpos( $logger_file, $plugin_root ) ) {
                return;
            }

            require_once $logger_file;
            if ( ! class_exists( '\E2E_Event_Logger' ) ) {
                return;
            }

            foreach ( $events as $event ) {
                if ( is_object( $event ) && method_exists( $event, 'normalize' ) ) {
                    \E2E_Event_Logger::log_event( $test_id, 'capi', $event->normalize() );
                }
            }
        } catch ( \Throwable $t ) {
            // Never let test instrumentation affect the live send path.
            return;
        }
    }
}
