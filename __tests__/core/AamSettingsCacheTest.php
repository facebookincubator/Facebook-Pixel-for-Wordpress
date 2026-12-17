<?php
/**
 * Facebook Pixel Plugin AamSettingsCacheTest class.
 *
 * @package FacebookPixelPlugin
 */

namespace FacebookPixelPlugin\Tests\Core;

use FacebookPixelPlugin\Core\AamSettingsCache;
use FacebookPixelPlugin\Core\FacebookPluginConfig;
use FacebookPixelPlugin\FacebookAds\Http\SimpleRequest;
use FacebookPixelPlugin\FacebookAds\Http\Client;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\AdsPixelSettings;
use FacebookPixelPlugin\Tests\FacebookWordpressTestBase;

/**
 * Tests that page loads never wait on Meta more than once per retry window.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class AamSettingsCacheTest extends FacebookWordpressTestBase {

    /**
     * Stored options.
     *
     * @var array
     */
    private $options = array();

    /**
     * Stored transients and their lifetimes.
     *
     * @var array
     */
    private $transients = array();

    /**
     * Pixel IDs the fetcher was called with.
     *
     * @var string[]
     */
    private $fetched = array();

    /**
     * Sets up in-memory options and transients.
     */
    public function setUp(): void {
        parent::setUp();
        \WP_Mock::userFunction(
            'get_transient',
            array(
                'return' => function ( $key ) {
                    return $this->transients[ $key ][0] ?? false;
                },
            )
        );
        \WP_Mock::userFunction(
            'set_transient',
            array(
                'return' => function ( $key, $value, $ttl ) {
                    $this->transients[ $key ] = array( $value, $ttl );
                    return true;
                },
            )
        );
        \WP_Mock::userFunction(
            'delete_transient',
            array(
                'return' => function ( $key ) {
                    unset( $this->transients[ $key ] );
                    return true;
                },
            )
        );
        \WP_Mock::userFunction(
            'get_option',
            array(
                'return' => function ( $key, $fallback = false ) {
                    return $this->options[ $key ] ?? $fallback;
                },
            )
        );
        \WP_Mock::userFunction(
            'update_option',
            array(
                'return' => function ( $key, $value, $autoload = null ) {
                    $this->assertFalse( $autoload, 'The state is read only when the fresh copy expired.' );
                    $this->options[ $key ] = $value;
                    return true;
                },
            )
        );
        \WP_Mock::userFunction(
            'delete_option',
            array(
                'return' => function ( $key ) {
                    unset( $this->options[ $key ] );
                    return true;
                },
            )
        );
    }

    /**
     * A cache whose fetcher answers from the given script, one entry per
     * fetch: settings, null, or a Throwable to throw.
     *
     * @param array $script Answers.
     * @return AamSettingsCache
     */
    private function cache( array $script ) {
        return new AamSettingsCache(
            function ( $pixel_id ) use ( &$script ) {
                $this->fetched[] = $pixel_id;
                $answer          = array_shift( $script );
                if ( $answer instanceof \Throwable ) {
                    throw $answer;
                }
                return $answer;
            }
        );
    }

    /**
     * Settings as Meta's endpoint builds them.
     *
     * @param bool $enabled Whether automatic matching is on.
     * @return AdsPixelSettings
     */
    private static function served( $enabled = true ) {
        return new AdsPixelSettings(
            array(
                'pixel_id'                       => '123',
                'enableAutomaticMatching'        => $enabled,
                'enabledAutomaticMatchingFields' => $enabled ? array( 'em', 'ph' ) : array(),
            )
        );
    }

    /**
     * Moves the next allowed fetch into the past.
     */
    private function retryWindowPasses() {
        $this->options[ AamSettingsCache::STATE_KEY ]['retry_at'] = time() - 1;
    }

    /** A fresh copy is used without fetching. */
    public function testFreshCopyIsUsed() {
        $this->transients[ FacebookPluginConfig::AAM_SETTINGS_KEY ] = array(
            array(
                'pixelId'                        => '123',
                'enableAutomaticMatching'        => true,
                'enabledAutomaticMatchingFields' => array( 'em' ),
            ),
            1200,
        );

        $settings = $this->cache( array() )->get( '123' );

        $this->assertSame( array(), $this->fetched );
        $this->assertTrue( $settings->getEnableAutomaticMatching() );
        $this->assertSame( array( 'em' ), $settings->getEnabledAutomaticMatchingFields() );
    }

    /** A fetched copy is cached for twenty minutes and kept as the last good one. */
    public function testFetchedSettingsAreCachedAndKept() {
        $settings = $this->cache( array( self::served() ) )->get( '123' );

        $this->assertSame( array( '123' ), $this->fetched );
        $this->assertSame( '123', $settings->getPixelId() );
        $this->assertSame( array( 'em', 'ph' ), $settings->getEnabledAutomaticMatchingFields() );
        $this->assertSame( 1200, $this->transients[ FacebookPluginConfig::AAM_SETTINGS_KEY ][1] );
        $this->assertSame( 0, $this->options[ AamSettingsCache::STATE_KEY ]['retry_at'] );
        $this->assertSame( 0, $this->options[ AamSettingsCache::STATE_KEY ]['failures'] );
    }

    /**
     * During an outage, only one request per retry window tries Meta; the
     * others get the last settings at once.
     */
    public function testOutageTriesMetaOncePerWindowAndKeepsTheLastSettings() {
        $cache = $this->cache( array( self::served(), null, null, null ) );
        $cache->get( '123' );
        unset( $this->transients[ FacebookPluginConfig::AAM_SETTINGS_KEY ] );

        $settings = $cache->get( '123' );
        for ( $i = 0; $i < 20; $i++ ) {
            $this->assertTrue( $cache->get( '123' )->getEnableAutomaticMatching() );
        }

        $this->assertCount( 2, $this->fetched );
        $this->assertSame( array( 'em', 'ph' ), $settings->getEnabledAutomaticMatchingFields() );
        $state = $this->options[ AamSettingsCache::STATE_KEY ];
        $this->assertSame( 1, $state['failures'] );
        $this->assertEqualsWithDelta( time() + 300, $state['retry_at'], 2 );

        $this->retryWindowPasses();
        $cache->get( '123' );
        $this->assertCount( 3, $this->fetched );
        $this->assertEqualsWithDelta( time() + 600, $this->options[ AamSettingsCache::STATE_KEY ]['retry_at'], 2 );
    }

    /** The wait between failed fetches doubles up to an hour. */
    public function testWaitBetweenFailedFetchesIsCapped() {
        $cache = $this->cache( array_fill( 0, 8, null ) );
        $waits = array();
        for ( $i = 0; $i < 8; $i++ ) {
            $cache->get( '123' );
            $waits[] = $this->options[ AamSettingsCache::STATE_KEY ]['retry_at'] - time();
            $this->retryWindowPasses();
        }

        $this->assertSame( array( 300, 600, 1200, 2400, 3600, 3600, 3600, 3600 ), array_map( static function ( $w ) {
            return (int) ( round( $w / 100 ) * 100 );
        }, $waits ) );
    }

    /** Without settings fetched before, an outage leaves AAM off, as before, but still waits between tries. */
    public function testFirstFetchFailingReturnsNothingAndWaits() {
        $cache = $this->cache( array( null ) );

        $this->assertNull( $cache->get( '123' ) );
        $this->assertNull( $cache->get( '123' ) );
        $this->assertCount( 1, $this->fetched );
    }

    /** A response that isn't the expected JSON counts as a failed fetch, not an error on the page. */
    public function testFetchErrorsCountAsFailures() {
        $cache = $this->cache( array( self::served(), new \TypeError( 'array_key_exists(): Argument #2 ($array) must be of type array, null given' ) ) );
        $cache->get( '123' );
        unset( $this->transients[ FacebookPluginConfig::AAM_SETTINGS_KEY ] );

        $settings = $cache->get( '123' );

        $this->assertTrue( $settings->getEnableAutomaticMatching() );
        $this->assertSame( 1, $this->options[ AamSettingsCache::STATE_KEY ]['failures'] );
    }

    /** Invalid responses cannot replace the last known fields or bypass backoff. */
    public function testMalformedSettingsKeepLastGoodFields() {
        foreach ( array( null, 'em', array( array( 'em' ) ) ) as $fields ) {
            AamSettingsCache::forget();
            $invalid = self::served()->setEnabledAutomaticMatchingFields( $fields );
            $cache = $this->cache( array( self::served(), $invalid ) );
            $cache->get( '123' );
            unset( $this->transients[ FacebookPluginConfig::AAM_SETTINGS_KEY ] );
            $this->assertSame( array( 'em', 'ph' ), $cache->get( '123' )->getEnabledAutomaticMatchingFields() );
            $this->assertArrayNotHasKey( FacebookPluginConfig::AAM_SETTINGS_KEY, $this->transients );
            $this->assertSame( 1, $this->options[ AamSettingsCache::STATE_KEY ]['failures'] );
            $this->assertSame( array( 'em', 'ph' ), $cache->get( '123' )->getEnabledAutomaticMatchingFields() );
        }
    }

    /** An older build may already have stored a broken field list. */
    public function testMalformedCachedFieldsAreNeverUsed() {
        $cache = $this->cache( array( self::served(), new AdsPixelSettings() ) );
        $cache->get( '123' );
        $this->transients[ FacebookPluginConfig::AAM_SETTINGS_KEY ][0]['enabledAutomaticMatchingFields'] = 'em';
        $this->options[ AamSettingsCache::STATE_KEY ]['settings']['enabledAutomaticMatchingFields'] = 'em';
        $this->assertNull( $cache->get( '123' ) );
        $this->assertNull( $cache->get( '123' ) );
        $this->assertCount( 2, $this->fetched );
    }

    /** Disabling matching takes effect even if Meta omits the field list. */
    public function testDisabledMatchingNeedsNoFields() {
        $cache = $this->cache( array( self::served(), self::served( false )->setEnabledAutomaticMatchingFields( null ) ) );
        $cache->get( '123' );
        unset( $this->transients[ FacebookPluginConfig::AAM_SETTINGS_KEY ] );
        $this->assertFalse( $cache->get( '123' )->getEnableAutomaticMatching() );
        $this->assertSame( array(), $cache->get( '123' )->getEnabledAutomaticMatchingFields() );
    }

    /** Once Meta answers again, its settings replace the last ones and the waits start over. */
    public function testRecoveryReplacesTheLastSettings() {
        $cache = $this->cache( array( self::served(), null, self::served( false ) ) );
        $cache->get( '123' );
        unset( $this->transients[ FacebookPluginConfig::AAM_SETTINGS_KEY ] );
        $cache->get( '123' );
        $this->retryWindowPasses();

        $settings = $cache->get( '123' );

        $this->assertFalse( $settings->getEnableAutomaticMatching() );
        $this->assertSame( 0, $this->options[ AamSettingsCache::STATE_KEY ]['failures'] );
        $this->assertSame( 0, $this->options[ AamSettingsCache::STATE_KEY ]['retry_at'] );
    }

    /** Another pixel's settings and waits don't apply: a new connection fetches at once. */
    public function testAnotherPixelFetchesAtOnce() {
        $cache = $this->cache( array( null, self::served() ) );
        $cache->get( '999' );

        $settings = $cache->get( '123' );

        $this->assertSame( array( '999', '123' ), $this->fetched );
        $this->assertSame( '123', $settings->getPixelId() );
    }

    /** Disconnecting drops both copies and the wait. */
    public function testForgetDropsEverything() {
        $this->cache( array( null ) )->get( '123' );

        AamSettingsCache::forget();

        $this->assertSame( array(), $this->options );
        $this->assertSame( array(), $this->transients );
    }

    /** Charge a failed fetch to this request, including when the SDK throws. */
    public function testSettingsFailureUsesTheStorefrontBudget() {
        \WP_Mock::userFunction( 'FacebookPixelPlugin\Core\hrtime' )->andReturn( 0, 2000000000 );
        $cache = $this->cache( array( new \TypeError( 'bad response' ) ) );
        $this->assertNull( $cache->get( '123' ) );
        $this->assertSame( 0, \FacebookPixelPlugin\Core\MetaRequestBudget::remaining_ms() );
        $this->assertNull( $cache->get( '456' ) );
        $this->assertSame( array( '123' ), $this->fetched );
    }

    /** The settings request is short and checks certificates. */
    public function testSettingsRequestIsShortAndVerified() {
        $client = new Client();
        new SimpleRequest( $client );
        $opts = $client->getAdapter()->getOpts();

        $this->assertSame( 2, $opts[ CURLOPT_CONNECTTIMEOUT ] );
        $this->assertSame( 2000, $opts[ CURLOPT_TIMEOUT_MS ] );
        $this->assertArrayNotHasKey( CURLOPT_TIMEOUT, $opts->getArrayCopy() );
        $this->assertArrayNotHasKey( CURLOPT_SSL_VERIFYPEER, $opts->getArrayCopy() );
        $this->assertFileExists( $opts[ CURLOPT_CAINFO ] );
    }
}
