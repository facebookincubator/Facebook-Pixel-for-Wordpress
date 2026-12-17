<?php
/**
 * Copyright (C) 2017-present, Meta, Inc.
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; version 2 of the License.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * @package FacebookPixelPlugin
 */

namespace FacebookPixelPlugin\Core;

use FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event;

defined( 'ABSPATH' ) || die( 'Direct access not allowed' );

/**
 * Class ServerEventAsyncTask
 */
class ServerEventAsyncTask extends \WP_Async_Task {
    /**
     * WordPress action for a non-blocking CAPI postback. Callers can pass one
     * Event or a flat array of Events.
     *
     * @var string
     */
    const ACTION = 'send_server_events';

    /**
     * The action to be performed by this task.
     *
     * @var string
     */
    protected $action = self::ACTION;

    /**
     * The tracking facade used to dispatch the events in the background.
     *
     * @var FacebookTrackingFacade
     */
    private $tracking_facade;

    /**
     * Normalized events accumulated across calls to the public action.
     * WP_Async_Task keeps only the last prepared payload before shutdown.
     *
     * @var array
     */
    private $pending_events = array();

    /**
     * Registers the async-task hooks and stores the tracking facade used to send
     * the events in the background postback.
     *
     * @param FacebookTrackingFacade $tracking_facade The tracking facade.
     */
    public function __construct( FacebookTrackingFacade $tracking_facade ) {
        parent::__construct();
        $this->tracking_facade = $tracking_facade;
    }

    /**
     * Prepares a flat list of normalized events for the postback. The optional
     * legacy count argument does not determine the shape of the payload.
     *
     * @param array $data Action arguments, with one Event or an array of Events first.
     * @return array The encoded batch and its actual count.
     * @throws \InvalidArgumentException If the action payload is not an Event batch.
     * @throws \RuntimeException Aborts launch without replacing an earlier valid payload.
     */
    protected function prepare_data( $data ) {
        $events = $data[0] ?? array();
        $events = is_array( $events ) ? $events : array( $events );

        try {
            if ( empty( $events ) ) {
                throw new \InvalidArgumentException( 'Missing CAPI events.' );
            }

            $events_as_array = $this->pending_events;
            foreach ( $events as $event ) {
                if ( ! $event instanceof Event ) {
                    throw new \InvalidArgumentException( 'Expected a flat batch of CAPI events.' );
                }
                $events_as_array[] = $event->normalize();
            }
            $encoded = wp_json_encode( $events_as_array );
            if ( false === $encoded ) {
                throw new \RuntimeException( 'Could not encode the CAPI event batch.' );
            }
        } catch ( \Throwable $error ) {
            // The parent catches Exception, but not Error (including TypeError).
            throw new \RuntimeException( 'Could not prepare the CAPI event postback.' );
        }

        $this->pending_events = $events_as_array;
        return array(
            'event_data' => base64_encode( $encoded ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
            'num_events' => count( $events_as_array ),
        );
    }

    /**
     * Reconstructs and dispatches a postback as one synchronous CAPI batch.
     *
     * @return void
     */
    protected function run_action() {
        try {
            // WP_Async_Task verifies its postback nonce before calling run_action().
            $event_data = $_POST['event_data'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            if ( ! is_string( $event_data ) || '' === $event_data ) {
                return;
            }
            $decoded = base64_decode( wp_unslash( $event_data ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
            if ( false === $decoded ) {
                return;
            }
            $events_as_array = json_decode( $decoded, true );
            if ( ! is_array( $events_as_array ) || empty( $events_as_array ) || array_values( $events_as_array ) !== $events_as_array ) {
                return;
            }

            $events = array();
            foreach ( $events_as_array as $event_as_array ) {
                if ( ! is_array( $event_as_array ) || ! is_string( $event_as_array['event_name'] ?? null ) || '' === $event_as_array['event_name'] ) {
                    return;
                }
                $events[] = ServerEventFactory::create_from_array( $event_as_array );
            }
            $this->tracking_facade->track_server_event( $events, FacebookTrackingFacade::SERVER_SYNC );
        } catch ( \Throwable $error ) {
            ( new Logger() )->error( 'Meta Pixel: Could not process the CAPI event postback.' );
        }
    }
}
