<?php
/**
 * Facebook Pixel Plugin CircuitBreakerAwareSyncCapiSender class.
 *
 * @package FacebookPixelPlugin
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

use FacebookPixelPlugin\FacebookAds\Http\Exception\RequestException;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\EventRequest;

defined( 'ABSPATH' ) || die( 'Direct access not allowed' );

/**
 * Sends server-side events to the Conversions API synchronously (inline, within
 * the current request).
 *
 * Gates sending through the circuit breaker, records success/failure outcomes,
 * logs errors, and resolves the partner agent (including the OpenBridge suffix).
 * See AsyncCapiSender for the out-of-band (background) path.
 */
class CircuitBreakerAwareSyncCapiSender extends CapiSenderBase {
    const CONNECT_TIMEOUT = 1;
    const TOTAL_TIMEOUT   = 2;
    // Background retries hold no visitor, so they can wait for a slow
    // connection or TLS handshake and a slow reply to a full batch.
    const BACKGROUND_CONNECT_TIMEOUT = 5;
    const BACKGROUND_TOTAL_TIMEOUT   = 15;

    /**
     * Production deferred delivery, omitted for test sends and retries.
     *
     * @var CapiRetryQueue|null
     */
    private $retry_queue;

    /**
     * Whether this sender runs in a background worker.
     *
     * @var bool
     */
    private $background;

    /**
     * Logger for CAPI send failures. Injected so it can be mocked in tests.
     *
     * @var Logger
     */
    private $logger;

    /**
     * Optional test event code; when set, the send is flagged as a test event
     * (and its RequestExceptions are treated as expected, not logged).
     *
     * @var string
     */
    private $test_event_code;

    /**
     * Stores the test event code and the injected logger used to report CAPI
     * send failures.
     *
     * @param Logger              $logger          Logger for CAPI send failures.
     * @param string              $test_event_code Optional test event code.
     * @param CapiRetryQueue|null $retry_queue     Production deferred delivery, if enabled.
     * @param bool                $background      Use the longer budget and bypass the storefront cooldown.
     */
    public function __construct( Logger $logger, $test_event_code = '', ?CapiRetryQueue $retry_queue = null, $background = false ) {
        $this->logger          = $logger;
        $this->test_event_code = $test_event_code;
        $this->retry_queue     = $retry_queue;
        $this->background      = $background;
    }

    /**
     * Sends events to the Conversions API inline. Gated by the circuit breaker,
     * records the outcome with it, and returns a result array in the shape
     * FacebookCapiEvent consumes ('success', 'events_received' or 'error'),
     * plus 'sent_event_ids' on success: the ids that went out after the
     * before_conversions_api_event_sent filter ran.
     *
     * @param \FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event[] $events           The events to send.
     * @param bool                                                       $already_filtered Whether the legacy caller already applied the send filter.
     * @param string|null                                                $partner_agent    The original partner agent for a deferred batch.
     * @return array The send result: 'success' bool, plus 'events_received' on
     *               success or an 'error' payload on failure.
     */
    public function send( $events, $already_filtered = false, $partner_agent = null ) {
        $this->last_sent_events = array();
        try {
            if ( ! FacebookCapiCircuitBreaker::is_send_allowed() ) {
                return $this->send_failure( 'Connection invalid (circuit open)', 'auth_blocked' );
            }
            $partner_agent = $partner_agent ?? $this->get_partner_agent( $events );
            if ( ! $this->background && ( FacebookCapiCircuitBreaker::is_transport_cooling_down()
                || ( $this->retry_queue && ! MetaRequestBudget::can_start() ) ) ) {
                $eligible = $already_filtered ? $events : apply_filters( 'before_conversions_api_event_sent', $events );
                return $this->defer( $eligible, $partner_agent, 'Conversions API temporarily unavailable (storefront wait limit)' );
            }

            $response = $this->send_request( $events, $partner_agent, $this->test_event_code, $already_filtered );
            if ( null === $response ) {
                // The before_conversions_api_event_sent filter removed every
                // event, so no request was made and there is no outcome to
                // record on the circuit breaker.
                return array(
                    'success'         => true,
                    'events_received' => 0,
                    'sent_event_ids'  => array(),
                );
            }
            // A response without a count is not a delivery receipt. Only
            // the worker can split a partially accepted batch to isolate
            // an uncounted event. Keep the original IDs for deduplication.
            $received = $response->getEventsReceived();
            $sent     = count( $this->last_sent_events );
            if ( ! is_int( $received ) || $received < 0 || $received > $sent ) {
                if ( ! $this->background ) {
                    FacebookCapiCircuitBreaker::start_transport_cooldown();
                }
                return $this->defer( $this->last_sent_events, $partner_agent, 'Missing Conversions API acknowledgement' );
            }
            if ( $received < $sent && ! $this->background && $this->retry_queue ) {
                return $this->defer( $this->last_sent_events, $partner_agent, 'Incomplete Conversions API acknowledgement' );
            }
            FacebookCapiCircuitBreaker::record_success();
            return array(
                'success'         => true,
                'events_received' => $received,
                // The ids that went out after the filter ran; callers that
                // acknowledge delivery must use this list, not their input.
                'sent_event_ids'  => $this->last_sent_event_ids(),
            );
        } catch ( \Throwable $error ) {
            $transport_failure = FacebookCapiCircuitBreaker::classify_transport_failure( $error );
            if ( null !== $transport_failure ) {
                if ( ! $this->background ) {
                    FacebookCapiCircuitBreaker::start_transport_cooldown();
                }
                return $this->defer( $this->last_sent_events, $partner_agent, 'Conversions API temporarily unavailable' );
            }

            if ( $error instanceof \Exception ) {
                FacebookCapiCircuitBreaker::record_exception( $error );
            }
            if ( $this->should_log_exception( $error ) ) {
                // SDK messages and traces can include request data or secrets.
                $this->logger->error( '[Facebook Pixel for WordPress] CAPI batch dropped: send failed.' );
            }
            return array(
                'success' => false,
                'status'  => FacebookCapiCircuitBreaker::is_tripped() ? 'auth_blocked' : ( $error instanceof RequestException ? 'rejected' : 'failed' ),
                'error'   => $this->build_error_payload( $error ),
            );
        }
    }

    /**
     * Executes a CAPI request with a short in-request network budget, or the
     * longer background budget for retries.
     *
     * @param EventRequest $request The request to execute.
     * @return \FacebookPixelPlugin\FacebookAds\Object\ServerSide\EventResponse
     */
    protected function execute_request( EventRequest $request ) {
        if ( $this->background ) {
            $request->setTimeouts( self::BACKGROUND_CONNECT_TIMEOUT, self::BACKGROUND_TOTAL_TIMEOUT );
            return parent::execute_request( $request );
        }
        if ( ! $this->retry_queue ) {
            // An admin test needs its own response, never a queued send.
            $request->setTimeouts( self::CONNECT_TIMEOUT, self::TOTAL_TIMEOUT );
            return parent::execute_request( $request );
        }

        // A slow but successful reply only shortens what is left for this
        // page. Other visitors keep sending synchronously.
        $request->setTimeouts( self::CONNECT_TIMEOUT, self::TOTAL_TIMEOUT, MetaRequestBudget::remaining_ms() );
        $start = hrtime( true );
        try {
            return parent::execute_request( $request );
        } finally {
            MetaRequestBudget::record( $start );
        }
    }

    /**
     * Hands the already filtered payload to the durable queue on a transient failure.
     *
     * @param array  $events  Events eligible to send.
     * @param string $agent   Original request partner agent.
     * @param string $message Safe failure reason.
     * @return array
     */
    private function defer( $events, $agent, $message ) {
        $result = $this->send_failure( $message, 'retryable' );
        if ( $this->background && ! $this->retry_queue ) {
            return $result;
        }
        if ( $this->retry_queue && empty( $this->test_event_code ) && is_array( $events ) && $events ) {
            try {
                $result['deferred_event_ids'] = $this->retry_queue->enqueue( $events, $agent );
            } catch ( \Throwable $error ) {
                $result['deferred_event_ids'] = array();
            }
            if ( count( $result['deferred_event_ids'] ) < count( $events ) ) {
                // During an outage this happens on every request; the queue
                // logs it once until it empties.
                $this->retry_queue->report_refused();
            }
        }
        return $result;
    }

    /**
     * Returns a failed send with a fixed message and no request details.
     *
     * @param string $message Safe failure reason.
     * @param string $status  Machine-readable failure category.
     * @return array
     */
    private function send_failure( $message, $status ) {
        return array(
            'success' => false,
            'status'  => $status,
            'error'   => array(
                'message' => $message,
                'code'    => 0,
            ),
        );
    }

    /**
     * Builds a user-facing error payload from an exception, preferring the CAPI
     * "error_user_msg" when the SDK provides one.
     *
     * @param \Throwable $e The exception raised by the CAPI send.
     * @return array The error payload: 'message', 'error_user_msg' and 'code'.
     */
    private function build_error_payload( \Throwable $e ) {
        $error_message      = $e instanceof RequestException ? $e->getMessage() : 'Conversions API send failed';
        $error_user_message = $error_message;

        if ( $e instanceof RequestException ) {
            $error_user_message = $e->getErrorUserMessage();
            if ( empty( $error_user_message ) ) {
                $error_user_message = $error_message;
            }
        }

        return array(
            'message'        => $error_message,
            'error_user_msg' => $error_user_message,
            'code'           => $e->getCode(),
        );
    }

    /**
     * Whether an exception should be logged. Test-event RequestExceptions are
     * expected when a payload is deliberately invalid, so they are not logged.
     *
     * @param \Throwable $e The exception raised by the CAPI send.
     * @return bool
     */
    private function should_log_exception( \Throwable $e ) {
        if ( ! empty( $this->test_event_code ) && $e instanceof RequestException ) {
            return false;
        }
        return true;
    }

    /**
     * Checks if the given events are a single OpenBridge event.
     *
     * Determines whether the array contains exactly one event whose custom data
     * has a 'fb_integration_tracking' property set to 'wp-cloudbridge-plugin',
     * in which case the partner agent is suffixed with '_ob'.
     *
     * @param array $events An array of events to check.
     * @return bool True if the event is an OpenBridge event, false otherwise.
     */
    private static function is_open_bridge_event( $events ) {
        if ( count( $events ) !== 1 ) {
            return false;
        }

        $custom_data = $events[0]->getCustomData();
        if ( ! $custom_data ) {
            return false;
        }

        $custom_properties = $custom_data->getCustomProperties();
        if ( ! $custom_properties ||
            ! isset( $custom_properties['fb_integration_tracking'] ) ) {
            return false;
        }

        return 'wp-cloudbridge-plugin' ===
        $custom_properties['fb_integration_tracking'];
    }

    /**
     * Suffixes the partner agent with '_ob' for OpenBridge events.
     *
     * @param \FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event[] $events The events.
     * @return string
     */
    private function get_partner_agent( $events = array() ) {
        $agent = FacebookWordpressOptions::get_agent_string();
        if ( self::is_open_bridge_event( $events ) ) {
            $agent .= '_ob';
        }
        return $agent;
    }
}
