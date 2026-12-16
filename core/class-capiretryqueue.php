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
 */
class CapiRetryQueue {
    const HOOK                 = 'fbpix_retry_capi_events';
    const INTERVAL             = 'fbpix_capi_retry_interval';
    const BACKOFF_KEY          = 'fbpix_capi_retry_backoff';
    const CIPHER               = 'aes-256-gcm';
    const RETENTION_SECONDS    = 3600;
    private const MAX_BACKOFF  = 300;
    private const TICK_SECONDS = 30;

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
        // phpcs:ignore WordPress.WP.CronInterval -- The constant above is a 30-second interval.
        add_filter( 'cron_schedules', array( $this, 'schedules' ) );
        add_action( self::HOOK, array( $this, 'drain' ) );
        foreach ( array( FacebookPluginConfig::SETTINGS_KEY, FacebookPluginConfig::FBL4B_SETTINGS_KEY, FacebookPluginConfig::OLD_SETTINGS_KEY ) as $option ) {
            add_action( 'update_option_' . $option, array( $this, 'connection_changed' ), 10, 3 );
            add_action( 'add_option_' . $option, array( $this, 'clear' ), 10, 0 );
            add_action( 'delete_option_' . $option, array( $this, 'clear' ), 10, 0 );
        }
    }

    /**
     * Registers the retry tick interval.
     *
     * @param array $schedules Existing cron schedules.
     * @return array
     */
    public function schedules( $schedules ) {
        $schedules[ self::INTERVAL ] = array(
            'interval' => self::TICK_SECONDS,
            'display'  => __( 'Meta Pixel Conversions API retries', 'official-facebook-pixel' ),
        );
        return $schedules;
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
        delete_transient( self::BACKOFF_KEY );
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
                        'id'      => $id,
                        'payload' => $payload,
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
            try {
                if ( false === wp_next_scheduled( self::HOOK ) && ! wp_schedule_event( time() + 5, self::INTERVAL, self::HOOK ) ) {
                    $this->logger->error( '[Facebook Pixel for WordPress] Could not schedule the CAPI retry worker.' );
                }
            } catch ( \Throwable $error ) {
                // The write already succeeded. A later enqueue can restore the schedule.
                $this->logger->error( '[Facebook Pixel for WordPress] Could not schedule the CAPI retry worker.' );
            }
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
     * Sends at most one batch with one lease per site.
     *
     * @return void
     */
    public function drain() {
        $pixel = (string) FacebookWordpressOptions::get_active_pixel_id();
        $token = (string) FacebookWordpressOptions::get_active_access_token();
        if ( '' === $pixel || '' === $token ) {
            $this->clear();
            return;
        }

        $scope = self::connection_scope( $pixel, $token );
        $lease = $this->store->acquire( 'site' );
        if ( null === $lease ) {
            return;
        }
        try {
            // Read even during backoff so retention is enforced independently
            // of attempts. When WP-Cron cannot run, expired rows aren't sent.
            $rows = $this->store->read( $scope );
            if ( ! $rows ) {
                delete_transient( self::BACKOFF_KEY );
                return;
            }
            $state = get_transient( self::BACKOFF_KEY );
            if ( ! is_array( $state ) || ( $state['pixel'] ?? '' ) !== $scope ) {
                $state = array();
            }
            $seconds_until_retry = (int) ( $state['next'] ?? 0 ) - time();
            if ( 0 < $seconds_until_retry ) {
                return;
            }
            if ( hash_equals( $scope, self::connection_scope( (string) FacebookWordpressOptions::get_active_pixel_id(), (string) FacebookWordpressOptions::get_active_access_token() ) ) ) {
                $this->deliver( $scope, $rows, $state );
            }
        } catch ( \Throwable $error ) {
            $this->logger->error( '[Facebook Pixel for WordPress] The CAPI retry worker could not complete its batch.' );
        } finally {
            $this->store->release( 'site', $lease );
        }
    }

    /**
     * Retries one group with the same partner agent, preserving normalized values.
     *
     * @param string $pixel Destination Pixel ID.
     * @param array  $rows  Rows from the current destination.
     * @param array  $state Previous backoff state.
     * @return void
     */
    private function deliver( $pixel, array $rows, array $state ) {
        $events  = array();
        $invalid = array();
        $agent   = null;
        foreach ( $rows as $row ) {
            $data = self::unseal( $row['payload'], $pixel, $row['id'] );
            if ( ! $data || ( $data['event']['event_id'] ?? null ) !== $row['id'] || ! is_string( $data['agent'] ?? null ) ) {
                $invalid[] = $row['id'];
                continue;
            }
            if ( null !== $agent && $agent !== $data['agent'] ) {
                continue;
            }
            $agent    = $data['agent'];
            $events[] = new class( $data['event'] ) extends Event {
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
                        'event_name' => $payload['event_name'],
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
            if ( ! empty( $state['single'] ) ) {
                break;
            }
        }

        if ( $invalid ) {
            $this->store->delete( $pixel, $invalid );
            $this->logger->error( '[Facebook Pixel for WordPress] Unreadable CAPI retry entries discarded.' );
        }
        if ( ! $events ) {
            return;
        }

        $result = $this->sender->send( $events, true, $agent );
        $ids    = ReleaseSignalsAjax::acknowledged_event_ids( $events, $result );
        if ( $ids ) {
            $this->store->delete( $pixel, $ids );
            delete_transient( self::BACKOFF_KEY );
            foreach ( $ids as $id ) {
                do_action( 'facebook_pixel_deferred_event_sent', $id );
            }
            return;
        }

        $status = $result['status'] ?? '';
        if ( 'auth_blocked' === $status || 'retryable' === $status ) {
            $attempt = min( 5, 1 + (int) ( $state['attempt'] ?? 0 ) );
            $delay   = min( self::MAX_BACKOFF, self::TICK_SECONDS * ( 2 ** ( $attempt - 1 ) ) + wp_rand( 0, 15 ) );
            set_transient(
                self::BACKOFF_KEY,
                array(
                'pixel'   => $pixel,
                'attempt' => $attempt,
                'next'    => time() + $delay,
                'single'  => ! empty( $state['single'] ),
                ),
                self::MAX_BACKOFF * 2
            );
            return;
        }

        // A batch rejection or partial count doesn't say which rows worked.
        // Isolate events across ticks; never retry a terminal single rejection.
        if ( count( $events ) > 1 ) {
            set_transient(
                self::BACKOFF_KEY,
                array(
                'pixel'  => $pixel,
                'single' => true,
                ),
                self::MAX_BACKOFF * 2
            );
        } elseif ( 'rejected' === $status ) {
            $this->store->delete( $pixel, array( $events[0]->getEventId() ) );
            $this->logger->error( '[Facebook Pixel for WordPress] A CAPI retry event was rejected.' );
        } else {
            // No per-event acknowledgement: keep the row until retry or expiry.
            set_transient(
                self::BACKOFF_KEY,
                array(
                    'pixel' => $pixel,
                    'next'  => time() + self::TICK_SECONDS,
                ),
                self::MAX_BACKOFF * 2
            );
        }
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
