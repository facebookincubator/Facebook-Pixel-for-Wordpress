<?php
/**
 * Bounded background retries for eligible Conversions API events.
 *
 * @package FacebookPixelPlugin
 */

namespace FacebookPixelPlugin\Core;

use FacebookPixelPlugin\FacebookAds\Object\ServerSide\Event;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the longer network budget off storefront requests. The database is the
 * source of truth; the scheduled action carries no event data or credentials.
 *
 * The worker is a one-off WP-Cron event that exists only while events wait:
 * each run schedules the next one if rows remain, so an empty queue costs
 * nothing. A run sends the whole queue in as few requests as Meta accepts.
 */
class CapiRetryQueue {
    const HOOK              = 'fbpix_retry_capi_events';
    const BACKOFF_KEY       = 'fbpix_capi_retry_backoff';
    const CIPHER            = 'aes-256-gcm';
    const RETENTION_SECONDS = 3600;

    /**
     * Option holding when a refusal was last logged. Removed when the queue
     * empties, which ends the outage. Autoloaded so the check during an
     * outage costs no query; it exists only while the queue is full.
     */
    const REFUSAL_LOG_KEY = CapiRetryStore::REFUSAL_KEY;

    /**
     * Most events in one request. The Conversions API accepts up to 1,000;
     * the store holds at most 500 rows, so one request can empty it.
     */
    const MAX_BATCH = 500;

    private const FIRST_DELAY  = 5;
    private const BASE_BACKOFF = 30;
    private const MAX_BACKOFF  = 300;
    // Matches CapiRetryStore's lease lifetime.
    private const LEASE_WAIT = 60;
    // Stop starting requests after this many seconds. With the background
    // sender's 15-second request limit a run ends well inside its lease.
    private const RUN_BUDGET = 15;
    // If the worker never runs (WP-Cron off), the queue never empties.
    // Repeat the refusal line at most once a day there.
    private const REFUSAL_LOG_INTERVAL = 86400;
    // Sends of an event on its own that Meta answers without counting it,
    // before the event is dropped.
    private const UNCOUNTED_ATTEMPTS = 3;
    // Requests in one run. A healthy run needs one per partner agent; more
    // means batches are being split, so pause before going on.
    private const MAX_REQUESTS = 32;
    // The settings that decide where events go.
    private const SETTINGS_OPTIONS = array( FacebookPluginConfig::SETTINGS_KEY, FacebookPluginConfig::FBL4B_SETTINGS_KEY, FacebookPluginConfig::OLD_SETTINGS_KEY );

    // Events a full queue keeps longest. Everything else is low priority.
    private const HIGH_PRIORITY_EVENTS   = array( 'Purchase', 'Lead', 'CompleteRegistration', 'Subscribe', 'StartTrial', 'SubmitApplication', 'Schedule', 'Contact', 'Donate' );
    private const MEDIUM_PRIORITY_EVENTS = array( 'AddToCart', 'InitiateCheckout', 'AddPaymentInfo', 'AddToWishlist', 'CustomizeProduct', 'FindLocation' );

    /**
     * Durable store.
     *
     * @var CapiRetryStore
     */
    private $store;

    /**
     * Retry diagnostics.
     *
     * @var Logger
     */
    private $logger;

    /**
     * Background transport.
     *
     * @var CircuitBreakerAwareSyncCapiSender
     */
    private $sender;

    /**
     * Whether a failed schedule will be retried when the request ends.
     *
     * @var bool
     */
    private $retry_at_shutdown = false;

    /**
     * Configures the worker dependencies.
     *
     * @param CapiRetryStore                    $store  The bounded retry store.
     * @param Logger                            $logger Safe queue diagnostics.
     * @param CircuitBreakerAwareSyncCapiSender $sender The background transport.
     */
    public function __construct( CapiRetryStore $store, Logger $logger, CircuitBreakerAwareSyncCapiSender $sender ) {
        $this->store  = $store;
        $this->logger = $logger;
        $this->sender = $sender;
    }

    /**
     * Creates the queue for the current site.
     *
     * @return self
     */
    public static function create() {
        $logger = new Logger();
        return new self( new CapiRetryStore(), $logger, new CircuitBreakerAwareSyncCapiSender( $logger, '', null, true ) );
    }

    /**
     * Registers the worker and connection lifecycle.
     *
     * @return void
     */
    public function register() {
        add_action( self::HOOK, array( $this, 'drain' ) );
        foreach ( self::SETTINGS_OPTIONS as $option ) {
            add_action( 'update_option_' . $option, array( $this, 'connection_changed' ), 10, 3 );
            add_action( 'add_option_' . $option, array( $this, 'clear' ), 10, 0 );
            add_action( 'delete_option_' . $option, array( $this, 'clear' ), 10, 0 );
        }
    }

    /**
     * Maps an event name to its place in a full queue.
     *
     * @param mixed $event_name The event's name.
     * @return int One of the CapiRetryStore::PRIORITY_* values.
     */
    public static function priority_of( $event_name ) {
        if ( in_array( $event_name, self::HIGH_PRIORITY_EVENTS, true ) ) {
            return CapiRetryStore::PRIORITY_HIGH;
        }
        if ( in_array( $event_name, self::MEDIUM_PRIORITY_EVENTS, true ) ) {
            return CapiRetryStore::PRIORITY_MEDIUM;
        }
        return CapiRetryStore::PRIORITY_LOW;
    }

    /**
     * Purges queued data when connection credentials or destination change.
     *
     * @param mixed  $previous Previous settings value.
     * @param mixed  $current  New settings value.
     * @param string $option   Option name.
     * @return void
     */
    public function connection_changed( $previous, $current, $option ) {
        $keys = array(
            FacebookPluginConfig::SETTINGS_KEY       => array( FacebookPluginConfig::PIXEL_ID_KEY, FacebookPluginConfig::ACCESS_TOKEN_KEY, FacebookPluginConfig::IS_FBE_INSTALLED_KEY ),
            FacebookPluginConfig::FBL4B_SETTINGS_KEY => array( FacebookPluginConfig::FBL4B_PIXEL_ID_KEY, FacebookPluginConfig::FBL4B_ACCESS_TOKEN_KEY ),
            FacebookPluginConfig::OLD_SETTINGS_KEY   => array( FacebookPluginConfig::OLD_PIXEL_ID_KEY, FacebookPluginConfig::OLD_ACCESS_TOKEN_KEY ),
        );
        foreach ( $keys[ $option ] ?? array() as $key ) {
            if ( ( $previous[ $key ] ?? '' ) !== ( $current[ $key ] ?? '' ) ) {
                $this->clear();
                return;
            }
        }
    }

    /**
     * Clears retained events without revoking the worker lease.
     *
     * @return void
     */
    public function clear() {
        $this->store->clear();
        $this->emptied();
    }

    /**
     * Logs that events could not be queued, once per outage: the next line
     * waits until the worker has emptied the queue.
     *
     * @return void
     */
    public function report_refused() {
        try {
            $logged = (int) get_option( self::REFUSAL_LOG_KEY, 0 );
            if ( $logged > time() - self::REFUSAL_LOG_INTERVAL ) {
                return;
            }
            // Concurrent requests can all get this far; only one wins the claim.
            if ( $this->store->claim_refusal_log( self::REFUSAL_LOG_INTERVAL ) ) {
                $this->logger->error( '[Facebook Pixel for WordPress] CAPI retry queue could not accept all events. Further refusals are not logged until the queue empties.' );
            }
        } catch ( \Throwable $error ) {
            // Logging must never break a storefront request.
            return;
        }
    }

    /**
     * Forgets retry state once nothing is waiting.
     *
     * @return void
     */
    private function emptied() {
        delete_transient( self::BACKOFF_KEY );
        delete_option( self::REFUSAL_LOG_KEY );
    }

    /**
     * Cleans up retry state on single-site or network-wide deactivation.
     *
     * @param bool $network_wide Whether the plugin was deactivated for the network.
     * @return void
     */
    public static function deactivate( $network_wide = false ) {
        if ( $network_wide && is_multisite() ) {
            $offset = 0;
            do {
                $sites = get_sites(
                    array(
                        'fields' => 'ids',
                        'number' => 100,
                        'offset' => $offset,
                    )
                );
                foreach ( $sites as $site ) {
                    switch_to_blog( $site );
                    try {
                        self::deactivate();
                    } finally {
                        restore_current_blog();
                    }
                }
                $site_count = count( $sites );
                $offset    += $site_count;
            } while ( 100 === $site_count );
            return;
        }
        self::create()->clear();
        wp_clear_scheduled_hook( self::HOOK );
    }

    /**
     * Persist events after consent and the outbound event filter have run.
     *
     * @param Event[] $events Filtered events.
     * @param string  $agent  Original request agent (not a credential).
     * @return string[] IDs accepted into durable storage.
     */
    public function enqueue( array $events, $agent ) {
        $pixel = (string) FacebookWordpressOptions::get_active_pixel_id();
        $token = (string) FacebookWordpressOptions::get_active_access_token();
        if ( '' === $pixel || '' === $token ) {
            return array();
        }
        // Bind each row to the connection without storing the access token.
        $scope = self::connection_scope( $pixel, $token );
        $rows  = array();
        foreach ( $events as $event ) {
            if ( ! $event instanceof Event || ! is_string( $event->getEventId() ) || '' === $event->getEventId() ) {
                continue;
            }
            $id = $event->getEventId();
            // No raw matching fields, payloads or access tokens in cron args,
            // logs, or plaintext WordPress options.
            try {
                $payload = self::seal(
                    array(
                    'event' => $event->normalize(),
                    'agent' => $agent,
                    ),
                    $scope,
                    $id
                );
                if ( null !== $payload ) {
                    $rows[] = array(
                        'id'       => $id,
                        'payload'  => $payload,
                        // Stored in clear so a full queue can choose what to
                        // drop without decrypting rows; it is only a rank.
                        'priority' => self::priority_of( $event->getEventName() ),
                    );
                }
            } catch ( \Throwable $error ) {
                // A malformed event must not block other events in the batch.
                continue;
            }
        }
        if ( ! $rows ) {
            return array();
        }
        $ids = $this->store->add( $scope, $rows );
        if ( $ids ) {
            // The write already succeeded. If scheduling fails, a later
            // enqueue restores it before the rows expire.
            $this->schedule( self::FIRST_DELAY );
        }
        return $ids;
    }

    /**
     * Checks whether an event is already durably pending for this connection.
     *
     * @param string $id Stable event ID.
     * @return bool
     */
    public static function is_pending( $id ) {
        $pixel = (string) FacebookWordpressOptions::get_active_pixel_id();
        $token = (string) FacebookWordpressOptions::get_active_access_token();
        return '' !== $pixel && '' !== $token && ( new CapiRetryStore() )->contains( self::connection_scope( $pixel, $token ), $id );
    }

    /**
     * Sends waiting events with one lease per site, then schedules the next
     * run only if rows remain.
     *
     * @return void
     */
    public function drain() {
        // WP-Cron removed this run's event before calling it. If the run dies
        // (a fatal error, or the host stops it), schedule the next one when
        // the request ends.
        $finished = false;
        $this->at_shutdown(
            function () use ( &$finished ) {
                if ( ! $finished ) {
                    $this->schedule( self::BASE_BACKOFF );
                }
            }
        );
        try {
            $next_run = $this->start();
        } catch ( \Throwable $error ) {
            $this->logger->error( '[Facebook Pixel for WordPress] The CAPI retry worker could not complete its batch.' );
            $next_run = self::BASE_BACKOFF;
        }
        if ( null !== $next_run ) {
            $this->schedule( $next_run );
        }
        $finished = true;
    }

    /**
     * Loads the current settings, takes the site lease and runs.
     *
     * @return int|null Seconds until the next run, or null for none.
     */
    private function start() {
        $this->clear_legacy_schedule();
        // Other cron events may have run first in this request. Load the
        // settings as stored now, and make sure they didn't change while
        // loading, so the credentials match the baseline the run checks.
        $settings = $this->store->fingerprint( self::SETTINGS_OPTIONS );
        if ( null === $settings ) {
            return self::BASE_BACKOFF;
        }
        self::reload_settings();
        $pixel = (string) FacebookWordpressOptions::get_active_pixel_id();
        $token = (string) FacebookWordpressOptions::get_active_access_token();
        $after = $this->store->fingerprint( self::SETTINGS_OPTIONS );
        if ( $after !== $settings ) {
            // Changed while loading: start over. Unreadable: wait.
            return null === $after ? self::BASE_BACKOFF : 0;
        }
        if ( '' === $pixel || '' === $token ) {
            // Nothing can be sent. Disconnecting clears the queue through the
            // settings hooks; if the settings only failed to load, the rows
            // stay for a later run. They expire on their own either way.
            return false === $this->store->pending() ? null : self::MAX_BACKOFF;
        }

        $scope = self::connection_scope( $pixel, $token );
        $lease = $this->store->acquire( 'site' );
        if ( null === $lease ) {
            // The lease holder schedules the next run when it finishes. This
            // check covers a holder that died before it could.
            return self::LEASE_WAIT;
        }
        try {
            return $this->run( $scope, $settings );
        } finally {
            $this->store->release( 'site', $lease );
        }
    }

    /**
     * Sends the destination's rows in batches of up to MAX_BATCH events.
     *
     * Meta rejects a whole request when one event is invalid, so a rejected
     * batch is split in two and each half is tried, until the bad event is
     * isolated and dropped. A run that stops during that search saves the
     * size it reached, so the next run resumes it.
     *
     * An event that Meta answers for without counting it, even on its own, is
     * set aside: later runs send it alone after every other event, so it can't
     * hold them up, and drop it after UNCOUNTED_ATTEMPTS such answers.
     *
     * @param string $scope    Destination namespace.
     * @param string $settings Fingerprint of the settings the scope came from.
     * @return int|null Seconds until the next run, or null when the queue is empty.
     */
    private function run( $scope, $settings ) {
        $state = get_transient( self::BACKOFF_KEY );
        if ( ! is_array( $state ) || ( $state['scope'] ?? '' ) !== $scope ) {
            $state = array();
        }
        $limit     = max( 1, min( self::MAX_BATCH, (int) ( $state['limit'] ?? self::MAX_BATCH ) ) );
        $uncounted = self::uncounted( $state );
        // Read before the rows, so a clear() after this point is caught by
        // the check before each request.
        $generation = $this->store->generation();
        // Read even during backoff so retention is enforced independently
        // of attempts. When WP-Cron cannot run, expired rows aren't sent.
        $rows = null === $generation ? null : $this->store->read( $scope );
        if ( null === $rows ) {
            // A failed read says nothing about whether rows are waiting.
            $this->logger->error( '[Facebook Pixel for WordPress] The CAPI retry worker could not read its queue.' );
            return $this->back_off( $scope, $state, $limit, $uncounted );
        }
        if ( ! $rows ) {
            return $this->nothing_left();
        }
        $wait = (int) ( $state['next'] ?? 0 ) - time();
        if ( 0 < $wait ) {
            return $wait;
        }
        $revisions = array_column( $rows, 'revision', 'id' );
        foreach ( $uncounted as $id => $entry ) {
            // Attempts count for the version of the event they were made with.
            if ( ( $revisions[ $id ] ?? null ) !== $entry[0] ) {
                unset( $uncounted[ $id ] );
            }
        }
        $events = $this->open( $scope, $rows );
        if ( null === $events ) {
            return $this->back_off( $scope, $state, $limit, $uncounted );
        }

        // Fresh events go first, grouped by agent in the order of each
        // agent's first fresh event (rows come highest priority first), then
        // set-aside events one at a time. A search the last run didn't finish
        // continues in the first batch.
        $fresh = array();
        $aside = array();
        foreach ( $events as $item ) {
            if ( isset( $uncounted[ $item[1]->getEventId() ] ) ) {
                $aside[] = self::batch( $item[0], array( $item[1] ), false, false );
            } else {
                $fresh[ $item[0] ][] = $item[1];
            }
        }
        $batches = array();
        $size    = $limit;
        foreach ( $fresh as $agent => $list ) {
            while ( $list ) {
                $batches[] = self::batch( (string) $agent, array_splice( $list, 0, $size ), true, $size < self::MAX_BATCH );
                $size      = self::MAX_BATCH;
            }
        }
        $batches = array_merge( $batches, $aside );

        $deadline = $this->clock() + self::RUN_BUDGET;
        $requests = 0;
        $tried    = array();
        while ( $batches ) {
            $front = $batches[0];
            // Only an unfinished search carries its size to the next run.
            $resume = $front['search'] ? count( $front['events'] ) : self::MAX_BATCH;
            $late   = $this->clock() >= $deadline;
            if ( self::MAX_REQUESTS <= $requests || ( $late && ! $front['fresh'] ) ) {
                // Splitting is making many requests, or only set-aside events
                // are left: wait before going on.
                $this->save_state( $scope, $resume, 0, time() + self::BASE_BACKOFF, $uncounted );
                return self::BASE_BACKOFF;
            }
            if ( $late ) {
                $this->save_state( $scope, $resume, 0, 0, $uncounted );
                return 0;
            }
            $now_settings   = $this->store->fingerprint( self::SETTINGS_OPTIONS );
            $now_generation = null === $now_settings ? null : $this->store->generation();
            if ( null === $now_generation ) {
                return $this->back_off( $scope, $state, $resume, $uncounted );
            }
            if ( $now_settings !== $settings || $now_generation !== $generation ) {
                // The settings changed or the queue was cleared during the
                // run, so these rows must not be sent. A new run starts over
                // with the stored settings.
                return 0;
            }
            array_shift( $batches );
            $batch = $front['events'];
            foreach ( $batch as $event ) {
                $tried[ $event->getEventId() ] = true;
            }
            ++$requests;
            $result = $this->sender->send( $batch, true, $front['agent'] );
            $ids    = ReleaseSignalsAjax::acknowledged_event_ids( $batch, $result );
            if ( $ids ) {
                foreach ( $ids as $id ) {
                    unset( $uncounted[ $id ] );
                    $this->delivered( $id );
                }
                if ( ! $this->store->delete( $scope, $ids, $revisions ) ) {
                    // Meta would discard a resend as a duplicate, but don't
                    // resend them on every run.
                    return $this->could_not_update( $scope, $state, $resume, $uncounted );
                }
                $state = array();
                continue;
            }

            $status = $result['status'] ?? '';
            if ( in_array( $status, array( 'auth_blocked', 'retryable', 'failed' ), true ) ) {
                // Not caused by the events: wait and retry the same rows.
                return $this->back_off( $scope, $state, $resume, $uncounted );
            }
            if ( count( $batch ) > 1 ) {
                // A rejection or partial count doesn't say which events
                // worked. Try each half; the second only after the first.
                $half = (int) ceil( count( $batch ) / 2 );
                array_unshift(
                    $batches,
                    self::batch( $front['agent'], array_slice( $batch, 0, $half ), $front['fresh'], true ),
                    self::batch( $front['agent'], array_slice( $batch, $half ), $front['fresh'], true )
                );
                continue;
            }
            $id = $batch[0]->getEventId();
            if ( 'rejected' !== $status ) {
                // Meta answered without counting this event on its own.
                $count            = 1 + ( $uncounted[ $id ][1] ?? 0 );
                $uncounted[ $id ] = array( $revisions[ $id ] ?? '', $count );
                if ( $count < self::UNCOUNTED_ATTEMPTS ) {
                    continue;
                }
            }
            if ( ! $this->store->delete( $scope, array( $id ), $revisions ) ) {
                return $this->could_not_update( $scope, $state, $resume, $uncounted );
            }
            unset( $uncounted[ $id ] );
            $this->logger->error(
                'rejected' === $status
                    ? '[Facebook Pixel for WordPress] A CAPI retry event was rejected.'
                    : '[Facebook Pixel for WordPress] A CAPI retry event was dropped because Meta did not count it.'
            );
        }

        // Rows can arrive while a run sends. Run again at once for those, but
        // wait if a row this run already sent is still stored (an event Meta
        // didn't count), or every run would resend it at once.
        $remaining = $this->store->read( $scope );
        if ( null === $remaining ) {
            $this->save_state( $scope, self::MAX_BATCH, 0, time() + self::BASE_BACKOFF, $uncounted );
            return self::BASE_BACKOFF;
        }
        if ( ! $remaining ) {
            return $this->nothing_left();
        }
        $ids       = array_column( $remaining, 'id' );
        $uncounted = array_intersect_key( $uncounted, array_flip( $ids ) );
        foreach ( $ids as $id ) {
            if ( isset( $tried[ $id ] ) ) {
                $this->save_state( $scope, self::MAX_BATCH, 0, time() + self::BASE_BACKOFF, $uncounted );
                return self::BASE_BACKOFF;
            }
        }
        $this->save_state( $scope, self::MAX_BATCH, 0, 0, $uncounted );
        return 0;
    }

    /**
     * Tells listeners Meta has an event, whether or not its row can be
     * deleted; they must handle hearing it twice. A failing listener must
     * not keep the row, or the event would be sent again and again.
     *
     * @param string $id Event ID.
     * @return void
     */
    private function delivered( $id ) {
        try {
            do_action( 'facebook_pixel_deferred_event_sent', $id );
        } catch ( \Throwable $error ) {
            $this->logger->error( '[Facebook Pixel for WordPress] A listener failed after a CAPI retry event was delivered.' );
        }
    }

    /**
     * Describes one request's worth of events.
     *
     * @param string  $agent  Partner agent.
     * @param Event[] $events Events to send together.
     * @param bool    $fresh  False for a set-aside event.
     * @param bool    $search Whether the batch is part of a split search.
     * @return array
     */
    private static function batch( $agent, array $events, $fresh, $search ) {
        return array(
            'agent'  => (string) $agent,
            'events' => $events,
            'fresh'  => $fresh,
            'search' => $search,
        );
    }

    /**
     * Ends a run that found no rows for the active connection. Rows of
     * another connection mean the settings changed without the queue being
     * cleared, or couldn't be read: check again until those rows expire.
     *
     * @return int|null
     */
    private function nothing_left() {
        if ( false === $this->store->pending() ) {
            $this->emptied();
            return null;
        }
        return self::MAX_BACKOFF;
    }

    /**
     * Backs off after the queue could not be written, so rows that should
     * have left it aren't sent again at once.
     *
     * @param string $scope     Destination namespace.
     * @param array  $state     Previous retry state.
     * @param int    $limit     Batch size to resume with.
     * @param array  $uncounted Events Meta answered for without counting.
     * @return int
     */
    private function could_not_update( $scope, array $state, $limit, array $uncounted ) {
        $this->logger->error( '[Facebook Pixel for WordPress] The CAPI retry worker could not update its queue.' );
        return $this->back_off( $scope, $state, $limit, $uncounted );
    }

    /**
     * Reads the events Meta answered for without counting, with how many
     * times that happened, from the saved retry state.
     *
     * @param array $state Saved retry state.
     * @return array<string, array{0: string, 1: int}> Revision and count per event ID.
     */
    private static function uncounted( array $state ) {
        $uncounted = array();
        foreach ( is_array( $state['uncounted'] ?? null ) ? $state['uncounted'] : array() as $id => $entry ) {
            if ( is_array( $entry ) && is_string( $entry[0] ?? null ) && is_int( $entry[1] ?? null ) && 0 < $entry[1] ) {
                $uncounted[ $id ] = array( $entry[0], $entry[1] );
            }
        }
        return $uncounted;
    }

    /**
     * Decrypts rows into events with their partner agents, keeping read
     * order, and discards rows that cannot be read.
     *
     * @param string $scope Destination namespace.
     * @param array  $rows  Rows from the current destination.
     * @return array|null Pairs of partner agent and event, in read order, or
     *                    null when unreadable rows could not be removed.
     */
    private function open( $scope, array $rows ) {
        $events  = array();
        $invalid = array();
        foreach ( $rows as $row ) {
            $data = self::unseal( $row['payload'], $scope, $row['id'] );
            if ( ! $data || ( $data['event']['event_id'] ?? null ) !== $row['id'] || ! is_string( $data['agent'] ?? null ) ) {
                $invalid[] = $row['id'];
                continue;
            }
            $events[] = array( $data['agent'], self::stored_event( $data['event'] ) );
        }
        if ( $invalid ) {
            if ( ! $this->store->delete( $scope, $invalid, array_column( $rows, 'revision', 'id' ) ) ) {
                $this->logger->error( '[Facebook Pixel for WordPress] The CAPI retry worker could not update its queue.' );
                return null;
            }
            $this->logger->error( '[Facebook Pixel for WordPress] Unreadable CAPI retry entries discarded.' );
        }
        return $events;
    }

    /**
     * Wraps a stored payload so it is sent exactly as it was first normalized.
     *
     * @param array $payload Original normalized event.
     * @return Event
     */
    private static function stored_event( array $payload ) {
        return new class( $payload ) extends Event {
            /**
             * Exact normalized request payload.
             *
             * @var array
             */
            private $payload;

            /**
             * Stores the payload without re-normalizing it.
             *
             * @param array $payload Original event payload.
             */
            public function __construct( array $payload ) {
                parent::__construct(
                    array(
                        'event_id'   => $payload['event_id'],
                        'event_name' => $payload['event_name'] ?? null,
                    )
                );
                $this->payload = $payload;
            }

            /**
             * Returns the original normalized event.
             *
             * @return array
             */
            public function normalize() {
                return $this->payload;
            }
        };
    }

    /**
     * Records a failed attempt and returns the delay before the next run.
     *
     * @param string $scope     Destination namespace.
     * @param array  $state     Previous retry state.
     * @param int    $limit     Current batch size.
     * @param array  $uncounted Events Meta answered for without counting.
     * @return int
     */
    private function back_off( $scope, array $state, $limit, array $uncounted = array() ) {
        $attempt = min( 5, 1 + (int) ( $state['attempt'] ?? 0 ) );
        $delay   = min( self::MAX_BACKOFF, self::BASE_BACKOFF * ( 2 ** ( $attempt - 1 ) ) + wp_rand( 0, 15 ) );
        $this->save_state( $scope, $limit, $attempt, time() + $delay, $uncounted );
        return $delay;
    }

    /**
     * Keeps the batch size, backoff and uncounted events between runs, or
     * forgets them once all are back to normal.
     *
     * @param string $scope     Destination namespace.
     * @param int    $limit     Current batch size.
     * @param int    $attempt   Consecutive failed attempts.
     * @param int    $next      Unix time before which no request is made.
     * @param array  $uncounted Events Meta answered for without counting.
     * @return void
     */
    private function save_state( $scope, $limit, $attempt = 0, $next = 0, array $uncounted = array() ) {
        if ( self::MAX_BATCH <= $limit && 0 === $attempt && $next <= time() && ! $uncounted ) {
            delete_transient( self::BACKOFF_KEY );
            return;
        }
        set_transient(
            self::BACKOFF_KEY,
            array(
                'scope'     => $scope,
                'limit'     => $limit,
                'attempt'   => $attempt,
                'next'      => $next,
                'uncounted' => $uncounted,
            ),
            // As long as a row can wait, so infrequent WP-Cron runs keep it.
            self::RETENTION_SECONDS
        );
    }

    /**
     * Schedules a one-off run unless one is already waiting. If that fails,
     * tries once more when the request ends.
     *
     * @param int $delay Seconds from now.
     * @return bool Whether a run is scheduled.
     */
    private function schedule( $delay ) {
        if ( $this->try_schedule( $delay ) ) {
            return true;
        }
        if ( ! $this->retry_at_shutdown ) {
            $this->retry_at_shutdown = true;
            $this->at_shutdown(
                function () use ( $delay ) {
                    $this->retry_at_shutdown = false;
                    if ( ! $this->try_schedule( $delay ) ) {
                        $this->logger->error( '[Facebook Pixel for WordPress] Could not schedule the CAPI retry worker.' );
                    }
                }
            );
        }
        return false;
    }

    /**
     * Schedules a one-off run unless one is already waiting.
     *
     * @param int $delay Seconds from now.
     * @return bool Whether a run is scheduled.
     */
    private function try_schedule( $delay ) {
        try {
            $next = wp_next_scheduled( self::HOOK );
            if ( false !== $next && $next > time() ) {
                return true;
            }
            // Scheduling writes the whole cron option. This request read it
            // when it began: a due run may have removed its event since, and
            // other requests may have added theirs. Start from the stored one.
            self::reload_cron();
            if ( false !== wp_next_scheduled( self::HOOK ) || wp_schedule_single_event( time() + max( 0, (int) $delay ), self::HOOK ) ) {
                return true;
            }
            // Requests that schedule the same run at the same moment write the
            // same value, and WordPress reports the second write as a failure.
            self::reload_cron();
            return false !== wp_next_scheduled( self::HOOK );
        } catch ( \Throwable $error ) {
            return false;
        }
    }

    /**
     * Runs a callback when the request ends; separate so tests can run it.
     *
     * @param callable $callback Callback.
     * @return void
     */
    protected function at_shutdown( callable $callback ) {
        register_shutdown_function( $callback );
    }

    /**
     * Reloads the connection settings from the database.
     *
     * @return void
     */
    private static function reload_settings() {
        foreach ( self::SETTINGS_OPTIONS as $option ) {
            wp_cache_delete( $option, 'options' );
        }
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        FacebookWordpressOptions::reload_connection_settings();
    }

    /**
     * Makes the next cron lookup read the database instead of the copy of
     * the autoloaded options this request loaded.
     *
     * @return void
     */
    private static function reload_cron() {
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'cron', 'options' );
    }

    /**
     * Removes the 30-second recurring event that earlier builds scheduled.
     * WordPress keeps rescheduling a recurring event from its saved interval,
     * even with the queue empty or the plugin's folder removed.
     *
     * @return void
     */
    private function clear_legacy_schedule() {
        if ( false !== wp_get_schedule( self::HOOK ) ) {
            wp_clear_scheduled_hook( self::HOOK );
        }
    }

    /**
     * Current time in seconds; separate so tests can control the run budget.
     *
     * @return float
     */
    protected function clock() {
        return microtime( true );
    }

    /**
     * Derives a queue namespace from the active connection credentials.
     *
     * @param string $pixel Destination Pixel ID.
     * @param string $token Active access token (not persisted).
     * @return string
     */
    private static function connection_scope( $pixel, $token ) {
        return hash_hmac( 'sha256', $pixel . ':' . $token, wp_salt( 'auth' ) );
    }

    /**
     * Authenticates and encrypts the queued event.
     *
     * @param array  $data  Normalized event and original partner agent.
     * @param string $pixel Destination Pixel ID.
     * @param string $id    Event identifier.
     * @return array|null Encrypted payload.
     */
    private static function seal( array $data, $pixel, $id ) {
        $json = wp_json_encode( $data, JSON_PRESERVE_ZERO_FRACTION );
        if ( false === $json ) {
            return null;
        }
        $iv  = random_bytes( 12 );
        $tag = '';
        $key = hash_hmac( 'sha256', 'facebook-pixel-capi-retry', wp_salt( 'auth' ), true );
        $raw = openssl_encrypt( $json, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $pixel . ':' . $id );
        if ( false === $raw ) {
            return null;
        }
        return array( 'ciphertext' => base64_encode( $iv . $tag . $raw ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext for storage.
    }

    /**
     * Opens a stored event only for its original destination.
     *
     * @param array  $payload Encrypted payload.
     * @param string $pixel   Destination Pixel ID.
     * @param string $id      Event identifier.
     * @return array|null Original event and partner agent.
     */
    private static function unseal( array $payload, $pixel, $id ) {
        $raw = base64_decode( $payload['ciphertext'] ?? '', true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext from storage.
        if ( false === $raw || strlen( $raw ) <= 28 ) {
            return null;
        }
        $key  = hash_hmac( 'sha256', 'facebook-pixel-capi-retry', wp_salt( 'auth' ), true );
        $json = openssl_decrypt( substr( $raw, 28 ), self::CIPHER, $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), $pixel . ':' . $id );
        return false === $json ? null : json_decode( $json, true );
    }
}
