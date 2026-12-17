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
    private const REFUSAL = 'facebook_pixel_capi_retry_refusal_logged';
    private const PIXEL = '12345';
    private const OTHER_PIXEL = '67890';

    private $db;
    private $store;
    private $cache_deletes = array();

    protected function setUp(): void {
        \WP_Mock::setUp();
        $this->db = new CapiRetryStoreTestDatabase( array( self::QUEUE, self::LEASES, self::REFUSAL ) );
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
        $this->assertSame( array( $first, $integer ), $this->read( self::PIXEL ) );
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
        $this->assertSame( array(), $this->read( self::PIXEL ) );

        $existing = self::row( 'existing' );
        $this->assertSame( array( 'existing' ), $this->store->add( self::PIXEL, array( $existing ) ) );
        $this->db->before_write( 'UPDATE', self::QUEUE, $fail );
        $this->assertSame(
            array( 'existing' ),
            $this->store->add( self::PIXEL, array( self::row( 'also-missing' ), $existing ) )
        );
        $this->assertSame( array( $existing ), $this->read( self::PIXEL ) );
    }

    public function testReadReturnsWholeDestinationHighestPriorityFirstAndDeleteIsDestinationScoped(): void {
        $views = self::rows( 1, 35 );
        $carts = array( self::ranked( 'cart-1', CapiRetryStore::PRIORITY_MEDIUM ), self::ranked( 'cart-2', CapiRetryStore::PRIORITY_MEDIUM ) );
        $sales = array( self::ranked( 'sale-1', CapiRetryStore::PRIORITY_HIGH ), self::ranked( 'sale-2', CapiRetryStore::PRIORITY_HIGH ) );
        $other = self::row( 'event-1', 'other destination' );
        $this->store->add( self::OTHER_PIXEL, array( $other ) );
        $this->store->add( self::PIXEL, array_merge( array_slice( $views, 0, 20 ), array( $sales[0] ) ) );
        $this->store->add( self::PIXEL, array_merge( $carts, array_slice( $views, 20 ), array( $sales[1] ) ) );

        $this->assertSame(
            array_merge( array( 'sale-1', 'sale-2', 'cart-1', 'cart-2' ), array_column( $views, 'id' ) ),
            array_column( $this->read( self::PIXEL ), 'id' )
        );
        $this->assertSame( array( 'id', 'payload', 'revision' ), array_keys( $this->store->read( self::PIXEL )[0] ) );
        $this->store->delete( self::PIXEL, array( 'sale-1', 'cart-2', 'event-1' ) );
        $this->assertSame(
            array_merge( array( 'sale-2', 'cart-1' ), array_column( array_slice( $views, 1 ), 'id' ) ),
            array_column( $this->read( self::PIXEL ), 'id' )
        );
        $this->assertSame( array( $other ), $this->read( self::OTHER_PIXEL ) );
    }

    public function testFullQueueEvictsOldestLowerPriorityRowsAndRejectsNewLowPriorityRows(): void {
        $views = self::rows( 1, 500 );
        $this->assertCount( 500, $this->store->add( self::PIXEL, $views ) );

        $this->assertSame( array( 'sale' ), $this->store->add( self::PIXEL, array( self::ranked( 'sale', CapiRetryStore::PRIORITY_HIGH ) ) ) );
        $this->assertSame( array( 'cart' ), $this->store->add( self::PIXEL, array( self::ranked( 'cart', CapiRetryStore::PRIORITY_MEDIUM ) ) ) );
        $ids = array_column( $this->entries( self::QUEUE ), 'id' );
        $this->assertCount( 500, $ids );
        $this->assertNotContains( 'event-1', $ids );
        $this->assertNotContains( 'event-2', $ids );
        $this->assertContains( 'event-3', $ids );

        // A new low-priority row never evicts, so the option isn't rewritten.
        $before = $this->db->current( self::QUEUE );
        $this->assertSame( array(), $this->store->add( self::PIXEL, array( self::row( 'late-view' ) ) ) );
        $this->assertSame( $before, $this->db->current( self::QUEUE ) );
    }

    public function testHighPriorityRowEvictsOlderRowOfItsPriorityOnlyWithinItsDestination(): void {
        $others = array();
        for ( $i = 1; $i <= 499; ++$i ) {
            $others[] = self::ranked( 'other-' . $i, CapiRetryStore::PRIORITY_HIGH );
        }
        $this->store->add( self::OTHER_PIXEL, $others );
        $this->store->add( self::PIXEL, array( self::ranked( 'sale-old', CapiRetryStore::PRIORITY_HIGH ) ) );

        $this->assertSame( array( 'sale-new' ), $this->store->add( self::PIXEL, array( self::ranked( 'sale-new', CapiRetryStore::PRIORITY_HIGH ) ) ) );
        $this->assertSame( array( 'sale-new' ), array_column( $this->read( self::PIXEL ), 'id' ) );
        $this->assertCount( 499, $this->read( self::OTHER_PIXEL ) );

        // With no rows of its own to give up, the destination can't take space.
        $this->store->delete( self::PIXEL, array( 'sale-new' ) );
        $this->store->add( self::OTHER_PIXEL, array( self::ranked( 'other-500', CapiRetryStore::PRIORITY_LOW ) ) );
        $this->assertSame( array(), $this->store->add( self::PIXEL, array( self::ranked( 'sale-x', CapiRetryStore::PRIORITY_HIGH ) ) ) );
        $this->assertCount( 500, $this->read( self::OTHER_PIXEL ) );
    }

    public function testEvictionByBytesKeepsTheOptionUnderItsLimitAndReportsOnlyStoredIds(): void {
        $big   = str_repeat( 'x', 16 * 1024 );
        $views = self::rows( 1, 20, $big );
        $kept  = $this->store->add( self::PIXEL, $views );
        $this->assertLessThan( 20, count( $kept ), 'The byte limit must be reached before the row limit.' );

        // More high-priority rows than fit: lows go first, then the oldest of
        // this same call. Only rows still stored are reported.
        $sales = array();
        for ( $i = 1; $i <= 20; ++$i ) {
            $sales[] = self::ranked( 'sale-' . $i, CapiRetryStore::PRIORITY_HIGH, $big );
        }
        $accepted = $this->store->add( self::PIXEL, $sales );
        $stored   = array_column( $this->read( self::PIXEL ), 'id' );
        $this->assertSame( $stored, $accepted );
        $this->assertSame( array_slice( array_column( $sales, 'id' ), -count( $stored ) ), $stored );
        $this->assertLessThanOrEqual( 256 * 1024, strlen( $this->db->current( self::QUEUE )['option_value'] ) );

        // Every low-priority row was evicted before any high-priority one.
        foreach ( $this->entries( self::QUEUE ) as $entry ) {
            $this->assertSame( CapiRetryStore::PRIORITY_HIGH, $entry['priority'] );
        }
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
        $this->assertSame( $accepted, array_column( $this->read( self::OTHER_PIXEL ), 'id' ) );
    }

    public function testRejectsOversizeRowsAndEnforcesEncodedQueueByteLimit(): void {
        $too_big = self::row( 'oversize', str_repeat( 'x', 32 * 1024 + 1 ) );
        $this->assertSame( array(), $this->store->add( self::PIXEL, array( $too_big ) ) );
        $this->assertSame( array(), $this->read( self::PIXEL ) );

        $rows = self::rows( 1, 20, str_repeat( 'x', 16 * 1024 ) );
        $accepted = $this->store->add( self::PIXEL, $rows );
        $this->assertNotEmpty( $accepted );
        $this->assertLessThan( count( $rows ), count( $accepted ) );
        $this->assertLessThanOrEqual( 256 * 1024, strlen( $this->db->current( self::QUEUE )['option_value'] ) );
        $this->assertSame( $accepted, array_column( $this->read( self::PIXEL ), 'id' ) );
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

        $this->assertSame( array( $live ), $this->read( self::PIXEL ) );
        // Inspect the persisted state before reading the other destination.
        $this->assertSame( array( 'live' ), array_column( $this->entries( self::QUEUE ), 'id' ) );
        $this->assertSame( array(), $this->read( self::OTHER_PIXEL ) );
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
        $this->assertSame( array( $winner, $ours ), $this->read( self::PIXEL ) );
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
        $this->assertSame( array( $removed, $winner, $ours ), $this->read( self::PIXEL ) );

        $late = self::row( 'late' );
        $this->db->before_write(
            'UPDATE', self::QUEUE, static function () use ( $late ) {
                ( new CapiRetryStore() )->add( self::PIXEL, array( $late ) );
            }
        );
        $this->store->delete( self::PIXEL, array( 'removed' ) );
        $this->assertSame( array( $winner, $ours, $late ), $this->read( self::PIXEL ) );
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
        $this->assertSame( array(), $this->read( self::PIXEL ) );
        $this->assertSame( array( $new ), $this->read( self::OTHER_PIXEL ) );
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
        $this->assertSame( array( $row ), $this->read( self::PIXEL ) );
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
        $this->assertSame( array(), $this->read( self::PIXEL ) );
        $this->assertIsString( $this->store->acquire( self::PIXEL ) );
        $this->store->add( self::PIXEL, array( $row ) );

        $this->db->options = 'wp_options';
        $this->cache_deletes = array();
        $this->store->clear();
        $this->assertNull( $this->db->current( self::QUEUE ) );
        $this->assertSame( array(), $this->read( self::PIXEL ) );
        $this->assertSame( array(), $this->read( self::OTHER_PIXEL ) );
        $this->assertNull( $this->store->acquire( self::PIXEL ) );
        foreach ( array( self::QUEUE, 'notoptions', 'alloptions' ) as $key ) {
            $this->assertContains( array( $key, 'options' ), $this->cache_deletes );
        }
        $this->assertNotContains( array( self::LEASES, 'options' ), $this->cache_deletes );

        $this->db->options = 'wp_2_options';
        $this->assertSame( array( $row ), $this->read( self::PIXEL ) );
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

    public function testReadReportsADatabaseFailureInsteadOfAnEmptyQueue(): void {
        $this->store->add( self::PIXEL, array( self::row( 'waiting' ) ) );
        // Both the read and its fallback snapshot fail.
        $this->db->failing_selects = 2;
        $this->assertNull( $this->read( self::PIXEL ) );
        $this->assertSame( array( 'waiting' ), array_column( $this->read( self::PIXEL ), 'id' ) );
        // A destination with no rows is still an empty array, not a failure.
        $this->assertSame( array(), $this->read( self::OTHER_PIXEL ) );
    }

    public function testReadStillReturnsLiveRowsWhenPruningExpiredRowsFails(): void {
        $live = self::row( 'live' );
        $this->store->add( self::PIXEL, array( self::row( 'expired' ), $live ) );
        $this->expire( self::QUEUE, 'id', 'expired' );
        $this->db->before_write(
            'UPDATE', self::QUEUE, function () {
                $this->db->last_error = 'Simulated database write failure';
            }
        );

        $this->assertSame( array( $live ), $this->read( self::PIXEL ) );
        $this->assertSame( array( 'expired', 'live' ), array_column( $this->entries( self::QUEUE ), 'id' ) );
    }

    public function testOnlyOneConcurrentCallerClaimsTheRefusalLog(): void {
        // Another request inserts the option between our read and our insert.
        $this->db->before_write(
            'INSERT', self::REFUSAL, function () {
                $this->assertTrue( ( new CapiRetryStore() )->claim_refusal_log( 86400 ) );
            }
        );
        $this->assertFalse( $this->store->claim_refusal_log( 86400 ) );
        $row = $this->db->current( self::REFUSAL );
        $this->assertSame( 'yes', $row['autoload'] );
        $this->assertEqualsWithDelta( time(), (int) $row['option_value'], 1 );
        $this->assertFalse( $this->store->claim_refusal_log( 86400 ), 'A recent claim must hold.' );
        $this->assertContains( array( 'alloptions', 'options' ), $this->cache_deletes );
    }

    public function testExpiredRefusalLogClaimIsRetakenByOnlyOneCaller(): void {
        $this->assertTrue( $this->store->claim_refusal_log( 86400 ) );
        $row                 = $this->db->current( self::REFUSAL );
        $row['option_value'] = (string) ( time() - 86401 );
        $this->db->replace( self::REFUSAL, $row );

        $this->db->before_write(
            'UPDATE', self::REFUSAL, function () {
                $this->assertTrue( ( new CapiRetryStore() )->claim_refusal_log( 86400 ) );
            }
        );
        $this->assertFalse( $this->store->claim_refusal_log( 86400 ) );
        $this->assertEqualsWithDelta( time(), (int) $this->db->current( self::REFUSAL )['option_value'], 1 );
    }

    public function testRefusalLogIsNotClaimedWhenTheDatabaseFails(): void {
        $this->db->failing_selects = 1;
        $this->assertFalse( $this->store->claim_refusal_log( 86400 ) );
        $this->db->before_write(
            'INSERT', self::REFUSAL, function () {
                $this->db->last_error = 'Simulated database write failure';
            }
        );
        $this->assertFalse( $this->store->claim_refusal_log( 86400 ) );
        $this->assertNull( $this->db->current( self::REFUSAL ) );
    }

    public function testDeleteRemovesOnlyTheRevisionThatWasRead(): void {
        $this->store->add( self::PIXEL, array( self::row( 'requeued', 'original' ), self::row( 'other' ) ) );
        $read = array_column( $this->store->read( self::PIXEL ), 'revision', 'id' );
        // The row is evicted and queued again, with a new revision, before
        // the worker's delete for the version it read.
        $this->store->delete( self::PIXEL, array( 'requeued' ) );
        $corrected = self::row( 'requeued', 'corrected' );
        $this->store->add( self::PIXEL, array( $corrected ) );

        $this->assertTrue( $this->store->delete( self::PIXEL, array( 'requeued', 'other' ), $read ) );
        $this->assertSame( array( $corrected ), $this->read( self::PIXEL ) );
        // Without a revision any version is removed, as before.
        $this->assertTrue( $this->store->delete( self::PIXEL, array( 'requeued' ) ) );
        $this->assertSame( array(), $this->read( self::PIXEL ) );
    }

    public function testDeleteReportsAFailedWrite(): void {
        $this->store->add( self::PIXEL, array( self::row( 'kept' ) ) );
        $this->db->before_write(
            'UPDATE', self::QUEUE, function () {
                $this->db->last_error = 'Simulated database write failure';
            }
        );
        $this->assertFalse( $this->store->delete( self::PIXEL, array( 'kept' ) ) );
        $this->assertSame( array( 'kept' ), array_column( $this->read( self::PIXEL ), 'id' ) );
        $this->assertTrue( $this->store->delete( self::PIXEL, array( 'absent' ) ), 'Nothing to delete is not a failure.' );
    }

    public function testGenerationChangesOnlyWhenTheQueueIsCleared(): void {
        $this->assertSame( 0, $this->store->generation() );
        $this->store->add( self::PIXEL, array( self::row( 'first' ) ) );
        $generation = $this->store->generation();
        $this->assertGreaterThan( 0, $generation );
        $this->store->add( self::PIXEL, array( self::row( 'second' ) ) );
        $this->store->delete( self::PIXEL, array( 'first', 'second' ) );
        $this->assertSame( $generation, $this->store->generation() );

        $this->store->clear();
        $this->assertSame( 0, $this->store->generation() );
        $this->store->add( self::PIXEL, array( self::row( 'third' ) ) );
        $this->assertNotSame( $generation, $this->store->generation() );
        $this->db->failing_selects = 1;
        $this->assertNull( $this->store->generation() );
    }

    public function testPendingSeesLiveRowsOfAnyDestinationAndPrunesExpiredOnes(): void {
        $this->assertFalse( $this->store->pending() );
        $this->store->add( self::OTHER_PIXEL, array( self::row( 'other' ) ) );
        $this->assertTrue( $this->store->pending() );
        $this->expire( self::QUEUE, 'id', 'other' );
        $this->assertFalse( $this->store->pending() );
        $this->assertSame( array(), $this->entries( self::QUEUE ), 'Expired payloads must not stay stored.' );
        // Both the pruning read and its fallback fail.
        $this->db->failing_selects = 2;
        $this->assertNull( $this->store->pending() );
    }

    public function testPendingReportsExpiredRowsItCouldNotRemove(): void {
        $this->store->add( self::PIXEL, array( self::row( 'expired' ) ) );
        $this->expire( self::QUEUE, 'id', 'expired' );
        $this->db->before_write(
            'UPDATE', self::QUEUE, function () {
                $this->db->last_error = 'Simulated database write failure';
            }
        );
        $this->assertNull( $this->store->pending() );
        $this->assertFalse( $this->store->pending() );
        $this->assertSame( array(), $this->entries( self::QUEUE ) );
    }

    public function testFingerprintFollowsStoredValuesAndReportsFailures(): void {
        $names = array( 'facebook_business_extension_config', 'facebook_fbl4b_config' );
        $empty = $this->store->fingerprint( $names );
        $this->assertIsString( $empty );
        $this->db->replace( 'facebook_fbl4b_config', array( 'option_id' => '90', 'option_value' => 'a:1:{s:1:"p";s:1:"1";}', 'autoload' => 'yes' ) );
        $connected = $this->store->fingerprint( $names );
        $this->assertNotSame( $empty, $connected );
        $this->assertSame( $connected, $this->store->fingerprint( $names ) );
        $this->db->replace( 'facebook_fbl4b_config', array( 'option_id' => '90', 'option_value' => 'a:1:{s:1:"p";s:1:"2";}', 'autoload' => 'yes' ) );
        $this->assertNotSame( $connected, $this->store->fingerprint( $names ) );
        $this->db->failing_selects = 1;
        $this->assertNull( $this->store->fingerprint( $names ) );
    }

    private function read( string $pixel ): ?array {
        $rows = $this->store->read( $pixel );
        if ( null === $rows ) {
            return null;
        }
        foreach ( $rows as &$row ) {
            $this->assertIsString( $row['revision'] );
            unset( $row['revision'] );
        }
        return $rows;
    }

    private static function row( $id, string $value = 'value' ): array {
        return array( 'id' => $id, 'payload' => array( 'event_name' => 'Purchase', 'value' => $value ) );
    }

    public function testEvictionAccountsForEveryByteAtTheExactLimit(): void {
        $max     = 256 * 1024;
        $wrapper = strlen( json_encode( array( 'stamp' => str_repeat( '0', 32 ), 'entries' => array() ) ) );
        $value   = 1000;
        $size    = self::entry_size( 'r-0001', 0, $value );
        $count   = intdiv( $max - $wrapper + 1, $size + 1 );
        $rows    = array();
        for ( $i = 1; $i <= $count; ++$i ) {
            $rows[] = self::row( sprintf( 'r-%04d', $i ), str_repeat( 'x', $value ) );
        }
        // Grow the newest row so the option is exactly at the limit.
        $remainder = $max - ( $wrapper + $count * $size + $count - 1 );
        $rows[ $count - 1 ]['payload']['value'] .= str_repeat( 'x', $remainder );
        $this->assertCount( $count, $this->store->add( self::PIXEL, $rows ) );
        $this->assertSame( $max, strlen( $this->db->current( self::QUEUE )['option_value'] ) );

        // A row of the same size replaces exactly one row.
        $same = self::ranked( 'h-0001', CapiRetryStore::PRIORITY_HIGH, str_repeat( 'x', $value ) );
        $this->assertSame( array( 'h-0001' ), $this->store->add( self::PIXEL, array( $same ) ) );
        $ids = array_column( $this->entries( self::QUEUE ), 'id' );
        $this->assertNotContains( 'r-0001', $ids );
        $this->assertContains( 'r-0002', $ids );
        $this->assertSame( $max, strlen( $this->db->current( self::QUEUE )['option_value'] ) );

        // One byte larger needs a second eviction and must still be written.
        $larger = self::ranked( 'h-0002', CapiRetryStore::PRIORITY_HIGH, str_repeat( 'x', $value + 1 ) );
        $this->assertSame( array( 'h-0002' ), $this->store->add( self::PIXEL, array( $larger ) ) );
        $ids = array_column( $this->entries( self::QUEUE ), 'id' );
        $this->assertNotContains( 'r-0002', $ids );
        $this->assertNotContains( 'r-0003', $ids );
        $this->assertContains( 'r-0004', $ids );
        $this->assertContains( 'h-0001', $ids );
        $this->assertLessThanOrEqual( $max, strlen( $this->db->current( self::QUEUE )['option_value'] ) );
    }

    private static function entry_size( string $id, int $priority, int $value ): int {
        return strlen(
            json_encode(
                array(
                    'pixel_id'   => self::PIXEL,
                    'id'         => $id,
                    'payload'    => array( 'event_name' => 'Purchase', 'value' => str_repeat( 'x', $value ) ),
                    'priority'   => $priority,
                    'expires_at' => time() + 3600,
                    'revision'   => str_repeat( '0', 32 ),
                ),
                JSON_PRESERVE_ZERO_FRACTION
            )
        );
    }

    private static function ranked( string $id, int $priority, string $value = 'value' ): array {
        return self::row( $id, $value ) + array( 'priority' => $priority );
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
    public $failing_selects = 0;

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

    public function get_results( string $handle, $output = 'OBJECT' ) {
        list( $sql, $args ) = $this->take_prepared( $handle );
        $table = preg_quote( $this->options, '/' );
        Assert::assertMatchesRegularExpression( '/^SELECT option_name, ?option_value FROM `?' . $table . '`? WHERE option_name IN \(%s(, %s)*\) ORDER BY option_name$/iD', $sql );
        Assert::assertSame( 'ARRAY_A', $output );
        if ( 0 < $this->failing_selects ) {
            --$this->failing_selects;
            $this->last_error = 'Simulated database read failure';
            return null;
        }
        $rows = array();
        foreach ( $args as $name ) {
            $row = $this->current( $name );
            if ( null !== $row ) {
                $rows[ $name ] = array( 'option_name' => $name, 'option_value' => $row['option_value'] );
            }
        }
        ksort( $rows );
        return array_values( $rows );
    }

    public function get_var( string $handle ) {
        list( $sql, $args ) = $this->take_prepared( $handle );
        $table = preg_quote( $this->options, '/' );
        Assert::assertMatchesRegularExpression( '/^SELECT option_id FROM `?' . $table . '`? WHERE option_name\s*=\s*%s$/iD', $sql );
        Assert::assertCount( 1, $args );
        Assert::assertContains( $args[0], $this->keys );
        if ( 0 < $this->failing_selects ) {
            --$this->failing_selects;
            $this->last_error = 'Simulated database read failure';
            return null;
        }
        $row = $this->current( $args[0] );
        return null === $row ? null : $row['option_id'];
    }

    public function get_row( string $handle, $output = 'OBJECT' ) {
        list( $sql, $args ) = $this->take_prepared( $handle );
        $table = preg_quote( $this->options, '/' );
        Assert::assertMatchesRegularExpression( '/^SELECT option_id, ?option_value, ?autoload FROM `?' . $table . '`? WHERE option_name\s*=\s*%s(?: LIMIT 1)?$/iD', $sql );
        Assert::assertCount( 1, $args );
        Assert::assertContains( $args[0], $this->keys );
        if ( 0 < $this->failing_selects ) {
            --$this->failing_selects;
            $this->last_error = 'Simulated database read failure';
            return null;
        }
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
        $ignore       = false;
        $keep_autoload = false;
        switch ( $verb ) {
            case 'INSERT':
                $ignore = 0 === stripos( $sql, 'INSERT IGNORE' );
                if ( $ignore ) {
                    Assert::assertMatchesRegularExpression( "/^INSERT IGNORE INTO {$table} \(option_name, ?option_value, ?autoload\) VALUES \(%s, ?%s, ?'yes'\)$/iD", $sql );
                } else {
                    Assert::assertMatchesRegularExpression( "/^INSERT INTO {$table} \(option_name, ?option_value, ?autoload\) VALUES \(%s, ?%s, ?'no'\) ON DUPLICATE KEY UPDATE (option_id|option_name)\s*=\s*\\1$/iD", $sql );
                }
                Assert::assertCount( 2, $args );
                $key = $args[0];
                break;
            case 'UPDATE':
                if ( false === stripos( $sql, 'autoload' ) ) {
                    Assert::assertMatchesRegularExpression( "/^UPDATE {$table} SET option_value\s*=\s*%s WHERE option_name\s*=\s*%s AND option_id\s*=\s*%d AND CAST\(option_value AS BINARY\)\s*=\s*%s$/iD", $sql );
                    Assert::assertCount( 4, $args );
                    $keep_autoload = true;
                    $key           = $args[1];
                    break;
                }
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
                return $ignore ? 0 : $this->duplicate_insert_result;
            }
            $this->replace( $key, array( 'option_id' => (string) $this->next_option_id++, 'option_value' => $args[1], 'autoload' => $ignore ? 'yes' : 'no' ) );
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
        $changed = $row['option_value'] !== $args[0] || ( ! $keep_autoload && 'no' !== $row['autoload'] );
        $row['option_value'] = $args[0];
        if ( ! $keep_autoload ) {
            $row['autoload'] = 'no';
        }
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
