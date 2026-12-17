<?php
/**
 * Offline tests for deferred Conversions API delivery.
 *
 * @package FacebookPixelPlugin
 */

namespace FacebookPixelPlugin\Tests\Core;

use FacebookPixelPlugin\Core\CapiRetryQueue;
use FacebookPixelPlugin\Core\CapiRetryStore;
use FacebookPixelPlugin\Core\CircuitBreakerAwareSyncCapiSender;
use FacebookPixelPlugin\Core\Logger;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\CustomData;
use FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event;
use FacebookPixelPlugin\Tests\FacebookWordpressTestBase;

/**
 * Exercises the handoff and worker with an in-memory store, a scripted
 * sender and a simulated WP-Cron, so no database, cron or network is used.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CapiRetryQueueTest extends FacebookWordpressTestBase {
    /**
     * Simulated cron events: each is [timestamp, hook, recurrence or false].
     *
     * @var array
     */
    private $cron = array();

    /**
     * Simulated transients.
     *
     * @var array
     */
    private $transients = array();

    /**
     * Logged messages.
     *
     * @var string[]
     */
    private $logged = array();

    /**
     * Site salt; changing it changes the queue namespace like a new connection.
     *
     * @var string
     */
    private $salt = 'synthetic-site-salt';

    /**
     * Simulated options.
     *
     * @var array
     */
    private $options = array();

    /**
     * The cron events this request loaded when it began, or null when it
     * sees the database's current state.
     *
     * @var array|null
     */
    private $cached_cron = null;

    /**
     * Whether wp_schedule_single_event() stores the event but reports a
     * failure, as when a concurrent request wrote the same value.
     *
     * @var bool
     */
    private $schedule_reports_failure = false;

    /**
     * Scheduling writes that fail before anything is stored.
     *
     * @var int
     */
    private $failing_schedules = 0;

    public function setUp(): void {
        parent::setUp();
        $this->mockFacebookWordpressOptions(
            'testWorkerKeepsRowsWhenCredentialsAreMissing' === $this->getName( false )
                ? array(
                    'pixel_id'     => '',
                    'access_token' => '',
                )
                : array()
        );
        // The worker must reload only the connection settings: initialize()
        // can make network requests.
        $this->mocked_options->shouldReceive( 'reload_connection_settings' );
        \WP_Mock::userFunction(
            'wp_salt',
            array(
                'return' => function () {
                    return $this->salt;
                },
            )
        );
        \WP_Mock::userFunction(
            'wp_json_encode',
            array(
                'return' => static function ( $value, $flags ) {
                    return json_encode( $value, $flags );
                },
            )
        );
        \WP_Mock::userFunction( 'wp_rand', array( 'return' => 0 ) );
        \WP_Mock::userFunction(
            'get_transient',
            array(
                'return' => function ( $key ) {
                    return $this->transients[ $key ] ?? false;
                },
            )
        );
        \WP_Mock::userFunction(
            'set_transient',
            array(
                'return' => function ( $key, $value ) {
                    $this->transients[ $key ] = $value;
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
                'return' => function ( $key, $value ) {
                    $this->options[ $key ] = $value;
                    return true;
                },
            )
        );
        \WP_Mock::userFunction(
            'delete_option',
            array(
                'return' => function ( $key ) {
                    $existed = isset( $this->options[ $key ] );
                    unset( $this->options[ $key ] );
                    return $existed;
                },
            )
        );
        \WP_Mock::userFunction(
            'wp_next_scheduled',
            array(
                'return' => function ( $hook ) {
                    foreach ( $this->cached_cron ?? $this->cron as $event ) {
                        if ( $hook === $event[1] ) {
                            return $event[0];
                        }
                    }
                    return false;
                },
            )
        );
        \WP_Mock::userFunction(
            'wp_schedule_single_event',
            array(
                'return' => function ( $timestamp, $hook ) {
                    if ( 0 < $this->failing_schedules ) {
                        --$this->failing_schedules;
                        return false;
                    }
                    // WordPress refuses an event within ten minutes of one it
                    // believes is already scheduled.
                    foreach ( $this->cached_cron ?? $this->cron as $event ) {
                        if ( $hook === $event[1] && abs( $event[0] - $timestamp ) < 600 ) {
                            return false;
                        }
                    }
                    // WordPress writes back the whole option as this request
                    // last read it, plus the new event.
                    if ( null !== $this->cached_cron ) {
                        $this->cron        = $this->cached_cron;
                        $this->cached_cron = null;
                    }
                    $this->cron[] = array( $timestamp, $hook, false );
                    return ! $this->schedule_reports_failure;
                },
            )
        );
        \WP_Mock::userFunction(
            'wp_cache_delete',
            array(
                'return' => function ( $key ) {
                    if ( 'alloptions' === $key ) {
                        $this->cached_cron = null;
                    }
                    return true;
                },
            )
        );
        \WP_Mock::userFunction(
            'wp_get_schedule',
            array(
                'return' => function ( $hook ) {
                    foreach ( $this->cron as $event ) {
                        if ( $hook === $event[1] ) {
                            return $event[2];
                        }
                    }
                    return false;
                },
            )
        );
        \WP_Mock::userFunction(
            'wp_clear_scheduled_hook',
            array(
                'return' => function ( $hook ) {
                    $before     = count( $this->cron );
                    $this->cron = array_values(
                        array_filter(
                            $this->cron,
                            static function ( $event ) use ( $hook ) {
                                return $hook !== $event[1];
                            }
                        )
                    );
                    return $before - count( $this->cron );
                },
            )
        );
    }

    /**
     * An event is encrypted at rest, sent verbatim with its original ID,
     * timestamp, custom data and partner agent, and the worker stops once
     * the queue is empty.
     */
    public function testWorkerSendsExactPayloadAndStopsWhenQueueIsEmpty() {
        $custom = new CustomData();
        $custom->addCustomProperty( 'synthetic_property', 'test-value' );
        $event = ( new Event() )
            ->setEventName( 'Purchase' )
            ->setEventId( 'original-purchase-id' )
            ->setEventTime( time() - 120 )
            ->setCustomData( $custom );
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender( array( self::class, 'acknowledge' ) );
        \WP_Mock::expectAction( 'facebook_pixel_deferred_event_sent', 'original-purchase-id' );
        $queue = $this->queue( $store, $sender );

        $this->assertSame( array( 'original-purchase-id' ), $queue->enqueue( array( $event ), 'wordpress_ob' ) );
        $stored = reset( $store->rows );
        $this->assertSame( CapiRetryStore::PRIORITY_HIGH, $stored['priority'] );
        $this->assertArrayHasKey( 'ciphertext', $stored['payload'] );
        $this->assertStringNotContainsString( 'synthetic_property', $stored['payload']['ciphertext'] );
        $this->assertCount( 1, $this->cron );
        $this->assertFalse( $this->cron[0][2], 'The worker must be a one-off event, not a recurring one.' );
        $this->assertGreaterThan( time(), $this->cron[0][0] );

        $this->runDueEvent( $queue );

        $this->assertCount( 1, $sender->requests );
        $this->assertSame( array( $event->normalize() ), $sender->requests[0]['payloads'] );
        $this->assertSame( 'wordpress_ob', $sender->requests[0]['agent'] );
        $this->assertSame( array(), $store->rows );
        $this->assertSame( array(), $this->cron, 'An empty queue must not schedule another run.' );
        $this->assertSame( array(), $this->transients );
        $this->assertSame( array(), $this->logged );
    }

    /**
     * One run sends the whole queue: one request per partner agent, highest
     * priority first, instead of 30 events per tick.
     */
    public function testRunSendsWholeQueueInOneRequestPerAgent() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender( array( self::class, 'acknowledge' ) );
        $queue  = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'PageView', 'view-', 120 ), 'wordpress_ob' );
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 5 ), 'wordpress' );

        $this->runDueEvent( $queue );

        $this->assertSame( array( 'wordpress', 'wordpress_ob' ), array_column( $sender->requests, 'agent' ) );
        $this->assertSame( array( 5, 120 ), array_map( 'count', array_column( $sender->requests, 'ids' ) ) );
        $this->assertSame( array(), $store->rows );
        $this->assertSame( array(), $this->cron );
    }

    /**
     * Meta rejects a whole batch for one invalid event. The batch is halved
     * until that event is isolated and dropped; every other event goes out.
     */
    public function testRejectedBatchIsHalvedUntilTheInvalidEventIsDropped() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender(
            static function ( array $ids ) {
                return in_array( 'event-5', $ids, true ) ? self::failure( 'rejected' ) : self::acknowledge( $ids );
            }
        );
        $queue = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Lead', 'event-', 8 ), 'wordpress' );

        $this->runDueEvent( $queue );

        $this->assertSame(
            array( 8, 4, 4, 2, 1, 1, 2 ),
            array_map( 'count', array_column( $sender->requests, 'ids' ) )
        );
        // Rows leave the store only when acknowledged or, for event-5, rejected alone.
        $this->assertSame( array(), $store->rows );
        $this->assertSame( array( '[Facebook Pixel for WordPress] A CAPI retry event was rejected.' ), $this->logged );
        $this->assertSame( array(), $this->cron );
        $this->assertSame( array(), $this->transients );
    }

    /**
     * A run that reaches its time budget keeps the halved batch size, so the
     * next run continues the search instead of starting over.
     */
    public function testRunStoppedByTimeBudgetResumesWithTheSmallerBatch() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender(
            static function ( array $ids ) {
                return in_array( 'event-5', $ids, true ) ? self::failure( 'rejected' ) : self::acknowledge( $ids );
            }
        );
        $queue       = $this->queue( $store, $sender );
        $queue->step = 10.0;
        $queue->enqueue( self::events( 'Lead', 'event-', 8 ), 'wordpress' );

        $this->runDueEvent( $queue );

        $this->assertSame( array( 8 ), array_map( 'count', array_column( $sender->requests, 'ids' ) ) );
        $this->assertSame( 4, $this->transients[ CapiRetryQueue::BACKOFF_KEY ]['limit'] );
        $this->assertCount( 1, $this->cron, 'Unfinished work must schedule the next run.' );
        $this->assertLessThanOrEqual( time(), $this->cron[0][0] );

        $queue->step = 0.0;
        $this->runDueEvent( $queue );

        $this->assertSame( 4, count( $sender->requests[1]['ids'] ) );
        $this->assertSame( array(), $store->rows );
        $this->assertSame( array(), $this->cron );
    }

    /**
     * A timeout keeps the rows, backs off, and an early run neither sends
     * nor schedules a second event.
     */
    public function testTransportFailureKeepsRowsAndBacksOff() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender(
            static function () {
                return self::failure( 'retryable' );
            }
        );
        $queue = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 3 ), 'wordpress' );

        $this->runDueEvent( $queue );

        $this->assertCount( 3, $store->rows );
        $this->assertCount( 1, $sender->requests );
        $state = $this->transients[ CapiRetryQueue::BACKOFF_KEY ];
        $this->assertSame( 1, $state['attempt'] );
        $this->assertCount( 1, $this->cron );
        $this->assertEqualsWithDelta( $state['next'], $this->cron[0][0], 1 );
        $this->assertGreaterThanOrEqual( time() + 29, $this->cron[0][0] );

        $queue->drain();

        $this->assertCount( 1, $sender->requests, 'No request may be made before the backoff ends.' );
        $this->assertCount( 1, $this->cron );
    }

    /**
     * A row Meta acknowledged but that is still stored (a failed delete) must
     * not trigger an immediate rerun that resends it on every page view.
     */
    public function testFailedDeleteDoesNotCauseAnImmediateRerun() {
        $store                = new InMemoryRetryStore();
        $store->fail_deletes  = true;
        $sender               = new ScriptedRetrySender( array( self::class, 'acknowledge' ) );
        $queue                = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' );

        $this->runDueEvent( $queue );

        $this->assertCount( 1, $this->cron );
        $this->assertGreaterThanOrEqual( time() + 30, $this->cron[0][0] );
    }

    /**
     * A disconnect clears the queue, but the settings this request loaded
     * still look connected. The worker checks the stored queue before each
     * request and stops sending what it read before the clear.
     */
    public function testClearedQueueStopsTheRunBeforeTheNextRequest() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender(
            function ( array $ids ) use ( &$store ) {
                $store->clear();
                return self::acknowledge( $ids );
            }
        );
        $queue = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'first-', 1 ), 'wordpress' );
        $queue->enqueue( self::events( 'Purchase', 'second-', 1 ), 'wordpress_ob' );

        $this->runDueEvent( $queue );

        $this->assertSame( array( 'wordpress' ), array_column( $sender->requests, 'agent' ) );
        $this->runDueEvent( $queue );
        $this->assertCount( 1, $sender->requests );
        $this->assertSame( array(), $this->cron );
    }

    /**
     * Without credentials nothing is sent, but the rows stay: settings that
     * failed to load are not a disconnect. A later run tries again.
     */
    public function testWorkerKeepsRowsWhenCredentialsAreMissing() {
        $store                 = new InMemoryRetryStore();
        $store->rows['kept-0'] = array(
            'id'      => 'kept-0',
            'payload' => array(),
            'scope'   => 'any',
        );
        $sender = new ScriptedRetrySender( array( self::class, 'acknowledge' ) );
        $queue  = $this->queue( $store, $sender );

        $queue->drain();

        $this->assertSame( array( 'kept-0' ), array_keys( $store->rows ) );
        $this->assertSame( array(), $sender->requests );
        $this->assertCount( 1, $this->cron );
        $this->assertGreaterThanOrEqual( time() + 300, $this->cron[0][0] );

        $store->rows = array();
        $this->runDueEvent( $queue );
        $this->assertSame( array(), $this->cron, 'With nothing waiting, no run is scheduled.' );
    }

    /**
     * Events set aside in one partner agent must not go before fresh events
     * of another, even when a run can make only one request.
     */
    public function testFreshEventsOfEveryAgentGoBeforeSetAsideEvents() {
        $store       = new InMemoryRetryStore();
        $sender      = new ScriptedRetrySender( array( self::class, 'acknowledge' ) );
        $queue       = $this->queue( $store, $sender );
        $queue->step = 10.0;
        $queue->enqueue( self::events( 'Purchase', 'old-', 1 ), 'wordpress_ob' );
        $queue->enqueue( self::events( 'Purchase', 'new-', 1 ), 'wordpress' );
        $this->transients[ CapiRetryQueue::BACKOFF_KEY ] = array(
            'scope'     => $store->rows['old-0']['scope'],
            'limit'     => 500,
            'attempt'   => 0,
            'next'      => 0,
            'uncounted' => array( 'old-0' => array( $store->rows['old-0']['revision'], 1 ) ),
        );

        $this->runDueEvent( $queue );

        $this->assertSame( array( array( 'new-0' ) ), array_column( $sender->requests, 'ids' ) );
    }

    /**
     * Meta counting one event fewer than every request carries splits every
     * batch down to single events. A run stops after a fixed number of
     * requests and waits before going on.
     */
    public function testRunStopsAfterItsRequestLimit() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender( array( self::class, 'uncounted' ) );
        $queue  = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'PageView', 'view-', 100 ), 'wordpress' );

        $this->runDueEvent( $queue );

        $this->assertCount( 32, $sender->requests );
        $this->assertCount( 1, $this->cron );
        $this->assertGreaterThanOrEqual( time() + 30, $this->cron[0][0] );
        $this->assertGreaterThanOrEqual( time() + 30, $this->transients[ CapiRetryQueue::BACKOFF_KEY ]['next'] );
    }

    /**
     * A request that began before a worker run started still holds the cron
     * option from then, with the run's event in it. Enqueueing must look at
     * the database instead of trusting that copy.
     */
    public function testEnqueueSchedulesWhenItsCronCopyShowsARunThatAlreadyStarted() {
        $this->cached_cron = array( array( time() - 1, CapiRetryQueue::HOOK, false ) );
        $queue             = $this->queue( new InMemoryRetryStore(), new ScriptedRetrySender( array( self::class, 'acknowledge' ) ) );

        $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' );

        $this->assertCount( 1, $this->cron );
        $this->assertSame( array(), $this->logged );
    }

    /**
     * Two requests that schedule the same run at the same moment: WordPress
     * reports the second write as a failure although the run is scheduled.
     */
    public function testConcurrentSchedulingIsNotLoggedAsAFailure() {
        $this->schedule_reports_failure = true;
        $queue                          = $this->queue( new InMemoryRetryStore(), new ScriptedRetrySender( array( self::class, 'acknowledge' ) ) );

        $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' );

        $this->assertCount( 1, $this->cron );
        $this->assertSame( array(), $this->logged );
    }

    /** A competing worker must not read the queue; it schedules a later check. */
    public function testAnotherWorkerHoldingLeaseSchedulesACheckInsteadOfSending() {
        $store        = new InMemoryRetryStore();
        $store->lease = 'held-elsewhere';
        $sender       = new ScriptedRetrySender( array( self::class, 'acknowledge' ) );
        $queue        = $this->queue( $store, $sender );

        $queue->drain();

        $this->assertSame( 0, $store->reads );
        $this->assertSame( array(), $sender->requests );
        $this->assertCount( 1, $this->cron );
        $this->assertGreaterThanOrEqual( time() + 60, $this->cron[0][0] );
    }

    /** Builds before this change scheduled a 30-second recurring event. */
    public function testRunRemovesTheLegacyRecurringEvent() {
        $this->cron[] = array( time(), CapiRetryQueue::HOOK, 'fbpix_capi_retry_interval' );
        $queue        = $this->queue( new InMemoryRetryStore(), new ScriptedRetrySender( array( self::class, 'acknowledge' ) ) );

        $queue->drain();

        $this->assertSame( array(), $this->cron );
    }

    /**
     * A full queue refuses events on every request during an outage. That is
     * logged once, and again only after the worker has emptied the queue.
     */
    public function testRefusalsAreLoggedOncePerOutage() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender( array( self::class, 'acknowledge' ) );
        $queue  = $this->queue( $store, $sender );
        $line   = '[Facebook Pixel for WordPress] CAPI retry queue could not accept all events. Further refusals are not logged until the queue empties.';

        $queue->report_refused();
        $queue->report_refused();
        $queue->report_refused();
        $this->assertSame( array( $line ), $this->logged );

        // Meta recovers and the worker empties the queue: the outage is over.
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' );
        $this->runDueEvent( $queue );
        $this->assertSame( array(), $store->rows );
        $this->assertArrayNotHasKey( CapiRetryQueue::REFUSAL_LOG_KEY, $this->options );

        $queue->report_refused();
        $queue->report_refused();
        $this->assertSame( array( $line, $line ), $this->logged );
    }

    /**
     * Where the worker never runs, the queue never empties; the line then
     * repeats at most once a day. Clearing the queue also ends the outage.
     */
    public function testRefusalLogRepeatsDailyWhenTheQueueNeverEmpties() {
        $queue = $this->queue( new InMemoryRetryStore(), new ScriptedRetrySender( array( self::class, 'acknowledge' ) ) );

        $this->options[ CapiRetryQueue::REFUSAL_LOG_KEY ] = time() - 23 * 3600;
        $queue->report_refused();
        $this->assertSame( array(), $this->logged );

        $this->options[ CapiRetryQueue::REFUSAL_LOG_KEY ] = time() - 24 * 3600 - 1;
        $queue->report_refused();
        $this->assertCount( 1, $this->logged );
        $this->assertGreaterThanOrEqual( time() - 1, $this->options[ CapiRetryQueue::REFUSAL_LOG_KEY ] );

        $queue->clear();
        $this->assertArrayNotHasKey( CapiRetryQueue::REFUSAL_LOG_KEY, $this->options );
    }

    /**
     * A database failure while reading the queue is not an empty queue: the
     * worker backs off and delivers the rows once the database answers.
     */
    public function testFailedReadBacksOffInsteadOfStopping() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender( array( self::class, 'acknowledge' ) );
        $queue  = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 2 ), 'wordpress' );
        $store->failing_reads = 1;

        $this->runDueEvent( $queue );

        $this->assertSame( array(), $sender->requests );
        $this->assertCount( 2, $store->rows );
        $this->assertSame( array( '[Facebook Pixel for WordPress] The CAPI retry worker could not read its queue.' ), $this->logged );
        $this->assertCount( 1, $this->cron, 'A failed read must schedule another run.' );
        $this->assertGreaterThanOrEqual( time() + 29, $this->cron[0][0] );

        $this->transients[ CapiRetryQueue::BACKOFF_KEY ]['next'] = time() - 1;
        $this->runDueEvent( $queue );

        $this->assertCount( 1, $sender->requests );
        $this->assertSame( array(), $store->rows );
        $this->assertSame( array(), $this->cron );
    }

    /**
     * A failed read after sending must not end the run as if the queue were
     * empty either.
     */
    public function testFailedReadAfterSendingSchedulesAnotherRun() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender(
            function ( array $ids ) use ( &$store ) {
                $store->failing_reads = 1;
                return self::acknowledge( $ids );
            }
        );
        $queue = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' );

        $this->runDueEvent( $queue );

        $this->assertCount( 1, $this->cron );
        $this->assertGreaterThanOrEqual( time() + 30, $this->cron[0][0] );
        $this->assertSame( array(), $this->logged, 'The run itself succeeded.' );
    }

    /**
     * An event Meta answers for without counting it, even alone, must not
     * hold up the others: they are sent, it is set aside and sent alone in
     * later runs, and it is dropped after three such answers.
     */
    public function testEventMetaDoesNotCountDoesNotHoldUpOtherEvents() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender(
            static function ( array $ids ) {
                return in_array( 'event-0', $ids, true ) ? self::uncounted( $ids ) : self::acknowledge( $ids );
            }
        );
        $queue = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'event-', 4 ), 'wordpress' );

        $this->runDueEvent( $queue );

        $this->assertSame(
            array( array( 'event-0', 'event-1', 'event-2', 'event-3' ), array( 'event-0', 'event-1' ), array( 'event-0' ), array( 'event-1' ), array( 'event-2', 'event-3' ) ),
            array_column( $sender->requests, 'ids' )
        );
        $this->assertSame( array( 'event-0' ), array_keys( $store->rows ) );
        $this->assertCount( 1, $this->cron );
        $this->assertGreaterThanOrEqual( time() + 30, $this->cron[0][0] );

        // A run that comes early, such as one an enqueue scheduled, waits.
        $queue->enqueue( self::events( 'Purchase', 'new-', 1 ), 'wordpress' );
        $queue->drain();
        $this->assertCount( 5, $sender->requests );

        // A new purchase goes out first; the set-aside event goes alone after it.
        $this->transients[ CapiRetryQueue::BACKOFF_KEY ]['next'] = time() - 1;
        $this->runDueEvent( $queue );

        $this->assertSame( array( array( 'new-0' ), array( 'event-0' ) ), array_slice( array_column( $sender->requests, 'ids' ), 5 ) );
        $this->assertSame( array( 'event-0' ), array_keys( $store->rows ) );
        $this->assertSame( array(), $this->logged );

        $this->transients[ CapiRetryQueue::BACKOFF_KEY ]['next'] = time() - 1;
        $this->runDueEvent( $queue );

        $this->assertSame( array( array( 'event-0' ) ), array_slice( array_column( $sender->requests, 'ids' ), 7 ) );
        $this->assertSame( array(), $store->rows );
        $this->assertSame( array( '[Facebook Pixel for WordPress] A CAPI retry event was dropped because Meta did not count it.' ), $this->logged );
        $this->assertSame( array(), $this->cron );
        $this->assertSame( array(), $this->transients );
    }

    /**
     * A set-aside event that Meta later counts is delivered like any other.
     */
    public function testSetAsideEventIsDeliveredWhenMetaCountsIt() {
        $store   = new InMemoryRetryStore();
        $counted = false;
        $sender  = new ScriptedRetrySender(
            static function ( array $ids ) use ( &$counted ) {
                return $counted ? self::acknowledge( $ids ) : self::uncounted( $ids );
            }
        );
        $queue = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'event-', 1 ), 'wordpress' );

        $this->runDueEvent( $queue );
        $this->assertSame( 1, $this->transients[ CapiRetryQueue::BACKOFF_KEY ]['uncounted']['event-0'][1] );

        $counted = true;
        $this->transients[ CapiRetryQueue::BACKOFF_KEY ]['next'] = time() - 1;
        $this->runDueEvent( $queue );

        $this->assertSame( array(), $store->rows );
        $this->assertSame( array(), $this->transients );
        $this->assertSame( array(), $this->cron );
        $this->assertSame( array(), $this->logged );
    }

    /**
     * A rejected event whose delete fails is still stored; the worker waits
     * before trying again instead of resending it at once.
     */
    public function testRejectedEventWhoseDeleteFailsIsNotResentAtOnce() {
        $store               = new InMemoryRetryStore();
        $store->fail_deletes = true;
        $sender              = new ScriptedRetrySender(
            static function () {
                return self::failure( 'rejected' );
            }
        );
        $queue = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' );

        $this->runDueEvent( $queue );

        $this->assertCount( 1, $sender->requests );
        $this->assertCount( 1, $this->cron );
        $this->assertGreaterThanOrEqual( time() + 30, $this->cron[0][0] );
    }

    /**
     * A transport failure says nothing about batch size: once Meta is back,
     * the queue goes out in full batches again.
     */
    public function testTransportFailureKeepsFullBatches() {
        $store  = new InMemoryRetryStore();
        $down   = true;
        $sender = new ScriptedRetrySender(
            static function ( array $ids ) use ( &$down ) {
                return $down ? self::failure( 'retryable' ) : self::acknowledge( $ids );
            }
        );
        $queue = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'first-', 1 ), 'wordpress' );
        $this->runDueEvent( $queue );
        $this->assertSame( 500, $this->transients[ CapiRetryQueue::BACKOFF_KEY ]['limit'] );

        $queue->enqueue( self::events( 'Purchase', 'later-', 99 ), 'wordpress' );
        $down = false;
        $this->transients[ CapiRetryQueue::BACKOFF_KEY ]['next'] = time() - 1;
        $this->runDueEvent( $queue );

        $this->assertSame( array( 1, 100 ), array_map( 'count', array_column( $sender->requests, 'ids' ) ) );
        $this->assertSame( array(), $store->rows );
    }

    /**
     * Settings changed by another request during a run (a disconnect or a
     * new connection) stop it before the next request, even if clearing the
     * queue failed.
     */
    public function testSettingsChangedDuringARunStopItBeforeTheNextRequest() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender(
            static function ( array $ids ) use ( &$store ) {
                $store->settings = 'changed';
                return self::acknowledge( $ids );
            }
        );
        $queue = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'first-', 1 ), 'wordpress' );
        $queue->enqueue( self::events( 'Purchase', 'second-', 1 ), 'wordpress_ob' );

        $this->runDueEvent( $queue );

        $this->assertCount( 1, $sender->requests );
        $this->assertSame( array( 'second-0' ), array_keys( $store->rows ) );
        $this->assertCount( 1, $this->cron, 'A new run starts with the stored settings.' );
    }

    /**
     * If the settings can't be checked before a request, nothing is sent
     * and the worker backs off instead of retrying at once.
     */
    public function testUncheckableSettingsBeforeARequestBackOff() {
        $store                       = new InMemoryRetryStore();
        // The first two checks belong to loading the settings.
        $store->failing_fingerprints = array( 3 );
        $sender                      = new ScriptedRetrySender( array( self::class, 'acknowledge' ) );
        $queue                       = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' );

        $this->runDueEvent( $queue );

        $this->assertSame( array(), $sender->requests );
        $this->assertSame( 1, $this->transients[ CapiRetryQueue::BACKOFF_KEY ]['attempt'] );
        $this->assertGreaterThanOrEqual( time() + 29, $this->cron[0][0] );
    }

    /**
     * When settings fall back to another connection, the active one has no
     * rows, but the queue still holds the other's. The worker keeps checking
     * until those rows are sent or expire.
     */
    public function testRowsOfAnotherConnectionKeepTheWorkerScheduled() {
        $store                  = new InMemoryRetryStore();
        $store->rows['other-0'] = array(
            'id'       => 'other-0',
            'payload'  => array(),
            'scope'    => 'another-connection',
            'revision' => 'r',
        );
        $queue = $this->queue( $store, new ScriptedRetrySender( array( self::class, 'acknowledge' ) ) );
        $this->options[ CapiRetryQueue::REFUSAL_LOG_KEY ] = time();

        $queue->drain();

        $this->assertCount( 1, $this->cron );
        $this->assertGreaterThanOrEqual( time() + 300, $this->cron[0][0] );
        $this->assertArrayHasKey( CapiRetryQueue::REFUSAL_LOG_KEY, $this->options, 'The outage is not over.' );
    }

    /**
     * Meta acknowledged the purchase, so listeners hear about it even if the
     * row can't be deleted.
     */
    public function testAcknowledgedEventIsReportedEvenIfItsDeleteFails() {
        $store               = new InMemoryRetryStore();
        $store->fail_deletes = true;
        $queue               = $this->queue( $store, new ScriptedRetrySender( array( self::class, 'acknowledge' ) ) );
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' );
        \WP_Mock::expectAction( 'facebook_pixel_deferred_event_sent', 'purchase-0' );

        $this->runDueEvent( $queue );

        $this->assertCount( 1, $store->rows );
        $this->assertGreaterThanOrEqual( time() + 29, $this->cron[0][0] );
    }

    /**
     * When the request limit and the time budget run out together, the
     * request limit's wait applies.
     */
    public function testRequestLimitWaitAppliesWhenTheBudgetRunsOutToo() {
        $store       = new InMemoryRetryStore();
        $sender      = new ScriptedRetrySender( array( self::class, 'uncounted' ) );
        $queue       = $this->queue( $store, $sender );
        $queue->step = 0.46;
        $queue->enqueue( self::events( 'PageView', 'view-', 100 ), 'wordpress' );

        $this->runDueEvent( $queue );

        $this->assertCount( 32, $sender->requests );
        $this->assertGreaterThanOrEqual( time() + 30, $this->transients[ CapiRetryQueue::BACKOFF_KEY ]['next'] );
        $this->assertGreaterThanOrEqual( time() + 30, $this->cron[0][0] );
    }

    /**
     * An event queued again after its row expired is a new version: the old
     * version's uncounted answers don't count against it.
     */
    public function testRequeuedEventStartsItsUncountedAttemptsOver() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender( array( self::class, 'uncounted' ) );
        $queue  = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' );
        $this->transients[ CapiRetryQueue::BACKOFF_KEY ] = array(
            'scope'     => $store->rows['purchase-0']['scope'],
            'limit'     => 500,
            'attempt'   => 0,
            'next'      => 0,
            'uncounted' => array( 'purchase-0' => array( 'an-older-revision', 2 ) ),
        );

        $this->runDueEvent( $queue );

        $this->assertSame( array( 'purchase-0' ), array_keys( $store->rows ) );
        $this->assertSame( array(), $this->logged );
        $this->assertSame( 1, $this->transients[ CapiRetryQueue::BACKOFF_KEY ]['uncounted']['purchase-0'][1] );
    }

    /**
     * A set-aside purchase must not put its agent's fresh PageViews ahead
     * of another agent's fresh purchase.
     */
    public function testAgentsAreOrderedByTheirFirstFreshEvent() {
        $store       = new InMemoryRetryStore();
        $sender      = new ScriptedRetrySender( array( self::class, 'acknowledge' ) );
        $queue       = $this->queue( $store, $sender );
        $queue->step = 10.0;
        $queue->enqueue( self::events( 'Purchase', 'aside-', 1 ), 'wordpress_ob' );
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' );
        $queue->enqueue( self::events( 'PageView', 'view-', 1 ), 'wordpress_ob' );
        $this->transients[ CapiRetryQueue::BACKOFF_KEY ] = array(
            'scope'     => $store->rows['aside-0']['scope'],
            'limit'     => 500,
            'attempt'   => 0,
            'next'      => 0,
            'uncounted' => array( 'aside-0' => array( $store->rows['aside-0']['revision'], 1 ) ),
        );

        $this->runDueEvent( $queue );

        $this->assertSame( array( array( 'purchase-0' ) ), array_column( $sender->requests, 'ids' ) );
    }

    /**
     * The worker's request loaded the cron option before its run. Another
     * request schedules an unrelated event meanwhile; scheduling the next run
     * must not write back the old option and remove it.
     */
    public function testSchedulingTheNextRunKeepsEventsAddedDuringTheRun() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender(
            function () {
                $this->cached_cron = $this->cron;
                $this->cron[]      = array( time() + 60, 'unrelated_hook', false );
                return self::failure( 'retryable' );
            }
        );
        $queue = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' );

        $this->runDueEvent( $queue );

        $this->assertSame( array( 'unrelated_hook', CapiRetryQueue::HOOK ), array_column( $this->cron, 1 ) );
    }

    /**
     * Settings that change while the worker loads them start the run over,
     * so the credentials it uses match the baseline it checks against.
     */
    public function testSettingsChangedWhileLoadingThemStartTheRunOver() {
        $store                     = new InMemoryRetryStore();
        $store->fingerprint_values = array( 'before-disconnect', 'after-disconnect' );
        $sender                    = new ScriptedRetrySender( array( self::class, 'acknowledge' ) );
        $queue                     = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' );

        $this->runDueEvent( $queue );

        $this->assertSame( array(), $sender->requests );
        $this->assertSame( 0, $store->reads, 'No rows are read with unsettled settings.' );
        $this->assertCount( 1, $this->cron );
        $this->assertLessThanOrEqual( time(), $this->cron[0][0] );
    }

    /**
     * A scheduling write that fails once must not strand a stored purchase:
     * the request tries again when it ends.
     */
    public function testFailedScheduleIsRetriedWhenTheRequestEnds() {
        $this->failing_schedules = 1;
        $store                   = new InMemoryRetryStore();
        $queue                   = $this->queue( $store, new ScriptedRetrySender( array( self::class, 'acknowledge' ) ) );

        $this->assertSame( array( 'purchase-0' ), $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' ) );
        $this->assertSame( array(), $this->cron );
        $queue->enqueue( self::events( 'Purchase', 'second-', 1 ), 'wordpress' );

        $this->assertCount( 1, $this->cron, 'A later enqueue in the same request schedules normally.' );
        $this->cron = array();
        $queue->end_request();

        $this->assertCount( 1, $this->cron );
        $this->assertSame( array(), $this->logged );
    }

    /**
     * Without credentials, or with another worker holding the lease, the
     * worker returns early; a failed schedule there is retried too.
     */
    public function testFailedScheduleOnAnEarlyReturnIsRetried() {
        $store        = new InMemoryRetryStore();
        $store->lease = 'held-elsewhere';
        $queue        = $this->queue( $store, new ScriptedRetrySender( array( self::class, 'acknowledge' ) ) );
        $this->failing_schedules = 1;

        $queue->drain();
        $this->assertSame( array(), $this->cron );
        $queue->end_request();

        $this->assertCount( 1, $this->cron );
        $this->assertGreaterThanOrEqual( time() + 60, $this->cron[0][0] );
    }

    /**
     * A delivery listener that throws (an order that can't be saved) must not
     * keep the acknowledged rows, or the batch would be sent on every run.
     */
    public function testThrowingDeliveryListenerDoesNotKeepTheBatch() {
        $store  = new InMemoryRetryStore();
        $sender = new ScriptedRetrySender( array( self::class, 'acknowledge' ) );
        $queue  = $this->queue( $store, $sender );
        $queue->enqueue( self::events( 'Purchase', 'purchase-', 3 ), 'wordpress' );
        $queue->enqueue( self::events( 'Purchase', 'other-', 1 ), 'wordpress_ob' );
        \WP_Mock::onAction( 'facebook_pixel_deferred_event_sent' )->with( 'purchase-0' )->perform(
            static function () {
                throw new \RuntimeException( 'Synthetic order save failure' );
            }
        );

        $this->runDueEvent( $queue );

        $this->assertCount( 2, $sender->requests );
        $this->assertSame( array(), $store->rows );
        $this->assertSame( array( '[Facebook Pixel for WordPress] A listener failed after a CAPI retry event was delivered.' ), $this->logged );
        $this->assertSame( array(), $this->cron );
    }

    /**
     * A storefront request loaded the cron option before another request
     * scheduled an unrelated event. Scheduling the first run must start from
     * the stored option, not that copy.
     */
    public function testEnqueueKeepsEventsOtherRequestsScheduled() {
        $this->cached_cron = array();
        $this->cron        = array( array( time() + 60, 'unrelated_hook', false ) );
        $queue             = $this->queue( new InMemoryRetryStore(), new ScriptedRetrySender( array( self::class, 'acknowledge' ) ) );

        $queue->enqueue( self::events( 'Purchase', 'purchase-', 1 ), 'wordpress' );

        $this->assertSame( array( 'unrelated_hook', CapiRetryQueue::HOOK ), array_column( $this->cron, 1 ) );
    }

    /** Conversions keep their place in a full queue longest. */
    public function testPriorityOfEventNames() {
        foreach ( array( 'Purchase', 'Lead', 'CompleteRegistration', 'Subscribe' ) as $name ) {
            $this->assertSame( CapiRetryStore::PRIORITY_HIGH, CapiRetryQueue::priority_of( $name ), $name );
        }
        foreach ( array( 'AddToCart', 'InitiateCheckout', 'AddPaymentInfo' ) as $name ) {
            $this->assertSame( CapiRetryStore::PRIORITY_MEDIUM, CapiRetryQueue::priority_of( $name ), $name );
        }
        foreach ( array( 'PageView', 'ViewContent', 'Search', 'MyCustomEvent', null ) as $name ) {
            $this->assertSame( CapiRetryStore::PRIORITY_LOW, CapiRetryQueue::priority_of( $name ) );
        }
    }

    /**
     * Acknowledges every event in a request.
     *
     * @param string[] $ids Event IDs in the request.
     * @return array
     */
    public static function acknowledge( array $ids ) {
        return array(
            'success'         => true,
            'events_received' => count( $ids ),
            'sent_event_ids'  => $ids,
        );
    }

    /**
     * A successful answer that counts one event fewer than were sent.
     *
     * @param string[] $ids Event IDs in the request.
     * @return array
     */
    public static function uncounted( array $ids ) {
        return array(
            'success'         => true,
            'events_received' => count( $ids ) - 1,
            'sent_event_ids'  => $ids,
        );
    }

    /**
     * A failed send with the given status.
     *
     * @param string $status Failure category.
     * @return array
     */
    public static function failure( $status ) {
        return array(
            'success' => false,
            'status'  => $status,
            'error'   => array(
                'message' => 'synthetic',
                'code'    => 0,
            ),
        );
    }

    /**
     * Builds events with predictable IDs.
     *
     * @param string $name   Event name.
     * @param string $prefix ID prefix.
     * @param int    $count  Number of events.
     * @return Event[]
     */
    private static function events( $name, $prefix, $count ) {
        $events = array();
        for ( $i = 0; $i < $count; ++$i ) {
            $events[] = ( new Event() )->setEventName( $name )->setEventId( $prefix . $i )->setEventTime( time() );
        }
        return $events;
    }

    /**
     * Creates a queue whose logger records messages.
     *
     * @param InMemoryRetryStore  $store  Store.
     * @param ScriptedRetrySender $sender Sender.
     * @return ClockedRetryQueue
     */
    private function queue( InMemoryRetryStore $store, ScriptedRetrySender $sender ) {
        $logger = \Mockery::mock( Logger::class );
        $logger->shouldReceive( 'error' )->andReturnUsing(
            function ( $message ) {
                $this->logged[] = $message;
            }
        );
        $store->options = &$this->options;
        return new ClockedRetryQueue( $store, $logger, $sender );
    }

    /**
     * Runs the next due cron event the way wp-cron.php does: unschedule, then run.
     *
     * @param CapiRetryQueue $queue Queue under test.
     */
    private function runDueEvent( CapiRetryQueue $queue ) {
        $this->assertNotEmpty( $this->cron, 'Expected a scheduled run.' );
        array_shift( $this->cron );
        $queue->drain();
    }
}

/**
 * Queue with a controllable clock for the run budget.
 */
final class ClockedRetryQueue extends CapiRetryQueue {
    /**
     * Current simulated time.
     *
     * @var float
     */
    public $now = 0.0;

    /**
     * Seconds added on every clock read.
     *
     * @var float
     */
    public $step = 0.0;

    /**
     * Callbacks registered for the end of the request.
     *
     * @var callable[]
     */
    public $shutdown = array();

    /**
     * Runs the callbacks registered for the end of the request.
     */
    public function end_request() {
        $callbacks      = $this->shutdown;
        $this->shutdown = array();
        foreach ( $callbacks as $callback ) {
            $callback();
        }
    }

    /**
     * Keeps the callback for end_request() instead of PHP's shutdown.
     *
     * @param callable $callback Callback.
     */
    protected function at_shutdown( callable $callback ) {
        $this->shutdown[] = $callback;
    }

    /**
     * Returns the simulated time and advances it.
     *
     * @return float
     */
    protected function clock() {
        $now        = $this->now;
        $this->now += $this->step;
        return $now;
    }
}

/**
 * In-memory stand-in for the option-backed store, ordered like the real one.
 */
final class InMemoryRetryStore extends CapiRetryStore {
    public $rows         = array();
    public $lease        = null;
    public $reads        = 0;
    public $fail_deletes = false;
    public $failing_reads = 0;
    public $options;
    public $generation = 1;
    public $settings = 'stored-settings';
    public $failing_fingerprints = array();
    public $fingerprint_values = array();
    private $fingerprints = 0;
    private $adds = 0;

    public function add( $pixel_id, array $rows ): array {
        $revision = 'revision-' . ++$this->adds;
        foreach ( $rows as $row ) {
            $this->rows[ $row['id'] ] = $row + array(
                'scope'    => $pixel_id,
                'revision' => $revision,
            );
        }
        return array_column( $rows, 'id' );
    }

    public function read( $pixel_id ): ?array {
        ++$this->reads;
        if ( 0 < $this->failing_reads ) {
            --$this->failing_reads;
            return null;
        }
        $rows = array_values(
            array_filter(
                $this->rows,
                static function ( $row ) use ( $pixel_id ) {
                    return $pixel_id === $row['scope'];
                }
            )
        );
        $order = array_keys( $rows );
        usort(
            $order,
            static function ( $a, $b ) use ( $rows ) {
                return ( ( $rows[ $b ]['priority'] ?? 0 ) <=> ( $rows[ $a ]['priority'] ?? 0 ) ) ?: ( $a <=> $b );
            }
        );
        $result = array();
        foreach ( $order as $index ) {
            $result[] = array(
                'id'       => $rows[ $index ]['id'],
                'payload'  => $rows[ $index ]['payload'],
                'revision' => $rows[ $index ]['revision'] ?? '',
            );
        }
        return $result;
    }

    public function contains( $scope, $id ): bool {
        return isset( $this->rows[ $id ] ) && $scope === $this->rows[ $id ]['scope'];
    }

    public function delete( $pixel_id, array $ids, array $revisions = array() ): bool {
        if ( $this->fail_deletes ) {
            return false;
        }
        foreach ( $ids as $id ) {
            unset( $this->rows[ $id ] );
        }
        return true;
    }

    public function clear(): void {
        $this->rows = array();
        ++$this->generation;
    }

    public function generation(): ?int {
        return $this->generation;
    }

    public function pending(): ?bool {
        return array() !== $this->rows;
    }

    public function fingerprint( array $names ): ?string {
        if ( in_array( ++$this->fingerprints, $this->failing_fingerprints, true ) ) {
            return null;
        }
        return $this->fingerprint_values ? array_shift( $this->fingerprint_values ) : $this->settings;
    }

    public function claim_refusal_log( int $interval ): bool {
        if ( (int) ( $this->options[ CapiRetryStore::REFUSAL_KEY ] ?? 0 ) > time() - $interval ) {
            return false;
        }
        $this->options[ CapiRetryStore::REFUSAL_KEY ] = time();
        return true;
    }

    public function acquire( $pixel_id ): ?string {
        if ( null !== $this->lease ) {
            return null;
        }
        $this->lease = 'lease';
        return $this->lease;
    }

    public function release( $pixel_id, $token ): void {
        if ( $token === $this->lease ) {
            $this->lease = null;
        }
    }
}

/**
 * Sender that records each request and answers from a script.
 */
final class ScriptedRetrySender extends CircuitBreakerAwareSyncCapiSender {
    public $requests = array();
    private $respond;

    public function __construct( callable $respond ) {
        $this->respond = $respond;
    }

    public function send( $events, $already_filtered = false, $partner_agent = null ) {
        $ids              = array_map(
            static function ( $event ) {
                return $event->getEventId();
            },
            $events
        );
        $this->requests[] = array(
            'ids'      => $ids,
            'agent'    => $partner_agent,
            'payloads' => array_map(
                static function ( $event ) {
                    return $event->normalize();
                },
                $events
            ),
        );
        return call_user_func( $this->respond, $ids );
    }
}
