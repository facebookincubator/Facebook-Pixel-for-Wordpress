<?php
/**
 * Cache preloader coverage for the Pixel/CAPI dispatch boundary.
 *
 * @package FacebookPixelPlugin
 */

namespace FacebookPixelPlugin\Tests\Core;

use FacebookPixelPlugin\Core\Capi;
use FacebookPixelPlugin\Core\FacebookTrackingFacade;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event;
use FacebookPixelPlugin\Tests\FacebookWordpressTestBase;

/**
 * Tests dispatch with no external transport.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class FacebookTrackingFacadeTest extends FacebookWordpressTestBase {
    /**
     * Only requests with an explicit warmup marker skip CAPI.
     *
     * @dataProvider providePageRequests
     * @param string $method HTTP request method.
     * @param array  $headers Server header fixtures.
     * @param bool   $send Whether the CAPI transport should be called.
     * @return void
     */
    public function testCachePreloaderDoesNotSendCapi( $method, $headers, $send ) {
        $_COOKIE = array();
        $_SERVER['REQUEST_METHOD'] = $method;
        foreach ( $headers as $name => $value ) {
            $_SERVER[ $name ] = $value;
        }
        \WP_Mock::userFunction( 'sanitize_text_field', array( 'return_arg' => 0 ) );
        \WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );

        $event = ( new Event() )->setEventName( 'ViewContent' )->setEventId( 'render-id' );
        $capi  = \Mockery::mock( Capi::class );
        if ( $send ) {
            $capi->shouldReceive( 'send' )->once()->with( array( $event ), Capi::CAPI_SYNC );
        } else {
            $capi->shouldNotReceive( 'send' );
        }
        $facade = \Mockery::mock( FacebookTrackingFacade::class )->makePartial();
        $facade->shouldReceive( 'is_enabled' )->andReturn( true );
        $property = new \ReflectionProperty( FacebookTrackingFacade::class, 'capi' );
        if ( PHP_VERSION_ID < 80100 ) {
            $property->setAccessible( true );
        }
        $property->setValue( $facade, $capi );
        $facade->track_server_event( $event );
    }

    /**
     * @return array<string, array>
     */
    public static function providePageRequests() {
        return array(
            'WP Rocket warmup'  => array( 'GET', array( 'HTTP_USER_AGENT' => 'WP Rocket/Preload' ), false ),
            'WP loopback'       => array( 'GET', array( 'HTTP_USER_AGENT' => 'WordPress/7.0; https://example.com' ), false ),
            'anonymous warmup'  => array( 'GET', array(), false ),
            'navigation no UA'  => array( 'GET', array( 'HTTP_SEC_FETCH_MODE' => 'navigate' ), true ),
            'LiteSpeed crawler' => array( 'HEAD', array( 'HTTP_USER_AGENT' => 'LiteSpeed Cache Crawler' ), false ),
            'prefetch header'   => array( 'GET', array( 'HTTP_SEC_PURPOSE' => 'prefetch;prerender' ), false ),
            'cookieless guest'  => array( 'GET', array( 'HTTP_USER_AGENT' => 'Mozilla/5.0' ), true ),
            'action POST'       => array( 'POST', array( 'HTTP_SEC_PURPOSE' => 'prefetch' ), true ),
        );
    }
}
