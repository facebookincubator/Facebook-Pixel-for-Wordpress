<?php
/**
 * Facebook Pixel Plugin Pixel class.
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

defined( 'ABSPATH' ) || die( 'Direct access not allowed' );

use FacebookPixelPlugin\FacebookAds\Object\ServerSide\CustomData;

/**
 * Handles browser-side Meta Pixel event tracking.
 *
 * Queues events during a request and renders consent-aware calls for the
 * FacebookSignal runtime, distinguishing standard events from custom events.
 */
class Pixel {

    /**
     * Browser events queued during the request for output in the footer.
     *
     * @var \FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event[]
     */
    private $browser_events = array();

    const EVENT_ID     = 'eventID';
    const TRACK        = 'track';
    const TRACK_CUSTOM = 'trackCustom';
    const SCRIPT_TAG   =
    "<script type='text/javascript'>%s</script>";
    /**
     * The list of standard (normal) Meta Pixel events.
     *
     * Built from the event constants on FacebookPixel. Any event whose name is
     * not in this list is treated as a custom event (fired with `trackCustom`
     * instead of `track`).
     *
     * @var string[]
     */
    const NORMAL_EVENTS = array(
        FacebookPixel::ADDPAYMENTINFO,
        FacebookPixel::ADDTOCART,
        FacebookPixel::ADDTOWISHLIST,
        FacebookPixel::COMPLETEREGISTRATION,
        FacebookPixel::CONTACT,
        FacebookPixel::CUSTOMIZEPRODUCT,
        FacebookPixel::DONATE,
        FacebookPixel::FINDLOCATION,
        FacebookPixel::INITIATECHECKOUT,
        FacebookPixel::LEAD,
        FacebookPixel::PAGEVIEW,
        FacebookPixel::PURCHASE,
        FacebookPixel::SCHEDULE,
        FacebookPixel::SEARCH,
        FacebookPixel::STARTTRIAL,
        FacebookPixel::SUBMITAPPLICATION,
        FacebookPixel::SUBSCRIBE,
        FacebookPixel::VIEWCONTENT,
    );

    /**
     * Registered AJAX DOM elements (footer markup such as AJAX listener scripts
     * or cart-fragment placeholders) printed on wp_footer.
     *
     * @var string[]
     */
    private $ajax_dom_elements = array();

    /**
     * Registers the render hooks.
     */
    public function __construct() {
        add_action( 'wp_head', array( $this, 'initialize' ) );
        add_action( 'wp_footer', array( $this, 'print_out_pending_dom_elements' ), 99 );
        add_action( 'wp_footer', array( $this, 'print_out_ajax_dom_elements' ), 99 );
    }

    /**
     * Initializes the pixel on wp_head.
     *
     * @return void
     */
    public function initialize() {
    }

    /**
     * Registers a footer AJAX DOM element to be printed on wp_footer.
     *
     * @param string $ajax_dom_element The element markup (e.g. an AJAX listener
     *                                 script or a cart-fragment placeholder div).
     * @return void
     */
    public function register_ajax_dom_element( $ajax_dom_element ) {
        $this->ajax_dom_elements[] = $ajax_dom_element;
    }

    /**
     * Prints all registered AJAX DOM elements into the page footer, verbatim.
     *
     * @return void
     */
    public function print_out_ajax_dom_elements() {
        $html = '';
        foreach ( $this->ajax_dom_elements as $ajax_dom_element ) {
            $html .= $ajax_dom_element;
        }
        printf(
            '%s',
            $html // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Pixel DOM is plugin-generated script, not user input.
        );
    }

    /**
     * Prints the queued pixel events into the page footer.
     *
     * Wraps the generated event script in Meta Pixel Event Code comment markers.
     *
     * @return void
     */
    public function print_out_pending_dom_elements() {
        $pixel_dom = $this->generate_script_for_tracked_events( true );
        printf(
            '
            <!-- Meta Pixel Event Code -->
            %s
            <!-- End Meta Pixel Event Code -->',
            $pixel_dom // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Pixel DOM is plugin-generated script, not user input.
        );
    }

    /**
     * Queues an event to be rendered later in the page.
     *
     * @param \FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event $event The event to enqueue.
     * @return void
     */
    public function enqueue( $event ) {
        $this->browser_events[] = $event;
    }

    /**
     * Generates the browser queue JavaScript for a single event.
     *
     * @param \FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event $event              The event to render.
     * @param bool                                                     $include_script_tag Whether to wrap the output in a <script> tag. Default true.
     * @return string The generated script, or an empty string when the event is empty.
     */
    public function generate_script_for_event( $event, $include_script_tag ) {
        if ( empty( $event ) ) {
            return '';
        }

        $result = $this->generate_queue_code_for_event( $event );

        if ( $include_script_tag ) {
            $result = sprintf( self::SCRIPT_TAG, $result );
        }

        return $result;
    }

    /**
     * Generates the browser queue JavaScript for all queued events.
     *
     * Flushes the queued browser events after generating the script.
     *
     * @param bool $include_script_tag Whether to wrap the output in a <script> tag. Default true.
     * @return string The generated script, or an empty string when no events are queued.
     */
    public function generate_script_for_tracked_events( $include_script_tag ) {
        if ( empty( $this->browser_events ) ) {
            return '';
        }

        $result = '';
        foreach ( $this->browser_events as $event ) {
            $result .= $this->generate_queue_code_for_event( $event );
        }
        $this->flush_browser_events();

        if ( $include_script_tag ) {
            $result = sprintf( self::SCRIPT_TAG, $result );
        }

        return $result;
    }

    /**
     * Gets the page age, in seconds, beyond which the browser treats a page as
     * served from a full-page cache.
     *
     * Event ids rendered into cached HTML are shared by every visitor who
     * receives the copy, so Pixel fires from a cached copy omit them and flag
     * the agent string instead. The browser measures the age from when it
     * requested the page, so the threshold only has to absorb clock differences
     * between the server and the visitor's device.
     *
     * Too low costs more than too high. A clock that is off by more than the
     * threshold strips the id from every event on a fresh page, so no Pixel
     * event pairs with its server event any more. Too high only loses the
     * cached visitors who arrive within that many seconds of each cache fill.
     *
     * @return int The threshold in seconds, never negative.
     */
    public static function get_cache_threshold() {
        /**
         * Filters the page age, in seconds, beyond which the browser treats a
         * page as served from a full-page cache.
         *
         * @param int $threshold Page age in seconds. Default 300.
         */
        $threshold = apply_filters(
            FacebookPluginConfig::CACHE_STALE_THRESHOLD_FILTER,
            FacebookPluginConfig::CACHE_STALE_THRESHOLD
        );

        return max( 0, (int) $threshold );
    }

    /**
     * Clears the queue of browser events.
     *
     * @return void
     */
    public function flush_browser_events() {
        $this->browser_events = array();
    }

    /**
     * Generates JavaScript that checks browser consent before sending.
     *
     * @param \FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event $event The event.
     * @return string The generated queue script.
     */
    private function generate_queue_code_for_event( $event ) {
        // build_queue_payload() expects the custom data as an array; pass the
        // normalized custom_data (which already carries fb_integration_tracking)
        // and fold the event id in so it survives into the queued payload.
        $normalized_custom_data = self::get_normalized_custom_data( $event );
        if ( ! empty( $event->getEventId() ) ) {
            $normalized_custom_data[ self::EVENT_ID ] = $event->getEventId();
        }

        $payload               = FacebookPixel::build_queue_payload(
            $event->getEventName(),
            $normalized_custom_data,
            '',
            ! in_array( $event->getEventName(), self::NORMAL_EVENTS, true )
        );
        $payload['event_time'] = $event->getEventTime();

        return 'FacebookSignal.queueEvent(' .
            wp_json_encode(
                $payload,
                JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP |
                    JSON_HEX_APOS | JSON_HEX_QUOT
            ) .
            ');';
    }

    /**
     * Returns the event's normalized custom data, falling back to an empty
     * CustomData when the event has none.
     *
     * @param \FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event $event The event.
     * @return array The normalized custom data.
     */
    private static function get_normalized_custom_data( $event ) {
        // The fb_integration_tracking custom property is added to the event's
        // custom_data at event-creation time (see ServerEventFactory), so it is
        // already present in normalize() below — the Pixel layer no longer needs
        // to know the integration name.
        $normalized_custom_data = (
            $event->getCustomData() !== null ?
            $event->getCustomData() :
            new CustomData()
        )->normalize();

        return $normalized_custom_data;
    }
}
