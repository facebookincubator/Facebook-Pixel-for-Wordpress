<?php
/**
 * Facebook Pixel Plugin FacebookWordpressPixelInjectionTest class.
 *
 * This file contains the main logic for FacebookWordpressPixelInjectionTest.
 *
 * @package FacebookPixelPlugin
 */

/**
 * Define FacebookWordpressPixelInjectionTest class.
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

use FacebookPixelPlugin\Core\AAMSettingsFields;
use FacebookPixelPlugin\Core\FacebookPixel;
use FacebookPixelPlugin\Core\FacebookSignalState;
use FacebookPixelPlugin\Core\FacebookWordpressPixelInjection;
use FacebookPixelPlugin\Core\FacebookPluginConfig;
use FacebookPixelPlugin\Core\FacebookWordpressOptions;
use FacebookPixelPlugin\Tests\FacebookWordpressTestBase;

/**
 * FacebookWordpressPixelInjectionTest class.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 *
 * All tests in this test class should be run in separate PHP process to
 * make sure tests are isolated.
 * Stop preserving global state from the parent process.
 */
final class FacebookWordpressPixelInjectionTest extends FacebookWordpressTestBase {
  /**
   * Tests the inject method from the FacebookWordpressPixelInjection class.
   *
   * Verifies that, when a pixel id is configured, inject() registers the
   * WordPress actions for the signal script, pixel code and noscript code.
   * Third-party integration setup now happens in
   * FacebookForWordpress::initialize_integrations(), not here.
   *
   * @return void
   */
  public function testPixelInjection() {
    self::mockGetOption( '1234' );
    self::mockGetTransientAAMSettings(
      1234,
      false,
      AAMSettingsFields::get_all_fields()
    );

    $injection_obj = new FacebookWordpressPixelInjection();
    \WP_Mock::expectActionAdded(
      'wp_enqueue_scripts',
      array( $injection_obj, 'enqueue_signal_script' )
    );
    \WP_Mock::expectActionAdded(
      'wp_head',
      array( $injection_obj, 'inject_pixel_code' )
    );
    \WP_Mock::expectActionAdded(
      'wp_body_open',
      array( $injection_obj, 'inject_pixel_noscript_code' )
    );

    FacebookWordpressOptions::initialize();
    $injection_obj->inject();

    $this->assertHooksAdded();
  }

  /**
   * Mocks the get_option function to return specified mock values.
   *
   * @param string $mock_pixel_id     The mock pixel ID to return.
   * @param string $mock_access_token The mock access token to return.
   *
   * This method sets up a mock for the get_option function, ensuring
   * that it returns the provided mock pixel ID and access token when
   * called. Useful for testing scenarios where specific WordPress
   * options need to be simulated.
   */
  private function mockGetOption(
    $mock_pixel_id = '',
    $mock_access_token = ''
  ) {
    \WP_Mock::userFunction(
      'get_option',
      array(
        'return' => array(
          FacebookPluginConfig::PIXEL_ID_KEY     => $mock_pixel_id,
          FacebookPluginConfig::ACCESS_TOKEN_KEY => $mock_access_token,
        ),
      )
    );
  }

  /**
   * Mocks the return value of get_transient for AAM settings.
   *
   * This function sets up a mock for the get_transient function to return
   * specific AAM settings. It allows testing scenarios that involve AAM
   * settings without relying on actual WordPress transients.
   *
   * @param string|null $pixel_id The mock pixel ID to return.
   * @param bool        $enable_aam Whether to mock AAM as enabled.
   * @param array       $aam_fields The mock enabled AAM fields.
   *
   * @return void
   */
  private function mockGetTransientAAMSettings(
    $pixel_id = null,
    $enable_aam = false,
    $aam_fields = array()
  ) {
    if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
      define( 'MINUTE_IN_SECONDS', 60 );
    }
    \WP_Mock::userFunction(
      'get_transient',
      array(
        'return' => array(
          'pixelId'                        => $pixel_id,
          'enableAutomaticMatching'        => $enable_aam,
          'enabledAutomaticMatchingFields' => $aam_fields,
        ),
      )
    );
  }

  /**
   * A consent-managed site cannot send a noscript PageView, even when the
   * copy being cached was rendered when Marketing was already allowed.
   */
  public function testOmitsNoscriptPixelWhenBrowserConsentIsRequired() {
    FacebookPixel::set_pixel_id( '1234' );
    \WP_Mock::onFilter( 'facebook_signals_require_browser_consent' )->with( false )->reply( true );
    $this->expectOutputString( '' );
    ( new FacebookWordpressPixelInjection() )->inject_pixel_noscript_code();
  }

  /**
   * Tests that held injection includes the gating bootstrap and held init.
   *
   * @return void
   */
  public function testInjectPixelCodeIncludesHeldBootstrap() {
    \WP_Mock::userFunction( 'is_ssl', array( 'return' => false ) );

    FacebookSignalState::hold();
    FacebookWordpressPixelInjection::$render_cache = array();
    FacebookPixel::set_pixel_id( '1234' );

    $mocked_options = \Mockery::mock(
      'alias:FacebookPixelPlugin\Core\FacebookWordpressOptions'
    );
    $mocked_options->shouldReceive( 'get_capi_integration_status' )
      ->andReturn( '1' );
    $mocked_options->shouldReceive( 'get_capig' )
      ->andReturn( '0' );
    $mocked_options->shouldReceive( 'get_agent_string' )
      ->andReturn( 'WordPress' );
    $mocked_options->shouldReceive( 'get_user_info' )
      ->andReturn( array() );

    $mocked_utils = \Mockery::mock(
      'alias:FacebookPixelPlugin\Core\FacebookPluginUtils'
    );
    $mocked_utils->shouldReceive( 'is_internal_user' )
      ->andReturn( false );
    $this->mockCacheableResponse();

    \WP_Mock::userFunction(
      'wp_json_encode',
      array(
        'return' => function ( $data ) {
          return json_encode( $data );
        },
      )
    );
    \WP_Mock::userFunction(
      'wp_create_nonce',
      array(
        'return' => 'nonce',
      )
    );
    \WP_Mock::userFunction(
      'admin_url',
      array(
        'return' => 'https://www.pikachu.com/wp-admin/admin-ajax.php',
      )
    );
    \WP_Mock::userFunction(
      'esc_js',
      array(
        'return' => function ( $value ) {
          return $value;
        },
      )
    );

    FacebookSignalState::set_attribution_data( 'fbp', 'fb.1.123.test' );

    $injection_obj = new FacebookWordpressPixelInjection();

    ob_start();
    $injection_obj->inject_pixel_code();
    $output = ob_get_clean();

    $this->assertStringContainsString( 'FacebookSignal.init', $output );
    $this->assertStringContainsString( 'FacebookSignal.queueEvent', $output );
    $this->assertStringContainsString( 'FacebookSignal.initPixel', $output );
    $this->assertStringContainsString( '"includeCapiIntegration":true', $output );
    $this->assertStringNotContainsString( "fbq('consent', 'revoke');", $output );
    $this->assertStringContainsString( '"held":false', $output );
    $this->assertStringContainsString( '"attribution"', $output );
  }

  /**
   * Tests that attribution captured while held is forwarded via init config.
   *
   * @return void
   */
  public function testHeldInitCodeIncludesCapturedAttribution() {
    \WP_Mock::userFunction( 'is_ssl', array( 'return' => false ) );

    FacebookSignalState::hold();
    FacebookSignalState::set_attribution_data( 'fbp', 'fb.1.123.browser' );
    FacebookSignalState::set_attribution_data( 'fbc', 'fb.1.123.click' );
    FacebookWordpressPixelInjection::$render_cache = array();
    FacebookPixel::set_pixel_id( '1234' );

    $mocked_options = \Mockery::mock(
      'alias:FacebookPixelPlugin\Core\FacebookWordpressOptions'
    );
    $mocked_options->shouldReceive( 'get_capi_integration_status' )
      ->andReturn( '1' );
    $mocked_options->shouldReceive( 'get_capig' )
      ->andReturn( '0' );
    $mocked_options->shouldReceive( 'get_agent_string' )
      ->andReturn( 'WordPress' );
    $mocked_options->shouldReceive( 'get_user_info' )
      ->andReturn( array() );

    $mocked_utils = \Mockery::mock(
      'alias:FacebookPixelPlugin\Core\FacebookPluginUtils'
    );
    $mocked_utils->shouldReceive( 'is_internal_user' )
      ->andReturn( false );
    $this->mockCacheableResponse();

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
    \WP_Mock::userFunction(
      'wp_json_encode',
      array(
        'return' => function ( $data ) {
          return json_encode( $data );
        },
      )
    );
    \WP_Mock::userFunction(
      'wp_create_nonce',
      array(
        'return' => 'nonce',
      )
    );
    \WP_Mock::userFunction(
      'admin_url',
      array(
        'return' => 'https://www.pikachu.com/wp-admin/admin-ajax.php',
      )
    );
    \WP_Mock::userFunction(
      'esc_js',
      array(
        'return' => function ( $value ) {
          return $value;
        },
      )
    );

    $injection_obj = new FacebookWordpressPixelInjection();

    ob_start();
    $injection_obj->inject_pixel_code();
    $output = ob_get_clean();

    $this->assertStringContainsString( '"attribution"', $output );
    $this->assertStringContainsString( 'fb.1.123.browser', $output );
    $this->assertStringContainsString( 'fb.1.123.click', $output );
  }

  /**
   * Tests that attribution is omitted from init config while not held.
   *
   * @return void
   */
  public function testActiveInitCodeOmitsAttribution() {
    FacebookSignalState::set_attribution_data( 'fbp', 'fb.1.123.browser' );
    FacebookSignalState::set_attribution_data( 'fbc', 'fb.1.123.click' );
    FacebookWordpressPixelInjection::$render_cache = array();
    FacebookPixel::set_pixel_id( '1234' );

    $mocked_options = \Mockery::mock(
      'alias:FacebookPixelPlugin\Core\FacebookWordpressOptions'
    );
    $mocked_options->shouldReceive( 'get_capi_integration_status' )
      ->andReturn( '1' );
    $mocked_options->shouldReceive( 'get_capig' )
      ->andReturn( '0' );
    $mocked_options->shouldReceive( 'get_agent_string' )
      ->andReturn( 'WordPress' );
    $mocked_options->shouldReceive( 'get_user_info' )
      ->andReturn( array() );

    $mocked_utils = \Mockery::mock(
      'alias:FacebookPixelPlugin\Core\FacebookPluginUtils'
    );
    $mocked_utils->shouldReceive( 'is_internal_user' )
      ->andReturn( false );
    $this->mockCacheableResponse();

    \WP_Mock::userFunction(
      'wp_json_encode',
      array(
        'return' => function ( $data ) {
          return json_encode( $data );
        },
      )
    );
    \WP_Mock::userFunction(
      'wp_create_nonce',
      array(
        'return' => 'nonce',
      )
    );
    \WP_Mock::userFunction(
      'admin_url',
      array(
        'return' => 'https://www.pikachu.com/wp-admin/admin-ajax.php',
      )
    );
    \WP_Mock::userFunction(
      'esc_js',
      array(
        'return' => function ( $value ) {
          return $value;
        },
      )
    );

    $injection_obj = new FacebookWordpressPixelInjection();

    ob_start();
    $injection_obj->inject_pixel_code();
    $output = ob_get_clean();

    $this->assertStringContainsString( 'FacebookSignal.init', $output );
    $this->assertStringContainsString( '"includeCapiIntegration":true', $output );
    $this->assertStringContainsString( '"held":false', $output );
    $this->assertStringContainsString( '"attribution":{}', $output );
    $this->assertStringContainsString( '"capig":"0"', $output );
    $this->assertStringNotContainsString( 'fb.1.123.browser', $output );
    $this->assertStringNotContainsString( 'fb.1.123.click', $output );
  }

  /**
   * The Conversions API Gateway (CAPIG) toggle value is threaded into the
   * FacebookSignal.init config so the JS init can emit
   * fbq('optinMetaEnabledCapi', ...) before fbq('init', ...).
   */
  public function testInitConfigIncludesCapigWhenEnabled() {
    FacebookWordpressPixelInjection::$render_cache = array();
    FacebookPixel::set_pixel_id( '1234' );

    $mocked_options = \Mockery::mock(
      'alias:FacebookPixelPlugin\Core\FacebookWordpressOptions'
    );
    $mocked_options->shouldReceive( 'get_capi_integration_status' )
      ->andReturn( '1' );
    $mocked_options->shouldReceive( 'get_capig' )
      ->andReturn( '1' );
    $mocked_options->shouldReceive( 'get_agent_string' )
      ->andReturn( 'WordPress' );
    $mocked_options->shouldReceive( 'get_user_info' )
      ->andReturn( array() );

    $mocked_utils = \Mockery::mock(
      'alias:FacebookPixelPlugin\Core\FacebookPluginUtils'
    );
    $mocked_utils->shouldReceive( 'is_internal_user' )
      ->andReturn( false );
    $this->mockCacheableResponse();

    \WP_Mock::userFunction(
      'wp_json_encode',
      array(
        'return' => function ( $data ) {
          return json_encode( $data );
        },
      )
    );
    \WP_Mock::userFunction(
      'admin_url',
      array(
        'return' => 'https://www.pikachu.com/wp-admin/admin-ajax.php',
      )
    );

    $injection_obj = new FacebookWordpressPixelInjection();

    ob_start();
    $injection_obj->inject_pixel_code();
    $output = ob_get_clean();

    $this->assertStringContainsString( '"capig":"1"', $output );
  }

  /**
   * The page generation time and stale threshold are threaded into the
   * FacebookSignal.init config of a page a cache may store, so the JS can
   * tell a cached copy apart, tag the agent string with "_c" and drop the
   * event ids rendered into the copy.
   */
  public function testInitConfigIncludesCacheDetectionFields() {
    FacebookWordpressPixelInjection::$render_cache = array();
    FacebookPixel::set_pixel_id( '1234' );

    $mocked_options = \Mockery::mock(
      'alias:FacebookPixelPlugin\Core\FacebookWordpressOptions'
    );
    $mocked_options->shouldReceive( 'get_capi_integration_status' )
      ->andReturn( '1' );
    $mocked_options->shouldReceive( 'get_capig' )
      ->andReturn( '0' );
    $mocked_options->shouldReceive( 'get_agent_string' )
      ->andReturn( 'WordPress' );
    $mocked_options->shouldReceive( 'get_user_info' )
      ->andReturn( array() );

    $mocked_utils = \Mockery::mock(
      'alias:FacebookPixelPlugin\Core\FacebookPluginUtils'
    );
    $mocked_utils->shouldReceive( 'is_internal_user' )
      ->andReturn( false );
    $this->mockCacheableResponse();

    \WP_Mock::userFunction(
      'wp_json_encode',
      array(
        'return' => function ( $data ) {
          return json_encode( $data );
        },
      )
    );
    \WP_Mock::userFunction(
      'admin_url',
      array(
        'return' => 'https://www.pikachu.com/wp-admin/admin-ajax.php',
      )
    );

    $injection_obj = new FacebookWordpressPixelInjection();

    $before = time();
    ob_start();
    $injection_obj->inject_pixel_code();
    $output = ob_get_clean();
    $after = time();

    $this->assertMatchesRegularExpression(
      '/"generatedAt":(\d+)/',
      $output
    );
    preg_match( '/"generatedAt":(\d+)/', $output, $matches );
    $this->assertGreaterThanOrEqual( $before, (int) $matches[1] );
    $this->assertLessThanOrEqual( $after, (int) $matches[1] );
    $this->assertStringContainsString(
      '"staleAfter":' . FacebookPluginConfig::CACHE_STALE_THRESHOLD,
      $output
    );
  }

  /**
   * Mocks everything inject_pixel_code() touches for an active guest visitor
   * and returns the injection object.
   *
   * @param bool $cacheable Whether a page cache may store the response.
   * @return FacebookWordpressPixelInjection
   */
  private function mock_active_injection( $cacheable = true ) {
    FacebookWordpressPixelInjection::$render_cache = array();
    FacebookPixel::set_pixel_id( '1234' );

    $mocked_options = \Mockery::mock(
      'alias:FacebookPixelPlugin\Core\FacebookWordpressOptions'
    );
    $mocked_options->shouldReceive( 'get_capi_integration_status' )
      ->andReturn( '1' );
    $mocked_options->shouldReceive( 'get_capig' )
      ->andReturn( '0' );
    $mocked_options->shouldReceive( 'get_agent_string' )
      ->andReturn( 'WordPress' );
    $mocked_options->shouldReceive( 'get_user_info' )
      ->andReturn( array() );

    $mocked_utils = \Mockery::mock(
      'alias:FacebookPixelPlugin\Core\FacebookPluginUtils'
    );
    $mocked_utils->shouldReceive( 'is_internal_user' )
      ->andReturn( false );
    $this->mockCacheableResponse( $cacheable );

    \WP_Mock::userFunction(
      'wp_json_encode',
      array(
        'return' => function ( $data ) {
          return json_encode( $data );
        },
      )
    );
    \WP_Mock::userFunction(
      'admin_url',
      array(
        'return' => 'https://www.pikachu.com/wp-admin/admin-ajax.php',
      )
    );

    return new FacebookWordpressPixelInjection();
  }

  /**
   * A page rendered for a logged-in visitor is never stored by a page cache,
   * so it carries no generation time and every check on it reports fresh.
   */
  public function testInitConfigOmitsCacheDetectionFieldsForLoggedInVisitor() {
    $injection_obj = $this->mock_active_injection( false );

    ob_start();
    $injection_obj->inject_pixel_code();
    $output = ob_get_clean();

    $this->assertStringContainsString( 'FacebookSignal.init', $output );
    $this->assertStringNotContainsString( '"generatedAt"', $output );
    $this->assertStringNotContainsString( '"staleAfter"', $output );
  }

  /**
   * The threshold a site sets through the filter reaches the browser.
   */
  public function testInitConfigUsesFilteredCacheThreshold() {
    \WP_Mock::onFilter( FacebookPluginConfig::CACHE_STALE_THRESHOLD_FILTER )
      ->with( FacebookPluginConfig::CACHE_STALE_THRESHOLD )
      ->reply( 120 );
    $injection_obj = $this->mock_active_injection();

    ob_start();
    $injection_obj->inject_pixel_code();
    $output = ob_get_clean();

    $this->assertStringContainsString( '"staleAfter":120', $output );
  }

  /**
   * Tests that OpenBridge setup is configured before pixel init.
   *
   * @return void
   */
  public function testOpenBridgeSetIsBeforePixelInitInSignalScript() {
    $script_path = __DIR__ . '/../../js/facebook_signal.js';
    $script      = file_get_contents( $script_path );

    $this->assertNotFalse( $script );

    $open_bridge_pos = strpos(
      $script,
      "fbq('set', 'openbridge', this._pixelId, url);"
    );
    $init_pos        = strpos(
      $script,
      "fbq('init', this._pixelId, this._pixelUserInfo, this._pixelOptions);"
    );

    $this->assertNotFalse( $open_bridge_pos );
    $this->assertNotFalse( $init_pos );
    $this->assertLessThan( $init_pos, $open_bridge_pos );
  }
}
