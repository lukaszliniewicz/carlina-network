<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The provider contract, version 1: another plugin on the same site that
 * offers an organisation's official records to official groups.
 *
 * The Network never names a provider. Its key, record types, ids and scope ids
 * are opaque strings; ids are strings on both sides. The reconcile reads a
 * provider; searches, links, proposals and stewards' changes call it too
 * (writes only through the writable interface below). Every call goes
 * through IARF_Group_Contacts_Provider_Calls, which checks every answer
 * against the contract.
 *
 * This file is loaded with the plugin, not by the autoloader, so a provider
 * that asks interface_exists() from the registration action finds the
 * interface and the registry together.
 */
interface IARF_Group_Contacts_Provider {
    public function key(): string;

    /** @return array{name:string, badge:string} */
    public function labels(): array;

    /** @return list<array{id:string,label:string,description:string}>|WP_Error */
    public function scopes(): array|WP_Error;

    /**
     * @param list<string>                         $scope_ids
     * @param list<array{type:string,id:string}>   $refs
     * @return array{items:list<array>, unknown_scopes:list<string>, missing:list<array>}|WP_Error
     */
    public function index( array $scope_ids, array $refs ): array|WP_Error;

    /**
     * @param list<array{type:string,id:string}> $refs  1 to 100
     * @param array{role:string,user_id:int}     $actor
     * @return array{items:list<array>, missing:list<array>}|WP_Error
     */
    public function records( array $refs, array $actor ): array|WP_Error;

    /**
     * @param string $kind 'person', 'organisation' or '' for both
     * @return list<array>|WP_Error
     */
    public function search( string $text, string $kind, array $actor, int $limit ): array|WP_Error;

    /** A link to the record in the provider for this user, or '' when they may not open it. */
    public function record_url( array $ref, int $user_id ): string;
}

/**
 * Writing to the provider, for stewards and site administrators (phase 3d).
 * A provider that implements only IARF_Group_Contacts_Provider is read-only:
 * groups mirror it, and nobody in a group writes to it.
 */
interface IARF_Group_Contacts_Writable_Provider extends IARF_Group_Contacts_Provider {
    /**
     * Change some of a record's fields, guarded by the revision the editor saw.
     *
     * @param array{type:string,id:string}   $ref
     * @param array<string,mixed>            $fields            Writable fields only; at least one.
     * @param array{role:string,user_id:int} $actor             site_admin or steward.
     * @return array<string,mixed>|WP_Error The record as records() gives it, after the write.
     */
    public function update( array $ref, array $fields, int $expected_revision, array $actor ): array|WP_Error;

    /**
     * Create a record in one of the provider's scopes.
     *
     * @param string                         $kind        'person' or 'organisation'
     * @param array<string,mixed>            $fields      Writable fields; display_name required.
     * @param array{role:string,user_id:int} $actor       site_admin or steward.
     * @param bool                           $confirm_new Create even when the provider finds a likely duplicate.
     * @return array<string,mixed>|WP_Error The new record as records() gives it.
     */
    public function create( string $kind, array $fields, string $scope_id, array $actor, bool $confirm_new ): array|WP_Error;
}

/**
 * The providers registered on this site, filled once per request.
 *
 * A provider registers from REGISTER_ACTION only, which the registry fires at
 * init, or on an earlier get() or all() after plugins_loaded, with this class's
 * name and the contract version. A provider checks the version first and does
 * nothing unless it implements that version.
 *
 * Filled at init in every request, not only when the Network asks: a provider
 * hooks its change events and filters from its registration callback, and a
 * request that only edits the provider's records never asks the registry, so
 * its events would otherwise be fired with nobody listening.
 */
final class IARF_Group_Contacts_Providers {
    public const CONTRACT_VERSION = 1;
    public const REGISTER_ACTION  = 'iarf_group_contacts_register_providers';
    // Provider keys and record types.
    public const KEY_PATTERN = '/^[a-z0-9_]{1,40}$/';
    // Record ids and scope ids.
    public const ID_PATTERN = '/^[A-Za-z0-9_.:-]{1,64}$/';

    /** @var array<string,IARF_Group_Contacts_Provider> */
    private static $providers = [];
    private static $filled = false;
    /** @var array<string,bool> What was logged in this request, so each fault is logged once. */
    private static $logged = [];

    public static function register_hooks(): void {
        add_action( 'init', [ __CLASS__, 'fill_at_init' ], 1 );
    }

    /** The init callback: fills the registry, so every provider's hooks are live. */
    public static function fill_at_init(): void {
        self::fill();
    }

    /** True when registered; false for a bad key, a key taken, or not a provider. */
    public static function register( IARF_Group_Contacts_Provider $provider ): bool {
        try {
            $key = $provider->key();
        } catch ( \Throwable $failure ) {
            self::log_once( 'register:' . get_class( $provider ), 'iarf-network: group contacts: a provider (' . get_class( $provider ) . ') failed to give its key and was not registered.' );
            return false;
        }
        if ( ! preg_match( self::KEY_PATTERN, $key ) || isset( self::$providers[ $key ] ) ) return false;
        self::$providers[ $key ] = $provider;
        return true;
    }

    public static function get( string $key ): ?IARF_Group_Contacts_Provider {
        return self::all()[ $key ] ?? null;
    }

    /** @return array<string,IARF_Group_Contacts_Provider> keyed by key */
    public static function all(): array {
        self::fill();
        return self::$providers;
    }

    /** Forget every provider and fill again on the next call: for tests only. */
    public static function reset_for_tests(): void {
        self::$providers = [];
        self::$filled = false;
        self::$logged = [];
    }

    /**
     * One line in the PHP error log, once per request for the same subject.
     * Never a value from a record: names of providers, methods and faults only.
     */
    public static function log_once( string $subject, string $message ): void {
        if ( isset( self::$logged[ $subject ] ) ) return;
        self::$logged[ $subject ] = true;
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- An operator must learn why official records stopped flowing.
        error_log( $message );
    }

    /**
     * Fire the registration action once, after plugins_loaded. Before that
     * nothing is filled, so a later call still asks. A provider that throws
     * while registering is logged and skipped, and the registry stays filled
     * with whatever registered before it.
     */
    private static function fill(): void {
        if ( self::$filled ) return;
        if ( ! function_exists( 'did_action' ) || ! did_action( 'plugins_loaded' ) ) return;
        // Marked first, so a provider that asks the registry while registering
        // gets what is there so far instead of a second round.
        self::$filled = true;
        try {
            /**
             * Fires once per request, after plugins load, so that plugins can register a group contacts provider.
             * Check the contract version passed, then call register() on the class passed.
             */
            do_action( self::REGISTER_ACTION, self::class, self::CONTRACT_VERSION );
        } catch ( \Throwable $failure ) {
            self::log_once( 'register', 'iarf-network: group contacts: a provider failed while registering (' . get_class( $failure ) . ') and was skipped.' );
        }
    }
}
