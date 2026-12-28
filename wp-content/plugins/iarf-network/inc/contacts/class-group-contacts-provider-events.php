<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/notifications/after-response.php';

/**
 * Change events from providers, and the small batch of work they leave for
 * after the response.
 *
 * The listener does no provider work: it queues an erased record, or marks
 * the provider's official groups due for a reconcile, at most once per
 * provider in a request. The batch then runs after the response has gone,
 * when the server can finish it and it is safe: a few erasures and one
 * group, and the rest is left to cron. Where the response cannot be finished,
 * cron takes the batch at once.
 */
final class IARF_Group_Contacts_Provider_Events {
    public const CHANGED_ACTION = 'iarf_group_contacts_provider_changed';
    private const KINDS = [ 'changed', 'deleted', 'erased' ];
    private const AFTER_RESPONSE_ERASURES = 20;
    private const AFTER_RESPONSE_GROUPS = 1;
    private const AFTER_RESPONSE_BUDGET = 25;
    private const CRON_DELAY = 30;
    private const FATAL = [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ];

    /** @var bool Whether an event in this request left work for after the response. */
    private static $owed = false;

    public static function register_hooks(): void {
        add_action( self::CHANGED_ACTION, [ __CLASS__, 'on_changed' ], 10, 4 );
    }

    /**
     * A provider record was changed, deleted or erased. Fired by the
     * provider after its data is durable. Never throws: the provider's own
     * write must not fail because of the Network.
     *
     * @param mixed $provider
     * @param mixed $type
     * @param mixed $id
     * @param mixed $kind
     */
    public static function on_changed( $provider = null, $type = null, $id = null, $kind = null ): void {
        try {
            if ( ! is_string( $provider ) || ! is_string( $type ) || ! is_string( $id ) || ! is_string( $kind ) ) return;
            if ( ! preg_match( IARF_Group_Contacts_Providers::KEY_PATTERN, $provider ) ) return;
            if ( null === IARF_Group_Contacts_Provider_Calls::ref_key( [ 'type' => $type, 'id' => $id ] ) ) return;
            if ( ! in_array( $kind, self::KINDS, true ) ) return;
            if ( ! IARF_Group_Contacts_Schema::is_current() ) return;
            if ( null === IARF_Group_Contacts_Providers::get( $provider ) ) return;

            if ( 'erased' === $kind ) self::queue_erasure( $provider, $type, $id );
            // Every change asks: a group that a run claimed since the last one is owed again.
            IARF_Group_Contacts_Official_Store::mark_provider_due( $provider );
            self::owe_work();
        } catch ( \Throwable $failure ) {
            IARF_Group_Contacts_Providers::log_once( 'event', 'iarf-network: group contacts: a provider change event could not be recorded (' . get_class( $failure ) . ').' );
        }
    }

    /**
     * The batch an event left, once the response has gone: a few erasures and
     * one group, then cron for the rest. Nothing runs after a fatal error, or
     * while a transaction is open on the connection: one another plugin left
     * open must never be committed by ours. Then cron is only scheduled.
     */
    public static function run_after_response(): void {
        if ( ! self::$owed ) return;
        self::$owed = false;
        try {
            if ( self::safe_to_work() ) {
                IARF_Group_Contacts_Reconcile::process_erasures( self::AFTER_RESPONSE_ERASURES );
                IARF_Group_Contacts_Reconcile::run_due( self::AFTER_RESPONSE_GROUPS, self::AFTER_RESPONSE_BUDGET );
            }
            IARF_Group_Contacts_Reconcile::schedule( self::CRON_DELAY );
        } catch ( \Throwable $failure ) {
            IARF_Group_Contacts_Providers::log_once( 'after-response', 'iarf-network: group contacts: the reconcile after the response stopped (' . get_class( $failure ) . ').' );
        }
    }

    /**
     * Owes the batch once per request. It is collected for the run after the
     * response (the pattern of the chat pushes); where that run is not
     * available, cron is scheduled at once instead.
     */
    private static function owe_work(): void {
        if ( self::$owed ) return;
        self::$owed = true;
        if ( ! iarf_run_after_response( [ __CLASS__, 'run_after_response' ] ) ) {
            IARF_Group_Contacts_Reconcile::schedule( self::CRON_DELAY );
        }
    }

    /** Forget this request's state: for tests only. */
    public static function reset_for_tests(): void {
        self::$owed = false;
    }

    private static function queue_erasure( string $provider, string $type, string $id ): void {
        global $wpdb;
        $queued = $wpdb->query( $wpdb->prepare(
            'INSERT IGNORE INTO %i ( provider, external_type, external_id, queued_at, attempts ) VALUES ( %s, %s, %s, %s, 0 )',
            IARF_Group_Contacts_Schema::table( 'erasures' ),
            $provider,
            $type,
            $id,
            IARF_Group_Contacts_Store::now()
        ) );
        // The id stays out of the log: it names someone who asked to be erased.
        if ( false === $queued ) {
            IARF_Group_Contacts_Providers::log_once( 'erasure-queue', "iarf-network: group contacts: an erasure from provider {$provider} (type {$type}) could not be queued." );
        }
    }

    private static function is_mariadb(): bool {
        global $wpdb;
        if ( ! method_exists( $wpdb, 'db_server_info' ) ) return false;
        return false !== stripos( (string) $wpdb->db_server_info(), 'mariadb' );
    }

    /**
     * Whether the end-of-request work may run now, with no transaction open. MariaDB reports every open
     * transaction in @@in_transaction. MySQL has no such variable, so there the plugin's own transactions decide.
     */
    private static function safe_to_work(): bool {
        global $wpdb;
        $error = error_get_last();
        if ( null !== $error && in_array( $error['type'], self::FATAL, true ) ) return false;
        if ( ! self::is_mariadb() ) {
            return ! IARF_Group_Contacts_Store::in_transaction();
        }
        $suppressed = $wpdb->suppress_errors( true );
        $open = $wpdb->get_var( 'SELECT @@in_transaction' );
        $failed = '' !== (string) $wpdb->last_error;
        $wpdb->suppress_errors( $suppressed );
        return ! $failed && null !== $open && '0' === (string) $open;
    }
}
