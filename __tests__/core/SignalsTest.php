<?php
/**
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

use FacebookPixelPlugin\Core\Signals;
use FacebookPixelPlugin\Tests\FacebookWordpressTestBase;

/**
 * SignalsTest class.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class SignalsTest extends FacebookWordpressTestBase {
  /**
   * Test tri-state cookie reads.
   *
   * @return void
   */
  public function testGetSignalsStateReadsCookieValues() {
    \WP_Mock::userFunction(
      'sanitize_text_field',
      array(
        'return' => function ( $value ) {
          return $value;
        },
      )
    );
    \WP_Mock::userFunction(
      'wp_unslash',
      array(
        'return' => function ( $value ) {
          return $value;
        },
      )
    );

    $this->assertNull( Signals::get_signal_state() );
    $this->assertFalse( Signals::should_hold_signals() );

    $_COOKIE[ Signals::COOKIE_NAME ] = Signals::STATE_HELD;
    $this->assertSame(
      Signals::STATE_HELD,
      Signals::get_signal_state()
    );
    $this->assertTrue( Signals::should_hold_signals() );

    $_COOKIE[ Signals::COOKIE_NAME ] = Signals::STATE_ACTIVE;
    $this->assertSame(
      Signals::STATE_ACTIVE,
      Signals::get_signal_state()
    );
    $this->assertFalse( Signals::should_hold_signals() );
  }

  /**
   * Test that the AJAX handler updates request cookie state.
   *
   * @return void
   */
  public function testHandleUpdateStateUpdatesCookieState() {
    $_POST['state'] = Signals::STATE_ACTIVE;

    \WP_Mock::userFunction(
      'check_ajax_referer',
      array(
        'args'   => array( Signals::NONCE_ACTION, 'security', false ),
        'return' => 1,
      )
    );
    \WP_Mock::userFunction(
      'sanitize_text_field',
      array(
        'return' => function ( $value ) {
          return $value;
        },
      )
    );
    \WP_Mock::userFunction(
      'wp_unslash',
      array(
        'return' => function ( $value ) {
          return $value;
        },
      )
    );
    \WP_Mock::userFunction( 'is_ssl', array( 'return' => false ) );

    $captured_payload = null;
    \WP_Mock::userFunction(
      'wp_send_json_success',
      array(
        'return' => function ( $payload ) use ( &$captured_payload ) {
          $captured_payload = $payload;
          return $payload;
        },
      )
    );

    $handler = new Signals();
    $handler->handle_update_state();

    $this->assertEquals(
      Signals::STATE_ACTIVE,
      $_COOKIE[ Signals::COOKIE_NAME ]
    );
    $this->assertEquals(
      array( 'state' => Signals::STATE_ACTIVE ),
      $captured_payload
    );
  }

  /**
   * An expired nonce cannot mutate consent state.
   */
  public function testInvalidNonceDoesNotUpdateState() {
    $_POST['state'] = Signals::STATE_ACTIVE;
    $_COOKIE[ Signals::COOKIE_NAME ] = Signals::STATE_HELD;
    \WP_Mock::userFunction( 'check_ajax_referer', array( 'args' => array( Signals::NONCE_ACTION, 'security', false ), 'return' => false ) );
    \WP_Mock::userFunction( 'wp_send_json_error', array( 'args' => array( array( 'code' => 'invalid_nonce' ), 403 ), 'times' => 1 ) );
    ( new Signals() )->handle_update_state();
    $this->assertSame( Signals::STATE_HELD, $_COOKIE[ Signals::COOKIE_NAME ] );
  }

  /**
   * A refresh must be uncached and is restricted to same-origin POSTs with
   * the custom header; only an accepted request mints a scoped nonce.
   *
   * @dataProvider provideNonceRefreshRequests
   * @param string $method HTTP method.
   * @param string $header Refresh opt-in header.
   * @param string $site   Fetch metadata.
   * @param bool   $ok     Whether the request is allowed.
   */
  public function testNonceRefresh( $method, $header, $site, $ok ) {
    $_SERVER['REQUEST_METHOD']             = $method;
    $_SERVER['HTTP_X_FBPIX_NONCE_REFRESH'] = $header;
    $_SERVER['HTTP_SEC_FETCH_SITE']        = $site;
    $_COOKIE[ Signals::COOKIE_NAME ]       = Signals::STATE_HELD;
    \WP_Mock::userFunction( 'nocache_headers', array( 'times' => 1 ) );
    \WP_Mock::userFunction( 'get_http_origin', array( 'return' => 'https://example.test' ) );
    \WP_Mock::userFunction( 'is_allowed_http_origin', array( 'args' => array( 'https://example.test' ), 'return' => 'https://example.test' ) );
    \WP_Mock::userFunction( 'sanitize_text_field', array( 'return_arg' => 0 ) );
    \WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );
    if ( $ok ) {
      \WP_Mock::userFunction( 'wp_create_nonce', array( 'args' => array( Signals::NONCE_ACTION ), 'return' => 'fresh', 'times' => 1 ) );
      \WP_Mock::userFunction( 'wp_send_json_success', array( 'args' => array( array( 'nonce' => 'fresh' ) ), 'times' => 1 ) );
    } else {
      \WP_Mock::userFunction( 'wp_send_json_error', array( 'args' => array( array( 'code' => 'forbidden' ), 403 ), 'times' => 1 ) );
    }
    ( new Signals() )->handle_refresh_nonce();
    $this->assertSame( Signals::STATE_HELD, $_COOKIE[ Signals::COOKIE_NAME ] );
  }

  /**
   * @return array<string, array>
   */
  public static function provideNonceRefreshRequests() {
    return array(
      'same origin POST' => array( 'POST', '1', 'same-origin', true ),
      'wrong method'     => array( 'GET', '1', 'same-origin', false ),
      'missing header'   => array( 'POST', '', 'same-origin', false ),
      'cross origin'     => array( 'POST', '1', 'same-site', false ),
    );
  }

  /**
   * Helper: set up WP function mocks needed by handle_update_state().
   *
   * @param array|null $captured_payload Reference to capture wp_send_json_success payload.
   * @return void
   */
  private function mockHandleUpdateStateDeps( &$captured_payload ) {
    \WP_Mock::userFunction(
      'check_ajax_referer',
      array(
        'args'   => array( Signals::NONCE_ACTION, 'security', false ),
        'return' => 1,
      )
    );
    \WP_Mock::userFunction(
      'sanitize_text_field',
      array(
        'return' => function ( $value ) {
          return $value;
        },
      )
    );
    \WP_Mock::userFunction(
      'wp_unslash',
      array(
        'return' => function ( $value ) {
          return $value;
        },
      )
    );
    \WP_Mock::userFunction( 'is_ssl', array( 'return' => false ) );
    \WP_Mock::userFunction(
      'wp_send_json_success',
      array(
        'return' => function ( $payload ) use ( &$captured_payload ) {
          $captured_payload = $payload;
          return $payload;
        },
      )
    );
  }

  /**
   * Test handle_update_state() defaults to held when state param is absent.
   *
   * @return void
   */
  public function testHandleUpdateStateDefaultsToHeldWhenParamMissing() {
    unset( $_POST['state'] );
    $captured_payload = null;
    $this->mockHandleUpdateStateDeps( $captured_payload );

    ( new Signals() )->handle_update_state();

    $this->assertSame(
      Signals::STATE_HELD,
      $_COOKIE[ Signals::COOKIE_NAME ]
    );
    $this->assertEquals(
      array( 'state' => Signals::STATE_HELD ),
      $captured_payload
    );
  }

  /**
   * Test handle_update_state() with explicit state='held'.
   *
   * @return void
   */
  public function testHandleUpdateStateExplicitHeld() {
    $_POST['state'] = Signals::STATE_HELD;
    $captured_payload = null;
    $this->mockHandleUpdateStateDeps( $captured_payload );

    ( new Signals() )->handle_update_state();

    $this->assertSame(
      Signals::STATE_HELD,
      $_COOKIE[ Signals::COOKIE_NAME ]
    );
    $this->assertEquals(
      array( 'state' => Signals::STATE_HELD ),
      $captured_payload
    );
  }

  /**
   * Test handle_update_state() normalises invalid values to held.
   *
   * @dataProvider provideInvalidStateValues
   *
   * @param string $invalid_value
   * @return void
   */
  public function testHandleUpdateStateInvalidValueBecomesHeld( $invalid_value ) {
    $_POST['state'] = $invalid_value;
    $captured_payload = null;
    $this->mockHandleUpdateStateDeps( $captured_payload );

    ( new Signals() )->handle_update_state();

    $this->assertSame(
      Signals::STATE_HELD,
      $_COOKIE[ Signals::COOKIE_NAME ]
    );
    $this->assertEquals(
      array( 'state' => Signals::STATE_HELD ),
      $captured_payload
    );
  }

  /**
   * @return array<array<string>>
   */
  public static function provideInvalidStateValues() {
    return array(
      'garbage string' => array( 'garbage' ),
      'empty string'   => array( '' ),
      'numeric one'    => array( '1' ),
      'granted legacy' => array( 'granted' ),
    );
  }

  /**
   * Test that an unrecognised cookie value is treated as unset by all predicates.
   *
   * @return void
   */
  public function testUnrecognisedCookieValueTreatedAsUnset() {
    \WP_Mock::userFunction(
      'sanitize_text_field',
      array(
        'return' => function ( $value ) {
          return $value;
        },
      )
    );
    \WP_Mock::userFunction(
      'wp_unslash',
      array(
        'return' => function ( $value ) {
          return $value;
        },
      )
    );

    $_COOKIE[ Signals::COOKIE_NAME ] = 'garbage';
    $this->assertNull( Signals::get_signal_state() );
    $this->assertFalse( Signals::is_signals_active() );
    $this->assertFalse( Signals::should_hold_signals() );
  }

  /**
   * Test is_signals_active() mirrors should_hold_signals() inverse.
   *
   * @return void
   */
  public function testIsSignalsActiveReturnsTrueOnlyWhenActive() {
    \WP_Mock::userFunction(
      'sanitize_text_field',
      array(
        'return' => function ( $value ) {
          return $value;
        },
      )
    );
    \WP_Mock::userFunction(
      'wp_unslash',
      array(
        'return' => function ( $value ) {
          return $value;
        },
      )
    );

    // Unset cookie — neither active nor held.
    unset( $_COOKIE[ Signals::COOKIE_NAME ] );
    $this->assertFalse( Signals::is_signals_active() );

    // Explicitly held.
    $_COOKIE[ Signals::COOKIE_NAME ] = Signals::STATE_HELD;
    $this->assertFalse( Signals::is_signals_active() );

    // Explicitly active.
    $_COOKIE[ Signals::COOKIE_NAME ] = Signals::STATE_ACTIVE;
    $this->assertTrue( Signals::is_signals_active() );
  }
}
