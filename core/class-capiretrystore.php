<?php
/**
 * WordPress option storage for the Conversions API retry queue.
 *
 * @package FacebookPixelPlugin
 */

/*
* Copyright (C) 2017-present, Meta, Inc.
*
* This program is free software; you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation; version 2 of the License.
*
* This program is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
* GNU General Public License for more details.
*/

namespace FacebookPixelPlugin\Core;

defined( 'ABSPATH' ) || die( 'Direct access not allowed' );

/**
 * A bounded, per-site queue and separate worker leases. Queue operations are
 * scoped to the given Pixel ID. The settings lifecycle must call clear() on a
 * destination change or disconnect; a stale caller must not evict a different
 * destination's rows. Expired entries are reclaimed on access to the option.
 *
 * Each row carries a priority. When the queue is full, a new row may evict
 * rows of the same destination: lower-priority rows first, then older rows of
 * its own priority. Low-priority rows never evict, so a long outage doesn't
 * rewrite the whole option for every page view.
 */
class CapiRetryStore {
    const PRIORITY_LOW    = 0;
    const PRIORITY_MEDIUM = 1;
    const PRIORITY_HIGH   = 2;

    /**
     * Autoloaded option holding when a refused event was last logged.
     */
    const REFUSAL_KEY = 'facebook_pixel_capi_retry_refusal_logged';

    private const QUEUE_KEY      = 'facebook_pixel_capi_retry_queue';
    private const LEASE_KEY      = 'facebook_pixel_capi_retry_leases';
    private const ROW_TTL        = 3600;
    private const LEASE_TTL      = 60;
    private const MAX_ROWS       = 500;
    private const MAX_BYTES      = 262144;
    private const MAX_ROW_BYTES  = 32768;
    private const MAX_LEASES     = 64;
    private const READ_LIMIT     = self::MAX_ROWS;
    private const WRITE_ATTEMPTS = 5;
    private const JSON_FLAGS     = JSON_PRESERVE_ZERO_FRACTION;

    /**
     * Appends rows in input order, retaining the original payload on duplicate.
     * A row that does not fit evicts lower-priority rows of the same destination,
     * then older rows of its own priority; a low-priority row is rejected instead.
     *
     * @param string|int $pixel_id Destination Pixel ID.
     * @param array      $rows     Rows containing a stable ID, array payload and
     *                             optional PRIORITY_* value (default low).
     * @return string[] Distinct IDs stored after this call, in input order.
     */
    public function add( $pixel_id, array $rows ): array {
        $pixel_id = $this->identifier( $pixel_id, 128 );
        if ( null === $pixel_id || ! $rows ) {
            return array();
        }

        $accepted = $this->mutate(
            self::QUEUE_KEY,
            function ( array $entries, int $now ) use ( $pixel_id, $rows ) {
                $existing = $this->destination_ids( $entries, $pixel_id );
                $bytes    = strlen( $this->encode( $entries, str_repeat( '0', 32 ) ) );
                $accepted = array();
                $revision = bin2hex( random_bytes( 16 ) );
                foreach ( $rows as $row ) {
                    $id = $this->input_id( $row );
                    if ( null === $id ) {
                        continue;
                    }
                    if ( isset( $existing[ $id ] ) ) {
                        $accepted[ $id ] = $id;
                        continue;
                    }
                    $priority = self::priority( $row );
                    $entry    = array(
                        'pixel_id'   => $pixel_id,
                        'id'         => $id,
                        'payload'    => $row['payload'],
                        'priority'   => $priority,
                        'expires_at' => $now + self::ROW_TTL,
                        'revision'   => $revision,
                    );
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Reject invalid UTF-8 rather than rewriting retry data.
                    $json = json_encode( $entry, self::JSON_FLAGS, 60 );
                    if ( false === $json || strlen( $json ) > self::MAX_ROW_BYTES ) {
                        continue;
                    }
                    $evict = $this->room_for( $entries, $bytes, $pixel_id, $priority, strlen( $json ) );
                    if ( null === $evict ) {
                        continue;
                    }
                    foreach ( $evict as $index ) {
                        // Removing one of n entries also removes a separator when n > 1.
                        $bytes -= self::entry_bytes( $entries[ $index ] ) + ( count( $entries ) > 1 ? 1 : 0 );
                        unset( $existing[ $entries[ $index ]['id'] ], $accepted[ $entries[ $index ]['id'] ] );
                        unset( $entries[ $index ] );
                    }
                    $entries         = array_values( $entries );
                    $bytes          += strlen( $json ) + ( $entries ? 1 : 0 );
                    $entries[]       = json_decode( $json, true, 64 );
                    $existing[ $id ] = true;
                    $accepted[ $id ] = $id;
                }
                return array( $entries, array_values( $accepted ) );
            }
        );
        if ( null !== $accepted ) {
            return $accepted;
        }

        // A failed write may have included existing IDs. Only acknowledge
        // those we can still verify as durable in a fresh database read.
        $snapshot = $this->snapshot( self::QUEUE_KEY );
        if ( ! is_object( $snapshot ) ) {
            return array();
        }
        $entries  = $this->decode_entries( $snapshot->option_value );
        $live     = $this->live_entries( $entries ?? array(), time(), self::QUEUE_KEY );
        $existing = $this->destination_ids( $live, $pixel_id );
        $accepted = array();
        foreach ( $rows as $row ) {
            $id = $this->input_id( $row );
            if ( null !== $id && isset( $existing[ $id ] ) ) {
                $accepted[ $id ] = $id;
            }
        }
        return array_values( $accepted );
    }

    /**
     * Gets one destination's live rows, highest priority first and oldest
     * first within a priority. Expired rows are pruned on the way; when that
     * write loses, the rows are still read from a fresh snapshot.
     *
     * @param string|int $pixel_id Destination Pixel ID.
     * @return array[]|null Rows with id, payload and revision keys, or null
     *                      when the database could not be read.
     */
    public function read( $pixel_id ): ?array {
        $pixel_id = $this->identifier( $pixel_id, 128 );
        if ( null === $pixel_id ) {
            return array();
        }

        $batch = $this->mutate(
            self::QUEUE_KEY,
            static function ( array $entries ) use ( $pixel_id ) {
                return array( $entries, self::ranked( $entries, $pixel_id ) );
            }
        );
        if ( null !== $batch ) {
            return $batch;
        }
        $snapshot = $this->snapshot( self::QUEUE_KEY );
        if ( false === $snapshot ) {
            return null;
        }
        $entries = null === $snapshot ? array() : ( $this->decode_entries( $snapshot->option_value ) ?? array() );
        return self::ranked( $this->live_entries( $entries, time(), self::QUEUE_KEY ), $pixel_id );
    }

    /**
     * Claims the right to log a refused event, at most once per interval.
     * Concurrent requests race on one insert or compare-and-swap, so only
     * one of them wins. The option is autoloaded, so callers can check it
     * with get_option() first at no cost.
     *
     * @param int $interval Seconds before the claim can be taken again.
     * @return bool Whether this caller won the claim.
     */
    public function claim_refusal_log( int $interval ): bool {
        global $wpdb;
        $snapshot = $this->snapshot( self::REFUSAL_KEY );
        if ( false === $snapshot ) {
            return false;
        }
        $now = time();
        if ( null === $snapshot ) {
            $sql = $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'yes')",
                self::REFUSAL_KEY,
                (string) $now
            );
        } elseif ( (int) $snapshot->option_value > $now - $interval ) {
            return false;
        } else {
            $sql = $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s
                WHERE option_name = %s AND option_id = %d AND CAST(option_value AS BINARY) = %s",
                (string) $now,
                self::REFUSAL_KEY,
                (int) $snapshot->option_id,
                $snapshot->option_value
            );
        }
        if ( 1 !== $this->execute( $sql ) ) {
            return false;
        }
        $this->invalidate( self::REFUSAL_KEY, true );
        return true;
    }

    /**
     * Checks for a pending event without changing the queue.
     *
     * @param string $scope Destination namespace.
     * @param string $id    Stable event ID.
     * @return bool
     */
    public function contains( $scope, $id ): bool {
        global $wpdb;
        if ( ! is_object( $wpdb ) ) {
            return false;
        }
        $snapshot = $this->snapshot( self::QUEUE_KEY );
        if ( ! is_object( $snapshot ) ) {
            return false;
        }
        $entries = $this->decode_entries( $snapshot->option_value ) ?? array();
        $ids     = $this->destination_ids( $this->live_entries( $entries, time(), self::QUEUE_KEY ), $scope );
        return isset( $ids[ $id ] );
    }

    /**
     * Removes acknowledged IDs only for the specified destination. With
     * revisions, a row is removed only if it is still the version that was
     * read: an event evicted and queued again in the meantime stays.
     *
     * @param string|int $pixel_id  Destination Pixel ID.
     * @param array      $ids       Acknowledged event IDs.
     * @param array      $revisions Optional revision per event ID, from read().
     * @return bool False when the queue could not be written.
     */
    public function delete( $pixel_id, array $ids, array $revisions = array() ): bool {
        $pixel_id = $this->identifier( $pixel_id, 128 );
        if ( null === $pixel_id || ! $ids ) {
            return true;
        }
        $wanted = array();
        foreach ( $ids as $id ) {
            $id = $this->identifier( $id, 255 );
            if ( null !== $id ) {
                $wanted[ $id ] = isset( $revisions[ $id ] ) && is_string( $revisions[ $id ] ) && '' !== $revisions[ $id ] ? $revisions[ $id ] : null;
            }
        }
        $observed = null;
        return null !== $this->mutate(
            self::QUEUE_KEY,
            static function ( array $entries ) use ( $pixel_id, $wanted, &$observed ) {
                // On CAS conflict do not delete a concurrently requeued row.
                if ( null === $observed ) {
                    $observed = array();
                    foreach ( $entries as $entry ) {
                        if ( $pixel_id === $entry['pixel_id'] && array_key_exists( $entry['id'], $wanted )
                            && ( null === $wanted[ $entry['id'] ] || ( $entry['revision'] ?? null ) === $wanted[ $entry['id'] ] ) ) {
                            $observed[ $entry['id'] ] = $entry;
                        }
                    }
                }
                $kept = array();
                foreach ( $entries as $entry ) {
                    if ( $pixel_id !== $entry['pixel_id'] || ( $observed[ $entry['id'] ] ?? null ) !== $entry ) {
                        $kept[] = $entry;
                    }
                }
                return array( $kept, true );
            }
        );
    }

    /**
     * Identifies the stored queue: the value changes only when clear()
     * removes the queue, for example on a disconnect.
     *
     * @return int|null The option's row ID, 0 when there is no queue, or null
     *                  when the database could not be read.
     */
    public function generation(): ?int {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Need a fresh value.
        $id = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", self::QUEUE_KEY ) );
        if ( $wpdb->last_error ) {
            return null;
        }
        return null === $id ? 0 : (int) $id;
    }

    /**
     * Checks for live rows of any destination, pruning expired rows on the
     * way like read().
     *
     * @return bool|null Null when the database could not be read, or expired
     *                   rows could not be removed.
     */
    public function pending(): ?bool {
        $pending = $this->mutate(
            self::QUEUE_KEY,
            static function ( array $entries ) {
                return array( $entries, array() !== $entries );
            }
        );
        if ( null !== $pending ) {
            return $pending;
        }
        $snapshot = $this->snapshot( self::QUEUE_KEY );
        if ( false === $snapshot ) {
            return null;
        }
        if ( null === $snapshot ) {
            return false;
        }
        $entries = $this->decode_entries( $snapshot->option_value ) ?? array();
        if ( array() !== $this->live_entries( $entries, time(), self::QUEUE_KEY ) ) {
            return true;
        }
        // Only expired rows, which couldn't be removed: not done yet.
        return array() === $entries ? false : null;
    }

    /**
     * Fingerprints the stored values of the given options, read from the
     * database rather than this request's cache, so a change made by
     * another request is seen at once.
     *
     * @param string[] $names Option names.
     * @return string|null Null when the database could not be read.
     */
    public function fingerprint( array $names ): ?string {
        global $wpdb;
        $names = array_values( array_filter( $names, 'is_string' ) );
        if ( ! $names ) {
            return '';
        }
        $list = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Fresh read; $list holds only placeholders.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ($list) ORDER BY option_name", $names ), ARRAY_A );
        if ( $wpdb->last_error || ! is_array( $rows ) ) {
            return null;
        }
        $data = '';
        foreach ( $rows as $row ) {
            $data .= strlen( $row['option_name'] ) . ':' . $row['option_name'] . strlen( $row['option_value'] ) . ':' . $row['option_value'];
        }
        return md5( $data );
    }

    /**
     * Removes all buffered payloads for this site. Do not revoke a worker's
     * lease: doing so could let a second worker overlap a live one.
     */
    public function clear(): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table name.
        $sql = $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::QUEUE_KEY );
        if ( $this->execute( $sql ) > 0 ) {
            $this->invalidate( self::QUEUE_KEY, true );
        }
    }

    /**
     * Attempts to lease the destination to one worker for up to 60 seconds.
     *
     * @param string|int $pixel_id Destination Pixel ID.
     * @return string|null The lease token, or null if not acquired.
     */
    public function acquire( $pixel_id ): ?string {
        $pixel_id = $this->identifier( $pixel_id, 128 );
        if ( null === $pixel_id ) {
            return null;
        }

        return $this->mutate(
            self::LEASE_KEY,
            static function ( array $entries, int $now ) use ( $pixel_id ) {
                foreach ( $entries as $entry ) {
                    if ( $pixel_id === $entry['pixel_id'] ) {
                        return array( $entries, null );
                    }
                }
                if ( count( $entries ) >= self::MAX_LEASES ) {
                    return array( $entries, null );
                }
                $token     = bin2hex( random_bytes( 16 ) );
                $entries[] = array(
                    'pixel_id'   => $pixel_id,
                    'token'      => $token,
                    'expires_at' => $now + self::LEASE_TTL,
                );
                return array( $entries, $token );
            }
        );
    }

    /**
     * Releases only the caller's lease, never a successor's lease.
     *
     * @param string|int $pixel_id Destination Pixel ID.
     * @param string     $token    Token returned by acquire().
     */
    public function release( $pixel_id, $token ): void {
        $pixel_id = $this->identifier( $pixel_id, 128 );
        if ( null === $pixel_id || ! is_string( $token ) || '' === $token ) {
            return;
        }

        $this->mutate(
            self::LEASE_KEY,
            static function ( array $entries ) use ( $pixel_id, $token ) {
                $kept = array();
                foreach ( $entries as $entry ) {
                    if ( $pixel_id !== $entry['pixel_id'] || $token !== $entry['token'] ) {
                        $kept[] = $entry;
                    }
                }
                return array( $kept, null );
            }
        );
    }

    /**
     * Canonicalizes a supplied identifier without generating or changing it.
     *
     * @param mixed $id    Candidate identifier.
     * @param int   $limit Byte limit.
     * @return string|null
     */
    private function identifier( $id, int $limit ): ?string {
        if ( ! is_string( $id ) && ! is_int( $id ) ) {
            return null;
        }
        $id = (string) $id;
        return strlen( $id ) <= $limit && '' !== trim( $id ) ? $id : null;
    }

    /**
     * Checks the public row envelope before admitting or acknowledging an ID.
     *
     * @param mixed $row Proposed row.
     * @return string|null
     */
    private function input_id( $row ): ?string {
        if ( ! is_array( $row ) || ! isset( $row['id'], $row['payload'] ) || ! is_array( $row['payload'] ) ) {
            return null;
        }
        return $this->identifier( $row['id'], 255 );
    }

    /**
     * Reads a row's or entry's priority; anything unknown counts as low.
     *
     * @param array $row Proposed row or stored entry.
     * @return int
     */
    private static function priority( array $row ): int {
        $priority = $row['priority'] ?? self::PRIORITY_LOW;
        return is_int( $priority ) && $priority >= self::PRIORITY_LOW && $priority <= self::PRIORITY_HIGH
            ? $priority
            : self::PRIORITY_LOW;
    }

    /**
     * Orders one destination's entries for sending: highest priority first,
     * then insertion order.
     *
     * @param array  $entries  Live entries in insertion order.
     * @param string $pixel_id Destination Pixel ID.
     * @return array[] Rows with id, payload and revision keys.
     */
    private static function ranked( array $entries, string $pixel_id ): array {
        $ranked = array();
        foreach ( $entries as $index => $entry ) {
            if ( $pixel_id === $entry['pixel_id'] ) {
                $ranked[] = array( self::priority( $entry ), $index );
            }
        }
        // The index breaks ties so the sort doesn't depend on usort() being
        // stable (PHP 7.4).
        usort(
            $ranked,
            static function ( $a, $b ) {
                return $a[0] === $b[0] ? $a[1] <=> $b[1] : $b[0] <=> $a[0];
            }
        );
        $rows = array();
        foreach ( array_slice( $ranked, 0, self::READ_LIMIT ) as $rank ) {
            $rows[] = array(
                'id'       => $entries[ $rank[1] ]['id'],
                'payload'  => $entries[ $rank[1] ]['payload'],
                'revision' => is_string( $entries[ $rank[1] ]['revision'] ?? null ) ? $entries[ $rank[1] ]['revision'] : '',
            );
        }
        return $rows;
    }

    /**
     * Plans which entries to evict so a new entry fits.
     *
     * @param array  $entries  Live entries in insertion order.
     * @param int    $bytes    Encoded size of the queue option.
     * @param string $pixel_id Destination of the new entry.
     * @param int    $priority Priority of the new entry.
     * @param int    $size     Encoded size of the new entry.
     * @return int[]|null Indexes to evict (possibly none), or null if it can't fit.
     */
    private function room_for( array $entries, int $bytes, string $pixel_id, int $priority, int $size ): ?array {
        $count = count( $entries );
        if ( $this->fits( $count, $bytes, $size ) ) {
            return array();
        }
        if ( self::PRIORITY_LOW === $priority ) {
            return null;
        }
        $candidates = array();
        foreach ( $entries as $index => $entry ) {
            $rank = self::priority( $entry );
            if ( $pixel_id === $entry['pixel_id'] && $rank <= $priority ) {
                $candidates[] = array( $rank, $index );
            }
        }
        // Lowest priority first, then oldest.
        usort(
            $candidates,
            static function ( $a, $b ) {
                return $a[0] === $b[0] ? $a[1] <=> $b[1] : $a[0] <=> $b[0];
            }
        );
        $evict = array();
        foreach ( $candidates as $candidate ) {
            $bytes -= self::entry_bytes( $entries[ $candidate[1] ] ) + ( $count > 1 ? 1 : 0 );
            --$count;
            $evict[] = $candidate[1];
            if ( $this->fits( $count, $bytes, $size ) ) {
                return $evict;
            }
        }
        return null;
    }

    /**
     * Checks the row and byte limits for one more entry.
     *
     * @param int $count Current number of entries.
     * @param int $bytes Encoded size of the queue option.
     * @param int $size  Encoded size of the new entry.
     * @return bool
     */
    private function fits( int $count, int $bytes, int $size ): bool {
        return $count < self::MAX_ROWS && $bytes + $size + ( $count > 0 ? 1 : 0 ) <= self::MAX_BYTES;
    }

    /**
     * Encoded size of a stored entry, as it appears inside the queue option.
     *
     * @param array $entry Stored entry.
     * @return int
     */
    private static function entry_bytes( array $entry ): int {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Must match the CAS representation byte for byte.
        $json = json_encode( $entry, self::JSON_FLAGS, 63 );
        return false === $json ? 0 : strlen( $json );
    }

    /**
     * Indexes the live event IDs for one destination.
     *
     * @param array  $entries Live queue entries.
     * @param string $pixel_id Destination Pixel ID.
     * @return array
     */
    private function destination_ids( array $entries, string $pixel_id ): array {
        $existing = array();
        foreach ( $entries as $entry ) {
            if ( $pixel_id === $entry['pixel_id'] ) {
                $existing[ $entry['id'] ] = true;
            }
        }
        return $existing;
    }

    /**
     * Encodes a snapshot with a stamp so a value cannot cycle back to an
     * earlier byte sequence and allow a stale compare-and-swap to succeed.
     *
     * @param array  $entries Queue or lease entries.
     * @param string $stamp   Snapshot revision.
     * @return string|false
     */
    private function encode( array $entries, string $stamp ) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve the exact CAS representation.
        return json_encode(
            array(
                'stamp'   => $stamp,
                'entries' => $entries,
            ),
            self::JSON_FLAGS,
            64
        );
    }

    /**
     * Drops invalid/expired entries without trusting the stored JSON shape.
     *
     * @param array  $entries Stored entries.
     * @param int    $now     Current Unix time.
     * @param string $key     Option being read.
     * @return array
     */
    private function live_entries( array $entries, int $now, string $key ): array {
        $live = array();
        foreach ( $entries as $entry ) {
            if ( ! is_array( $entry ) || ! isset( $entry['pixel_id'], $entry['expires_at'] ) ||
                ! is_string( $entry['pixel_id'] ) || ! is_int( $entry['expires_at'] ) || $entry['expires_at'] <= $now ) {
                continue;
            }
            if ( self::QUEUE_KEY === $key ) {
                if ( ! isset( $entry['id'], $entry['payload'] ) || ! is_string( $entry['id'] ) || ! is_array( $entry['payload'] ) ) {
                    continue;
                }
            } elseif ( ! isset( $entry['token'] ) || ! is_string( $entry['token'] ) ) {
                continue;
            }
            $live[] = $entry;
        }
        return $live;
    }

    /**
     * Decodes the stored list, or null for an invalid option.
     *
     * @param string $value Raw option value.
     * @return array|null
     */
    private function decode_entries( string $value ): ?array {
        $state = json_decode( $value, true, 64 );
        return isset( $state['entries'] ) && is_array( $state['entries'] ) ? $state['entries'] : null;
    }

    /**
     * Reads SQL directly, bypassing WordPress' cached option hits and misses.
     *
     * @param string $key Option name.
     * @return object|null|false Row, missing row, or database error.
     */
    private function snapshot( string $key ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Need a fresh snapshot.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT option_id, option_value, autoload FROM {$wpdb->options} WHERE option_name = %s",
                $key
            )
        );
        return $wpdb->last_error ? false : $row;
    }

    /**
     * Reapplies a change to fresh SQL snapshots until it wins or gives up.
     * The callback receives only live entries and returns [entries, result].
     *
     * @param string   $key    Non-autoloaded site option name.
     * @param callable $change Callback applied on each attempt.
     * @return mixed Callback result on success; null on failed storage.
     */
    private function mutate( string $key, callable $change ) {
        global $wpdb;
        $option_id = null;
        for ( $attempt = 0; $attempt < self::WRITE_ATTEMPTS; ++$attempt ) {
            $row = $this->snapshot( $key );
            if ( false === $row ) {
                return null;
            }
            $current_id = null === $row ? null : (int) $row->option_id;
            if ( null !== $option_id && $option_id !== $current_id ) {
                // clear() removed this generation. Do not reapply a stale write.
                return null;
            }
            $option_id                = $current_id;
            $entries                  = null === $row ? array() : $this->decode_entries( $row->option_value );
            $now                      = time();
            list( $updated, $result ) = $change( $this->live_entries( $entries ?? array(), $now, $key ), $now );
            if ( $updated === $entries ) {
                return $result;
            }

            if ( null === $row ) {
                // Initialize without replacing a concurrent insert. A no-op
                // upsert can report a nonzero count, so always re-read it.
                $sql = $wpdb->prepare(
                    "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
                    VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_id = option_id",
                    $key,
                    $this->encode( array(), str_repeat( '0', 32 ) )
                );
                if ( false === $this->execute( $sql ) ) {
                    return null;
                }
                $this->invalidate( $key, false );
                continue;
            }

            $value = $this->encode( $updated, bin2hex( random_bytes( 16 ) ) );
            if ( false === $value || strlen( $value ) > self::MAX_BYTES ) {
                return null;
            }
            $sql     = $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no'
                WHERE option_name = %s AND option_id = %d
                AND CAST(option_value AS BINARY) = %s AND autoload = %s",
                $value,
                $key,
                $option_id,
                $row->option_value,
                $row->autoload
            );
            $written = $this->execute( $sql );
            if ( false === $written ) {
                return null;
            }
            if ( $written > 0 ) {
                $this->invalidate( $key, ! in_array( $row->autoload, array( 'no', 'off', 'auto-off' ), true ) );
                return $result;
            }
        }
        return null;
    }

    /**
     * Executes prepared SQL without printing/logging event payloads on error.
     *
     * @param string $sql SQL prepared with wpdb::prepare().
     * @return int|bool
     */
    private function execute( string $sql ) {
        global $wpdb;
        $previous = $wpdb->suppress_errors( true );
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared CAS or DELETE above.
            return $wpdb->query( $sql );
        } finally {
            $wpdb->suppress_errors( $previous );
        }
    }

    /**
     * Deletes cached snapshots and cached misses, without re-caching a value
     * that may already have been superseded by another request.
     *
     * @param string $key          Option name.
     * @param bool   $is_autoloaded Whether the previous row may be autoloaded.
     */
    private function invalidate( string $key, bool $is_autoloaded ): void {
        \wp_cache_delete( $key, 'options' );
        \wp_cache_delete( 'notoptions', 'options' );
        if ( $is_autoloaded ) {
            \wp_cache_delete( 'alloptions', 'options' );
        }
    }
}
