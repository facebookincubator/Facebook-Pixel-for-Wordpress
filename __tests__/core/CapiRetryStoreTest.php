<?php
/**
 * Tests for the CAPI retry option store.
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
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

namespace FacebookPixelPlugin\Tests\Core;

use FacebookPixelPlugin\Core\CapiRetryStore;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CapiRetryStoreTest extends TestCase {
    private const QUEUE = 'facebook_pixel_capi_retry_queue';
    private const LEASES = 'facebook_pixel_capi_retry_leases';
    private const PIXEL = '12345';
    private const OTHER_PIXEL = '67890';

    private $db;
    private $store;
    private $cache_deletes = array();

    protected function setUp(): void {
        \WP_Mock::setUp();
        $this->db = new CapiRetryStoreTestDatabase( array( self::QUEUE, self::LEASES ) );
        $GLOBALS['wpdb'] = $this->db;
        $this->store = new CapiRetryStore();
        \WP_Mock::userFunction(
            'wp_cache_delete',
            array(
                'return' => function ( $key, $group ) {
                    $this->cache_deletes[] = array( $key, $group );
                    return true;
                },
            )
        );
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'] );
        \WP_Mock::tearDown();
    }

    public function testOnlyValidPersistedIdsAreReportedAndDuplicatesKeepOriginalPayload(): void {
        $first = self::row( 'stable-001', "original '%s' \\" );
        $integer = self::row( 42 );
        $this->assertSame(
            array( 'stable-001', '42' ),
            $this->store->add(
                self::PIXEL,
                array(
                    $first,
                    $integer,
                    self::row( 'stable-001', 'duplicate in same batch' ),
                    self::row( '' ),
                    self::row( false ),
                    self::row( array() ),
                    self::row( 'bad-utf8', "\xFF" ),
                    array( 'id' => 'bad-payload', 'payload' => 'not an array' ),
                    array( 'payload' => array() ),
                )
            )
        );
        $this->assertSame(
            array( 'stable-001', '42' ),
            $this->store->add( self::PIXEL, array( self::row( 'stable-001', 'replacement' ), self::row( '42', 'replacement' ) ) )
        );
        $integer['id'] = '42';
        $this->assertSame( array( $first, $integer ), $this->store->read( self::PIXEL ) );
        $this->assertSame( 'no', $this->db->current( self::QUEUE )['autoload'] );
        $this->assertContains( array( self::QUEUE, 'options' ), $this->cache_deletes );
        $this->assertContains( array( 'notoptions', 'options' ), $this->cache_deletes );
    }

    public function testFailedInsertAndUpdateDoNotAcknowledgeUnstoredIds(): void {
        $fail = function () {
            $this->db->last_error = 'Simulated database write failure';
        };
        $this->db->before_write( 'INSERT', self::QUEUE, $fail );
        $this->assertSame( array(), $this->store->add( self::PIXEL, array( self::row( 'missing' ) ) ) );
        $this->assertSame( array(), $this->store->read( self::PIXEL ) );

        $existing = self::row( 'existing' );
        $this->assertSame( array( 'existing' ), $this->store->add( self::PIXEL, array( $existing ) ) );
        $this->db->before_write( 'UPDATE', self::QUEUE, $fail );
        $this->assertSame(
            array( 'existing' ),
            $this->store->add( self::PIXEL, array( self::row( 'also-missing' ), $existing ) )
        );
        $this->assertSame( array( $existing ), $this->store->read( self::PIXEL ) );
    }

    public function testReadReturnsOnlyThirtyRowsInFifoOrderAndDeleteIsDestinationScoped(): void {
        $rows = self::rows( 1, 35 );
        $other = self::row( 'event-1', 'other destination' );
        $this->store->add( self::OTHER_PIXEL, array( $other ) );
        $this->store->add( self::PIXEL, $rows );
        $this->assertSame( array_slice( $rows, 0, 30 ), $this->store->read( self::PIXEL ) );
        $this->store->delete( self::PIXEL, array_column( array_slice( $rows, 0, 30 ), 'id' ) );
        $this->assertSame( array_slice( $rows, 30 ), $this->store->read( self::PIXEL ) );
        $this->assertSame( array( $other ), $this->store->read( self::OTHER_PIXEL ) );
    }

    public function testTotalRowLimitAppliesAcrossDestinations(): void {
        $first = self::rows( 1, 499 );
        $last = self::rows( 500, 3 );
        $this->assertSame( array_column( $first, 'id' ), $this->store->add( self::PIXEL, $first ) );
        $accepted = $this->store->add( self::OTHER_PIXEL, $last );
        $this->assertSame( array( 'event-500' ), $accepted );
        $this->assertSame(
            array_merge( array_column( $first, 'id' ), $accepted ),
            array_column( $this->entries( self::QUEUE ), 'id' )
        );
        $this->assertSame( $accepted, array_column( $this->store->read( self::OTHER_PIXEL ), 'id' ) );
    }

    public function testRejectsOversizeRowsAndEnforcesEncodedQueueByteLimit(): void {
        $too_big = self::row( 'oversize', str_repeat( 'x', 32 * 1024 + 1 ) );
        $this->assertSame( array(), $this->store->add( self::PIXEL, array( $too_big ) ) );
        $this->assertSame( array(), $this->store->read( self::PIXEL ) );

        $rows = self::rows( 1, 20, str_repeat( 'x', 16 * 1024 ) );
        $accepted = $this->store->add( self::PIXEL, $rows );
        $this->assertNotEmpty( $accepted );
        $this->assertLessThan( count( $rows ), count( $accepted ) );
        $this->assertLessThanOrEqual( 256 * 1024, strlen( $this->db->current( self::QUEUE )['option_value'] ) );
        $this->assertSame( $accepted, array_column( $this->store->read( self::PIXEL ), 'id' ) );
    }

    public function testReadPrunesExpiredRowsAcrossDestinations(): void {
        $before = time();
        $live = self::row( 'live' );
        $this->store->add( self::PIXEL, array( self::row( 'expired' ), $live ) );
        $this->store->add( self::OTHER_PIXEL, array( self::row( 'expired' ) ) );
        foreach ( $this->entries( self::QUEUE ) as $entry ) {
            $this->assertGreaterThanOrEqual( $before + 3600, $entry['expires_at'] );
            $this->assertLessThanOrEqual( time() + 3600, $entry['expires_at'] );
        }
        $this->expire( self::QUEUE, 'id', 'expired' );

        $this->assertSame( array( $live ), $this->store->read( self::PIXEL ) );
        // Inspect the persisted state before reading the other destination.
        $this->assertSame( array( 'live' ), array_column( $this->entries( self::QUEUE ), 'id' ) );
        $this->assertSame( array(), $this->store->read( self::OTHER_PIXEL ) );
    }

    public function testConcurrentFirstInsertDoesNotLoseRowsWhenNoopReportsOneAffectedRow(): void {
        $winner = self::row( 'winner' );
        $ours = self::row( 'ours' );
        $this->db->duplicate_insert_result = 1; // MySQL CLIENT_FOUND_ROWS behavior.
        $this->db->before_write(
            'INSERT', self::QUEUE, function () use ( $winner ) {
                $this->assertSame( array( 'winner' ), ( new CapiRetryStore() )->add( self::PIXEL, array( $winner ) ) );
            }
        );
        $this->assertSame( array( 'ours' ), $this->store->add( self::PIXEL, array( $ours ) ) );
        $this->assertSame( array( $winner, $ours ), $this->store->read( self::PIXEL ) );
    }

    public function testConflictingAddAndDeleteReapplyTheirChangesToFreshSnapshots(): void {
        $removed = self::row( 'removed' );
        $winner = self::row( 'winner' );
        $ours = self::row( 'ours' );
        $this->store->add( self::PIXEL, array( $removed ) );
        $this->db->before_write(
            'UPDATE', self::QUEUE, static function () use ( $winner ) {
                ( new CapiRetryStore() )->add( self::PIXEL, array( $winner ) );
            }
        );
        $this->assertSame( array( 'ours' ), $this->store->add( self::PIXEL, array( $ours ) ) );
        $this->assertSame( array( $removed, $winner, $ours ), $this->store->read( self::PIXEL ) );

        $late = self::row( 'late' );
        $this->db->before_write(
            'UPDATE', self::QUEUE, static function () use ( $late ) {
                ( new CapiRetryStore() )->add( self::PIXEL, array( $late ) );
            }
        );
        $this->store->delete( self::PIXEL, array( 'removed' ) );
        $this->assertSame( array( $winner, $ours, $late ), $this->store->read( self::PIXEL ) );
        $this->assertSame( 2, $this->db->cas_misses );
    }

    public function testStaleAddDoesNotRepopulateQueueAfterClearAndRecreate(): void {
        $this->store->add( self::PIXEL, array( self::row( 'old' ) ) );
        $new = self::row( 'new' );
        $this->db->before_write(
            'UPDATE', self::QUEUE, static function () use ( $new ) {
                $other = new CapiRetryStore();
                $other->clear();
                $other->add( self::OTHER_PIXEL, array( $new ) );
            }
        );
        $this->assertSame( array(), $this->store->add( self::PIXEL, array( self::row( 'stale' ) ) ) );
        $this->assertSame( array(), $this->store->read( self::PIXEL ) );
        $this->assertSame( array( $new ), $this->store->read( self::OTHER_PIXEL ) );
        $this->assertSame( 1, $this->db->cas_misses );
    }

    public function testConflictingDeleteDoesNotRemoveRequeuedVersionOfSameId(): void {
        $row = self::row( 'requeued' );
        $this->store->add( self::PIXEL, array( $row ) );
        $this->db->before_write(
            'UPDATE', self::QUEUE, static function () use ( $row ) {
                $other = new CapiRetryStore();
                $other->delete( self::PIXEL, array( 'requeued' ) );
                $other->add( self::PIXEL, array( $row ) );
            }
        );
        $this->store->delete( self::PIXEL, array( 'requeued' ) );
        $this->assertSame( array( $row ), $this->store->read( self::PIXEL ) );
        $this->assertSame( 1, $this->db->cas_misses );
    }

    public function testLeaseIsExclusiveExpiresAndStaleReleaseCannotUnlockReplacement(): void {
        $before = time();
        $token = $this->store->acquire( self::PIXEL );
        $this->assertIsString( $token );
        $this->assertNotSame( '', $token );
        $this->assertNull( ( new CapiRetryStore() )->acquire( self::PIXEL ) );
        $other = $this->store->acquire( self::OTHER_PIXEL );
        $this->assertIsString( $other );
        $this->assertNotSame( $token, $other );
        foreach ( $this->entries( self::LEASES ) as $lease ) {
            $this->assertGreaterThanOrEqual( $before + 60, $lease['expires_at'] );
            $this->assertLessThanOrEqual( time() + 60, $lease['expires_at'] );
        }

        $replacement = null;
        $this->db->before_write(
            'UPDATE', self::LEASES, function () use ( $token, &$replacement ) {
                $this->expire( self::LEASES, 'token', $token );
                $replacement = ( new CapiRetryStore() )->acquire( self::PIXEL );
            }
        );
        $this->store->release( self::PIXEL, $token );
        $this->assertIsString( $replacement );
        $this->assertNotSame( $token, $replacement );
        $this->assertNull( $this->store->acquire( self::PIXEL ) );
        $this->assertNull( $this->store->acquire( self::OTHER_PIXEL ) );
        $this->assertSame( 1, $this->db->cas_misses );
        $this->store->release( self::PIXEL, $replacement );
        $this->assertIsString( $this->store->acquire( self::PIXEL ) );
    }

    public function testClearPurgesAllDestinationsOnCurrentSiteButDoesNotRevokeLeases(): void {
        $row = self::row( 'same-id' );
        $token = $this->store->acquire( self::PIXEL );
        $this->assertIsString( $token );
        $this->store->add( self::PIXEL, array( $row ) );
        $this->store->add( self::OTHER_PIXEL, array( $row ) );

        $this->db->options = 'wp_2_options';
        $this->assertSame( array(), $this->store->read( self::PIXEL ) );
        $this->assertIsString( $this->store->acquire( self::PIXEL ) );
        $this->store->add( self::PIXEL, array( $row ) );

        $this->db->options = 'wp_options';
        $this->cache_deletes = array();
        $this->store->clear();
        $this->assertNull( $this->db->current( self::QUEUE ) );
        $this->assertSame( array(), $this->store->read( self::PIXEL ) );
        $this->assertSame( array(), $this->store->read( self::OTHER_PIXEL ) );
        $this->assertNull( $this->store->acquire( self::PIXEL ) );
        foreach ( array( self::QUEUE, 'notoptions', 'alloptions' ) as $key ) {
            $this->assertContains( array( $key, 'options' ), $this->cache_deletes );
        }
        $this->assertNotContains( array( self::LEASES, 'options' ), $this->cache_deletes );

        $this->db->options = 'wp_2_options';
        $this->assertSame( array( $row ), $this->store->read( self::PIXEL ) );
        $this->assertNull( $this->store->acquire( self::PIXEL ) );
    }

    public function testWriteDisablesLegacyAutoloadAndInvalidatesAlloptions(): void {
        $this->store->add( self::PIXEL, array( self::row( 'first' ) ) );
        $row = $this->db->current( self::QUEUE );
        $row['autoload'] = 'yes';
        $this->db->replace( self::QUEUE, $row );
        $this->cache_deletes = array();
        $this->assertSame( array( 'second' ), $this->store->add( self::PIXEL, array( self::row( 'second' ) ) ) );
        $this->assertSame( 'no', $this->db->current( self::QUEUE )['autoload'] );
        $this->assertContains( array( 'alloptions', 'options' ), $this->cache_deletes );
    }

    private static function row( $id, string $value = 'value' ): array {
        return array( 'id' => $id, 'payload' => array( 'event_name' => 'Purchase', 'value' => $value ) );
    }

    private static function rows( int $start, int $count, string $value = 'value' ): array {
        $rows = array();
        for ( $i = $start; $i < $start + $count; ++$i ) {
            $rows[] = self::row( 'event-' . $i, $value );
        }
        return $rows;
    }

    private function entries( string $key ): array {
        return json_decode( $this->db->current( $key )['option_value'], true, 512, JSON_THROW_ON_ERROR )['entries'];
    }

    private function expire( string $key, string $field, string $value ): void {
        $row = $this->db->current( $key );
        $state = json_decode( $row['option_value'], true, 512, JSON_THROW_ON_ERROR );
        foreach ( $state['entries'] as &$entry ) {
            if ( $value === $entry[ $field ] ) {
                $entry['expires_at'] = time() - 1;
            }
        }
        unset( $entry );
        $row['option_value'] = json_encode( $state, JSON_THROW_ON_ERROR );
        $this->db->replace( $key, $row );
    }
}

/**
 * Minimal option-table double. Query handles keep the format and arguments
 * separate so interpolating an option name, value, or CAS predicate fails.
 */
final class CapiRetryStoreTestDatabase {
    public $options = 'wp_options';
    public $last_error = '';
    public $duplicate_insert_result = 0;
    public $cas_misses = 0;

    private $keys;
    private $tables = array();
    private $next_option_id = 1;
    private $prepared = array();
    private $next_handle = 1;
    private $before = array();
    private $errors_suppressed = false;

    public function __construct( array $keys ) {
        $this->keys = $keys;
    }

    public function current( string $key ): ?array {
        return $this->tables[ $this->options ][ $key ] ?? null;
    }

    public function replace( string $key, array $row ): void {
        $this->tables[ $this->options ][ $key ] = $row;
    }

    public function before_write( string $verb, string $key, callable $callback ): void {
        $this->before[ $verb ][ $key ] = $callback;
    }

    public function prepare( string $sql, ...$args ): string {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $handle = 'prepared-' . $this->next_handle++;
        $this->prepared[ $handle ] = array( trim( preg_replace( '/\s+/', ' ', $sql ) ), $args );
        return $handle;
    }

    public function get_row( string $handle, $output = 'OBJECT' ) {
        list( $sql, $args ) = $this->take_prepared( $handle );
        $table = preg_quote( $this->options, '/' );
        Assert::assertMatchesRegularExpression( '/^SELECT option_id, ?option_value, ?autoload FROM `?' . $table . '`? WHERE option_name\s*=\s*%s(?: LIMIT 1)?$/iD', $sql );
        Assert::assertCount( 1, $args );
        Assert::assertContains( $args[0], $this->keys );
        $row = $this->current( $args[0] );
        if ( null === $row || 'ARRAY_A' === $output ) {
            return $row;
        }
        Assert::assertSame( 'OBJECT', $output );
        return (object) $row;
    }

    public function suppress_errors( bool $suppress = true ): bool {
        $previous = $this->errors_suppressed;
        $this->errors_suppressed = $suppress;
        return $previous;
    }

    public function query( string $handle ) {
        list( $sql, $args ) = $this->take_prepared( $handle );
        $table = '`?' . preg_quote( $this->options, '/' ) . '`?';
        $verb = strtoupper( strtok( $sql, ' ' ) );
        $cas_autoload = false;
        switch ( $verb ) {
            case 'INSERT':
                Assert::assertMatchesRegularExpression( "/^INSERT INTO {$table} \(option_name, ?option_value, ?autoload\) VALUES \(%s, ?%s, ?'no'\) ON DUPLICATE KEY UPDATE (option_id|option_name)\s*=\s*\\1$/iD", $sql );
                Assert::assertCount( 2, $args );
                $key = $args[0];
                break;
            case 'UPDATE':
                Assert::assertMatchesRegularExpression( "/^UPDATE {$table} SET option_value\s*=\s*%s, ?autoload\s*=\s*'no' WHERE option_name\s*=\s*%s AND option_id\s*=\s*%d AND CAST\(option_value AS BINARY\)\s*=\s*%s(?: AND autoload\s*=\s*%s)?$/iD", $sql );
                $cas_autoload = 5 === substr_count( $sql, '%' );
                Assert::assertCount( $cas_autoload ? 5 : 4, $args );
                $key = $args[1];
                break;
            default:
                Assert::assertMatchesRegularExpression( "/^DELETE FROM {$table} WHERE option_name\s*=\s*%s$/iD", $sql );
                Assert::assertCount( 1, $args );
                $key = $args[0];
                break;
        }
        Assert::assertContains( $key, $this->keys );
        if ( isset( $this->before[ $verb ][ $key ] ) ) {
            $callback = $this->before[ $verb ][ $key ];
            unset( $this->before[ $verb ][ $key ] );
            $callback();
        }
        if ( '' !== $this->last_error ) {
            return false;
        }
        $row = $this->current( $key );
        if ( 'INSERT' === $verb ) {
            if ( null !== $row ) {
                return $this->duplicate_insert_result;
            }
            $this->replace( $key, array( 'option_id' => (string) $this->next_option_id++, 'option_value' => $args[1], 'autoload' => 'no' ) );
            return 1;
        }
        if ( 'DELETE' === $verb ) {
            unset( $this->tables[ $this->options ][ $key ] );
            return null === $row ? 0 : 1;
        }
        if ( null === $row || (int) $row['option_id'] !== (int) $args[2] || $row['option_value'] !== $args[3] || ( $cas_autoload && $row['autoload'] !== $args[4] ) ) {
            ++$this->cas_misses;
            return 0;
        }
        $changed = $row['option_value'] !== $args[0] || 'no' !== $row['autoload'];
        $row['option_value'] = $args[0];
        $row['autoload'] = 'no';
        $this->replace( $key, $row );
        return $changed ? 1 : 0;
    }

    private function take_prepared( string $handle ): array {
        Assert::assertArrayHasKey( $handle, $this->prepared, 'Expected a parameterized wpdb::prepare() call' );
        $statement = $this->prepared[ $handle ];
        unset( $this->prepared[ $handle ] );
        $this->last_error = '';
        return $statement;
    }
}
