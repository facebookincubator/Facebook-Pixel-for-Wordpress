<?php
/**
 * Facebook Pixel Plugin AamSettingsCache class.
 *
 * Keeps the pixel's automatic advanced matching settings, which every
 * request reads, without making requests wait on Meta.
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

namespace FacebookPixelPlugin\Core;

use FacebookPixelPlugin\FacebookAds\Object\ServerSide\AdsPixelSettings;

defined( 'ABSPATH' ) || die( 'Direct access not allowed' );

/**
 * Caches the settings Meta serves for a pixel.
 *
 * A fresh copy is kept for FRESH_SECONDS. After it expires, the last
 * settings Meta returned stay in use while one request fetches new ones.
 * When a fetch fails, requests keep using the last settings and the next
 * fetch waits, longer after each failure, so an outage at Meta doesn't
 * make every page load wait on a connection that can't succeed.
 */
class AamSettingsCache {

    /**
     * Option holding the last settings Meta returned and when to fetch next.
     */
    const STATE_KEY = 'facebook_pixel_aam_settings_state';

    /**
     * How long a fetched copy counts as fresh.
     */
    const FRESH_SECONDS = 1200;

    /**
     * Wait after the first failed fetch; it doubles after each further one.
     */
    const RETRY_BASE_SECONDS = 300;

    /**
     * Longest wait between failed fetches.
     */
    const RETRY_MAX_SECONDS = 3600;

    /**
     * Fetches the settings for a pixel ID: AdsPixelSettings, or null.
     *
     * @var callable
     */
    private $fetch;

    /**
     * Constructor.
     *
     * @param callable|null $fetch Fetcher; defaults to Meta's endpoint.
     */
    public function __construct( $fetch = null ) {
        $this->fetch = $fetch ?? array( self::class, 'fetch' );
    }

    /**
     * Returns the pixel's settings, fetching them only when due.
     *
     * @param string $pixel_id Pixel ID.
     * @return AdsPixelSettings|null Null when none were ever fetched.
     */
    public function get( $pixel_id ) {
        $pixel_id = (string) $pixel_id;
        $fresh    = self::settings( get_transient( FacebookPluginConfig::AAM_SETTINGS_KEY ), $pixel_id );
        if ( null !== $fresh ) {
            return $fresh;
        }

        $state = get_option( self::STATE_KEY );
        if ( ! is_array( $state ) || (string) ( $state['pixel'] ?? '' ) !== $pixel_id ) {
            // Nothing stored for this pixel: fetch now.
            $state = array();
        }
        $last = self::settings( $state['settings'] ?? null, $pixel_id );
        if ( (int) ( $state['retry_at'] ?? 0 ) > time() || ! MetaRequestBudget::can_start() ) {
            // A fetch failed recently, or another request is fetching.
            return $last;
        }

        // Claim the fetch first, so requests meanwhile use the last
        // settings. If it fails, the claim is the wait before the next.
        $failures = max( 0, (int) ( $state['failures'] ?? 0 ) );
        $state    = array(
            'pixel'    => $pixel_id,
            'settings' => null === $last ? null : $state['settings'],
            'failures' => $failures,
            'retry_at' => time() + self::retry_delay( $failures ),
        );
        update_option( self::STATE_KEY, $state, false );

        $start = hrtime( true );
        try {
            $settings = call_user_func( $this->fetch, $pixel_id );
        } catch ( \Throwable $error ) {
            // A network error, or a response that isn't the expected JSON.
            $settings = null;
        } finally {
            MetaRequestBudget::record( $start );
        }
        $data     = $settings instanceof AdsPixelSettings ? array(
            'pixelId'                        => $pixel_id,
            'enableAutomaticMatching'        => $settings->getEnableAutomaticMatching(),
            'enabledAutomaticMatchingFields' => $settings->getEnabledAutomaticMatchingFields(),
        ) : null;
        $settings = self::settings( $data, $pixel_id );
        if ( null === $settings ) {
            $state['failures'] = $failures + 1;
            update_option( self::STATE_KEY, $state, false );
            return $last;
        }

        $data['enabledAutomaticMatchingFields'] = $settings->getEnabledAutomaticMatchingFields();
        set_transient( FacebookPluginConfig::AAM_SETTINGS_KEY, $data, self::FRESH_SECONDS );
        update_option(
            self::STATE_KEY,
            array(
                'pixel'    => $pixel_id,
                'settings' => $data,
                'failures' => 0,
                'retry_at' => 0,
            ),
            false
        );
        return $settings;
    }

    /**
     * Drops the cached settings, so the next request fetches them. Used when
     * the connection changes.
     *
     * @return void
     */
    public static function forget() {
        delete_transient( FacebookPluginConfig::AAM_SETTINGS_KEY );
        delete_option( self::STATE_KEY );
    }

    /**
     * Fetches the settings from Meta.
     *
     * @param string $pixel_id Pixel ID.
     * @return AdsPixelSettings|null
     */
    public static function fetch( $pixel_id ) {
        return AdsPixelSettings::buildFromPixelId( $pixel_id, MetaRequestBudget::remaining_ms() );
    }

    /**
     * Wait before the next fetch after the given number of failures, plus
     * the one being made.
     *
     * @param int $failures Failed fetches so far.
     * @return int Seconds.
     */
    private static function retry_delay( $failures ) {
        return (int) min( self::RETRY_MAX_SECONDS, self::RETRY_BASE_SECONDS * ( 2 ** min( $failures, 10 ) ) );
    }

    /**
     * Builds settings from their stored form, if they belong to the pixel.
     *
     * @param mixed  $data     Stored settings.
     * @param string $pixel_id Pixel ID.
     * @return AdsPixelSettings|null
     */
    private static function settings( $data, $pixel_id ) {
        if ( ! is_array( $data ) || ! is_scalar( $data['pixelId'] ?? null )
            || (string) $data['pixelId'] !== $pixel_id
            || ! is_bool( $data['enableAutomaticMatching'] ?? null ) ) {
            return null;
        }

        // A disabled pixel needs no field list. When matching is on, a
        // malformed list would reach in_array() on every logged-in request.
        $enabled = $data['enableAutomaticMatching'];
        $fields  = $data['enabledAutomaticMatchingFields'] ?? null;
        if ( ! is_array( $fields ) || array_filter( $fields, 'is_string' ) !== $fields ) {
            if ( $enabled ) {
                return null;
            }
            $fields = array();
        }
        $settings = new AdsPixelSettings();
        $settings->setPixelId( $data['pixelId'] );
        $settings->setEnableAutomaticMatching( $enabled );
        $settings->setEnabledAutomaticMatchingFields( $fields );
        return $settings;
    }
}
