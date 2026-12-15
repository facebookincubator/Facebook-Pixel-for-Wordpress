<?php
/**
 * Regression tests for legacy and batched CAPI postbacks.
 *
 * @package FacebookPixelPlugin
 */

namespace FacebookPixelPlugin\Tests\Core;

use FacebookPixelPlugin\Core\Capi;
use FacebookPixelPlugin\Core\FacebookServerSideEvent;
use FacebookPixelPlugin\Core\FacebookSignalState;
use FacebookPixelPlugin\Core\FacebookTrackingFacade;
use FacebookPixelPlugin\Core\ServerEventAsyncTask;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event;
use FacebookPixelPlugin\Tests\FacebookWordpressTestBase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ServerEventAsyncTaskTest extends FacebookWordpressTestBase {
    public function testLegacyTrackFiresFlatSingleEventBatch() {
        $event = new Event( array( 'event_name' => 'Lead' ) );
        \WP_Mock::expectAction( ServerEventAsyncTask::ACTION, array( $event ), 1 );

        FacebookServerSideEvent::get_instance()->track( $event );

        $this->assertConditionsMet();
    }

    public function testLegacyTrackDispatchesAndStoresFlatBatches() {
        $events = array(
            new Event( array( 'event_name' => 'Lead' ) ),
            new Event( array( 'event_name' => 'Purchase' ) ),
        );
        \WP_Mock::expectAction( ServerEventAsyncTask::ACTION, $events, 2 );
        $legacy = FacebookServerSideEvent::get_instance();

        $legacy->track( $events );
        $legacy->track( $events, false );

        $this->assertSame( array_merge( $events, $events ), $legacy->get_tracked_events() );
        $this->assertSame( $events, $legacy->get_pending_events() );
    }

    public function testLegacyTrackKeepsRecordedEventWhenActionThrows() {
        $logger = \Mockery::mock( 'overload:FacebookPixelPlugin\Core\Logger' );
        $logger->shouldReceive( 'error' )->once()->with( 'Meta Pixel: Could not schedule the CAPI event postback.' );
        $event = new Event( array( 'event_name' => 'Lead' ) );
        \WP_Mock::onAction( ServerEventAsyncTask::ACTION )->with( array( $event ), 1 )->perform(
            static function () {
                throw new \TypeError( 'Synthetic action callback failure' );
            }
        );
        $legacy = FacebookServerSideEvent::get_instance();

        $legacy->track( $event );

        $this->assertSame( array( $event ), $legacy->get_tracked_events() );
    }

    public function testPostbackCombinesLegacyAndBatchCallsAndSendsFlatBatchOnce() {
        $capi = \Mockery::mock( Capi::class );
        $capi->shouldReceive( 'send' )->once()->with(
            \Mockery::on(
                static function ( $events ) {
                    return is_array( $events ) && array( 'one', 'two', 'three', 'four' ) === array_map(
                        static function ( Event $event ) {
                            return $event->getEventId();
                        },
                        $events
                    );
                }
            ),
            Capi::CAPI_SYNC
        );
        $task = new ServerEventAsyncTask( $this->make_facade( $capi ) );
        \WP_Mock::userFunction(
            'wp_json_encode',
            array( 'return' => static function ( $events ) { return json_encode( $events ); } )
        );
        \WP_Mock::userFunction( 'wp_nonce_tick', array( 'return' => 1 ) );
        \WP_Mock::userFunction( 'wp_hash', array( 'return' => '0123456789abcdef' ) );
        \WP_Mock::userFunction( 'has_action', array( 'return' => true ) );

        $task->launch( new Event( array( 'event_name' => 'Lead', 'event_id' => 'one' ) ), 1 );
        $task->launch( array( new Event( array( 'event_name' => 'Purchase', 'event_id' => 'two' ) ) ), 1 );
        $task->launch(
            array(
                new Event( array( 'event_name' => 'Lead', 'event_id' => 'three' ) ),
                new Event( array( 'event_name' => 'Purchase', 'event_id' => 'four' ) ),
            ),
            2
        );
        $broken_event = \Mockery::mock( Event::class );
        $broken_event->shouldReceive( 'normalize' )->once()->andThrow( new \TypeError( 'Synthetic normalization failure' ) );
        $task->launch( $broken_event, 1 );
        $task->launch( array(), 0 );

        // Inspect the exact body prepared for WP_Async_Task without invoking its HTTP sender.
        $body = new \ReflectionProperty( \WP_Async_Task::class, '_body_data' );
        if ( PHP_VERSION_ID < 80100 ) {
            $body->setAccessible( true );
        }
        $_POST = $body->getValue( $task );
        $this->assertSame( 4, $_POST['num_events'] );
        $this->run_postback( $task );
    }

    public function testMalformedPostbackDoesNotSend() {
        $capi = \Mockery::mock( Capi::class );
        $capi->shouldReceive( 'send' )->never();
        $task = new ServerEventAsyncTask( $this->make_facade( $capi ) );

        foreach ( array( null, array(), '!!!!', base64_encode( 'invalid JSON' ), base64_encode( '{"event_name":"Lead"}' ), base64_encode( '[false]' ) ) as $payload ) {
            $_POST['event_data'] = $payload;
            $this->run_postback( $task );
        }
        $this->assertConditionsMet();
    }

    public function testSenderTypeErrorDoesNotEscapePostback() {
        $logger = \Mockery::mock( 'overload:FacebookPixelPlugin\Core\Logger' );
        $logger->shouldReceive( 'error' )->once()->with( 'Meta Pixel: Could not process the CAPI event postback.' );
        $capi = \Mockery::mock( Capi::class );
        $capi->shouldReceive( 'send' )->once()->andThrow( new \TypeError( 'Synthetic sender failure' ) );
        $task = new ServerEventAsyncTask( $this->make_facade( $capi ) );
        $_POST['event_data'] = base64_encode( '[{"event_name":"Lead","event_id":"one"}]' );

        $this->run_postback( $task );
        $this->assertConditionsMet();
    }

    public function testHeldFacadeQueuesEachEventWithoutSending() {
        $capi = \Mockery::mock( Capi::class );
        $capi->shouldReceive( 'send' )->never();
        $facade = $this->make_facade( $capi );
        \WP_Mock::userFunction( 'is_admin', array( 'return' => false ) );
        \WP_Mock::userFunction( 'wp_doing_cron', array( 'return' => false ) );
        FacebookSignalState::hold();
        $first  = new Event( array( 'event_id' => 'one' ) );
        $second = new Event( array( 'event_id' => 'two' ) );

        $facade->track_server_event( array( $first, $second ) );

        $this->assertSame( $first, FacebookSignalState::get_queued_event( 'one' ) );
        $this->assertSame( $second, FacebookSignalState::get_queued_event( 'two' ) );
    }

    private function make_facade( Capi $capi ): FacebookTrackingFacade {
        $facade = \Mockery::mock( FacebookTrackingFacade::class )->makePartial();
        $facade->shouldReceive( 'is_enabled' )->andReturn( true );
        $property = new \ReflectionProperty( FacebookTrackingFacade::class, 'capi' );
        if ( PHP_VERSION_ID < 80100 ) {
            $property->setAccessible( true );
        }
        $property->setValue( $facade, $capi );
        return $facade;
    }

    private function run_postback( ServerEventAsyncTask $task ): void {
        $method = new \ReflectionMethod( ServerEventAsyncTask::class, 'run_action' );
        if ( PHP_VERSION_ID < 80100 ) {
            $method->setAccessible( true );
        }
        $method->invoke( $task );
    }
}
