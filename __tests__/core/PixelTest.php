<?php
/**
 * Facebook Pixel Plugin PixelTest class.
 *
 * This file contains the main logic for PixelTest.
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

namespace FacebookPixelPlugin\Tests\Core;

use FacebookPixelPlugin\Tests\FacebookWordpressTestBase;
use FacebookPixelPlugin\Core\FacebookSignalState;
use FacebookPixelPlugin\Core\Pixel;
use FacebookPixelPlugin\Core\FacebookPluginConfig;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event;
use FacebookPixelPlugin\Core\FacebookTrackingFacade;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\CustomData;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\UserData;
use FacebookPixelPlugin\Integration\TrackableIntegrationBase;

/**
 * PixelTest class.
 *
 * Migrated from PixelRendererTest: the browser-Pixel rendering that used to live
 * in PixelRenderer now lives in Pixel. Unlike PixelRenderer, Pixel does NOT
 * inject the fb_integration_tracking name — it is baked into the event's
 * custom_data at creation time (see ServerEventFactory), so these tests put it
 * on the event's custom data and assert it is rendered through.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class PixelTest extends FacebookWordpressTestBase {

    /**
     * Mocks the encoding functions the render path touches, and the request
     * context that decides whether the rendered markup may be stored by a page
     * cache (a guest page render by default).
     *
     * @param bool $cacheable  Whether a page cache may store the response.
     * @param bool $doing_ajax Whether the code is rendered into an AJAX response.
     * @return void
     */
    private function mock_wp_functions( $cacheable = true, $doing_ajax = false ) {
        $this->mockCacheableResponse( $cacheable, $doing_ajax );
        \WP_Mock::userFunction( 'get_option', array( 'return' => array() ) );
        \WP_Mock::userFunction(
            'wp_unslash',
            array(
                'return' => function ( $input ) {
                    return $input;
                },
            )
        );
        \WP_Mock::userFunction(
            'wp_json_encode',
            array(
                'return' => function ( $data, $options = 0 ) {
                    return json_encode( $data );
                },
            )
        );
    }

    /**
     * Builds an event whose custom data already carries fb_integration_tracking
     * (as ServerEventFactory would bake it in at creation time).
     *
     * @param string     $event_name  The Meta event name.
     * @param string     $event_id    The event id.
     * @param CustomData $custom_data Optional base custom data to extend.
     * @return Event The event.
     */
    private function make_event( $event_name, $event_id, $custom_data = null ) {
        $custom_data = $custom_data ?? new CustomData();
        $custom_data->addCustomProperty( 'fb_integration_tracking', 'Test' );

        return ( new Event() )
            ->setEventName( $event_name )
            ->setEventId( $event_id )
            ->setEventTime( 1234 )
            ->setCustomData( $custom_data );
    }

    /**
     * Tests that an active render emits consent-aware markup with the
     * event's custom data (including the baked-in fb_integration_tracking).
     *
     * @return void
     */
    public function testGenerateScriptForStandardEvent() {
        $this->mock_wp_functions();

        $pixel = new Pixel();
        $event = $this->make_event( 'ViewContent', 'TestEventId' );

        $code = $pixel->generate_script_for_event( $event, true );

        $this->assertStringContainsString( "<script type='text/javascript'>FacebookSignal.queueEvent(", $code );
        $this->assertStringContainsString( '"event_name":"ViewContent"', $code );
        $this->assertStringContainsString( '"is_custom":false', $code );
        $this->assertStringContainsString( '"cacheable":true', $code );
        $this->assertStringContainsString( '"fresh_event_id":true', $code );
        $this->assertStringContainsString( '"fb_integration_tracking":"Test"', $code );
        $this->assertStringNotContainsString( 'fbq(', $code );
    }

    /**
     * An event delivered through an AJAX response, such as a form plugin's
     * submit endpoint, is never stored by a page cache, so its event id is
     * rendered plainly and always sent.
     *
     * @return void
     */
    public function testGenerateScriptKeepsEventIdForAjaxDeliveredEvent() {
        $this->mock_wp_functions( true, true );

        $pixel = new Pixel();
        $event = $this->make_event( 'Lead', 'TestEventId' );

        $code = $pixel->generate_script_for_event( $event, false );

        $this->assertStringContainsString( 'FacebookSignal.queueEvent(', $code );
        $this->assertStringContainsString( '"event_id":"TestEventId"', $code );
        $this->assertStringContainsString( '"cacheable":false', $code );
        $this->assertStringNotContainsString( '<script', $code );
        $this->assertStringNotContainsString( 'isStalePage', $code );
    }

    /**
     * A page rendered for a logged-in visitor is never stored by a page cache
     * either, so its event ids are rendered plainly.
     *
     * @return void
     */
    public function testGenerateScriptKeepsEventIdForLoggedInVisitor() {
        $this->mock_wp_functions( false );

        $pixel = new Pixel();
        $event = $this->make_event( 'Purchase', 'TestEventId' );

        $code = $pixel->generate_script_for_event( $event, true );

        $this->assertStringContainsString( '"event_id":"TestEventId"', $code );
        $this->assertStringContainsString( '"cacheable":false', $code );
        $this->assertStringNotContainsString( 'isStalePage', $code );
    }

    /**
     * Tests that non-standard events are marked as custom.
     *
     * @return void
     */
    public function testGenerateScriptForCustomEvent() {
        $this->mock_wp_functions();

        $pixel = new Pixel();
        $event = $this->make_event( 'Custom', 'TestEventId' );

        $code = $pixel->generate_script_for_event( $event, true );

        $this->assertStringContainsString( '"event_name":"Custom"', $code );
        $this->assertStringContainsString( '"is_custom":true', $code );
    }

    /**
     * Tests that custom data (currency/value) is normalized and rendered.
     *
     * @return void
     */
    public function testGenerateScriptForCustomData() {
        $this->mock_wp_functions();

        $pixel       = new Pixel();
        $custom_data = ( new CustomData() )
            ->setCurrency( 'USD' )
            ->setValue( '30.00' );
        $event       = $this->make_event( 'Purchase', 'TestEventId', $custom_data );

        $code = $pixel->generate_script_for_event( $event, true );

        $this->assertStringContainsString( '"value":"30.00"', $code );
        $this->assertStringContainsString( '"currency":"usd"', $code );
    }

    /**
     * Tests that multiple queued events are each rendered as their own queueEvent()
     * call by generate_script_for_tracked_events().
     *
     * @return void
     */
    public function testGenerateScriptForMultipleTrackedEvents() {
        $this->mock_wp_functions();

        $pixel = new Pixel();
        $pixel->enqueue( $this->make_event( 'Lead', 'TestEventId1' ) );
        $pixel->enqueue( $this->make_event( 'Lead', 'TestEventId2' ) );

        $code = $pixel->generate_script_for_tracked_events( true );

        $this->assertSame( 2, substr_count( $code, 'FacebookSignal.queueEvent(' ) );
        $this->assertStringContainsString( '"event_id":"TestEventId1"', $code );
        $this->assertStringContainsString( '"event_id":"TestEventId2"', $code );
        $this->assertSame( '', $pixel->generate_script_for_tracked_events( true ) );
    }

    /**
     * Tests that held rendering queues the event (FacebookSignal.queueEvent)
     * instead of firing fbq() directly.
     *
     * @return void
     */
    public function testGenerateQueueScriptWhenHeld() {
        $this->mock_wp_functions();
        FacebookSignalState::hold();

        $pixel = new Pixel();
        $event = $this->make_event( 'Lead', 'TestEventId' );

        $code = $pixel->generate_script_for_event( $event, true );

        $this->assertStringContainsString( 'FacebookSignal.queueEvent(', $code );
        $this->assertStringContainsString( '"event_name":"Lead"', $code );
        $this->assertStringContainsString( '"event_id":"TestEventId"', $code );
        $this->assertStringContainsString( '"cacheable":true', $code );
        $this->assertStringContainsString(
            '"fb_integration_tracking":"Test"',
            $code
        );
        $this->assertStringNotContainsString( "fbq('track'", $code );
    }

    /**
     * A held event delivered through an AJAX response tells the browser its id
     * belongs to this visitor alone, so the id is kept on release.
     *
     * @return void
     */
    public function testGenerateQueueScriptMarksAjaxMarkupAsNotCacheable() {
        $this->mock_wp_functions( true, true );
        FacebookSignalState::hold();

        $pixel = new Pixel();
        $event = $this->make_event( 'Lead', 'TestEventId' );

        $code = $pixel->generate_script_for_event( $event, false );

        $this->assertStringContainsString( '"event_id":"TestEventId"', $code );
        $this->assertStringContainsString( '"cacheable":false', $code );
    }

    /**
     * An integration builds its AJAX queue payload before the response is returned.
     * The payload should keep matching data, but not the release request's context.
     *
     * @return void
     */
    public function testHeldAjaxDeliveryStagesUserDataBeforeRenderingWithoutSending() {
        $this->mock_wp_functions( true, true );
        FacebookSignalState::hold();
        FacebookSignalState::reset_queue();
        $facade = \Mockery::mock( FacebookTrackingFacade::class, array( 'test-agent', '1234' ) )->makePartial();
        $facade->shouldReceive( 'is_enabled' )->andReturn( true );
        $facade->shouldReceive( 'track_server_event' )->never();
        $integration = new class( $facade ) extends TrackableIntegrationBase {
            protected function set_up_tracking() {}

            protected function deliver_ajax_browser_event( $args ) {
                echo $this->generate_pixel_script_for_ajax( $args[0], false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured by the test.
            }

            public function submit( Event $event ) {
                $this->deliver( $event, self::BROWSER_AJAX, self::SERVER_SYNC, array( $event ) );
            }
        };
        $email = 'lead@example.test';
        $event = $this->make_event( 'Lead', 'held-lead' )->setUserData(
            ( new UserData() )->setEmail( $email )->setCity( 'Dublin' )->setClientUserAgent( 'request-only-agent' )
        );

        ob_start();
        try {
            $integration->submit( $event );
        } finally {
            $code = ob_get_clean();
        }

        $this->assertStringContainsString( 'FacebookSignal.queueEvent(', $code );
        $this->assertStringContainsString( '"event_id":"held-lead"', $code );
        $this->assertStringContainsString( '"em":["' . hash( 'sha256', $email ) . '"]', $code );
        $this->assertStringContainsString( '"ct":["' . hash( 'sha256', 'dublin' ) . '"]', $code );
        $this->assertStringNotContainsString( $email, $code );
        $this->assertStringNotContainsString( 'request-only-agent', $code );
        $this->assertStringNotContainsString( "fbq('track'", $code );
        $this->assertConditionsMet();
    }

    /**
     * Even staged matching data must not appear in HTML that can be cached.
     *
     * @return void
     */
    public function testHeldCacheableMarkupOmitsStagedUserData() {
        $this->mock_wp_functions();
        FacebookSignalState::hold();
        $email = 'lead@example.test';
        $event = $this->make_event( 'Lead', 'cacheable-lead' )->setUserData( ( new UserData() )->setEmail( $email ) );
        FacebookSignalState::queue_event( $event );

        $pixel = new Pixel( 'test-agent', '1234' );
        $code  = $pixel->generate_queue_script_for_event( $event );

        $this->assertStringContainsString( '"cacheable":true', $code );
        $this->assertStringNotContainsString( '"user_data"', $code );
        $this->assertStringNotContainsString( $email, $code );
        $this->assertStringNotContainsString( hash( 'sha256', $email ), $code );
    }

    /**
     * The cache threshold defaults to five minutes.
     *
     * @return void
     */
    public function testGetCacheThresholdDefaultsToFiveMinutes() {
        $this->assertSame( 300, FacebookPluginConfig::CACHE_STALE_THRESHOLD );
        $this->assertSame( 300, Pixel::get_cache_threshold() );
    }

    /**
     * Sites tune the cache threshold through a filter.
     *
     * @return void
     */
    public function testGetCacheThresholdIsFilterable() {
        \WP_Mock::onFilter( FacebookPluginConfig::CACHE_STALE_THRESHOLD_FILTER )
            ->with( FacebookPluginConfig::CACHE_STALE_THRESHOLD )
            ->reply( '120' );

        $this->assertSame( 120, Pixel::get_cache_threshold() );
    }

    /**
     * A filter cannot push the threshold below zero.
     *
     * @return void
     */
    public function testGetCacheThresholdIsNeverNegative() {
        \WP_Mock::onFilter( FacebookPluginConfig::CACHE_STALE_THRESHOLD_FILTER )
            ->with( FacebookPluginConfig::CACHE_STALE_THRESHOLD )
            ->reply( -5 );

        $this->assertSame( 0, Pixel::get_cache_threshold() );
    }

    /**
     * Tests that held raw rendering (no script tag) still returns queue-aware JS.
     *
     * @return void
     */
    public function testGenerateQueueScriptWhenHeldWithoutScriptTag() {
        $this->mock_wp_functions();
        FacebookSignalState::hold();

        $pixel = new Pixel();
        $event = $this->make_event( 'Purchase', 'TestEventId' );

        $code = $pixel->generate_script_for_event( $event, false );

        $this->assertStringContainsString( 'FacebookSignal.queueEvent(', $code );
        $this->assertStringContainsString( '"event_name":"Purchase"', $code );
        $this->assertStringContainsString( '"event_id":"TestEventId"', $code );
        $this->assertStringNotContainsString( '<script', $code );
    }

    /**
     * Tests that when held, all queued events are rendered as separate
     * FacebookSignal.queueEvent() calls (one per event) rather than fbq() calls.
     *
     * @return void
     */
    public function testGenerateScriptForMultipleTrackedEventsWhenHeld() {
        $this->mock_wp_functions();
        FacebookSignalState::hold();

        $pixel = new Pixel();
        $pixel->enqueue( $this->make_event( 'Lead', 'TestEventId1' ) );
        $pixel->enqueue( $this->make_event( 'Purchase', 'TestEventId2' ) );

        $code = $pixel->generate_script_for_tracked_events( true );

        // One queueEvent per event, and no direct fbq() firing.
        $this->assertSame( 2, substr_count( $code, 'FacebookSignal.queueEvent(' ) );
        $this->assertStringContainsString( '"event_name":"Lead"', $code );
        $this->assertStringContainsString( '"event_id":"TestEventId1"', $code );
        $this->assertStringContainsString( '"event_name":"Purchase"', $code );
        $this->assertStringContainsString( '"event_id":"TestEventId2"', $code );
        $this->assertStringContainsString(
            '"fb_integration_tracking":"Test"',
            $code
        );
        $this->assertStringNotContainsString( "fbq('track'", $code );
        $this->assertStringNotContainsString( "fbq('trackCustom'", $code );
    }
}
