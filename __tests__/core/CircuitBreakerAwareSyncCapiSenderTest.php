<?php
/**
 * Facebook Pixel Plugin CircuitBreakerAwareSyncCapiSenderTest class.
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

use FacebookPixelPlugin\Core\CapiRetryQueue;
use FacebookPixelPlugin\Core\CircuitBreakerAwareSyncCapiSender;
use FacebookPixelPlugin\Core\FacebookCapiCircuitBreaker;
use FacebookPixelPlugin\Core\Logger;
use FacebookPixelPlugin\FacebookAds\Api;
use FacebookPixelPlugin\FacebookAds\Exception\Exception as SdkException;
use FacebookPixelPlugin\FacebookAds\Http\Adapter\AdapterInterface;
use FacebookPixelPlugin\FacebookAds\Http\Exception\RequestException;
use FacebookPixelPlugin\FacebookAds\Http\Response;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\HttpServiceInterface;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\EventRequest;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\EventResponse;
use FacebookPixelPlugin\Tests\FacebookWordpressTestBase;

/**
 * Sender whose network call is replaced by a canned response, so the filter
 * and result-shaping logic in the base class runs for real.
 */
final class FakeNetworkSyncCapiSender extends CircuitBreakerAwareSyncCapiSender {
    /**
     * Events the fake "API" saw.
     *
     * @var Event[]
     */
    public $executed_events = array();

    /** @var \Throwable|null Synthetic failure before the API responds. */
    public $failure = null;

    /** @var int Number of attempted requests. */
    public $attempts = 0;

    /**
     * Records the request's events and answers as if the API accepted them all.
     *
     * @param EventRequest $request The built request.
     * @return EventResponse
     */
    protected function execute_request( EventRequest $request ) {
        ++$this->attempts;
        if ( null !== $this->failure ) {
            throw $this->failure;
        }
        $this->executed_events = $request->getEvents();
        return ( new EventResponse() )->setEventsReceived( count( $this->executed_events ) );
    }
}

/**
 * CircuitBreakerAwareSyncCapiSenderTest class.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CircuitBreakerAwareSyncCapiSenderTest extends FacebookWordpressTestBase {

    /**
     * Tests that when the before_conversions_api_event_sent filter removes every
     * event, send() returns a benign result (no request made) instead of
     * dereferencing a null response — the null-response regression.
     *
     * @return void
     */
    public function testFilterEmptyingEventsReturnsBenignResult() {
        self::mockFacebookWordpressOptions();
        // Circuit closed: is_send_allowed() reads this transient and allows send.
        \WP_Mock::userFunction( 'get_transient', array( 'return' => false ) );

        $event = \Mockery::mock(
            'FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event'
        );
        $event->shouldReceive( 'getCustomData' )->andReturn( null );
        $events = array( $event );

        // The filter drops all events before the request is built.
        \WP_Mock::onFilter( 'before_conversions_api_event_sent' )
            ->with( $events )
            ->reply( array() );

        $sender = new CircuitBreakerAwareSyncCapiSender(
            \Mockery::mock( Logger::class )
        );

        $result = $sender->send( $events );

        $this->assertTrue( $result['success'] );
        $this->assertSame( 0, $result['events_received'] );
        $this->assertSame( array(), $result['sent_event_ids'] );
    }

    /**
     * Tests that when the filter removes part of the batch, the result lists
     * only the ids that were actually sent, so a caller acknowledging delivery
     * does not drop the filtered-out events.
     *
     * @return void
     */
    public function testPartialFilteringReportsOnlyTheSentIds() {
        self::mockFacebookWordpressOptions();
        \WP_Mock::userFunction( 'get_transient', array( 'return' => false ) );
        \WP_Mock::userFunction( 'set_transient', array( 'return' => true ) );
        \WP_Mock::userFunction( 'delete_transient', array( 'return' => true ) );

        $api = \Mockery::mock( 'alias:FacebookPixelPlugin\FacebookAds\Api' );
        $api->shouldReceive( 'init' )->andReturn( $api );

        $one   = ( new Event() )->setEventId( 'id-one' );
        $two   = ( new Event() )->setEventId( 'id-two' );
        $three = ( new Event() )->setEventId( 'id-three' );
        $events = array( $one, $two, $three );

        // The filter drops the middle event before the request is built.
        \WP_Mock::onFilter( 'before_conversions_api_event_sent' )
            ->with( $events )
            ->reply( array( $one, $three ) );

        $sender = new FakeNetworkSyncCapiSender( \Mockery::mock( Logger::class ) );

        $result = $sender->send( $events );

        $this->assertTrue( $result['success'] );
        $this->assertSame( 2, $result['events_received'] );
        $this->assertSame( array( 'id-one', 'id-three' ), $result['sent_event_ids'] );
        $this->assertSame( array( $one, $three ), $sender->executed_events );
    }

    /**
     * @dataProvider transportFailures
     * @param string $reason The simulated failure category.
     */
    public function testTransportFailurePausesSendsUntilCooldownExpires( $reason ) {
        $failure = new SdkException( 'synthetic secret', 28 );
        $graph   = array(
            'upstream HTTP 5xx'     => array( 503, '{"error":{"message":"synthetic secret"}}' ),
            'graph throttle'        => array( 400, '{"error":{"message":"synthetic secret","code":4,"type":"OAuthException"}}' ),
            'graph rate limit'      => array( 400, '{"error":{"message":"synthetic secret","code":613}}' ),
            'graph temporary error' => array( 400, '{"error":{"message":"synthetic secret","code":2,"is_transient":true}}' ),
        );
        if ( isset( $graph[ $reason ] ) ) {
            $response = new Response();
            $response->setStatusCode( $graph[ $reason ][0] );
            $response->setBody( $graph[ $reason ][1] );
            $failure = RequestException::create( $response );
        }
        self::mockFacebookWordpressOptions();
        $api = \Mockery::mock( 'alias:FacebookPixelPlugin\FacebookAds\Api' );
        $api->shouldReceive( 'init' )->andReturn( $api );
        $cooling_down = false;
        $key          = FacebookCapiCircuitBreaker::TRANSPORT_COOLDOWN_TRANSIENT;
        \WP_Mock::userFunction(
            'get_transient',
            array( 'return' => static function ( $name ) use ( &$cooling_down, $key ) { return $key === $name && $cooling_down; } )
        );
        \WP_Mock::userFunction(
            'set_transient',
            array(
                'args'   => array( $key, true, 30 ),
                'times'  => 1,
                'return' => static function () use ( &$cooling_down ) { $cooling_down = true; return true; },
            )
        );
        $logger = \Mockery::mock( Logger::class );
        $queue  = \Mockery::mock( CapiRetryQueue::class );
        $queue->shouldReceive( 'enqueue' )->times( 3 )->andReturn( array( 'synthetic-id' ) );
        $sender          = new FakeNetworkSyncCapiSender( $logger, '', $queue );
        $sender->failure = $failure;
        $events          = array( ( new Event() )->setEventId( 'synthetic-id' ) );

        $initial = $sender->send( $events );
        $this->assertFalse( $initial['success'] );
        $this->assertSame( array( 'synthetic-id' ), $initial['deferred_event_ids'] );
        $this->assertSame( array( 'synthetic-id' ), $sender->send( $events )['deferred_event_ids'] );
        $this->assertSame( array( 'synthetic-id' ), $sender->send( $events )['deferred_event_ids'] );
        $this->assertSame( 1, $sender->attempts );

        $cooling_down    = false;
        $sender->failure = null;
        $this->assertTrue( $sender->send( $events )['success'] );
        $this->assertSame( 2, $sender->attempts );
    }

    public function testRefusedEventsAreReportedToTheQueueInsteadOfLoggedPerRequest() {
        self::mockFacebookWordpressOptions();
        $key = FacebookCapiCircuitBreaker::TRANSPORT_COOLDOWN_TRANSIENT;
        \WP_Mock::userFunction(
            'get_transient',
            array( 'return' => static function ( $name ) use ( $key ) { return $key === $name; } )
        );
        $logger = \Mockery::mock( Logger::class );
        $logger->shouldNotReceive( 'error' );
        $queue = \Mockery::mock( CapiRetryQueue::class );
        $queue->shouldReceive( 'enqueue' )->twice()->andReturn( array(), array( 'kept-id' ) );
        $queue->shouldReceive( 'report_refused' )->once();
        $sender = new FakeNetworkSyncCapiSender( $logger, '', $queue );

        $refused = $sender->send( array( ( new Event() )->setEventId( 'refused-id' ) ) );
        $kept    = $sender->send( array( ( new Event() )->setEventId( 'kept-id' ) ) );

        $this->assertSame( array(), $refused['deferred_event_ids'] );
        $this->assertSame( array( 'kept-id' ), $kept['deferred_event_ids'] );
        $this->assertSame( 0, $sender->attempts );
    }

    /** @return array Test cases for transport failures. */
    public function transportFailures() {
        return array(
            'timeout'        => array( 'transport timeout' ),
            '5xx'            => array( 'upstream HTTP 5xx' ),
            'throttle'       => array( 'graph throttle' ),
            'rate limit'     => array( 'graph rate limit' ),
            'temporary 400'  => array( 'graph temporary error' ),
        );
    }

    public function testUnexpectedThrowableIsCaughtWithoutLoggingItsMessage() {
        self::mockFacebookWordpressOptions();
        \WP_Mock::userFunction( 'get_transient', array( 'return' => false ) );
        \WP_Mock::userFunction( 'set_transient', array( 'times' => 0 ) );
        $api = \Mockery::mock( 'alias:FacebookPixelPlugin\FacebookAds\Api' );
        $api->shouldReceive( 'init' )->andReturn( $api );
        $logger = \Mockery::mock( Logger::class );
        $logger->shouldReceive( 'error' )->once()->with( '[Facebook Pixel for WordPress] CAPI batch dropped: send failed.' );
        $sender          = new FakeNetworkSyncCapiSender( $logger );
        $sender->failure = new \TypeError( 'synthetic secret' );

        $result = $sender->send( array( new Event() ) );

        $this->assertFalse( $result['success'] );
        $this->assertSame( 'Conversions API send failed', $result['error']['message'] );
    }

    public function testSyncBudgetIsAppliedWithoutChangingTheSdkDefaults() {
        $http = \Mockery::mock( HttpServiceInterface::class );
        $http->shouldReceive( 'executeRequest' )->once()->with(
            \Mockery::any(),
            'POST',
            \Mockery::on(
                static function ( $options ) {
                    return 1 === $options[ CURLOPT_CONNECTTIMEOUT ] && 2 === $options[ CURLOPT_TIMEOUT ];
                }
            ),
            \Mockery::any(),
            \Mockery::any()
        )->andReturn( new EventResponse() );
        $shared_api = Api::init( null, null, 'synthetic-token', false );
        $request    = ( new EventRequest( '1234' ) )->setHttpClient( $http );
        $sender     = new CircuitBreakerAwareSyncCapiSender( \Mockery::mock( Logger::class ) );
        $execute    = new \ReflectionMethod( $sender, 'execute_request' );
        if ( PHP_VERSION_ID < 80100 ) {
            $execute->setAccessible( true );
        }
        $execute->invoke( $sender, $request );

        $create = new \ReflectionMethod( EventRequest::class, 'createBoundedApi' );
        if ( PHP_VERSION_ID < 80100 ) {
            $create->setAccessible( true );
        }
        $bounded_api = $create->invoke( $request );
        $options     = $bounded_api->getHttpClient()->getAdapter()->getOpts();
        $defaults    = $shared_api->getHttpClient()->getAdapter()->getOpts();
        $this->assertSame( 1, $options[ CURLOPT_CONNECTTIMEOUT ] );
        $this->assertSame( 2, $options[ CURLOPT_TIMEOUT ] );
        $this->assertSame( 10, $defaults[ CURLOPT_CONNECTTIMEOUT ] );
        $this->assertSame( 60, $defaults[ CURLOPT_TIMEOUT ] );

        // Only background jobs may use the longer budget; verify this against
        // the same SDK-client options used by the real transport.
        $background_request = ( new EventRequest( '1234' ) )->setHttpClient( $http );
        $background         = new CircuitBreakerAwareSyncCapiSender( \Mockery::mock( Logger::class ), '', null, true );
        $http->expects( 'executeRequest' )->with(
            \Mockery::any(),
            'POST',
            \Mockery::on( static function ( $options ) { return 5 === $options[ CURLOPT_CONNECTTIMEOUT ] && 15 === $options[ CURLOPT_TIMEOUT ]; } ),
            \Mockery::any(),
            \Mockery::any()
        )->andReturn( new EventResponse() );
        $execute->invoke( $background, $background_request );
        $background_api     = $create->invoke( $background_request );
        $background_options = $background_api->getHttpClient()->getAdapter()->getOpts();
        $this->assertSame( 5, $background_options[ CURLOPT_CONNECTTIMEOUT ] );
        $this->assertSame( 15, $background_options[ CURLOPT_TIMEOUT ] );

        // A misbehaving upstream may return a 5xx status without a Graph error payload.
        $response = new Response();
        $response->setStatusCode( 503 );
        $response->setBody( '{"unexpected":"synthetic upstream data"}' );
        $adapter = \Mockery::mock( AdapterInterface::class );
        $adapter->shouldReceive( 'sendRequest' )->once()->andReturn( $response );
        $bounded_api->getHttpClient()->setAdapter( $adapter );
        $this->expectException( RequestException::class );
        $this->expectExceptionMessage( 'Conversions API temporarily unavailable' );
        $bounded_api->call( '/1234/events', 'POST' );
    }
}
