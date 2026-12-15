<?php
/**
 * Facebook Pixel Plugin FacebookPixelTest class.
 *
 * This file contains the main logic for FacebookPixelTest.
 *
 * @package FacebookPixelPlugin
 */

/**
 * Define FacebookPixelTest class.
 *
 * @return void
 */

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
 */

namespace FacebookPixelPlugin\Tests\Core;

use FacebookPixelPlugin\Core\FacebookPixel;
use FacebookPixelPlugin\Tests\FacebookWordpressTestBase;

/**
 * FacebookPixelTest class.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 *
 * All tests in this test class should be run in separate PHP process to
 * make sure tests are isolated.
 * Stop preserving global state from the parent process.
 */
final class FacebookPixelTest extends FacebookWordpressTestBase {
  /**
   * Tests the ability to initialize, get, and set the pixel ID.
   *
   * This test initializes the FacebookPixel with a pixel ID, verifies
   * that the pixel ID can be retrieved correctly, changes the pixel ID,
   * and verifies that the new pixel ID can be retrieved.
   *
   * @return void
   */
  public function testCanGetAndSetPixelId() {
    FacebookPixel::initialize( '123' );
    $this->assertEquals( '123', FacebookPixel::get_pixel_id() );
    FacebookPixel::set_pixel_id( '1' );
    $this->assertEquals( '1', FacebookPixel::get_pixel_id() );
  }

  /**
   * Asserts that the given code starts with <script and ends with </script.
   *
   * @param string $code The code to test.
   *
   * @return void
   */
  private function assertCodeStartAndEndWithScript( $code ) {
    $this->assertStringStartsWith( '<script', $code );
    $this->assertStringEndsWith( '</script>', $code );
  }

  /**
   * Asserts that the given code does not start
   * with <script and does not end with </script.
   *
   * @param string $code The code to test.
   *
   * @return void
   */
  private function assertCodeStartAndEndWithNoScript( $code ) {
    $this->assertStringStartsNotWith( '<script', $code );
    $this->assertStringEndsNotWith( '</script>', $code );
  }

  /**
   * Asserts that the given code contains all the given keywords.
   *
   * @param string $code   The code to test.
   * @param array  $keywords The keywords to search for.
   *
   * @return void
   */
  private function assertCodePatternMatch( $code, $keywords ) {
    foreach ( $keywords as $keyword ) {
      $this->assertTrue(
        strpos( $code, $keyword ) !==
        false,
        "Failed asserting that '$code' contains '$keyword'"
      );
    }
  }

  /**
   * Asserts that the given function behaves
   * correctly in terms of code pattern.
   *
   * It tests that when no pixel ID is set,
   * the function returns an empty string.
   * It tests that when a pixel ID is set, the
   * function returns a string that starts
   * with <script and ends with </script.
   * It also tests that the string contains
   * the given keyword, as well as the runtime queue call.
   *
   * @param string $method_name The name of the method to test.
   * @param string $keyword The keyword to search for.
   *
   * @return void
   */
  private function assertCodePattern( $method_name, $keyword ) {
    FacebookPixel::set_pixel_id( '' );
    $code = FacebookPixel::$method_name();
    $this->assertEmpty( $code );

    FacebookPixel::set_pixel_id( '123' );
    $code = FacebookPixel::$method_name();
    $this->assertCodeStartAndEndWithScript( $code );
    $this->assertCodePatternMatch( $code, array( 'FacebookSignal.queueEvent', $keyword ) );
  }

  /**
   * Tests that the get_pixel_track_code function behaves correctly.
   *
   * It tests that when no pixel ID is set, the
   * function returns an empty string.
   * It tests that when a pixel ID is set, the
   * function returns a string that starts
   * with <script and ends with </script. It
   * also tests that the string contains
   * the given keyword, as well as the runtime queue call. It also tests that if the
   * $with_script_tag parameter is set to false,
   * the returned string does not start
   * with <script and does not end with </script.
   *
   * @return void
   */
  public function testCanGetPixelTrackCode() {
    $this->mockCacheableResponse();
    \WP_Mock::userFunction(
      'wp_json_encode',
      array(
        'args'   => array(
          \Mockery::any(),
          \Mockery::type( 'int' ),
        ),
        'return' => function ( $data, $options ) {
          return json_encode( $data );
        },
      )
    );

    FacebookPixel::set_pixel_id( '' );
    $code = FacebookPixel::get_pixel_track_code(
      'mockEvent',
      array( 'key' => 'value' )
    );
    $this->assertEmpty( $code );

    FacebookPixel::set_pixel_id( '123' );
    $code = FacebookPixel::get_pixel_track_code(
      'mockEvent',
      array( 'key' => 'value' )
    );
    $this->assertCodeStartAndEndWithScript( $code );

    $this->assertStringContainsString( 'FacebookSignal.queueEvent(', $code );
    $this->assertStringContainsString( '"event_name":"mockEvent"', $code );
    $this->assertStringContainsString( '"is_custom":true', $code );
    $this->assertStringNotContainsString( 'fbq(', $code );

    $code = FacebookPixel::get_pixel_track_code(
      'mockEvent',
      '{"key": "value"}',
      '',
      false
    );
    $this->assertCodeStartAndEndWithNoScript( $code );
  }

  /**
   * Tests that the get_pixel_noscript_code function behaves correctly.
   *
   * It tests that when no pixel ID is set, the
   * function returns an empty string.
   * It tests that when a pixel ID is set, the function returns a string that
   * contains the given pixel ID, the given event name, as well as the given
   * parameters. The parameters should be URL encoded.
   *
   * @return void
   */
  public function testCanGetPixelNoScriptCode() {
    FacebookPixel::set_pixel_id( '' );
    $code = FacebookPixel::get_pixel_noscript_code(
      'mockEvent',
      array( 'key' => 'value' )
    );
    $this->assertEmpty( $code );

    FacebookPixel::set_pixel_id( '123' );
    $code = FacebookPixel::get_pixel_noscript_code(
      'mockEvent',
      array( 'key' => 'value' )
    );
    $this->assertCodePatternMatch(
      $code,
      array(
        '123',
        'mockEvent',
        '[key]=value',
      )
    );
  }

  /**
   * Tests that the get_pixel_page_view_code function behaves correctly.
   *
   * It tests that when no pixel ID is set, the
   * function returns an empty string.
   * It tests that when a pixel ID is set, the function returns a string that
   * contains the given pixel ID, the 'PageView'
   * event name, as well as the given
   * parameters. The parameters should be URL encoded.
   *
   * @return void
   */
  public function testGetPixelPageViewCode() {
    $this->mockCacheableResponse();
    \WP_Mock::userFunction(
      'wp_json_encode',
      array(
        'args'   => array(
          \Mockery::type( 'array' ),
          \Mockery::type( 'int' ),
        ),
        'return' => function ( $data, $options ) {
          return json_encode( $data );
        },
      )
    );

    $this->assertCodePattern( 'get_pixel_page_view_code', 'PageView' );
  }

  /**
   * The held queue payload tells the browser whether the markup it is
   * rendered into may be stored by a page cache, so an id rendered into a
   * cached copy is never sent while an id delivered by an AJAX response is.
   *
   * @return void
   */
  public function testBuildQueuePayloadMarksCacheableMarkup() {
    $this->mockCacheableResponse();

    $payload = FacebookPixel::build_queue_payload(
      'ViewContent',
      array( 'eventID' => 'event-1' )
    );

    $this->assertSame( 'event-1', $payload['event_id'] );
    $this->assertTrue( $payload['cacheable'] );
  }

  /**
   * User data staged for held delivery must never enter shared HTML.
   *
   * @return void
   */
  public function testCacheableMarkupOmitsStagedUserData() {
    $this->mockCacheableResponse();
    $user_data = ( new \FacebookPixelPlugin\FacebookAds\Object\ServerSide\UserData() )
      ->setEmail( 'guest@example.test' );
    $event = ( new \FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event() )
      ->setEventId( 'staged' )->setUserData( $user_data );
    \FacebookPixelPlugin\Core\FacebookSignalState::queue_event( $event );
    $payload = FacebookPixel::build_queue_payload( 'ViewContent', array( 'eventID' => 'staged' ) );
    $this->assertArrayNotHasKey( 'user_data', $payload );
  }

  /**
   * An AJAX response is never stored by a page cache.
   *
   * @return void
   */
  public function testBuildQueuePayloadMarksAjaxMarkupAsNotCacheable() {
    $this->mockCacheableResponse( true, true );

    $payload = FacebookPixel::build_queue_payload(
      'AddToCart',
      array( 'eventID' => 'event-2' )
    );

    $this->assertFalse( $payload['cacheable'] );
  }

  /**
   * The hand-built queue call for string params carries the flag too.
   *
   * @return void
   */
  public function testQueueCodeForStringParamsMarksCacheableMarkup() {
    \WP_Mock::userFunction(
      'wp_json_encode',
      array(
        'return' => function ( $data ) {
          return json_encode( $data );
        },
      )
    );
    $this->mockCacheableResponse();
    \FacebookPixelPlugin\Core\FacebookSignalState::hold();
    FacebookPixel::set_pixel_id( '123' );

    $code = FacebookPixel::get_pixel_track_code(
      'mockEvent',
      '{"key": "value"}',
      '',
      false
    );

    $this->assertStringContainsString( 'FacebookSignal.queueEvent(', $code );
    $this->assertStringContainsString( '"cacheable":true', $code );
  }
}
