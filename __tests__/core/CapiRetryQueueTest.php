<?php
/**
 * Offline tests for deferred Conversions API delivery.
 *
 * @package FacebookPixelPlugin
 */

namespace FacebookPixelPlugin\Tests\Core;

use FacebookPixelPlugin\Core\CapiRetryQueue;
use FacebookPixelPlugin\Core\CapiRetryStore;
use FacebookPixelPlugin\Core\CircuitBreakerAwareSyncCapiSender;
use FacebookPixelPlugin\Core\Logger;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\CustomData;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event;
use FacebookPixelPlugin\Tests\FacebookWordpressTestBase;

/**
 * Exercises the handoff and worker without WordPress cron or real network calls.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CapiRetryQueueTest extends FacebookWordpressTestBase {
    /**
     * An event is encrypted at rest, then delivered verbatim with its original
     * ID, timestamp, arbitrary custom data, and partner agent.
     */
    public function testWorkerRetainsExactPayloadUntilAcknowledged() {
        $this->mockFacebookWordpressOptions();
        \WP_Mock::userFunction( 'wp_salt', array( 'return' => 'synthetic-site-salt' ) );
        \WP_Mock::userFunction( 'wp_json_encode', array( 'return' => static function ( $value, $flags ) { return json_encode( $value, $flags ); } ) );
        \WP_Mock::userFunction( 'wp_next_scheduled', array( 'return' => false ) );
        \WP_Mock::userFunction( 'wp_schedule_event', array( 'times' => 1, 'return' => true ) );
        \WP_Mock::userFunction( 'get_transient', array( 'return' => false ) );
        \WP_Mock::userFunction( 'delete_transient', array( 'times' => 1, 'return' => true ) );
        $custom = new CustomData();
        $custom->addCustomProperty( 'synthetic_property', 'test-value' );
        $event = ( new Event() )
            ->setEventName( 'Purchase' )
            ->setEventId( 'original-purchase-id' )
            ->setEventTime( time() - 120 )
            ->setCustomData( $custom );
        $normalized = $event->normalize();
        $scope      = hash_hmac( 'sha256', '1234:abcd', 'synthetic-site-salt' );
        $rows       = array();
        $store      = \Mockery::mock( CapiRetryStore::class );
        $store->shouldReceive( 'add' )->once()->with( $scope, \Mockery::type( 'array' ) )->andReturnUsing(
            static function ( $pixel, $batch ) use ( &$rows ) {
                $rows = $batch;
                return array_column( $rows, 'id' );
            }
        );
        $store->shouldReceive( 'acquire' )->twice()->with( 'site' )->andReturn( 'lease', 'lease' );
        $store->shouldReceive( 'read' )->twice()->with( $scope )->andReturnUsing( static function () use ( &$rows ) { return $rows; } );
        $store->shouldReceive( 'delete' )->once()->with( $scope, array( 'original-purchase-id' ) );
        $store->shouldReceive( 'release' )->twice()->with( 'site', 'lease' );
        $sender = \Mockery::mock( CircuitBreakerAwareSyncCapiSender::class );
        $sender->shouldReceive( 'send' )->twice()->with( \Mockery::on( static function ( $events ) use ( $normalized ) {
            return count( $events ) === 1 && $events[0]->normalize() === $normalized;
        } ), true, 'wordpress_ob' )->andReturn(
            array( 'success' => true, 'events_received' => 0, 'sent_event_ids' => array( 'original-purchase-id' ) ),
            array( 'success' => true, 'events_received' => 1, 'sent_event_ids' => array( 'original-purchase-id' ) )
        );
        \WP_Mock::userFunction( 'set_transient', array( 'times' => 1, 'return' => true ) );
        \WP_Mock::expectAction( 'facebook_pixel_deferred_event_sent', 'original-purchase-id' );
        $logger = \Mockery::mock( Logger::class );
        $logger->shouldReceive( 'error' )->andReturnUsing( function ( $message ) { $this->fail( $message ); } );
        $queue = new CapiRetryQueue( $store, $logger, $sender );
        $this->assertSame( array( 'original-purchase-id' ), $queue->enqueue( array( $event ), 'wordpress_ob' ) );
        $this->assertArrayHasKey( 'ciphertext', $rows[0]['payload'] );
        $this->assertStringNotContainsString( 'synthetic_property', $rows[0]['payload']['ciphertext'] );
        $queue->drain();
        $queue->drain();
    }

    /** A competing worker must not read the queue or acquire a network slot. */
    public function testAnotherWorkerHoldingLeasePreventsSend() {
        $this->mockFacebookWordpressOptions();
        \WP_Mock::userFunction( 'wp_salt', array( 'return' => 'synthetic-site-salt' ) );
        $store = \Mockery::mock( CapiRetryStore::class );
        $store->shouldReceive( 'acquire' )->once()->with( 'site' )->andReturn( null );
        $store->shouldNotReceive( 'read' );
        $sender = \Mockery::mock( CircuitBreakerAwareSyncCapiSender::class );
        $sender->shouldNotReceive( 'send' );
        $queue = new CapiRetryQueue( $store, \Mockery::mock( Logger::class ), $sender );
        $queue->drain();
        $this->assertConditionsMet();
    }
}
