<?php
/**
 * Facebook Pixel Plugin OptionFormFieldMappingStore class.
 *
 * Persists form field mappings in a single WordPress option.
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

defined( 'ABSPATH' ) || die( 'Direct access not allowed' );

/**
 * Class OptionFormFieldMappingStore
 */
class OptionFormFieldMappingStore implements FormFieldMappingStore {
    /**
     * Reads the full mapping store from the WordPress option.
     *
     * @return array The stored mappings (empty array when none).
     */
    public function read() {
        $stored = \get_option(
            FacebookPluginConfig::FORM_FIELD_MAPPINGS_KEY,
            array()
        );
        return is_array( $stored ) ? $stored : array();
    }

    /**
     * Number of attempts before reporting a failed save under contention.
     *
     * @var int
     */
    private const MAX_WRITE_ATTEMPTS = 5;

    /**
     * Applies a change to the option without overwriting another request's
     * changes. Keep the existing option name and data format: existing
     * mappings need no migration, and the uninstall path still removes them.
     *
     * @param callable $change Receives the current store and returns the updated store.
     * @return bool True on success, including an unchanged store.
     */
    public function mutate( callable $change ) {
        global $wpdb;

        $key = FacebookPluginConfig::FORM_FIELD_MAPPINGS_KEY;
        for ( $attempt = 0; $attempt < self::MAX_WRITE_ATTEMPTS; ++$attempt ) {
            // Let normal reads use get_option(), but never base a write on a
            // cached snapshot. Match the exact serialized bytes in the UPDATE.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Writes need a fresh snapshot.
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s",
                    $key
                )
            );
            if ( $wpdb->last_error ) {
                return false;
            }

            $stored  = null === $row ? array() : \maybe_unserialize( $row->option_value );
            $current = is_array( $stored ) ? $stored : array();
            $updated = $change( $current );
            if ( $updated === $current ) {
                return true;
            }

            if ( null === $row ) {
                // Create an empty, non-autoloaded option without replacing a
                // concurrent insert, then read the winning row before writing.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The unique option name arbitrates concurrent creation.
                $inserted = $wpdb->query(
                    $wpdb->prepare(
                        "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
                        VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_id = option_id",
                        $key,
                        \maybe_serialize( array() )
                    )
                );
                if ( false === $inserted ) {
                    return false;
                }
                continue;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- update_option() has no conditional update; invalidate its caches below.
            $written = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$wpdb->options} SET option_value = %s
                    WHERE option_name = %s AND CAST(option_value AS BINARY) = %s AND autoload = %s",
                    \maybe_serialize( $updated ),
                    $key,
                    $row->option_value,
                    $row->autoload
                )
            );
            if ( false === $written ) {
                return false;
            }
            if ( $written > 0 ) {
                // Invalidate instead of setting cached values: a newer write
                // may already have committed. Clear cached misses as well.
                \wp_cache_delete( $key, 'options' );
                \wp_cache_delete( 'notoptions', 'options' );
                if ( ! in_array( $row->autoload, array( 'no', 'off', 'auto-off' ), true ) ) {
                    \wp_cache_delete( 'alloptions', 'options' );
                }
                return true;
            }
            // Another writer got there first. Reapply only this form's change.
        }
        return false;
    }
}
