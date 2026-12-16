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

use FacebookPixelPlugin\FacebookAds\Object\ServerSide\Content;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\CustomData;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\UserData;

defined( 'ABSPATH' ) || die( 'Direct access not allowed' );

/**
 * AJAX endpoint for releasing held signals.
 */
class ReleaseSignalsAjax {
    const ACTION        = 'fbpix_release_signals';
    const MAX_EVENTS    = 20;
    const MAX_EVENT_AGE = 1800;

    /**
     * Default rate-limit window in seconds (5 minutes).
     *
     * @var int
     */
    const RATE_LIMIT_WINDOW = 300;

    /**
     * Default maximum accepted events per IP per window.
     *
     * @var int
     */
    const RATE_LIMIT_MAX_EVENTS = 80;

    /**
     * Object-cache group used by atomic rate-limit counters.
     *
     * @var string
     */
    const RATE_LIMIT_GROUP = 'fbpix_release_signals_rl';

    /**
     * Well-known event names accepted on release.
     *
     * Advisory list — the validate_event() regex also passes any camelCase
     * custom event name. Keep this list in sync with facebook-for-woocommerce
     * ReleaseSignalsAjax::ALLOWED_EVENTS.
     *
     * @var string[]
     */
    private static $allowed_events = array(
        'PageView',
        'ViewContent',
        'ViewCategory',
        'Search',
        'AddToCart',
        'AddToWishlist',
        'InitiateCheckout',
        'AddPaymentInfo',
        'Purchase',
        'Lead',
        'CompleteRegistration',
        'Contact',
        'CustomizeProduct',
        'Donate',
        'FindLocation',
        'Schedule',
        'StartTrial',
        'SubmitApplication',
        'Subscribe',
    );

    /**
     * The CAPI transport used to send released events.
     *
     * @var Capi
     */
    private $capi;

    /**
     * Register AJAX handlers.
     *
     * @param Capi $capi The CAPI transport used to send released events.
     */
    public function __construct( Capi $capi ) {
        $this->capi = $capi;
        add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
        add_action( 'wp_ajax_nopriv_' . self::ACTION, array( $this, 'handle' ) );
    }

    /**
     * Process queued event release.
     *
     * @return void
     */
    public function handle() {
        $nonce = isset( $_SERVER['HTTP_X_FBPIX_SIGNALS_NONCE'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FBPIX_SIGNALS_NONCE'] ) )
            : '';
        if ( ! wp_verify_nonce( $nonce, Signals::NONCE_ACTION ) ) {
            wp_send_json_error( array( 'code' => Signals::INVALID_NONCE_CODE ), 403 );
            return;
        }

        $body = json_decode( file_get_contents( 'php://input' ), true );

        if ( ! is_array( $body ) ) {
            wp_send_json_error( array( 'message' => 'Invalid request body.' ), 400 );
            return;
        }

        // A nonce authorizes the request, not the visitor's consent. Respect
        // the active cookie and any server-side CMP hold on this request.
        if ( ! self::is_releasable_state( Signals::get_signal_state() ) || FacebookSignalState::is_held() ) {
            wp_send_json_error( array( 'message' => 'Signals are held.' ), 403 );
            return;
        }

        if ( $this->is_rate_limited() ) {
            wp_send_json_error( array( 'message' => 'Rate limit exceeded.' ), 429 );
        }

        $fbclid = ! empty( $body['fbclid'] ) ?
            sanitize_text_field( $body['fbclid'] ) : '';
        $fbp    = ! empty( $body['fbp'] ) ?
            sanitize_text_field( $body['fbp'] ) : '';
        $fbc    = ! empty( $body['fbc'] ) ?
            sanitize_text_field( $body['fbc'] ) : '';

        // Expose queued attribution to ServerEventFactory so released events
        // share the same attribution path as normal CAPI events.
        $restore_get_fbclid = $this->temporarily_set_superglobal_value( '_GET', 'fbclid', $fbclid );
        $restore_cookie_fbp = $this->temporarily_set_superglobal_value( '_COOKIE', '_fbp', $fbp );
        $restore_cookie_fbc = $this->temporarily_set_superglobal_value( '_COOKIE', '_fbc', $fbc );

        // Resolve missing fbc/fbp via ParamBuilder so released CAPI events carry
        // correct attribution even when cookies were not yet written during hold.
        if ( empty( $fbc ) || empty( $fbp ) ) {
            $this->resolve_attribution_via_param_builder( $fbc, $fbp );
            if ( ! empty( $fbp ) ) {
                $_COOKIE['_fbp'] = $fbp;
            }
            if ( ! empty( $fbc ) ) {
                $_COOKIE['_fbc'] = $fbc;
            }
        }

        $events = isset( $body['events'] ) && is_array( $body['events'] ) ?
            array_slice( $body['events'], 0, self::MAX_EVENTS ) :
            array();
        $now    = time();

        $events_to_send = array();
        foreach ( $events as $event_data ) {
            if ( ! $this->validate_event( $event_data, $now ) ) {
                continue;
            }

            $events_to_send[] = $this->build_event(
                $event_data,
                $this->resolve_event_time( $event_data, $now )
            );
        }

        $this->restore_superglobal_value( '_GET', 'fbclid', $restore_get_fbclid );
        $this->restore_superglobal_value( '_COOKIE', '_fbp', $restore_cookie_fbp );
        $this->restore_superglobal_value( '_COOKIE', '_fbc', $restore_cookie_fbc );

        $sent_event_ids     = array();
        $deferred_event_ids = array();
        if ( ! empty( $events_to_send ) ) {
            $this->record_rate_limit_usage( count( $events_to_send ) );
            $result             = $this->capi->send( $events_to_send, Capi::CAPI_SYNC );
            $sent_event_ids     = self::acknowledged_event_ids( $events_to_send, $result );
            $deferred_event_ids = self::deferred_event_ids( $events_to_send, $result );
            foreach ( $sent_event_ids as $sent_event_id ) {
                /**
                 * Fires when CAPI acknowledges a queued event after consent.
                 *
                 * @param string $sent_event_id The event ID acknowledged by CAPI.
                 */
                do_action( 'facebook_pixel_released_event_sent', $sent_event_id );
            }
            foreach ( $deferred_event_ids as $deferred_event_id ) {
                // The browser will replay its side; the worker confirms CAPI separately.
                do_action( 'facebook_pixel_released_event_deferred', $deferred_event_id );
            }
        }

        // Return fresh user_info so JS can initialise fbq with correct AAM data
        // after release, even when the cached page rendered with empty user_info.
        $user_info = array();
        try {
            if ( ! FacebookPluginUtils::is_internal_user() ) {
                $user_info = FacebookWordpressOptions::get_user_info();
            }
        // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
        } catch ( \Exception $e ) {
            // Best-effort.
        }

        wp_send_json_success(
            array(
                'fbp'                => ServerEventFactory::get_fbp_value(),
                'fbc'                => ServerEventFactory::get_fbc_value(),
                'sent_count'         => count( $sent_event_ids ),
                // The browser drops exactly these from its queue. Events over the
                // MAX_EVENTS cap, rejected by validate_event(), or whose delivery
                // the transport did not confirm are not listed, so a later
                // release can still deliver them.
                'sent_event_ids'     => $sent_event_ids,
                'deferred_event_ids' => $deferred_event_ids,
                'user_info'          => $user_info,
            )
        );
    }

    /**
     * Whether a signal-state cookie value allows queued events to be released.
     *
     * @param string|null $signal_state Cookie value.
     *
     * @return bool
     */
    public static function is_releasable_state( $signal_state ) {
        return Signals::STATE_ACTIVE === $signal_state;
    }

    /**
     * Lists the IDs the browser may drop from its queue: those of the given
     * events that the transport reports as sent. The before_conversions_api_
     * event_sent filter can remove some or all events on the way out, so the
     * input batch is not the delivered batch. A failed request, an open circuit
     * breaker, a transport that reports no list, or an API that accepted fewer
     * events than were sent acknowledges none, because the browser cannot
     * recover an event it has forgotten while a resend is deduplicated by
     * event_id.
     *
     * @param Event[]    $events Events handed to the transport.
     * @param array|null $result The transport's result, as returned by Capi::send().
     *
     * @return string[]
     */
    public static function acknowledged_event_ids( array $events, $result ) {
        if ( ! is_array( $result ) || empty( $result['success'] )
            || ! isset( $result['sent_event_ids'] ) || ! is_array( $result['sent_event_ids'] ) ) {
            return array();
        }

        $sent = array_values( array_filter( $result['sent_event_ids'], 'is_string' ) );
        if ( empty( $sent ) ) {
            return array();
        }

        if ( isset( $result['events_received'] ) && is_numeric( $result['events_received'] )
            && (int) $result['events_received'] < count( $sent ) ) {
            // The API accepted fewer events than went out; which ones is unknown.
            return array();
        }

        return array_values( array_intersect( self::get_event_ids( $events ), $sent ) );
    }

    /**
     * Reports durable handoff separately from confirmed CAPI delivery.
     *
     * @param Event[]    $events Original submitted events.
     * @param array|null $result Sender outcome.
     * @return string[]
     */
    public static function deferred_event_ids( array $events, $result ) {
        $ids = $result['deferred_event_ids'] ?? null;
        if ( ! is_array( $ids ) ) {
            return array();
        }
        return array_values( array_intersect( self::get_event_ids( $events ), array_filter( $ids, 'is_string' ) ) );
    }

    /**
     * Lists the event IDs of the given events, skipping any without one.
     *
     * @param Event[] $events Events that were handed to the transport.
     *
     * @return string[]
     */
    public static function get_event_ids( array $events ) {
        $ids = array();
        foreach ( $events as $event ) {
            if ( ! $event instanceof Event ) {
                continue;
            }
            $id = $event->getEventId();
            if ( is_string( $id ) && '' !== $id ) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Validate incoming queued event.
     *
     * @param mixed $event_data Event payload.
     * @param int   $now        Current timestamp.
     *
     * @return bool
     */
    private function validate_event( $event_data, $now ) {
        if ( ! is_array( $event_data ) || empty( $event_data['event_name'] ) ) {
            return false;
        }

        $event_name = sanitize_text_field( $event_data['event_name'] );
        if ( ! in_array( $event_name, self::$allowed_events, true )
            && ! preg_match( '/^[A-Za-z][A-Za-z0-9_]{0,49}$/', $event_name ) ) {
            return false;
        }

        return null !== $this->resolve_event_time( $event_data, $now );
    }

    /**
     * Resolves when a released event occurred, on the server's clock.
     *
     * The browser reports how many seconds ago it queued the event, measured
     * on its own clock, and the server subtracts that from its own time. Only
     * differences of the browser clock are used, so a browser that runs
     * minutes or hours ahead or behind the server places its events correctly
     * and never has them rejected as coming from the future.
     *
     * A request without an age, from an older copy of the browser script,
     * falls back to the absolute event_time it carries. A time later than the
     * server's can only be clock skew, so it counts as now. Either way an
     * event older than MAX_EVENT_AGE is refused, and an event with no timing
     * at all is placed at the time of the release.
     *
     * @param array $event_data Event payload.
     * @param int   $now        Current timestamp.
     *
     * @return int|null Unix timestamp, or null when the event is too old.
     */
    private function resolve_event_time( $event_data, $now ) {
        if ( isset( $event_data['event_age'] ) && is_numeric( $event_data['event_age'] ) ) {
            $age = max( 0, (int) $event_data['event_age'] );
            if ( $age > self::MAX_EVENT_AGE ) {
                return null;
            }

            return $now - $age;
        }

        if ( empty( $event_data['event_time'] ) ) {
            return $now;
        }

        $event_time = min( absint( $event_data['event_time'] ), $now );
        if ( ( $now - $event_time ) > self::MAX_EVENT_AGE ) {
            return null;
        }

        return $event_time;
    }

    /**
     * Build released event from queue payload.
     *
     * @param array    $event_data Event payload.
     * @param int|null $event_time When the event occurred, as resolved by
     *                             resolve_event_time(); null keeps the
     *                             payload's own event_time.
     *
     * @return Event
     */
    private function build_event( $event_data, $event_time = null ) {
        $event_name = sanitize_text_field( $event_data['event_name'] );
        $event      = ServerEventFactory::new_event( $event_name );

        if ( null !== $event_time ) {
            $event->setEventTime( $event_time );
        } elseif ( ! empty( $event_data['event_time'] ) ) {
            $event->setEventTime( absint( $event_data['event_time'] ) );
        }

        if ( ! empty( $event_data['event_id'] ) ) {
            $event->setEventId(
                sanitize_text_field( $event_data['event_id'] )
            );
        }

        if ( ! empty( $event_data['event_source_url'] ) ) {
            $event->setEventSourceUrl(
                esc_url_raw( $event_data['event_source_url'] )
            );
        }

        $custom_data = isset( $event_data['custom_data'] ) &&
            is_array( $event_data['custom_data'] ) ?
            $this->build_custom_data( $event_data['custom_data'] ) :
            new CustomData();

        $event->setCustomData( $custom_data );
        $event->setActionSource( 'website' );

        if ( ! empty( $event_data['user_data'] ) && is_array( $event_data['user_data'] ) ) {
            $forwarded = $this->build_user_data_from_payload( $event_data['user_data'] );
            if ( null !== $forwarded ) {
                $existing = $event->getUserData();
                if ( null !== $existing ) {
                    $forwarded->setFbp( $existing->getFbp() );
                    $forwarded->setFbc( $existing->getFbc() );
                    $forwarded->setClientIpAddress(
                        $existing->getClientIpAddress()
                    );
                    $forwarded->setClientUserAgent(
                        $existing->getClientUserAgent()
                    );
                }
                $event->setUserData( $forwarded );
            }
        }

        return $event;
    }

    /**
     * Build custom data object from queue payload.
     *
     * @param array $custom_data Event custom data.
     *
     * @return CustomData
     */
    private function build_custom_data( $custom_data ) {
        $sanitized  = array();
        $extra_data = array();
        $valid_keys = array(
            'value',
            'net_revenue',
            'currency',
            'content_name',
            'content_category',
            'content_ids',
            'contents',
            'content_type',
            'order_id',
            'predicted_ltv',
            'num_items',
            'status',
            'search_string',
            'item_number',
            'delivery_category',
        );

        foreach ( $custom_data as $key => $value ) {
            $key = sanitize_text_field( $key );
            if ( is_array( $value ) ) {
                $value = array_map(
                    array( $this, 'sanitize_scalar_or_array_value' ),
                    $value
                );
            } else {
                $value = $this->sanitize_scalar_or_array_value( $value );
            }

            if ( in_array( $key, $valid_keys, true ) ) {
                $sanitized[ $key ] = $value;
            } else {
                $extra_data[ $key ] = $value;
            }
        }

        $event_custom_data = new CustomData( $sanitized );

        if ( isset( $sanitized['contents'] ) ) {
            $contents = array();
            foreach ( $sanitized['contents'] as $content_as_array ) {
                if ( ! is_array( $content_as_array ) ) {
                    continue;
                }
                if ( isset( $content_as_array['id'] ) &&
                    ! isset( $content_as_array['product_id'] ) ) {
                    $content_as_array['product_id'] = $content_as_array['id'];
                }
                $contents[] = new Content( $content_as_array );
            }
            $event_custom_data->setContents( $contents );
        }

        foreach ( $extra_data as $key => $value ) {
            $event_custom_data->addCustomProperty( $key, $value );
        }

        return $event_custom_data;
    }

    /**
     * Build a UserData object from a forwarded release payload.
     *
     * Accepts the normalized short-key shape produced by UserData::normalize()
     * (em, ph, ln, fn, ct, st, zp, country, external_id, etc.). Hashable PII
     * keys are expected to already be SHA256 hashes; the SDK's normalize() at
     * send time skips hashing for already-hashed values.
     *
     * @param array $user_data Forwarded user_data payload.
     *
     * @return UserData|null
     */
    private function build_user_data_from_payload( array $user_data ) {
        $array_setters = array(
            'em'          => 'setEmails',
            'ph'          => 'setPhones',
            'ge'          => 'setGenders',
            'db'          => 'setDatesOfBirth',
            'ln'          => 'setLastNames',
            'fn'          => 'setFirstNames',
            'ct'          => 'setCities',
            'st'          => 'setStates',
            'zp'          => 'setZipCodes',
            'country'     => 'setCountryCodes',
            'external_id' => 'setExternalIds',
        );

        $scalar_setters = array(
            'subscription_id' => 'setSubscriptionId',
            'fb_login_id'     => 'setFbLoginId',
            'lead_id'         => 'setLeadId',
            'f5first'         => 'setF5first',
            'f5last'          => 'setF5last',
            'fi'              => 'setFi',
            'dobd'            => 'setDobd',
            'dobm'            => 'setDobm',
            'doby'            => 'setDoby',
            'madid'           => 'setMadid',
            'anon_id'         => 'setAnonId',
            'ctwa_clid'       => 'setCtwaClid',
            'page_id'         => 'setPageId',
        );

        $ud      = new UserData();
        $applied = false;

        foreach ( $array_setters as $key => $setter ) {
            if ( empty( $user_data[ $key ] ) || ! is_array( $user_data[ $key ] ) ) {
                continue;
            }
            $values = array();
            foreach ( $user_data[ $key ] as $value ) {
                if ( is_array( $value ) || is_object( $value ) ) {
                    continue;
                }
                $clean = sanitize_text_field( (string) $value );
                if ( '' !== $clean ) {
                    $values[] = $clean;
                }
            }
            if ( ! empty( $values ) ) {
                $ud->{$setter}( $values );
                $applied = true;
            }
        }

        foreach ( $scalar_setters as $key => $setter ) {
            if ( ! isset( $user_data[ $key ] ) ) {
                continue;
            }
            if ( is_array( $user_data[ $key ] ) || is_object( $user_data[ $key ] ) ) {
                continue;
            }
            $clean = sanitize_text_field( (string) $user_data[ $key ] );
            if ( '' === $clean ) {
                continue;
            }
            $ud->{$setter}( $clean );
            $applied = true;
        }

        return $applied ? $ud : null;
    }

    /**
     * Sanitize scalar value recursively.
     *
     * @param mixed $value Value to sanitize.
     *
     * @return mixed
     */
    private function sanitize_scalar_or_array_value( $value ) {
        if ( is_array( $value ) ) {
            return array_map(
                array( $this, 'sanitize_scalar_or_array_value' ),
                $value
            );
        }

        if ( is_numeric( $value ) ) {
            return $value + 0;
        }

        return sanitize_text_field( (string) $value );
    }

    /**
     * Temporarily sets a superglobal value and returns data needed to restore it.
     *
     * @param string $superglobal Superglobal name without dollar sign.
     * @param string $key         Key to set.
     * @param string $value       Value to set; empty string is a no-op.
     *
     * @return array
     */
    private function temporarily_set_superglobal_value( $superglobal, $key, $value ) {
        $had_value = isset( $GLOBALS[ $superglobal ][ $key ] );
        $original  = $had_value ? $GLOBALS[ $superglobal ][ $key ] : null;

        if ( '' !== $value && null !== $value ) {
            $GLOBALS[ $superglobal ][ $key ] = $value;
        }

        return array(
            'had_value' => $had_value,
            'original'  => $original,
        );
    }

    /**
     * Restores a superglobal value saved by temporarily_set_superglobal_value().
     *
     * @param string $superglobal Superglobal name without dollar sign.
     * @param string $key         Key to restore.
     * @param array  $restore     Restore data.
     *
     * @return void
     */
    private function restore_superglobal_value( $superglobal, $key, $restore ) {
        if ( ! empty( $restore['had_value'] ) ) {
            $GLOBALS[ $superglobal ][ $key ] = $restore['original'];
        } else {
            unset( $GLOBALS[ $superglobal ][ $key ] );
        }
    }

    /**
     * Fills in missing fbc/fbp using FacebookParamBuilder.
     *
     * @param string $fbc Attribution click ID (populated by reference if empty).
     * @param string $fbp Attribution browser ID (populated by reference if empty).
     */
    private function resolve_attribution_via_param_builder( &$fbc, &$fbp ) {
        try {
            if ( empty( $fbc ) ) {
                $resolved = FacebookParamBuilder::get_fbc();
                if ( ! empty( $resolved ) ) {
                    $fbc = $resolved;
                }
            }
            if ( empty( $fbp ) ) {
                $resolved = FacebookParamBuilder::get_fbp();
                if ( ! empty( $resolved ) ) {
                    $fbp = $resolved;
                }
            }
        // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
        } catch ( \Exception $e ) {
            // ParamBuilder is best-effort; proceed without it.
        }
    }

    /**
     * Whether the current client is over its release-tracking rate limit.
     *
     * Counts accepted events (not requests) per IP per window. Both the
     * window length and the cap are filterable.
     *
     * @return bool
     */
    private function is_rate_limited() {
        $max = (int) apply_filters(
            'fbpix_release_signals_rate_limit_max',
            self::RATE_LIMIT_MAX_EVENTS
        );

        if ( $max <= 0 ) {
            return false;
        }

        return $this->get_rate_limit_count() >= $max;
    }

    /**
     * Records that the current client just had N events accepted.
     *
     * Uses wp_cache_incr when a persistent object cache is available so the
     * counter increments atomically; falls back to a transient read+write for
     * single-process / no-object-cache installs.
     *
     * @param int $accepted_event_count Number of events accepted in this request.
     *
     * @return void
     */
    private function record_rate_limit_usage( $accepted_event_count ) {
        if ( $accepted_event_count <= 0 ) {
            return;
        }

        $window = (int) apply_filters(
            'fbpix_release_signals_rate_limit_window',
            self::RATE_LIMIT_WINDOW
        );
        if ( $window <= 0 ) {
            return;
        }

        $key   = $this->get_rate_limit_key();
        $delta = (int) $accepted_event_count;

        if ( $this->using_atomic_cache() ) {
            wp_cache_add( $key, 0, self::RATE_LIMIT_GROUP, $window );
            if ( false === wp_cache_incr( $key, $delta, self::RATE_LIMIT_GROUP ) ) {
                wp_cache_set( $key, $delta, self::RATE_LIMIT_GROUP, $window );
            }
            return;
        }

        $current = (int) get_transient( $key );
        set_transient( $key, $current + $delta, $window );
    }

    /**
     * Reads the current rate-limit counter for this client.
     *
     * @return int
     */
    private function get_rate_limit_count() {
        $key = $this->get_rate_limit_key();

        if ( $this->using_atomic_cache() ) {
            $count = wp_cache_get( $key, self::RATE_LIMIT_GROUP );
            if ( false !== $count ) {
                return (int) $count;
            }
        }

        return (int) get_transient( $key );
    }

    /**
     * Whether wp_cache_incr-backed atomic increments are available.
     *
     * @return bool
     */
    private function using_atomic_cache() {
        return function_exists( 'wp_cache_incr' )
            && function_exists( 'wp_using_ext_object_cache' )
            && wp_using_ext_object_cache();
    }

    /**
     * Builds a transient key scoped to the requesting client IP.
     *
     * @return string
     */
    private function get_rate_limit_key() {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ?
            sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) :
            '';
        return 'fbpix_release_signals_rl_' . md5( $ip );
    }
}
