<?php
/**
 * Facebook Pixel Plugin FacebookCapiCircuitBreakerTest class.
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

use FacebookPixelPlugin\Core\FacebookCapiCircuitBreaker;
use FacebookPixelPlugin\Core\FacebookPluginConfig;
use FacebookPixelPlugin\Tests\FacebookWordpressTestBase;

/**
 * FacebookCapiCircuitBreakerTest class.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class FacebookCapiCircuitBreakerTest extends FacebookWordpressTestBase {

  /**
   * Tests that sending is allowed when no transient is set.
   */
  public function testSendAllowedWhenNoTransient() {
    \WP_Mock::userFunction(
      'get_transient',
      array(
        'args'   => array(
          FacebookPluginConfig::CONNECTION_INVALID_TRANSIENT,
        ),
        'return' => false,
      )
    );

    $this->assertTrue( FacebookCapiCircuitBreaker::is_send_allowed() );
  }

  /**
   * Tests that sending is blocked when transient is fresh (circuit open).
   */
  public function testSendBlockedWhenTransientFresh() {
    \WP_Mock::userFunction(
      'get_transient',
      array(
        'args'   => array(
          FacebookPluginConfig::CONNECTION_INVALID_TRANSIENT,
        ),
        'return' => time() - 60,
      )
    );

    $this->assertFalse( FacebookCapiCircuitBreaker::is_send_allowed() );
  }

  /**
   * Tests that sending is allowed when transient is stale (half-open).
   */
  public function testSendAllowedWhenTransientStale() {
    \WP_Mock::userFunction(
      'get_transient',
      array(
        'args'   => array(
          FacebookPluginConfig::CONNECTION_INVALID_TRANSIENT,
        ),
        'return' => time() - FacebookPluginConfig::CONNECTION_RETRY_INTERVAL - 1,
      )
    );

    $this->assertTrue( FacebookCapiCircuitBreaker::is_send_allowed() );
  }

  /**
   * Tests that is_tripped returns false when no transient is set.
   */
  public function testNotTrippedWhenNoTransient() {
    \WP_Mock::userFunction(
      'get_transient',
      array(
        'args'   => array(
          FacebookPluginConfig::CONNECTION_INVALID_TRANSIENT,
        ),
        'return' => false,
      )
    );

    $this->assertFalse( FacebookCapiCircuitBreaker::is_tripped() );
  }

  /**
   * Tests that is_tripped returns true when transient is set.
   */
  public function testTrippedWhenTransientSet() {
    \WP_Mock::userFunction(
      'get_transient',
      array(
        'args'   => array(
          FacebookPluginConfig::CONNECTION_INVALID_TRANSIENT,
        ),
        'return' => time(),
      )
    );

    $this->assertTrue( FacebookCapiCircuitBreaker::is_tripped() );
  }

  /**
   * Tests that record_success clears the transient when tripped.
   */
  public function testRecordSuccessClearsTransientWhenTripped() {
    \WP_Mock::userFunction(
      'get_transient',
      array(
        'args'   => array(
          FacebookPluginConfig::CONNECTION_INVALID_TRANSIENT,
        ),
        'return' => time() - 100,
      )
    );

    \WP_Mock::userFunction(
      'delete_transient',
      array(
        'args'   => array(
          FacebookPluginConfig::CONNECTION_INVALID_TRANSIENT,
        ),
        'times'  => 1,
        'return' => true,
      )
    );

    FacebookCapiCircuitBreaker::record_success();
  }

  /**
   * Tests that record_success does nothing when not tripped.
   */
  public function testRecordSuccessNoOpWhenNotTripped() {
    \WP_Mock::userFunction(
      'get_transient',
      array(
        'args'   => array(
          FacebookPluginConfig::CONNECTION_INVALID_TRANSIENT,
        ),
        'return' => false,
      )
    );

    \WP_Mock::userFunction(
      'delete_transient',
      array(
        'times'  => 0,
      )
    );

    FacebookCapiCircuitBreaker::record_success();
  }

  /**
   * Tests that record_exception trips the breaker for AuthorizationException.
   */
  public function testRecordExceptionTripsForAuthError() {
    $response = \Mockery::mock(
      'FacebookPixelPlugin\FacebookAds\Http\ResponseInterface'
    );
    $response->shouldReceive( 'getHeaders' )->andReturn( null );
    $response->shouldReceive( 'getContent' )->andReturn(
      array(
        'error' => array(
          'code'            => 190,
          'error_subcode'   => 464,
          'message'         => 'User not confirmed',
          'type'            => 'OAuthException',
          'error_user_title' => null,
          'error_user_msg'  => null,
        ),
      )
    );

    $exception = new \FacebookPixelPlugin\FacebookAds\Http\Exception\AuthorizationException( $response );

    \WP_Mock::userFunction(
      'set_transient',
      array(
        'times'  => 1,
        'return' => true,
      )
    );

    FacebookCapiCircuitBreaker::record_exception( $exception );
  }

  /**
   * Tests that record_exception does NOT trip for subcode 452.
   */
  public function testRecordExceptionSkipsSubcode452() {
    $response = \Mockery::mock(
      'FacebookPixelPlugin\FacebookAds\Http\ResponseInterface'
    );
    $response->shouldReceive( 'getHeaders' )->andReturn( null );
    $response->shouldReceive( 'getContent' )->andReturn(
      array(
        'error' => array(
          'code'            => 190,
          'error_subcode'   => 452,
          'message'         => 'Session mismatch',
          'type'            => 'OAuthException',
          'error_user_title' => null,
          'error_user_msg'  => null,
        ),
      )
    );

    $exception = new \FacebookPixelPlugin\FacebookAds\Http\Exception\AuthorizationException( $response );

    \WP_Mock::userFunction(
      'set_transient',
      array(
        'times'  => 0,
      )
    );

    FacebookCapiCircuitBreaker::record_exception( $exception );
  }

  /**
   * Tests that record_exception trips for PermissionException.
   */
  public function testRecordExceptionTripsForPermissionError() {
    $response = \Mockery::mock(
      'FacebookPixelPlugin\FacebookAds\Http\ResponseInterface'
    );
    $response->shouldReceive( 'getHeaders' )->andReturn( null );
    $response->shouldReceive( 'getContent' )->andReturn(
      array(
        'error' => array(
          'code'            => 200,
          'message'         => 'Permission denied',
          'type'            => 'OAuthException',
          'error_user_title' => null,
          'error_user_msg'  => null,
        ),
      )
    );

    $exception = new \FacebookPixelPlugin\FacebookAds\Http\Exception\PermissionException( $response );

    \WP_Mock::userFunction(
      'set_transient',
      array(
        'times'  => 1,
        'return' => true,
      )
    );

    FacebookCapiCircuitBreaker::record_exception( $exception );
  }

  /**
   * Tests that record_exception does NOT trip for generic exceptions.
   */
  public function testRecordExceptionIgnoresGenericException() {
    $exception = new \Exception( 'Network error' );

    \WP_Mock::userFunction(
      'set_transient',
      array(
        'times'  => 0,
      )
    );

    FacebookCapiCircuitBreaker::record_exception( $exception );
  }

  /**
   * Builds the exception the SDK throws for a Graph API error response,
   * through RequestException::create() as FacebookAds\Http\Client does.
   *
   * @param array $error The "error" object of the response body.
   * @return \FacebookPixelPlugin\FacebookAds\Http\Exception\RequestException
   */
  private function create_graph_exception( array $error ) {
    $response = new \FacebookPixelPlugin\FacebookAds\Http\Response();
    $response->setStatusCode( 400 );
    $response->setBody( json_encode( array( 'error' => $error ) ) );
    return \FacebookPixelPlugin\FacebookAds\Http\Exception\RequestException::create( $response );
  }

  /**
   * Tests that an invalid-parameter error (code 100), which the SDK maps to
   * AuthorizationException, does not trip the breaker. One malformed event
   * must not switch off the Conversions API for the whole site.
   */
  public function testRecordExceptionIgnoresInvalidParameterError() {
    $response = new \FacebookPixelPlugin\FacebookAds\Http\Response();
    $response->setStatusCode( 400 );
    $response->setBody(
      '{"error":{"code":100,"message":"Invalid parameter","type":"OAuthException"}}'
    );
    $exception = \FacebookPixelPlugin\FacebookAds\Http\Exception\RequestException::create( $response );

    $this->assertInstanceOf(
      'FacebookPixelPlugin\FacebookAds\Http\Exception\AuthorizationException',
      $exception
    );

    \WP_Mock::userFunction(
      'set_transient',
      array(
        'times' => 0,
      )
    );

    FacebookCapiCircuitBreaker::record_exception( $exception );
  }

  /**
   * Graph API errors that mean the access token is invalid or lacks
   * permission, and so must trip the breaker.
   *
   * @return array
   */
  public function credentialFailureProvider() {
    return array(
      'code 190, no subcode'                => array(
        array(
          'code'    => 190,
          'message' => 'Error validating access token',
          'type'    => 'OAuthException',
        ),
      ),
      'code 190, subcode 463 expired'       => array(
        array(
          'code'          => 190,
          'error_subcode' => 463,
          'message'       => 'Session has expired',
          'type'          => 'OAuthException',
        ),
      ),
      'code 190, subcode 467 invalid token' => array(
        array(
          'code'          => 190,
          'error_subcode' => 467,
          'message'       => 'Invalid access token',
          'type'          => 'OAuthException',
        ),
      ),
      'code 102, no subcode'                => array(
        array(
          'code'    => 102,
          'message' => 'Session key invalid or no longer valid',
          'type'    => 'OAuthException',
        ),
      ),
      'subcode 458 without a token code'    => array(
        array(
          'error_subcode' => 458,
          'message'       => 'App not installed',
          'type'          => 'OAuthException',
        ),
      ),
      'subcode 459 without a token code'    => array(
        array(
          'error_subcode' => 459,
          'message'       => 'User checkpointed',
          'type'          => 'OAuthException',
        ),
      ),
      'subcode 460 without a token code'    => array(
        array(
          'error_subcode' => 460,
          'message'       => 'Password changed',
          'type'          => 'OAuthException',
        ),
      ),
      'subcode 463 without a token code'    => array(
        array(
          'error_subcode' => 463,
          'message'       => 'Expired',
          'type'          => 'OAuthException',
        ),
      ),
      'subcode 464 without a token code'    => array(
        array(
          'error_subcode' => 464,
          'message'       => 'Unconfirmed user',
          'type'          => 'OAuthException',
        ),
      ),
      'subcode 467 without a token code'    => array(
        array(
          'error_subcode' => 467,
          'message'       => 'Invalid access token',
          'type'          => 'OAuthException',
        ),
      ),
      'code 10, typed OAuthException'       => array(
        array(
          'code'    => 10,
          'message' => 'Permission denied',
          'type'    => 'OAuthException',
        ),
      ),
      'code 10, untyped'                    => array(
        array(
          'code'    => 10,
          'message' => 'Permission denied',
        ),
      ),
      'code 200, typed OAuthException'      => array(
        array(
          'code'    => 200,
          'message' => 'Permissions error',
          'type'    => 'OAuthException',
        ),
      ),
      'code 299, untyped'                   => array(
        array(
          'code'    => 299,
          'message' => 'Permissions error',
        ),
      ),
      'code 100, subcode 33 (pixel unreachable)' => array(
        array(
          'code'          => 100,
          'error_subcode' => 33,
          'message'       => "Unsupported post request. Object with ID '1' does not exist, cannot be loaded due to missing permissions, or does not support this operation.",
          'type'          => 'GraphMethodException',
        ),
      ),
    );
  }

  /**
   * Tests that invalid-token and permission errors trip the breaker,
   * whichever exception class the SDK maps them to.
   *
   * @dataProvider credentialFailureProvider
   * @param array $error The "error" object of the response body.
   */
  public function testRecordExceptionTripsForCredentialFailure( $error ) {
    $exception = $this->create_graph_exception( $error );

    \WP_Mock::userFunction(
      'set_transient',
      array(
        'args'   => array(
          FacebookPluginConfig::CONNECTION_INVALID_TRANSIENT,
          '*',
          DAY_IN_SECONDS,
        ),
        'times'  => 1,
        'return' => true,
      )
    );

    FacebookCapiCircuitBreaker::record_exception( $exception );
  }

  /**
   * Graph API errors that are not credential failures, and so must not
   * trip the breaker, even where the SDK maps them to
   * AuthorizationException.
   *
   * @return array
   */
  public function nonCredentialFailureProvider() {
    return array(
      'code 100 with a user message'             => array(
        array(
          'code'             => 100,
          'message'          => 'Invalid parameter',
          'type'             => 'OAuthException',
          'error_user_title' => 'Invalid event_time',
          'error_user_msg'   => 'event_time is too far in the past.',
        ),
      ),
      'subcode 33 with another code'             => array(
        array(
          'code'          => 803,
          'error_subcode' => 33,
          'message'       => 'Some of the aliases you requested do not exist',
          'type'          => 'OAuthException',
        ),
      ),
      'code 100, untyped'                        => array(
        array(
          'code'    => 100,
          'message' => 'Invalid parameter',
        ),
      ),
      'code 1 typed OAuthException (unknown)'    => array(
        array(
          'code'    => 1,
          'message' => 'An unknown error occurred',
          'type'    => 'OAuthException',
        ),
      ),
      'code 2 typed OAuthException (temporary)'  => array(
        array(
          'code'    => 2,
          'message' => 'Service temporarily unavailable',
          'type'    => 'OAuthException',
        ),
      ),
      'code 4 typed OAuthException (rate limit)' => array(
        array(
          'code'    => 4,
          'message' => '(#4) Application request limit reached',
          'type'    => 'OAuthException',
        ),
      ),
      'code 17 typed OAuthException'             => array(
        array(
          'code'    => 17,
          'message' => '(#17) User request limit reached',
          'type'    => 'OAuthException',
        ),
      ),
      'code 32 typed OAuthException'             => array(
        array(
          'code'    => 32,
          'message' => '(#32) Page request limit reached',
          'type'    => 'OAuthException',
        ),
      ),
      'code 341 typed OAuthException'            => array(
        array(
          'code'    => 341,
          'message' => '(#341) Application limit reached',
          'type'    => 'OAuthException',
        ),
      ),
      'code 613 typed OAuthException'            => array(
        array(
          'code'    => 613,
          'message' => '(#613) Calls to this api have exceeded the rate limit',
          'type'    => 'OAuthException',
        ),
      ),
      'code 368 typed OAuthException (policy)'   => array(
        array(
          'code'    => 368,
          'message' => 'Temporarily blocked for policies violations',
          'type'    => 'OAuthException',
        ),
      ),
      'code 199 typed OAuthException'            => array(
        array(
          'code'    => 199,
          'message' => 'Below the permission range',
          'type'    => 'OAuthException',
        ),
      ),
      'code 300 typed OAuthException'            => array(
        array(
          'code'    => 300,
          'message' => 'Above the permission range',
          'type'    => 'OAuthException',
        ),
      ),
      'undocumented subcode 461'                 => array(
        array(
          'error_subcode' => 461,
          'message'       => 'Undocumented subcode',
          'type'          => 'OAuthException',
        ),
      ),
      'code 190, subcode 452'                    => array(
        array(
          'code'          => 190,
          'error_subcode' => 452,
          'message'       => 'Session mismatch',
          'type'          => 'OAuthException',
        ),
      ),
      'code 200, subcode 452'                    => array(
        array(
          'code'          => 200,
          'error_subcode' => 452,
          'message'       => 'Session mismatch',
          'type'          => 'OAuthException',
        ),
      ),
    );
  }

  /**
   * Tests that errors other than invalid-token and permission errors do
   * not trip the breaker.
   *
   * @dataProvider nonCredentialFailureProvider
   * @param array $error The "error" object of the response body.
   */
  public function testRecordExceptionDoesNotTripForOtherErrors( $error ) {
    $exception = $this->create_graph_exception( $error );

    \WP_Mock::userFunction(
      'set_transient',
      array(
        'times' => 0,
      )
    );

    FacebookCapiCircuitBreaker::record_exception( $exception );
  }
}
