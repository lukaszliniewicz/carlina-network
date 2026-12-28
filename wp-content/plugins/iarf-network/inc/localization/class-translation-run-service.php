<?php
/** Durable, caller-driven translation runs for activity posts and calendar events, on contract revision 5. */
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-translation-source-adapter.php';
require_once __DIR__ . '/class-translation-language-policy.php';
if ( ! class_exists( 'IARF_Translation_Review_Provider', false ) ) {
    require_once __DIR__ . '/class-translation-review-provider.php';
}

final class IARF_Translation_Run_Service {
    /** The owner ceiling for one packet; the contract allows up to its LEAN_MAX_UNITS. */
    public const LEAN_MAX_UNITS = 32;

    /** Runs started before this release answer only these actions. */
    private const LEGACY_ACTIONS = [ 'status', 'cancel', 'list' ];

    private const ACTIONS = [ 'start', 'claim', 'get_batch', 'renew', 'release', 'submit', 'status', 'cancel', 'overview', 'list' ];
    /** A check run nobody has saved for this many days is ended by the daily clean-up. */
    public const IDLE_CHECK_DAYS = 14;
    public const IDLE_CHECK_HOOK = 'iarf_translation_idle_check_runs';

    private const OWNER = [ 'name' => 'network', 'kinds' => [ 'activity', 'event' ], 'max_limit' => 100 ];

    private $database;
    private $translations;
    private $event_translations;
    private array $tables;
    private array $adapters = [];

    public function __construct( $database, $translation_service, $event_translation_service = null ) {
        $this->database = $database;
        $this->translations = $translation_service;
        $this->event_translations = $event_translation_service;
        $this->tables = IARF_Activity_Translation_Schema::tables( $database );
    }

    /** Hold this run's named lock for one request; a held lock answers busy, retryable by the same call. */
    private function with_run_lock( string $run_id, callable $callback ): array|WP_Error {
        $name = 'iarf_tr_run_' . $run_id;
        $got = $this->database->get_var( $this->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 2 ) );
        if ( null === $got || false === $got || '' === $got ) return self::database_unavailable();
        if ( '1' !== (string) $got ) {
            return new WP_Error( 'translation_run_busy', 'Another request is working on this run.', [ 'status' => 409, 'reason' => 'busy', 'retry_after' => 1 ] );
        }
        try {
            return $callback();
        } finally {
            $this->database->get_var( $this->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
        }
    }

    public function execute( string $action, array $args, int $actor, string $resource_key ): array|WP_Error {
        if ( $actor < 1 || ! user_can( $actor, 'manage_options' ) ) return self::error( 'forbidden', 403 );
        if ( '' === $resource_key || strlen( $resource_key ) > 191 || ! self::utf8( $resource_key ) ) return self::error( 'invalid_resource', 400 );
        if ( ! in_array( $action, self::ACTIONS, true ) ) return self::error( 'invalid_action', 400 );
        try {
            if ( 'overview' === $action ) {
                $this->overview_actor = $actor;
                $this->overview_resource = $resource_key;
                return $this->overview( $args );
            }
            if ( 'start' === $action ) {
                if ( ! self::contract_ready() ) return self::error( 'unavailable', 503 );
                $schema = IARF_Activity_Translation_Schema::status( $this->database );
                if ( empty( $schema['ready'] ) ) return self::error( 'unavailable', 503 );
                $started = $this->start( $args, $actor, $resource_key );
                if ( is_wp_error( $started ) ) return $started;
                return $this->follow_up( 'start', $args, $started, $actor, $resource_key );
            }
            if ( 'list' === $action ) {
                $schema = IARF_Activity_Translation_Schema::status( $this->database );
                if ( empty( $schema['ready'] ) ) return self::error( 'unavailable', 503 );
                return $this->run_list( $args, $actor, $resource_key );
            }
            if ( ! self::uuid_valid( $args['run_id'] ?? null ) ) return self::error( 'invalid_run', 400 );
            $schema = IARF_Activity_Translation_Schema::status( $this->database );
            if ( empty( $schema['ready'] ) ) return self::error( 'unavailable', 503 );
            $run = $this->read_run( $args['run_id'], $actor, $resource_key, false );
            if ( is_wp_error( $run ) ) return $run;
            $gate = $this->gate( (string) ( $run['source_kind'] ?? 'activity' ) );
            if ( is_wp_error( $gate ) ) return $gate;
            $adapter = $this->adapter( $run['source_kind'] ?? 'activity' );
            if ( is_wp_error( $adapter ) ) return $adapter;
            $legacy = empty( $run['v2'] );
            if ( $legacy ) {
                if ( ! in_array( $action, self::LEGACY_ACTIONS, true ) ) return self::error( 'protocol_changed', 409 );
                return $this->legacy_action( $action, $run, $args, $adapter );
            }
            if ( ! self::contract_ready() ) return self::error( 'unavailable', 503 );
            if ( 'status' === $action ) {
                $needs_recovery = false;
                if ( ! empty( $run['current_batch'] ) ) {
                    $peek_batch = $this->read_batch( (string) $run['current_batch'], $run['id'] );
                    if ( ! is_wp_error( $peek_batch ) && 'leased' === $peek_batch['status'] && (int) $peek_batch['expires_at'] <= time() ) $needs_recovery = true;
                }
                if ( ! $needs_recovery && 'check' === ( $run['pass'] ?? '' ) && empty( $run['checks_recorded'] ) && empty( $run['checks_voided'] ) && empty( $run['probes_voided'] ) ) {
                    $any_open = false;
                    foreach ( (array) ( $run['units'] ?? [] ) as $unit ) if ( $this->unit_open( $unit ) ) { $any_open = true; break; }
                    if ( ! $any_open ) {
                        $probes_ok = true;
                        foreach ( (array) ( $run['probes'] ?? [] ) as $probe ) {
                            if ( 'dropped' !== ( $probe['status'] ?? '' ) || empty( $probe['answered'] ) ) { $probes_ok = false; break; }
                        }
                        if ( $probes_ok ) $needs_recovery = true;
                    }
                }
                if ( ! $needs_recovery ) {
                    $by_item = [];
                    foreach ( (array) ( $run['units'] ?? [] ) as $unit ) $by_item[ (string) $unit['item_key'] ][] = $unit;
                    foreach ( $by_item as $units ) {
                        $open = false;
                        $handed = false;
                        foreach ( $units as $unit ) {
                            if ( in_array( $unit['status'], [ 'pending', 'leased', 'problem' ], true ) ) $open = true;
                            if ( 'handed' === $unit['status'] ) $handed = true;
                        }
                        if ( $handed && ! $open ) { $needs_recovery = true; break; }
                    }
                }
                if ( ! $needs_recovery ) return $this->summary( $run, ! empty( $args['detail'] ) );
                $result = $this->with_run_lock( (string) $run['id'], function () use ( $adapter, $run, $actor, $resource_key, $args ) {
                    return $adapter->guard( (array) $run['ids'], function () use ( $run, $actor, $resource_key, $args, $adapter ) {
                    $locked = $this->read_run( $run['id'], $actor, $resource_key, true );
                    if ( is_wp_error( $locked ) ) return $locked;
                    $this->recover_expired( $locked );
                    $this->settle_ready_items( $locked, $adapter, $actor );
                    $locked['_dirty'] = true;
                    $saved = $this->save_run_if_dirty( $locked );
                    if ( is_wp_error( $saved ) ) return $saved;
                    return $this->summary( $locked, ! empty( $args['detail'] ) );
                    } );
                } );
                if ( is_wp_error( $result ) ) return $result;
                $this->maybe_finish_checks( $run['id'], $actor, $resource_key );
                return $result;
            }
            if ( 'cancel' === $action ) {
                $result = $this->with_run_lock( (string) $run['id'], function () use ( $adapter, $run, $actor, $resource_key ) {
                    return $adapter->guard( (array) $run['ids'], function () use ( $run, $actor, $resource_key ) {
                    $locked = $this->read_run( $run['id'], $actor, $resource_key, true );
                    if ( is_wp_error( $locked ) ) return $locked;
                    $summary = $this->summary( $locked );
                    // A finished run is left as it is (TR-02b S7).
                    if ( 'open' !== $summary['status'] ) return $summary;
                    return $this->cancel_locked_run( $locked );
                    } );
                } );
                if ( is_wp_error( $result ) ) return $result;
                $this->maybe_finish_checks( $run['id'], $actor, $resource_key );
                return $result;
            }
            if ( 'submit' === $action ) {
                $result = $this->with_run_lock( (string) $run['id'], fn() => $this->submit_action( $args, $actor, $resource_key ) );
                if ( is_wp_error( $result ) ) return $result;
                $this->maybe_finish_checks( $run['id'], $actor, $resource_key );
                return $this->follow_up( 'submit', $args, $result, $actor, $resource_key );
            }
            // claim, get_batch, renew, release: journal work inside the store guard.
            $guarded = function () use ( $action, $args, $actor, $resource_key, $adapter, $run ) {
                return $adapter->guard( (array) $run['ids'], function () use ( $action, $args, $actor, $resource_key, $adapter ) {
                $locked = $this->read_run( $args['run_id'], $actor, $resource_key, true );
                if ( is_wp_error( $locked ) ) return $locked;
                if ( 'cancelled' === (string) ( $locked['status'] ?? '' ) ) return self::error( 'cancelled', 409 );
                $manifest = $this->manifest_for_run( $locked, $adapter );
                if ( is_wp_error( $manifest ) ) return $manifest;
                if ( 'claim' === $action ) return $this->claim( $locked, $args, $adapter, $manifest );
                return $this->batch_action( $action, $locked, $args, $adapter, $manifest );
                } );
            };
            $result = 'claim' === $action ? $this->with_run_lock( (string) $run['id'], $guarded ) : $guarded();
            if ( is_wp_error( $result ) ) return $result;
            if ( 'claim' === $action ) $this->maybe_finish_checks( $run['id'], $actor, $resource_key );
            return $result;
        } catch ( InvalidArgumentException|TypeError $error ) {
            return self::error( 'invalid_request', 400 );
        } catch ( Throwable $error ) {
            return self::error( 'storage_failed', 503 );
        }
    }

    /** Revision 4 readiness: every contract method the run code calls, named one by one. */
    private static function contract_ready(): bool {
        $class = 'IARF_Translation_Contract_V1';
        if ( ! class_exists( $class, false ) || ! defined( $class . '::REVISION' ) ) return false;
        foreach ( [ 'canonical_json', 'fingerprint', 'manifest_lean', 'manifest_check', 'lean_unit', 'check_unit', 'lean_packet', 'fit_packet', 'unit_bytes', 'lean_limits', 'glossary', 'unit_problem', 'result_problem', 'selector', 'cursor_encode', 'cursor_decode', 'check_probes' ] as $method ) {
            if ( ! method_exists( $class, $method ) ) return false;
        }
        $constants = ( new ReflectionClass( $class ) )->getConstants();
        return isset( $constants['REVISION'] ) && is_int( $constants['REVISION'] ) && $constants['REVISION'] >= 4;
    }

    /** A check pass also needs revision 5 and its probe method. */
    private static function check_ready(): bool {
        $class = 'IARF_Translation_Contract_V1';
        if ( ! class_exists( $class, false ) || ! defined( $class . '::REVISION' ) ) return false;
        foreach ( [ 'manifest_check', 'check_unit', 'check_probes' ] as $method ) {
            if ( ! method_exists( $class, $method ) ) return false;
        }
        $constants = ( new ReflectionClass( $class ) )->getConstants();
        return isset( $constants['REVISION'] ) && is_int( $constants['REVISION'] ) && $constants['REVISION'] >= 5;
    }

    private function adapter( string $kind ): IARF_Translation_Source_Adapter|WP_Error {
        if ( isset( $this->adapters[ $kind ] ) ) return $this->adapters[ $kind ];
        if ( 'activity' === $kind ) {
            if ( null === $this->translations ) $this->translations = new IARF_Activity_Translation_Service( $this->database );
            return $this->adapters[ $kind ] = new IARF_Activity_Translation_Adapter( $this->translations );
        }
        if ( 'cal_event' !== $kind ) return self::error( 'invalid_request', 400 );
        if ( null === $this->event_translations ) $this->event_translations = new IARF_Event_Translation_Service( $this->database );
        return $this->adapters[ $kind ] = new IARF_Event_Translation_Adapter( $this->event_translations );
    }

    /** The per-kind feature gate; the run journal itself only needs the activity tables. */
    private function gate( string $kind ): true|WP_Error {
        if ( 'activity' === $kind ) {
            $activity = IARF_Activity_Translation_Schema::status( $this->database );
            return empty( $activity['enabled'] ) ? self::error( 'unavailable', 503 ) : true;
        }
        if ( 'cal_event' !== $kind ) return self::error( 'invalid_request', 400 );
        $event = IARF_Content_Translation_Schema::status( $this->database );
        if ( empty( $event['ready'] ) || empty( $event['enabled'] ) ) return self::error( 'unavailable', 503 );
        return true;
    }

    /** Registry-bound language pair: target any enabled language, source as declared. */
    private function languages( IARF_Translation_Source_Adapter $adapter, array $args ): array|WP_Error {
        try {
            $source = IARF_Translation_Contract_V1::normalize_language( (string) ( $args['source_language'] ?? ( 'activity' === $adapter->kind() ? IARF_Translation_Language_Policy::source_language() : '' ) ) );
            $target = IARF_Translation_Contract_V1::normalize_language( (string) ( $args['target_language'] ?? IARF_Translation_Language_Policy::default_target() ) );
        } catch ( InvalidArgumentException $error ) {
            return self::error( 'invalid_request', 400 );
        }
        if ( 'und' === $source || 'und' === $target ) return self::error( 'invalid_request', 400 );
        $pair = IARF_Translation_Language_Policy::kind_pair( $adapter->kind(), $source, $target );
        if ( is_wp_error( $pair ) ) return $pair;
        $valid = $adapter->validate_languages( $source, $target );
        if ( is_wp_error( $valid ) ) return $valid;
        return [ $source, $target ];
    }

    private function glossary( string $target, string $source ): array|WP_Error {
        /**
         * Supplies the glossary for a translation run between two languages.
         * Return a list of entries with `source`, `target` and an optional `note`; an invalid list refuses the run.
         */
        $entries = apply_filters( 'iarf_translation_glossary', [], $target, $source );
        if ( ! is_array( $entries ) ) return self::error( 'glossary_invalid', 422 );
        try {
            return IARF_Translation_Contract_V1::glossary( $entries );
        } catch ( InvalidArgumentException $error ) {
            return self::error( 'glossary_invalid', 422 );
        }
    }

    /** A selector refusal naming the parts that are wrong. */
    private static function selector_error( array $raw ): WP_Error {
        $fields = [];
        foreach ( array_diff( array_keys( $raw ), [ 'pass', 'states', 'made_by_run', 'kinds', 'within', 'since', 'limit' ] ) as $key ) $fields[] = (string) $key;
        $pass = $raw['pass'] ?? 'translate';
        if ( ! in_array( $pass, [ 'translate', 'check' ], true ) ) {
            $fields[] = 'pass';
        } elseif ( 'check' === $pass ) {
            $has_states = array_key_exists( 'states', $raw );
            $has_run = array_key_exists( 'made_by_run', $raw );
            if ( $has_states && $has_run ) { $fields[] = 'states'; $fields[] = 'made_by_run'; }
            elseif ( ! $has_states && ! $has_run ) $fields[] = 'states';
            if ( $has_run && ( ! is_string( $raw['made_by_run'] ) || 1 !== preg_match( '/^[A-Za-z0-9-]{1,64}$/D', $raw['made_by_run'] ) ) && ! in_array( 'made_by_run', $fields, true ) ) $fields[] = 'made_by_run';
            if ( $has_states && ( ! is_array( $raw['states'] ) || [] === $raw['states'] || array_diff( (array) $raw['states'], [ 'unchecked' ] ) || ! in_array( 'states', $fields, true ) && array_diff( [ 'unchecked' ], (array) $raw['states'] ) ) ) $fields[] = 'states';
        } else {
            if ( array_key_exists( 'made_by_run', $raw ) ) $fields[] = 'made_by_run';
            $states = $raw['states'] ?? null;
            if ( ! is_array( $states ) || [] === $states || array_diff( (array) $states, [ 'missing', 'source_changed' ] ) ) $fields[] = 'states';
        }
        if ( isset( $raw['since'] ) && ( ! is_string( $raw['since'] ) || 1 !== preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $raw['since'], $date ) || ! checkdate( (int) $date[2], (int) $date[3], (int) $date[1] ) ) ) $fields[] = 'since';
        if ( isset( $raw['limit'] ) && ( ! is_int( $raw['limit'] ) || $raw['limit'] < 1 || $raw['limit'] > 100 ) ) $fields[] = 'limit';
        if ( isset( $raw['within'] ) && ( ! is_string( $raw['within'] ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,31}\.[A-Za-z0-9_-]{1,64}$/D', $raw['within'] ) ) ) $fields[] = 'within';
        if ( [] === $fields ) $fields = [ 'selector' ];
        return new WP_Error( 'translation_run_invalid_request', 'Translation run operation failed.', [ 'status' => 400, 'reason' => 'invalid_request', 'fields' => array_values( array_unique( $fields ) ) ] );
    }

    /** The start of a YYYY-MM-DD day in the site's time zone, as a UTC datetime. */
    private static function since_utc( ?string $since ): ?string {
        if ( null === $since ) return null;
        $zone = null;
        if ( function_exists( 'wp_timezone' ) ) {
            $zone = wp_timezone();
        }
        if ( null === $zone ) {
            $name = function_exists( 'get_option' ) ? (string) get_option( 'timezone_string', '' ) : '';
            try { $zone = '' !== $name ? new DateTimeZone( $name ) : new DateTimeZone( 'UTC' ); } catch ( Throwable $error ) { $zone = new DateTimeZone( 'UTC' ); }
        }
        $day = DateTimeImmutable::createFromFormat( '!Y-m-d', $since, $zone );
        if ( false === $day ) return null;
        return $day->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
    }

    /** A worker label, validated against the contract pattern. */
    private static function worker_label( array $args ): string|WP_Error {
        if ( ! array_key_exists( 'worker', $args ) || null === $args['worker'] ) return '';
        $worker = $args['worker'];
        if ( ! is_string( $worker ) || 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9 ._:\/()+-]{0,79}$/D', $worker ) ) return self::error( 'invalid_worker', 400 );
        return $worker;
    }

    /** Workers' labels in first hand-in order, joined and cut to 80 characters at a label. */
    private static function join_workers( array $workers ): string {
        $joined = '';
        foreach ( $workers as $worker ) {
            $candidate = '' === $joined ? (string) $worker : $joined . ' + ' . (string) $worker;
            if ( strlen( $candidate ) > 80 ) break;
            $joined = $candidate;
        }
        return $joined;
    }

    /* ---------------- start ---------------- */

    private function start( array $args, int $actor, string $resource ): array|WP_Error {
        $lease = $args['lease_seconds'] ?? 900;
        if ( ! is_int( $lease ) || $lease < 60 || $lease > 3600 ) return self::error( 'invalid_lease', 400 );
        if ( array_key_exists( 'limits', $args ) ) return self::error( 'invalid_request', 400 );
        $max_units = $args['max_units'] ?? self::LEAN_MAX_UNITS;
        if ( ! is_int( $max_units ) || $max_units < 1 || $max_units > self::LEAN_MAX_UNITS ) return self::error( 'invalid_request', 400 );
        $replace = true === ( $args['replace_person_version'] ?? false );
        if ( array_key_exists( 'replace_person_version', $args ) && ! is_bool( $args['replace_person_version'] ) ) return self::error( 'invalid_request', 400 );
        $ending = $this->resolve_ending( $args );
        if ( is_wp_error( $ending ) ) return $ending;
        if ( isset( $args['selector'] ) ) {
            if ( ! is_array( $args['selector'] ) ) return self::error( 'invalid_request', 400 );
            if ( ( $args['selector']['pass'] ?? 'translate' ) === 'check' && ! self::check_ready() ) return new WP_Error( 'translation_pass_unavailable', 'A check run needs translation contract revision 5.', [ 'status' => 409, 'reason' => 'pass_unavailable' ] );
            return $this->start_selector( $args, $actor, $resource, $lease, $max_units, $ending, $replace );
        }
        return $this->start_list( $args, $actor, $resource, $lease, $max_units, $ending, $replace );
    }

    /** The ending a start asks for: the ending, or the old intent as its alias. */
    private function resolve_ending( array $args ): string|WP_Error {
        $has_ending = array_key_exists( 'ending', $args ) && null !== $args['ending'];
        $has_intent = array_key_exists( 'intent', $args ) && null !== $args['intent'];
        if ( $has_ending && $has_intent ) return self::error( 'invalid_request', 400 );
        if ( $has_ending ) {
            if ( ! is_string( $args['ending'] ) || ! in_array( $args['ending'], [ 'draft', 'review', 'publish' ], true ) ) return self::error( 'invalid_request', 400 );
            return $args['ending'];
        }
        if ( $has_intent ) {
            if ( ! in_array( $args['intent'], [ 'draft', 'activate_private' ], true ) ) return self::error( 'invalid_request', 400 );
            return 'activate_private' === $args['intent'] ? 'publish' : 'draft';
        }
        return 'draft';
    }

    /** The request fingerprint, in the pre-release shape unless a new key decides otherwise. */
    private function request_hash( array $base, string $kind, string $pass, string $ending, bool $replace, ?array $selector, ?string $cursor ): string {
        $request = $base;
        if ( 'activity' !== $kind ) $request = [ 'source_kind' => $kind ] + $request;
        if ( 'check' === $pass ) $request['pass'] = 'check';
        $legacy_intent = $base['intent'] ?? 'draft';
        $want_intent = 'publish' === $ending && 'activity' === $kind ? 'activate_private' : ( 'publish' === $ending ? 'publish' : 'draft' );
        if ( $want_intent !== $legacy_intent ) $request['intent'] = $want_intent;
        if ( 'review' === $ending ) $request['ending'] = 'review';
        if ( $replace ) $request['replace_person_version'] = true;
        if ( null !== $selector ) $request['selector'] = $selector;
        if ( null !== $cursor ) $request['cursor'] = $cursor;
        return self::hash( $request );
    }

    private function start_list( array $args, int $actor, string $resource, int $lease, int $max_units, string $ending, bool $replace ): array|WP_Error {
        $kind = $args['source_kind'] ?? 'activity';
        if ( ! is_string( $kind ) || ! in_array( $kind, [ 'activity', 'cal_event' ], true ) ) return self::error( 'invalid_request', 400 );
        $pass = $args['pass'] ?? 'translate';
        if ( ! is_string( $pass ) || ! in_array( $pass, [ 'translate', 'check' ], true ) ) return self::error( 'invalid_request', 400 );
        if ( 'check' === $pass && ! self::check_ready() ) return new WP_Error( 'translation_pass_unavailable', 'A check run needs translation contract revision 5.', [ 'status' => 409, 'reason' => 'pass_unavailable' ] );
        if ( 'publish' === $ending && 'cal_event' === $kind ) {
            // Events publish through a run now; the event feature gate below still applies.
        }
        if ( 'cal_event' === $kind && 'activate_private' === ( $args['intent'] ?? null ) ) return self::error( 'invalid_intent', 400 );
        $gate = $this->gate( $kind );
        if ( is_wp_error( $gate ) ) return $gate;
        $adapter = $this->adapter( $kind );
        if ( is_wp_error( $adapter ) ) return $adapter;
        $ids = $adapter->validate_ids( $args[ $adapter->ids_argument() ] ?? null );
        if ( is_wp_error( $ids ) ) return $ids;
        $key = self::key( $args );
        if ( is_wp_error( $key ) ) return $key;
        $intent_arg = $args['intent'] ?? 'draft';
        $base = [
            'ids' => $ids,
            'source_language' => null, 'target_language' => null,
            'intent' => $base_intent = ( 'publish' === $ending && 'activity' === $kind ? 'activate_private' : ( 'publish' === $ending ? 'publish' : 'draft' ) ),
            'max_units' => $max_units,
            'lease_seconds' => $lease,
        ];
        try {
            $base['source_language'] = IARF_Translation_Contract_V1::normalize_language( (string) ( $args['source_language'] ?? ( 'activity' === $kind ? IARF_Translation_Language_Policy::source_language() : '' ) ) );
            $base['target_language'] = IARF_Translation_Contract_V1::normalize_language( (string) ( $args['target_language'] ?? IARF_Translation_Language_Policy::default_target() ) );
        } catch ( InvalidArgumentException $error ) {
            return self::error( 'invalid_request', 400 );
        }
        if ( 'und' === $base['source_language'] || 'und' === $base['target_language'] ) return self::error( 'invalid_request', 400 );
        $request_hash = $this->request_hash( $base, $kind, $pass, $ending, $replace, null, null );
        unset( $base_intent, $intent_arg );
        return $adapter->guard( $ids, function () use ( $actor, $resource, $key, $request_hash, $adapter, $kind, $ids, $lease, $max_units, $pass, $ending, $replace, $base ) {
            $row = $this->row( $this->prepare( 'SELECT * FROM %i WHERE actor_id = %d AND resource_key = %s AND start_key = %s FOR UPDATE', $this->tables['runs'], $actor, $resource, $key ) );
            if ( is_wp_error( $row ) ) return $row;
            if ( null !== $row ) {
                if ( ! hash_equals( (string) $row['request_hash'], $request_hash ) ) return self::error( 'idempotency_conflict', 409 );
                $run = $this->decode_run( $row );
                if ( is_wp_error( $run ) ) return $run;
                if ( empty( $run['v2'] ) ) return $this->start_reply( $run );
                return $this->start_reply( $run );
            }
            $pair = $this->languages( $adapter, [ 'source_language' => $base['source_language'], 'target_language' => $base['target_language'] ] );
            if ( is_wp_error( $pair ) ) return $pair;
            [ $source, $target ] = $pair;
            $glossary = $this->glossary( $target, $source );
            if ( is_wp_error( $glossary ) ) return $glossary;
            $frozen = [
                'profile' => 'lean', 'pass' => $pass, 'max_units' => $max_units,
                'source_language' => $source, 'target_language' => $target, 'glossary' => $glossary,
            ];
            try {
                $manifest = $adapter->manifest_for_pass( $pass, $frozen );
            } catch ( InvalidArgumentException|TypeError $error ) {
                return self::error( 'invalid_request', 400 );
            }
            if ( ! is_string( $manifest['protocol_hash'] ?? null ) || ! is_array( $manifest['limits'] ?? null ) ) return self::error( 'invalid_request', 400 );
            $run_id = self::uuid();
            $run = [
                'v2' => true, 'id' => $run_id, 'actor_id' => $actor, 'resource_key' => $resource, 'revision' => 1,
                'status' => 'open', 'source_kind' => $kind, 'ids' => $ids,
                'source_language' => $source, 'target_language' => $target,
                'pass' => $pass, 'ending' => $ending, 'replace_person_version' => $replace,
                'selector' => null, 'cursor' => null,
                'items' => [], 'units' => [], 'probes' => [],
                'current_batch' => null, 'next_ordinal' => 1, 'claims' => [], 'workers' => [],
                'checks_voided' => null, 'checks_recorded' => false,
                'lease_seconds' => $lease,
                'lean' => $frozen, 'protocol_hash' => $manifest['protocol_hash'], 'limits' => $manifest['limits'],
            ];
            $skipped = [];
            if ( 'cal_event' === $kind ) {
                $mapped = $adapter->sources( $ids, $source, $target, $actor );
                if ( is_wp_error( $mapped ) ) return $mapped;
                $keys = is_array( $mapped['run_keys'] ?? null ) ? $mapped['run_keys'] : [];
                $data = $adapter->item_data( array_values( $keys ), $source, $target, $actor );
                if ( is_wp_error( $data ) ) return $data;
                foreach ( $ids as $identity ) {
                    $item_key = (string) ( $keys[ (string) $identity ] ?? ( 'event:' . $identity ) );
                    $this->plan_into_run( $run, $adapter, $item_key, (int) $identity, $data, null, $actor, $skipped );
                }
            } else {
                $data = $adapter->item_data( $ids, $source, $target, $actor );
                if ( is_wp_error( $data ) ) return $data;
                foreach ( $ids as $identity ) {
                    $this->plan_into_run( $run, $adapter, (string) $identity, (int) $identity, $data, null, $actor, $skipped );
                }
            }
            $this->plant_probes( $run, $adapter, $actor );
            $selected = 0;
            foreach ( $run['items'] as $item ) if ( ! empty( $item['taken'] ) ) $selected++;
            $run['start_outcome'] = [
                'selected' => $selected,
                'skipped' => array_slice( $skipped, 0, 100 ),
                'skipped_count' => count( $skipped ),
                'more' => false, 'cursor' => null,
            ];
            $now = gmdate( 'Y-m-d H:i:s' );
            $saved = $this->insert( $this->tables['runs'], [ 'id' => $run['id'], 'actor_id' => $actor, 'resource_key' => $resource, 'start_key' => $key, 'request_hash' => $request_hash, 'revision' => 1, 'state_json' => self::json( $run ), 'created_at' => $now, 'updated_at' => $now ] );
            return is_wp_error( $saved ) ? $saved : $this->start_reply( $run );
        } );
    }

    private function start_selector( array $args, int $actor, string $resource, int $lease, int $max_units, string $ending, bool $replace ): array|WP_Error {
        $raw_selector = $args['selector'];
        $kinds = $raw_selector['kinds'] ?? null;
        if ( ! is_array( $kinds ) || 1 !== count( array_unique( array_map( 'strval', $kinds ) ) ) ) return new WP_Error( 'translation_kinds_required', 'A selector names exactly one kind: activity or event.', [ 'status' => 400, 'reason' => 'kinds_required' ] );
        $target_arg = $args['target_language'] ?? IARF_Translation_Language_Policy::default_target();
        if ( ! is_string( $target_arg ) ) return self::error( 'invalid_request', 400 );
        try {
            $selector = IARF_Translation_Contract_V1::selector( $raw_selector, self::OWNER, $target_arg );
        } catch ( InvalidArgumentException $error ) {
            return self::selector_error( $raw_selector );
        }
        $kind_name = $selector['kinds'][0];
        $kind = 'event' === $kind_name ? 'cal_event' : 'activity';
        $pass = $selector['pass'];
        if ( 'check' === $pass && ! self::check_ready() ) return new WP_Error( 'translation_pass_unavailable', 'A check run needs translation contract revision 5.', [ 'status' => 409, 'reason' => 'pass_unavailable' ] );
        $gate = $this->gate( $kind );
        if ( is_wp_error( $gate ) ) return $gate;
        $adapter = $this->adapter( $kind );
        if ( is_wp_error( $adapter ) ) return $adapter;
        $cursor_arg = $args['cursor'] ?? null;
        if ( null !== $cursor_arg && ! is_string( $cursor_arg ) ) return self::error( 'invalid_cursor', 400 );
        $after = null;
        if ( null !== $cursor_arg ) {
            try {
                $after = IARF_Translation_Contract_V1::cursor_decode( $cursor_arg, $selector );
            } catch ( InvalidArgumentException $error ) {
                return self::error( 'invalid_cursor', 400 );
            }
        }
        $key = self::key( $args );
        if ( is_wp_error( $key ) ) return $key;
        $pair = $this->languages( $adapter, [ 'source_language' => $args['source_language'] ?? IARF_Translation_Language_Policy::source_language(), 'target_language' => $selector['language'] ] );
        if ( is_wp_error( $pair ) ) return $pair;
        [ $source, $target ] = $pair;
        $base = [
            'ids' => [], 'source_language' => $source, 'target_language' => $target,
            'intent' => 'draft', 'max_units' => $max_units, 'lease_seconds' => $lease,
        ];
        $request_hash = $this->request_hash( $base, $kind, $pass, $ending, $replace, $selector, $cursor_arg );
        $glossary = $this->glossary( $target, $source );
        if ( is_wp_error( $glossary ) ) return $glossary;
        $frozen = [
            'profile' => 'lean', 'pass' => $pass, 'max_units' => $max_units,
            'source_language' => $source, 'target_language' => $target, 'glossary' => $glossary,
        ];
        try {
            $manifest = $adapter->manifest_for_pass( $pass, $frozen );
        } catch ( InvalidArgumentException|TypeError $error ) {
            return self::error( 'invalid_request', 400 );
        }
        $run = [
            'v2' => true, 'id' => self::uuid(), 'actor_id' => $actor, 'resource_key' => $resource, 'revision' => 1,
            'status' => 'open', 'source_kind' => $kind, 'ids' => [],
            'source_language' => $source, 'target_language' => $target,
            'pass' => $pass, 'ending' => $ending, 'replace_person_version' => $replace,
            'selector' => $selector, 'cursor' => null,
            'items' => [], 'units' => [], 'probes' => [],
            'current_batch' => null, 'next_ordinal' => 1, 'claims' => [], 'workers' => [],
            'checks_voided' => null, 'checks_recorded' => false,
            'lease_seconds' => $lease,
            'lean' => $frozen, 'protocol_hash' => $manifest['protocol_hash'], 'limits' => $manifest['limits'],
        ];
        $skipped = [];
        try {
            if ( isset( $selector['made_by_run'] ) ) {
                $examined_result = $this->examine_made_by_run( $run, $adapter, $selector, $after, $actor, $skipped );
            } elseif ( 'activity' === $kind ) {
                $examined_result = $this->examine_activity_selector( $run, $adapter, $selector, $after, $actor, $skipped );
            } else {
                $examined_result = $this->examine_event_selector( $run, $adapter, $selector, $after, $actor, $skipped );
            }
        } catch ( RuntimeException $error ) {
            return self::database_unavailable();
        }
        if ( is_wp_error( $examined_result ) ) return $examined_result;
        [ $examined, $more, $last ] = $examined_result;
        $this->plant_probes( $run, $adapter, $actor );
        $cursor_out = null;
        if ( $more && null !== $last ) {
            try {
                $cursor_out = IARF_Translation_Contract_V1::cursor_encode( $selector, $last );
            } catch ( InvalidArgumentException $error ) {
                return self::error( 'invalid_cursor', 400 );
            }
        }
        $run['cursor'] = $cursor_out;
        $selected = 0;
        foreach ( $run['items'] as $item ) if ( ! empty( $item['taken'] ) ) $selected++;
        $run['start_outcome'] = [
            'selected' => $selected,
            'skipped' => array_slice( $skipped, 0, 100 ),
            'skipped_count' => count( $skipped ),
            'more' => $more, 'cursor' => $cursor_out,
        ];
        $guard_ids = array_map( 'intval', $run['ids'] );
        $insert = function () use ( $run, $actor, $resource, $key, $request_hash ) {
            $row = $this->row( $this->prepare( 'SELECT * FROM %i WHERE actor_id = %d AND resource_key = %s AND start_key = %s FOR UPDATE', $this->tables['runs'], $actor, $resource, $key ) );
            if ( is_wp_error( $row ) ) return $row;
            if ( null !== $row ) {
                if ( ! hash_equals( (string) $row['request_hash'], $request_hash ) ) return self::error( 'idempotency_conflict', 409 );
                $stored = $this->decode_run( $row );
                if ( is_wp_error( $stored ) ) return $stored;
                return $this->start_reply( $stored );
            }
            $now = gmdate( 'Y-m-d H:i:s' );
            $saved = $this->insert( $this->tables['runs'], [ 'id' => $run['id'], 'actor_id' => $actor, 'resource_key' => $resource, 'start_key' => $key, 'request_hash' => $request_hash, 'revision' => 1, 'state_json' => self::json( $run ), 'created_at' => $now, 'updated_at' => $now ] );
            return is_wp_error( $saved ) ? $saved : $this->start_reply( $run );
        };
        $result = [] === $guard_ids ? $insert() : $adapter->guard( $guard_ids, $insert );
        return is_wp_error( $result ) ? $result : $result;
    }

    /** Examine activity candidates past the cursor; returns [examined, more, last id]. */
    private function examine_activity_selector( array &$run, IARF_Translation_Source_Adapter $adapter, array $selector, $after, int $actor, array &$skipped ): array|WP_Error {
        $limit = (int) $selector['limit'];
        $since = self::since_utc( $selector['since'] ?? null );
        $states = $selector['states'] ?? [ 'unchecked' ];
        $examined = 0;
        $taken = 0;
        $last = null;
        $more = false;
        $after_id = is_int( $after ) ? $after : null;
        $within = isset( $selector['within'] );
        while ( $examined < 1000 && $taken < $limit ) {
            if ( $within ) { $more = false; break; }
            $rows = IARF_Translation_Review_Provider::run_activity_page( $selector['language'], $states, $since, $after_id, 100 );
            if ( [] === $rows ) { $more = false; break; }
            $ids = array_map( static fn( $row ) => (int) $row['item_id'], $rows );
            $data = $adapter->item_data( $ids, $run['source_language'], $run['target_language'], $actor );
            if ( is_wp_error( $data ) ) return $data;
            $chunk_done = true;
            foreach ( $ids as $identity ) {
                if ( $examined >= 1000 || $taken >= $limit ) { $chunk_done = false; break; }
                $examined++;
                $last = $identity;
                if ( isset( $data['errors'][ $identity ] ) ) {
                    $skipped[] = [ 'source' => $identity, 'reason' => 'unsupported' ];
                    continue;
                }
                $fresh = $data['items'][ $identity ] ?? null;
                if ( null === $fresh || ! $this->state_matches( $fresh, $adapter, $states ) ) {
                    $skipped[] = [ 'source' => $identity, 'reason' => 'unchanged' ];
                    continue;
                }
                if ( $this->plan_into_run( $run, $adapter, (string) $identity, $identity, $data, null, $actor, $skipped ) ) $taken++;
            }
            $after_id = $last;
            if ( ! $chunk_done ) {
                $more = true;
                break;
            }
            if ( count( $rows ) < 100 ) { $more = false; break; }
            if ( $examined >= 1000 || $taken >= $limit ) {
                $probe = IARF_Translation_Review_Provider::run_activity_page( $selector['language'], $states, $since, $after_id, 1 );
                $more = [] !== $probe;
                break;
            }
        }
        if ( $taken >= $limit && null !== $last && ! $more ) {
            // The limit stopped us inside or at the edge of a chunk; one more candidate means more.
            $probe = IARF_Translation_Review_Provider::run_activity_page( $selector['language'], $states, $since, $last, 1 );
            $more = [] !== $probe;
        }
        return [ $examined, $more, $last ];
    }

    /** Examine the bounded event population past the cursor key. */
    private function examine_event_selector( array &$run, IARF_Translation_Source_Adapter $adapter, array $selector, $after, int $actor, array &$skipped ): array|WP_Error {
        $limit = (int) $selector['limit'];
        $since = self::since_utc( $selector['since'] ?? null );
        $states = $selector['states'] ?? [ 'unchecked' ];
        $examined = 0;
        $taken = 0;
        $last = null;
        $more = false;
        if ( isset( $selector['within'] ) ) return [ 0, false, null ];
        $population = IARF_Translation_Review_Provider::run_event_population();
        $keys = array_keys( $population );
        usort( $keys, 'strcmp' );
        $heads = IARF_Translation_Review_Provider::run_event_heads( $keys, $selector['language'] );
        $versions = IARF_Translation_Review_Provider::run_versions_by_id( array_map( static fn( $row ) => $row['live_version_id'] ?? 0, $heads ) );
        $candidates = [];
        foreach ( $keys as $key ) {
            $row = $population[ $key ];
            if ( null !== $since && (string) ( $row['updated_at'] ?? '' ) < $since ) continue;
            if ( ! $this->event_state_matches( $row, $heads[ $key ] ?? null, $versions, $states ) ) continue;
            if ( is_string( $after ) && '' !== $after && strcmp( $key, $after ) <= 0 ) continue;
            $candidates[] = $key;
        }
        foreach ( array_chunk( $candidates, 100 ) as $chunk ) {
            if ( $examined >= 1000 || $taken >= $limit ) break;
            $data = $adapter->item_data( $chunk, $run['source_language'], $run['target_language'], $actor );
            if ( is_wp_error( $data ) ) return $data;
            $stop = false;
            foreach ( $chunk as $key ) {
                if ( $examined >= 1000 || $taken >= $limit ) { $stop = true; break; }
                $examined++;
                $last = $key;
                if ( isset( $data['errors'][ $key ] ) ) {
                    $skipped[] = [ 'source' => $key, 'reason' => 'unsupported' ];
                    continue;
                }
                if ( $this->plan_into_run( $run, $adapter, $key, (int) ( $data['items'][ $key ]['identity'] ?? 0 ), $data, null, $actor, $skipped ) ) $taken++;
            }
            if ( $stop ) break;
        }
        $more = $examined < count( $candidates ) && ( $taken >= $limit || $examined >= 1000 );
        return [ $examined, $more, $last ];
    }

    /** Examine the items a named run wrote. */
    private function examine_made_by_run( array &$run, IARF_Translation_Source_Adapter $adapter, array $selector, $after, int $actor, array &$skipped ): array|WP_Error {
        $made_id = (string) $selector['made_by_run'];
        if ( ! self::uuid_valid( $made_id ) ) return self::error( 'invalid_request', 400 );
        $made_row = $this->row( $this->prepare( 'SELECT * FROM %i WHERE id = %s AND actor_id = %d AND resource_key = %s', $this->tables['runs'], $made_id, $actor, $run['resource_key'] ) );
        if ( is_wp_error( $made_row ) ) return $made_row;
        if ( null === $made_row ) return self::error( 'made_by_run_not_found', 404 );
        $made = $this->decode_run( $made_row );
        if ( is_wp_error( $made ) ) return $made;
        if ( (string) ( $made['source_kind'] ?? 'activity' ) !== (string) $run['source_kind'] ) return self::error( 'invalid_request', 400 );
        $written = [];
        $order = [];
        foreach ( (array) ( $made['units'] ?? [] ) as $unit ) {
            if ( ! is_array( $unit ) || empty( $unit['written_fingerprint'] ) ) continue;
            $item_key = (string) ( $unit['item_key'] ?? '' );
            if ( '' === $item_key ) continue;
            $written[ $item_key ][ (string) $unit['passage'] ] = (string) $unit['written_fingerprint'];
            $order[ $item_key ] = [ 'identity' => (int) ( $unit['identity'] ?? 0 ) ];
        }
        if ( [] === $written ) {
            return new WP_Error( 'translation_run_outdated', 'That run predates written fingerprints. Check its items with states: unchecked.', [ 'status' => 409, 'reason' => 'outdated' ] );
        }
        $limit = (int) $selector['limit'];
        $examined = 0;
        $taken = 0;
        $last = null;
        $more = false;
        $item_keys = array_keys( $order );
        // Walk in the cursor's own order, so a key the cursor has passed is never revisited.
        usort( $item_keys, 'cal_event' === $run['source_kind'] ? 'strcmp' : static fn( $a, $b ) => (int) $a <=> (int) $b );
        $total = count( $item_keys );
        foreach ( $item_keys as $position => $item_key ) {
            if ( 'activity' === $run['source_kind'] ) {
                $cursor_value = (int) $item_key;
                if ( is_int( $after ) && $cursor_value <= $after ) continue;
            } else {
                if ( is_string( $after ) && '' !== $after && strcmp( $item_key, $after ) <= 0 ) continue;
            }
            if ( $examined >= 1000 || $taken >= $limit ) { $more = true; break; }
            $examined++;
            $last = 'activity' === $run['source_kind'] ? (int) $item_key : $item_key;
            $identity = (int) $order[ $item_key ]['identity'];
            $data = $adapter->item_data( [ 'activity' === $run['source_kind'] ? $identity : $item_key ], $run['source_language'], $run['target_language'], $actor );
            if ( is_wp_error( $data ) ) return $data;
            if ( isset( $data['errors'][ $item_key ] ) ) {
                $skipped[] = [ 'source' => 'activity' === $run['source_kind'] ? $identity : $item_key, 'reason' => 'unsupported' ];
                continue;
            }
            if ( $this->plan_into_run( $run, $adapter, $item_key, $identity, $data, $written[ $item_key ], $actor, $skipped ) ) $taken++;
            if ( $position === $total - 1 ) $more = false;
        }
        if ( $taken >= $limit || $examined >= 1000 ) {
            // More written items than examined remain unless this was the last one.
            $remaining = 0;
            foreach ( $item_keys as $item_key ) {
                if ( 'activity' === $run['source_kind'] ) {
                    if ( is_int( $last ) && (int) $item_key > $last ) $remaining++;
                } elseif ( is_string( $last ) && strcmp( $item_key, $last ) > 0 ) $remaining++;
            }
            $more = $remaining > 0;
        }
        return [ $examined, $more, $last ];
    }

    /** Whether an item's head is in any of the requested run states. */
    private function state_matches( array $fresh, IARF_Translation_Source_Adapter $adapter, array $states ): bool {
        $found = $this->states_of( $fresh, $adapter );
        return [] !== array_intersect( $found, $states );
    }

    /** @return list<string> */
    private function states_of( array $fresh, IARF_Translation_Source_Adapter $adapter ): array {
        $head = $fresh['head'];
        $live = $head['live'] ?? null;
        $working = $head['working'] ?? null;
        $digest = $this->english_digest( $adapter->store_kind(), $fresh['english'] );
        $out = [];
        if ( null === $live && 'model' !== (string) ( $head['working_written_as'] ?? '' ) ) $out[] = 'missing';
        // Source-changed is derived per passage: a present English passage whose
        // fingerprint the slot does not carry. A passage with no English left
        // (a removed title) does not count, so its slot is not stuck forever;
        // a slot with no fingerprints falls back to the digest comparison.
        $slot_changed = static function ( ?array $slot ) use ( $fresh, $adapter, $digest ): bool {
            if ( null === $slot ) return false;
            $hashes = IARF_Translation_Record::hash_map( $slot['unit_hashes'] ?? null );
            if ( [] === $hashes ) return ! is_string( $slot['source_digest'] ?? null ) || ! hash_equals( (string) $slot['source_digest'], $digest );
            foreach ( IARF_Translation_Record::passages( $adapter->store_kind() ) as $passage => $definition ) {
                $english_text = (string) ( $fresh['english'][ $passage ] ?? '' );
                if ( '' === $english_text ) continue;
                if ( ! isset( $hashes[ $passage ] ) || ! hash_equals( (string) $hashes[ $passage ], IARF_Translation_Record::fingerprint( $definition['format'], $english_text ) ) ) return true;
            }
            return false;
        };
        if ( null !== $live ? $slot_changed( $live ) : $slot_changed( $working ) ) $out[] = 'source_changed';
        if ( null !== $this->text_under_check( $fresh ) ) $out[] = 'unchecked';
        return $out;
    }

    private function english_digest( string $store_kind, array $english ): string {
        if ( 'activity' === $store_kind ) return IARF_Translation_Record::activity_digest( (string) ( $english['body'] ?? '' ), (string) ( $english['title'] ?? '' ) );
        return IARF_Translation_Record::event_digest( (string) ( $english['title'] ?? '' ), (string) ( $english['description'] ?? '' ) );
    }

    /** Whether one event population row is in any requested run state. */
    private function event_state_matches( array $row, ?array $head, array $versions, array $states ): bool {
        $digest = (string) ( $row['source_digest'] ?? '' );
        $live = null !== $head && isset( $head['live_mode'] ) && '' !== (string) $head['live_mode'];
        $found = [];
        if ( ! $live && 'model' !== (string) ( $head['working_written_as'] ?? '' ) ) $found[] = 'missing';
        if ( $live ) {
            if ( ! is_string( $head['live_source_digest'] ?? null ) || ! hash_equals( (string) $head['live_source_digest'], $digest ) ) $found[] = 'source_changed';
        } elseif ( is_string( $head['working_source_digest'] ?? null ) && ! hash_equals( (string) $head['working_source_digest'], $digest ) ) {
            $found[] = 'source_changed';
        }
        $version = $live && (int) ( $head['live_version_id'] ?? 0 ) > 0 ? ( $versions[ (int) $head['live_version_id'] ] ?? null ) : null;
        $machine = is_array( $version ) ? ( $version['machine_check'] ?? null ) : null;
        $working_candidate = 1 === (int) ( $head['has_draft'] ?? 0 ) && 'model' === (string) ( $head['working_written_as'] ?? '' );
        if ( $working_candidate ) {
            if ( is_string( $head['working_source_digest'] ?? null ) && hash_equals( (string) $head['working_source_digest'], $digest ) ) $found[] = 'unchecked';
        } elseif ( $live && 'model' === (string) $head['live_mode'] && empty( $machine ) && is_string( $head['live_source_digest'] ?? null ) && hash_equals( (string) $head['live_source_digest'], $digest ) ) {
            $found[] = 'unchecked';
        }
        return [] !== array_intersect( $found, $states );
    }

    /**
     * Plan one item into a starting run: its units, or a named skip.
     *
     * @phpstan-impure Mutates the run by reference.
     *
     * @param array<string,mixed> $data Adapter item_data reply.
     * @param array<string,string>|null $written Written fingerprints by passage (made_by_run).
     */
    private function plan_into_run( array &$run, IARF_Translation_Source_Adapter $adapter, string $item_key, int $identity, array $data, ?array $written, int $actor, array &$skipped ): bool {
        $source_ref = 'activity' === $run['source_kind'] ? $identity : $item_key;
        if ( isset( $data['errors'][ $item_key ] ) ) {
            $skipped[] = [ 'source' => $source_ref, 'reason' => 'unsupported' ];
            return false;
        }
        $fresh = $data['items'][ $item_key ] ?? null;
        if ( null === $fresh ) {
            $skipped[] = [ 'source' => $source_ref, 'reason' => 'unsupported' ];
            return false;
        }
        [ $specs, $skip ] = $this->plan_specs( $fresh, $adapter, $run['pass'], $run['ending'], (bool) $run['replace_person_version'], $written ?? [], 'start' );
        if ( null !== $skip || [] === $specs ) {
            // A publish run re-stamps a live slot whose only drift is a removed
            // passage (its digest still covers the gone title), without a model
            // call, so the queue and overview stop calling it changed.
            if ( 'unchanged' === $skip && 'publish' === ( $run['ending'] ?? '' ) && 'translate' === ( $run['pass'] ?? 'translate' ) && 'activity' === $run['source_kind'] ) $this->restamp_removed_passage( $run, $adapter, $item_key, $fresh, $actor );
            $skipped[] = [ 'source' => $source_ref, 'reason' => $skip ?? 'unsupported' ];
            return false;
        }
        $run['items'][ $item_key ] = [
            'item_key' => $item_key, 'identity' => $identity, 'taken' => true, 'settled' => false,
            'published_version' => null, 'checked_version' => null, 'check_recorded' => false,
        ];
        if ( ! in_array( $identity, $run['ids'], true ) && $identity > 0 ) $run['ids'][] = $identity;
        sort( $run['ids'], SORT_NUMERIC );
        foreach ( $specs as $spec ) {
            $unit_id = $adapter->unit_id_for( $item_key, $spec['passage'] );
            $run['units'][ self::unit_key( $item_key, $spec['passage'] ) ] = [
                'unit_id' => $unit_id, 'item_key' => $item_key, 'identity' => $identity,
                'passage' => $spec['passage'], 'format' => $spec['format'],
                'status' => 'pending', 'ending' => null, 'reason' => null, 'problems' => 0,
                'order' => count( $run['units'] ),
                'source_fingerprint' => null, 'current_fingerprint' => null,
                'source_hash' => null, 'checked_text' => $spec['checked_text'] ?? null,
                'written_fingerprint' => null, 'verdict' => null, 'note' => null, 'handed_text' => null,
            ];
        }
        return true;
    }

    /**
     * Re-stamp a live slot whose digest still covers a removed passage, by
     * republishing its carried texts with no handed passages. Best effort: a
     * person's live passage (or a newer unpublished draft) refuses it inside
     * the store, and the slot simply keeps its old stamp.
     */
    private function restamp_removed_passage( array $run, IARF_Translation_Source_Adapter $adapter, string $item_key, array $fresh, int $actor ): void {
        $live = $fresh['head']['live'] ?? null;
        if ( ! is_array( $live ) ) return;
        $current_digest = $this->english_digest( 'activity', $fresh['english'] );
        if ( is_string( $live['source_digest'] ?? null ) && hash_equals( (string) $live['source_digest'], $current_digest ) ) return;
        $working = $fresh['head']['working'] ?? null;
        if ( is_array( $working ) && IARF_Translation_Record::texts( 'activity', $working ) !== IARF_Translation_Record::texts( 'activity', $live ) ) return;
        $adapter->write_review( 'publish', $item_key, (string) $run['target_language'], [
            'source_hash' => (string) $fresh['source_hash'],
            'revision' => (int) ( $fresh['head']['working_revision'] ?? 0 ) + (int) ( $fresh['head']['live_revision'] ?? 0 ),
            'passages' => [], 'as' => 'model', 'for_run' => true,
        ], $actor );
    }

    private static function unit_key( string $item_key, string $passage ): string {
        return $item_key . ':' . $passage;
    }

    /**
     * The passages a run may take from one fresh item, or the reason it may not.
     *
     * @param array<string,string> $written Written fingerprints by passage.
     * @return array{0:list<array<string,mixed>>,1:?string}
     */
    private function plan_specs( array $fresh, IARF_Translation_Source_Adapter $adapter, string $pass, string $ending, bool $replace, array $written, string $when ): array {
        $store_kind = $adapter->store_kind();
        $english = $fresh['english'];
        $head = $fresh['head'];
        $person_passages = array_values( (array) ( $fresh['person_passages'] ?? [] ) );
        $working_person = null !== ( $head['working'] ?? null ) && 'person' === (string) ( $head['working_written_as'] ?? '' );
        $specs = [];
        if ( 'translate' === $pass ) {
            if ( 'in_review' === (string) ( $head['working_status'] ?? '' ) && ! $replace ) return [ [], 'awaiting_review' ];
            if ( $working_person && ! $replace && 'publish' !== $ending ) return [ [], 'person_version' ];
            $live = $head['live'] ?? null;
            $live_hashes = is_array( $live ) ? IARF_Translation_Record::hash_map( $live['unit_hashes'] ?? null ) : [];
            $live_texts = is_array( $live ) ? IARF_Translation_Record::texts( $store_kind, $live ) : [];
            // The live slot's guards must still bind this snapshot for its text to
            // be carried: a reply whose context moved is stale even though its own
            // English stands, and must be planned again. The body also needs its
            // source guard; the pre-TR-51 whole-binding hash is recognised too.
            $snapshot = is_array( $fresh['snapshot'] ?? null ) ? $fresh['snapshot'] : [];
            $binding_ok = ! is_array( $live ) || ! isset( $live['binding_hash'] ) || ( isset( $snapshot['binding_hash'] ) && is_string( $live['binding_hash'] ) && ( hash_equals( (string) $snapshot['binding_hash'], $live['binding_hash'] ) || ( is_array( $snapshot['binding'] ?? null ) && hash_equals( IARF_Translation_Contract_V1::fingerprint( $snapshot['binding'] ), $live['binding_hash'] ) ) ) );
            $source_ok = ! is_array( $live ) || ! isset( $live['source_hash'] ) || (string) $live['source_hash'] === (string) ( $fresh['source_hash'] ?? '' );
            $skipped_live = false;
            foreach ( IARF_Translation_Record::passages( $store_kind ) as $passage => $definition ) {
                if ( '' === (string) ( $english[ $passage ] ?? '' ) ) continue;
                if ( ! $replace && in_array( $passage, $person_passages, true ) ) continue;
                // A passage already live against this English is carried into the
                // settled write, not asked again: a title-only edit plans only the
                // title unit, a body-only edit only the body unit. A replace run
                // asks for every passage again, as it always has.
                // A moved root or parent alone keeps the live text carried, and the feed keeps serving it.
                $guards_ok = $binding_ok && ( 'body' !== $passage || $source_ok );
                // Activities only: an event's source hash also binds its language
                // tag, which fingerprints do not see, so an equivalent-tag move
                // must replan every passage as it always has.
                if ( 'activity' === $store_kind && ! $replace && $guards_ok && isset( $live_hashes[ $passage ] ) && '' !== (string) ( $live_texts[ $passage ] ?? '' ) && hash_equals( (string) $live_hashes[ $passage ], IARF_Translation_Record::fingerprint( $definition['format'], (string) $english[ $passage ] ) ) ) { $skipped_live = true; continue; }
                $specs[] = [
                    'passage' => $passage, 'format' => $definition['format'],
                    'about' => $this->about_for( $fresh, $passage ),
                    'checked_text' => null,
                ];
            }
            if ( [] === $specs ) {
                $reason = ( [] !== $person_passages || $working_person ) ? 'person_version' : ( $skipped_live ? 'unchanged' : 'unsupported' );
                return [ [], $reason ];
            }
            return [ $specs, null ];
        }
        // Check pass.
        $candidate = $this->text_under_check( $fresh );
        if ( null === $candidate ) {
            if ( [] !== $written ) return [ [], 'current_changed' ];
            if ( 'start' === $when ) {
                $reason = ( $working_person || 'review' === (string) ( $head['live_mode'] ?? '' ) ) ? 'person_version' : 'unchanged';
            } else {
                $reason = ( $working_person || 'review' === (string) ( $head['live_mode'] ?? '' ) ) ? 'person_version' : 'current_changed';
            }
            return [ [], $reason ];
        }
        if ( $this->english_changed_since( $candidate['slot'], $english, $store_kind ) ) return [ [], 'source_changed' ];
        foreach ( IARF_Translation_Record::passages( $store_kind ) as $passage => $definition ) {
            if ( '' === (string) ( $english[ $passage ] ?? '' ) ) continue;
            if ( in_array( $passage, $person_passages, true ) ) continue;
            $current = (string) ( $candidate['texts'][ $passage ] ?? '' );
            if ( '' === $current ) continue;
            if ( null !== IARF_Translation_Contract_V1::unit_problem( $definition['format'], $current ) ) continue;
            if ( [] !== $written ) {
                if ( ! isset( $written[ $passage ] ) ) continue;
                $fp = IARF_Translation_Record::fingerprint( $definition['format'], $current );
                if ( ! hash_equals( (string) $written[ $passage ], $fp ) ) continue;
            }
            $specs[] = [
                'passage' => $passage, 'format' => $definition['format'],
                'about' => $this->about_for( $fresh, $passage ),
                'checked_text' => $candidate['kind'],
                'current' => $current,
            ];
        }
        if ( [] === $specs ) {
            if ( [] !== $written ) return [ [], 'current_changed' ];
            return [ [], 'unsupported' ];
        }
        return [ $specs, null ];
    }

    /** The packet's about for one passage. */
    private function about_for( array $fresh, string $passage ): array {
        $field = match ( $passage ) {
            'title' => 'Title',
            'description' => 'Description',
            default => 'Text',
        };
        return [
            'item' => (string) ( $fresh['about_item'] ?? '' ),
            'kind' => (string) ( $fresh['about_kind'] ?? '' ),
            'field' => $field,
        ];
    }

    /**
     * The text under check of one item: a model's real draft first, else a live
     * model text no second model has checked.
     *
     * @return array{kind:string,texts:array<string,string>,slot:array<string,mixed>}|null
     */
    private function text_under_check( array $fresh ): ?array {
        $head = $fresh['head'];
        $working = $head['working'] ?? null;
        $live = $head['live'] ?? null;
        $store_kind = ( isset( $fresh['english']['body'] ) ) ? 'activity' : 'cal_event';
        if ( is_array( $working ) && 'model' === (string) ( $head['working_written_as'] ?? '' ) && 1 === (int) ( $head['has_draft'] ?? 0 ) ) {
            return [ 'kind' => 'working', 'texts' => IARF_Translation_Record::texts( $store_kind, $working ), 'slot' => $working ];
        }
        if ( is_array( $live ) && 'model' === (string) ( $head['live_mode'] ?? '' ) && empty( $fresh['machine_check'] ) ) {
            return [ 'kind' => 'live', 'texts' => IARF_Translation_Record::texts( $store_kind, $live ), 'slot' => $live ];
        }
        return null;
    }

    /** Whether the English changed since a stored text was made (missing fingerprints fail closed). */
    private function english_changed_since( array $slot, array $english, string $store_kind ): bool {
        $stored = IARF_Translation_Record::hash_map( $slot['unit_hashes'] ?? null );
        if ( [] === $stored ) {
            $digest = $this->english_digest( $store_kind, $english );
            return ! is_string( $slot['source_digest'] ?? null ) || ! hash_equals( (string) $slot['source_digest'], $digest );
        }
        foreach ( IARF_Translation_Record::passages( $store_kind ) as $passage => $definition ) {
            if ( '' === (string) ( $english[ $passage ] ?? '' ) ) continue;
            if ( ! isset( $stored[ $passage ] ) ) return true;
            $fp = IARF_Translation_Record::fingerprint( $definition['format'], (string) $english[ $passage ] );
            if ( ! hash_equals( (string) $stored[ $passage ], $fp ) ) return true;
        }
        return false;
    }

    /** Plant a check run's probes from its real units, deterministically. */
    private function plant_probes( array &$run, IARF_Translation_Source_Adapter $adapter, int $actor ): void {
        if ( 'check' !== ( $run['pass'] ?? '' ) || [] === $run['units'] ) return;
        $item_keys = [];
        foreach ( $run['units'] as $unit ) $item_keys[ (string) $unit['item_key'] ] = $unit['identity'];
        $identities = 'cal_event' === $adapter->kind() ? array_keys( $item_keys ) : array_values( $item_keys );
        $fresh_by_item = [];
        foreach ( array_chunk( $identities, 100 ) as $chunk ) {
            $data = $adapter->item_data( $chunk, $run['source_language'], $run['target_language'], $actor );
            if ( is_wp_error( $data ) ) {
                $run['probes_voided'] = true;
                return;
            }
            foreach ( $data['items'] as $key => $fresh ) $fresh_by_item[ $key ] = $fresh;
        }
        $units_map = [];
        foreach ( $run['units'] as $unit ) {
            $fresh = $fresh_by_item[ (string) $unit['item_key'] ] ?? null;
            $candidate = null !== $fresh ? $this->text_under_check( $fresh ) : null;
            if ( null === $candidate ) continue;
            $units_map[ (string) $unit['unit_id'] ] = [
                'format' => (string) $unit['format'],
                'english' => (string) ( $fresh['english'][ $unit['passage'] ] ?? '' ),
                'current' => (string) ( $candidate['texts'][ $unit['passage'] ] ?? '' ),
            ];
        }
        if ( [] === $units_map ) return;
        try {
            $probes = IARF_Translation_Contract_V1::check_probes( (string) $run['id'], $units_map );
        } catch ( InvalidArgumentException $error ) {
            $run['probes_voided'] = true;
            return;
        }
        $by_unit_id = [];
        foreach ( $run['units'] as $unit ) $by_unit_id[ (string) $unit['unit_id'] ] = $unit;
        $used = [];
        foreach ( $run['items'] as $item ) if ( (int) $item['identity'] > 0 ) $used[] = (int) $item['identity'];
        $allocated = [];
        $real_count = count( $run['units'] );
        foreach ( $probes as $spec ) {
            $target = $by_unit_id[ (string) $spec['english_of'] ] ?? null;
            if ( null === $target ) continue;
            $is_series = 'cal_event' === $adapter->kind() && str_starts_with( (string) $target['item_key'], 'series:' );
            if ( $is_series ) {
                // Real recurrence ids are 'rec-' plus 32 lowercase hex characters (36 in all).
                $suffix = 1;
                do {
                    $candidate_recurrence = 'rec-' . substr( hash( 'sha256', (string) $run['id'] . '|' . $target['unit_id'] . '|' . $suffix ), 0, 32 );
                    $suffix++;
                } while ( isset( $run['items'][ 'series:' . $candidate_recurrence ] ) || in_array( 'series:' . $candidate_recurrence, $allocated, true ) );
                $probe_id = 'series:' . $candidate_recurrence . ':' . (string) $target['passage'];
                $allocated[] = 'series:' . $candidate_recurrence;
            } else {
                $place_base = (int) $target['identity'];
                $free = null;
                for ( $distance = 0; $distance <= 1000; $distance++ ) {
                    $candidates = $distance === 0 ? [ $place_base ] : [ $place_base - $distance, $place_base + $distance ];
                    foreach ( $candidates as $candidate_id ) {
                        if ( $candidate_id < 1 ) continue;
                        if ( in_array( $candidate_id, $used, true ) || in_array( $candidate_id, $allocated, true ) ) continue;
                        $free = $candidate_id;
                        break 2;
                    }
                }
                if ( null === $free ) $free = max( array_merge( $used, $allocated, [ 0 ] ) ) + 1;
                $allocated[] = $free;
                $probe_id = 'activity' === $adapter->kind()
                    ? 'activity:' . $free . ':body'
                    : 'event:' . $free . ':' . (string) $target['passage'];
            }
            $rank = (int) hexdec( substr( hash( 'sha256', (string) $run['id'] . "\n" . $probe_id ), 0, 8 ) );
            $run['probes'][] = [
                'id' => $probe_id,
                'target_unit' => (string) $spec['english_of'],
                'donor_unit' => (string) $spec['current_of'],
                'english' => $units_map[ (string) $spec['english_of'] ]['english'],
                'current' => $units_map[ (string) $spec['current_of'] ]['current'],
                'format' => (string) $target['format'],
                'about' => $this->about_for( $fresh_by_item[ (string) $target['item_key'] ] ?? [], (string) $target['passage'] ),
                'passage' => (string) $target['passage'],
                'place' => $real_count > 0 ? $rank % $real_count : 0,
                'status' => 'pending', 'answered' => false, 'problems' => 0, 'reason' => null,
            ];
        }
    }

    /* ---------------- overview ---------------- */

    /** A population read failure answers retryable, never as an empty backlog. */
    private static function database_unavailable(): WP_Error {
        return new WP_Error( 'translation_database_unavailable', 'Translation runs are temporarily unavailable.', [ 'status' => 503, 'retryable' => true, 'reason' => 'database_unavailable' ] );
    }

    private function overview( array $args ): array|WP_Error {
        if ( ! self::contract_ready() ) return self::error( 'unavailable', 503 );
        // The pre-release overview named one source_kind; keep answering it as a missing-state count.
        if ( ! isset( $args['kinds'] ) && isset( $args['source_kind'] ) && ! isset( $args['states'] ) && ! isset( $args['pass'] ) ) {
            $args['kinds'] = [ 'cal_event' === $args['source_kind'] ? 'event' : 'activity' ];
            $args['states'] = [ 'missing' ];
        }
        $kinds = $args['kinds'] ?? null;
        if ( ! is_array( $kinds ) || 1 !== count( array_unique( array_map( 'strval', $kinds ) ) ) ) return new WP_Error( 'translation_kinds_required', 'A selector names exactly one kind: activity or event.', [ 'status' => 400, 'reason' => 'kinds_required' ] );
        $selector_args = [];
        foreach ( [ 'pass', 'states', 'made_by_run', 'kinds', 'within', 'since', 'limit' ] as $name ) {
            if ( array_key_exists( $name, $args ) ) $selector_args[ $name ] = $args[ $name ];
        }
        $target_arg = $args['target_language'] ?? null;
        if ( ! is_string( $target_arg ) || '' === $target_arg ) return self::error( 'invalid_request', 400 );
        try {
            $target = IARF_Translation_Contract_V1::normalize_language( $target_arg );
        } catch ( InvalidArgumentException $error ) {
            return self::error( 'invalid_request', 400 );
        }
        if ( 'und' === $target ) return self::error( 'invalid_request', 400 );
        try {
            $selector = IARF_Translation_Contract_V1::selector( $selector_args, self::OWNER, $target );
        } catch ( InvalidArgumentException $error ) {
            return self::selector_error( $selector_args );
        }
        $pass = $selector['pass'];
        if ( 'check' === $pass && ! self::check_ready() ) return new WP_Error( 'translation_pass_unavailable', 'A check run needs translation contract revision 5.', [ 'status' => 409, 'reason' => 'pass_unavailable' ] );
        $kind = 'event' === $selector['kinds'][0] ? 'cal_event' : 'activity';
        $gate = $this->gate( $kind );
        if ( is_wp_error( $gate ) ) return $gate;
        $replace = true === ( $args['replace_person_version'] ?? false );
        $since = self::since_utc( $selector['since'] ?? null );
        if ( isset( $selector['made_by_run'] ) ) {
            $count = $this->overview_made_by_run( $selector, $kind, $target, $args );
            if ( is_wp_error( $count ) ) return $count;
            return [ 'counts' => [ 'unchecked' => $count ], 'total' => $count ];
        }
        if ( isset( $selector['within'] ) ) {
            $counts = [];
            foreach ( $selector['states'] as $state ) $counts[ $state ] = 0;
            return [ 'counts' => $counts, 'total' => 0 ];
        }
        if ( 'activity' === $kind ) {
            try {
                $counts = IARF_Translation_Review_Provider::run_activity_counts( $target, $selector['states'], $since, 'translate' === $pass && ! $replace );
            } catch ( RuntimeException $error ) {
                return self::database_unavailable();
            }
            $total = (int) ( $counts['__total'] ?? 0 );
            unset( $counts['__total'] );
            return [ 'counts' => $counts, 'total' => $total ];
        }
        try {
            $counts = $this->overview_events( $selector, $target, $since, $replace );
        } catch ( RuntimeException $error ) {
            return self::database_unavailable();
        }
        $total = (int) ( $counts['__total'] ?? 0 );
        unset( $counts['__total'] );
        return [ 'counts' => $counts, 'total' => $total ];
    }

    private function overview_events( array $selector, string $target, ?string $since, bool $replace ): array {
        $population = IARF_Translation_Review_Provider::run_event_population();
        $keys = array_keys( $population );
        $heads = IARF_Translation_Review_Provider::run_event_heads( $keys, $target );
        $versions = IARF_Translation_Review_Provider::run_versions_by_id( array_map( static fn( $row ) => $row['live_version_id'] ?? 0, $heads ) );
        $counts = [];
        foreach ( $selector['states'] as $state ) $counts[ $state ] = 0;
        $total = 0;
        foreach ( $population as $key => $row ) {
            if ( null !== $since && (string) ( $row['updated_at'] ?? '' ) < $since ) continue;
            $head = $heads[ $key ] ?? null;
            if ( 'translate' === $selector['pass'] && ! $replace && ( 'person' === (string) ( $head['working_written_as'] ?? '' ) || 'in_review' === (string) ( $head['working_status'] ?? '' ) ) ) continue;
            $digest = (string) ( $row['source_digest'] ?? '' );
            $live = null !== $head && isset( $head['live_mode'] ) && '' !== (string) $head['live_mode'];
            $found = [];
            if ( ! $live && 'model' !== (string) ( $head['working_written_as'] ?? '' ) ) $found[] = 'missing';
            if ( $live ) {
                if ( ! is_string( $head['live_source_digest'] ?? null ) || ! hash_equals( (string) $head['live_source_digest'], $digest ) ) $found[] = 'source_changed';
            } elseif ( is_string( $head['working_source_digest'] ?? null ) && ! hash_equals( (string) $head['working_source_digest'], $digest ) ) {
                $found[] = 'source_changed';
            }
            $version = $live && (int) ( $head['live_version_id'] ?? 0 ) > 0 ? ( $versions[ (int) $head['live_version_id'] ] ?? null ) : null;
            $working_candidate = 1 === (int) ( $head['has_draft'] ?? 0 ) && 'model' === (string) ( $head['working_written_as'] ?? '' );
            if ( $working_candidate ) {
                if ( is_string( $head['working_source_digest'] ?? null ) && hash_equals( (string) $head['working_source_digest'], $digest ) ) $found[] = 'unchecked';
            } elseif ( $live && 'model' === (string) $head['live_mode'] && empty( $version['machine_check'] ?? null ) && is_string( $head['live_source_digest'] ?? null ) && hash_equals( (string) $head['live_source_digest'], $digest ) ) {
                $found[] = 'unchecked';
            }
            $hit = array_intersect( $found, $selector['states'] );
            if ( [] !== $hit ) $total++;
            foreach ( $hit as $state ) $counts[ $state ]++;
        }
        $counts['__total'] = $total;
        return $counts;
    }

    private function overview_made_by_run( array $selector, string $kind, string $target, array $args ): int|WP_Error {
        $made_id = (string) $selector['made_by_run'];
        if ( ! self::uuid_valid( $made_id ) ) return self::error( 'invalid_request', 400 );
        $actor = $args['__actor'] ?? $this->overview_actor;
        $resource = $args['__resource'] ?? $this->overview_resource;
        $row = $this->row( $this->prepare( 'SELECT * FROM %i WHERE id = %s AND actor_id = %d AND resource_key = %s', $this->tables['runs'], $made_id, (int) $actor, (string) $resource ) );
        if ( is_wp_error( $row ) ) return $row;
        if ( null === $row ) return self::error( 'made_by_run_not_found', 404 );
        $made = $this->decode_run( $row );
        if ( is_wp_error( $made ) ) return $made;
        $written = [];
        foreach ( (array) ( $made['units'] ?? [] ) as $unit ) {
            if ( ! is_array( $unit ) || empty( $unit['written_fingerprint'] ) ) continue;
            $written[ (string) $unit['item_key'] ][ (string) $unit['passage'] ] = (string) $unit['written_fingerprint'];
        }
        if ( [] === $written ) {
            return new WP_Error( 'translation_run_outdated', 'That run predates written fingerprints. Check its items with states: unchecked.', [ 'status' => 409, 'reason' => 'outdated' ] );
        }
        $adapter = $this->adapter( $kind );
        if ( is_wp_error( $adapter ) ) return $adapter;
        $count = 0;
        foreach ( $written as $item_key => $by_passage ) {
            $identity = 'activity' === $kind ? (int) $item_key : 0;
            $data = $adapter->item_data( [ 'activity' === $kind ? $identity : $item_key ], IARF_Translation_Language_Policy::source_language(), $target, (int) $actor );
            if ( is_wp_error( $data ) || isset( $data['errors'][ $item_key ] ) ) continue;
            $fresh = $data['items'][ $item_key ] ?? null;
            if ( null === $fresh ) continue;
            [ $specs ] = $this->plan_specs( $fresh, $adapter, 'check', 'draft', false, $by_passage, 'start' );
            if ( [] !== $specs ) $count++;
        }
        return $count;
    }

    private int $overview_actor = 0;
    private string $overview_resource = '';

    /* ---------------- list ---------------- */

    private function run_list( array $args, int $actor, string $resource ): array|WP_Error {
        $page = max( 1, (int) ( $args['page'] ?? 1 ) );
        $per_page = min( 50, max( 1, (int) ( $args['per_page'] ?? 25 ) ) );
        $all = true === ( $args['all'] ?? false );
        $this->overview_actor = $actor;
        $this->overview_resource = $resource;
        if ( $all ) {
            $total = $this->database->get_var( $this->prepare( 'SELECT COUNT(*) FROM %i', $this->tables['runs'] ) );
            $rows = $this->database->get_results( $this->prepare( 'SELECT * FROM %i ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', $this->tables['runs'], $per_page, ( $page - 1 ) * $per_page ), ARRAY_A );
        } else {
            $total = $this->database->get_var( $this->prepare( 'SELECT COUNT(*) FROM %i WHERE actor_id = %d AND resource_key = %s', $this->tables['runs'], $actor, $resource ) );
            $rows = $this->database->get_results( $this->prepare( 'SELECT * FROM %i WHERE actor_id = %d AND resource_key = %s ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', $this->tables['runs'], $actor, $resource, $per_page, ( $page - 1 ) * $per_page ), ARRAY_A );
        }
        if ( ! is_array( $rows ) ) return self::error( 'storage_failed', 503 );
        $runs = [];
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) ) continue;
            $run = $this->decode_run( $row );
            if ( is_wp_error( $run ) ) continue;
            $runs[] = $this->list_projection( $run, $row );
        }
        return [ 'runs' => $runs, 'page' => $page, 'per_page' => $per_page, 'total' => (int) ( $total ?? count( $runs ) ) ];
    }

    private function list_projection( array $run, array $row ): array {
        $created = (string) ( $row['created_at'] ?? '' );
        $iso = '';
        $ts = strtotime( $created . ' UTC' );
        if ( false !== $ts ) $iso = gmdate( 'Y-m-d\TH:i:s+00:00', $ts );
        if ( empty( $run['v2'] ) ) {
            $counts = $this->legacy_counts( $run )['counts'];
            $left = $this->open_count( $counts );
            return [
                'run_id' => (string) $run['id'], 'pass' => 'translate',
                'ending' => 'activate_private' === (string) ( $run['intent'] ?? 'draft' ) ? 'publish' : 'draft',
                'target_language' => (string) ( $run['target_language'] ?? IARF_Translation_Language_Policy::default_target() ),
                'status' => $this->legacy_status( $run, $counts ),
                'created_at' => $iso, 'counts' => $counts, 'left' => $left,
                'selector' => null, 'cursor' => null, 'checks_voided' => null, 'checks_withheld' => null,
            ];
        }
        $counts = $this->census( $run );
        return [
            'run_id' => (string) $run['id'], 'pass' => (string) ( $run['pass'] ?? 'translate' ),
            'ending' => (string) ( $run['ending'] ?? 'draft' ),
            'target_language' => (string) ( $run['target_language'] ?? IARF_Translation_Language_Policy::default_target() ),
            'status' => $this->run_status( $run, $counts ),
            'created_at' => $iso, 'counts' => $counts, 'left' => $this->open_count( $counts ),
            'selector' => $run['selector'] ?? null, 'cursor' => $run['cursor'] ?? null,
            'checks_voided' => $run['checks_voided'] ?? null,
            'checks_withheld' => self::checks_withheld( $run ),
        ];
    }

    /* ---------------- claim and batches ---------------- */

    private function claim( array $run, array $args, IARF_Translation_Source_Adapter $adapter, array $manifest ): array|WP_Error {
        $key = self::key( $args );
        if ( is_wp_error( $key ) ) return $key;
        $worker = self::worker_label( $args );
        if ( is_wp_error( $worker ) ) return $worker;
        $hash = self::hash( [ 'known_manifest_hash' => $args['known_manifest_hash'] ?? null, 'worker' => $worker ] );
        if ( isset( $run['claims'][ $key ] ) ) {
            $claim = $run['claims'][ $key ];
            if ( ! hash_equals( (string) $claim['hash'], $hash ) ) return self::error( 'idempotency_conflict', 409 );
            if ( empty( $claim['batch_id'] ) ) return (array) $claim['response'];
            $batch = $this->read_batch( (string) $claim['batch_id'], $run['id'] );
            if ( is_wp_error( $batch ) ) return $batch;
            if ( 'leased' !== $batch['status'] || (int) $batch['generation'] !== (int) $claim['generation'] || (int) $batch['expires_at'] <= time() ) return self::error( 'stale_retry', 409 );
            return $this->packet_for_batch( $run, $batch, $adapter, $manifest, ! empty( $claim['with_manifest'] ), (int) $run['actor_id'] );
        }
        $with_manifest = ! ( isset( $args['known_manifest_hash'] ) && is_string( $args['known_manifest_hash'] ) && hash_equals( (string) $run['protocol_hash'], $args['known_manifest_hash'] ) );
        $this->recover_expired( $run );
        $this->settle_ready_items( $run, $adapter, (int) $run['actor_id'] );
        if ( ! empty( $run['_dirty'] ) ) { $run['_dirty'] = false; }
        $batch = null;
        if ( ! empty( $run['current_batch'] ) ) {
            $batch = $this->read_batch( (string) $run['current_batch'], $run['id'] );
            if ( is_wp_error( $batch ) ) return $batch;
            if ( 'leased' === $batch['status'] && (int) $batch['expires_at'] > time() ) return self::error( 'lease_held', 409 );
        }
        $selection = $this->select( $run, $adapter, $manifest, (int) $run['actor_id'] );
        if ( is_wp_error( $selection ) ) return $selection;
        if ( [] === $selection['units'] && [] === $selection['probes'] ) {
            $summary = $this->summary( $run );
            $run['claims'][ $key ] = [ 'hash' => $hash, 'batch_id' => null, 'response' => $summary, 'with_manifest' => $with_manifest ];
            $run['claims'] = self::trim_claims( $run['claims'] );
            $saved = $this->save_run( $run );
            return is_wp_error( $saved ) ? $saved : $summary;
        }
        if ( null === $batch ) {
            $batch = [
                'id' => self::uuid(), 'run_id' => $run['id'], 'ordinal' => $run['next_ordinal']++,
                'unit_keys' => [], 'probe_ids' => [], 'context' => [],
                'generation' => 0, 'status' => 'available', 'ledger' => [],
            ];
        }
        $batch['generation'] = (int) $batch['generation'] + 1;
        $batch['ledger'] = [];
        $batch['nonce'] = bin2hex( random_bytes( 32 ) );
        $batch['expires_at'] = time() + (int) $run['lease_seconds'];
        $batch['status'] = 'leased';
        $batch['manifest_hash'] = (string) $manifest['protocol_hash'];
        $batch['lease_hash'] = hash( 'sha256', $this->lease_token( $batch ) );
        $batch['unit_keys'] = $selection['unit_keys'];
        $batch['probe_ids'] = $selection['probe_ids'];
        $batch['context'] = array_values( $selection['context_refs'] );
        foreach ( $selection['unit_keys'] as $unit_key ) {
            $run['units'][ $unit_key ]['status'] = 'leased';
            $run['units'][ $unit_key ]['source_fingerprint'] = $selection['bindings'][ $unit_key ]['source_fingerprint'] ?? null;
            $run['units'][ $unit_key ]['current_fingerprint'] = $selection['bindings'][ $unit_key ]['current_fingerprint'] ?? null;
            $run['units'][ $unit_key ]['source_hash'] = $selection['bindings'][ $unit_key ]['source_hash'] ?? null;
            $run['units'][ $unit_key ]['checked_text'] = $selection['bindings'][ $unit_key ]['checked_text'] ?? $run['units'][ $unit_key ]['checked_text'] ?? null;
        }
        foreach ( $run['probes'] as $index => $probe ) {
            if ( in_array( $probe['id'], $selection['probe_ids'], true ) ) $run['probes'][ $index ]['status'] = 'leased';
        }
        $token = $this->lease_token( $batch );
        if ( ! hash_equals( (string) $batch['lease_hash'], hash( 'sha256', $token ) ) ) return self::error( 'lease_recovery_required', 409 );
        try {
            $lean = IARF_Translation_Contract_V1::fit_packet( $manifest, $selection['units'], $selection['context'], $with_manifest );
        } catch ( InvalidArgumentException $error ) {
            return self::error( 'packet_too_large', 409 );
        }
        $packet = [
            'run_id' => $run['id'], 'batch_id' => $batch['id'], 'lease_token' => $token,
            'expires_at' => (int) $batch['expires_at'],
        ] + $lean;
        $batch['ledger']['claim'][ $key ] = [ 'hash' => $hash, 'generation' => $batch['generation'], 'with_manifest' => $with_manifest, 'expires_at' => $batch['expires_at'] ];
        $run['claims'][ $key ] = [ 'hash' => $hash, 'batch_id' => $batch['id'], 'generation' => $batch['generation'], 'with_manifest' => $with_manifest, 'expires_at' => $batch['expires_at'] ];
        $run['claims'] = self::trim_claims( $run['claims'] );
        $run['current_batch'] = $batch['id'];
        $run['current_lease_expires_at'] = $batch['expires_at'];
        $saved = $this->save_batch( $batch );
        if ( is_wp_error( $saved ) ) return $saved;
        $saved = $this->save_run( $run );
        return is_wp_error( $saved ) ? $saved : $packet;
    }

    /** Keep only the run's newest 64 claim receipts. */
    private static function trim_claims( array $claims ): array {
        if ( count( $claims ) <= 64 ) return $claims;
        return array_slice( $claims, -64, null, true );
    }

    /**
     * Choose the next packet's units against the frozen limits, planning each
     * candidate against the English as it is now.
     *
     * @return array{units:list<array>,probes:list<array>,unit_keys:list<string>,probe_ids:list<string>,context:list<array>,context_refs:array<string,array>,bindings:array<string,array>}|WP_Error
     */
    private function select( array &$run, IARF_Translation_Source_Adapter $adapter, array $manifest, int $actor ): array|WP_Error {
        $limits = $manifest['limits'];
        $max_units = min( (int) ( $run['lean']['max_units'] ?? self::LEAN_MAX_UNITS ), (int) $limits['max_units'] );
        $max_packet = (int) $limits['max_packet_bytes'];
        // Pending items in unit order, read in chunks only as the packet forms.
        $pending_items = [];
        foreach ( $run['units'] as $unit ) {
            if ( in_array( $unit['status'], [ 'pending', 'problem' ], true ) ) $pending_items[ $unit['item_key'] ] = $unit['identity'];
        }
        $pending_keys = array_map( 'strval', array_keys( $pending_items ) );
        $fresh_by_item = [];
        $loaded = 0;
        $load_error = null;
        $load_more = function () use ( &$loaded, &$fresh_by_item, &$load_error, $pending_keys, $pending_items, $adapter, $run, $actor ): bool {
            if ( $loaded >= count( $pending_keys ) ) return false;
            $chunk_keys = array_slice( $pending_keys, $loaded, 32 );
            $identities = 'cal_event' === $adapter->kind() ? $chunk_keys : array_map( static fn( $key ) => $pending_items[ $key ], $chunk_keys );
            $data = $adapter->item_data( $identities, $run['source_language'], $run['target_language'], $actor );
            if ( is_wp_error( $data ) ) {
                $load_error = $data;
                return false;
            }
            foreach ( $data['items'] as $item_key => $fresh ) $fresh_by_item[ (string) $item_key ] = $fresh;
            foreach ( $data['errors'] as $item_key => $error ) $fresh_by_item[ (string) $item_key ] = [ 'error' => $error ];
            $loaded += count( $chunk_keys );
            return true;
        };
        $ensure_loaded = static function ( string $item_key ) use ( &$loaded, $pending_keys, $load_more ): void {
            $index = array_search( $item_key, $pending_keys, true );
            if ( false === $index ) return;
            while ( $loaded <= $index && $load_more() ) {}
        };
        $planned = [];
        $bindings = [];
        $context_by_ref = [];
        $item_skip_cache = [];
        $planned_bytes = 1024;
        $planning_exhausted = true;
        foreach ( $run['units'] as $unit_key => $unit ) {
            if ( ! in_array( $unit['status'], [ 'pending', 'problem' ], true ) ) continue;
            if ( [] !== $planned && count( $planned ) >= $max_units ) { $planning_exhausted = false; break; }
            $item_key = (string) $unit['item_key'];
            $ensure_loaded( $item_key );
            if ( null !== $load_error ) return $load_error;
            $fresh = $fresh_by_item[ $item_key ] ?? null;
            if ( null === $fresh || isset( $fresh['error'] ) ) {
                $this->end_unit( $unit, 'skipped', 'unsupported' );
                $run['units'][ $unit_key ] = $unit;
                continue;
            }
            if ( ! array_key_exists( $item_key, $item_skip_cache ) ) {
                [ $specs, $skip ] = $this->plan_specs( $fresh, $adapter, $run['pass'], $run['ending'], (bool) $run['replace_person_version'], [], 'claim' );
                $item_skip_cache[ $item_key ] = [ 'specs' => $specs, 'skip' => $skip ];
            }
            $specs = $item_skip_cache[ $item_key ]['specs'];
            $skip = $item_skip_cache[ $item_key ]['skip'];
            $spec = null;
            foreach ( $specs as $candidate ) if ( $candidate['passage'] === $unit['passage'] ) $spec = $candidate;
            if ( null !== $skip || null === $spec ) {
                $reason = $skip ?? ( in_array( $unit['passage'], (array) ( $fresh['person_passages'] ?? [] ), true ) ? 'person_version' : ( 'check' === $run['pass'] ? 'current_changed' : 'unsupported' ) );
                $this->end_unit( $unit, 'skipped', $reason );
                $run['units'][ $unit_key ] = $unit;
                continue;
            }
            try {
                $unit_array = $this->build_planned_unit( $run, $adapter, $manifest, $fresh, $spec );
            } catch ( InvalidArgumentException|TypeError $error ) {
                $reason = $this->too_large( $fresh, $spec, $limits ) ? 'too_large' : 'unsupported';
                $this->end_unit( $unit, 'too_large' === $reason ? 'failed' : 'skipped', $reason );
                $run['units'][ $unit_key ] = $unit;
                continue;
            }
            $passage = (string) $unit['passage'];
            $bindings[ $unit_key ] = [
                'source_fingerprint' => IARF_Translation_Record::fingerprint( $spec['format'], (string) $fresh['english'][ $passage ] ),
                'current_fingerprint' => 'check' === $run['pass'] ? IARF_Translation_Record::fingerprint( $spec['format'], (string) $spec['current'] ) : null,
                'source_hash' => (string) $fresh['source_hash'],
                'checked_text' => $spec['checked_text'] ?? null,
            ];
            $planned[] = [ 'unit_key' => $unit_key, 'unit' => $unit_array, 'item_key' => $item_key ];
            $planned_bytes += IARF_Translation_Contract_V1::unit_bytes( $unit_array );
            foreach ( (array) ( $fresh['context'] ?? [] ) as $item ) {
                $ref = $adapter->context_ref( $item );
                $hash = self::hash( $ref );
                $context_by_ref[ $hash ] = [ 'ref' => $ref, 'entry' => self::context_entry( $item ) ];
            }
        }
        // Units ended at planning settle their handed siblings now (B1).
        $this->settle_ready_items( $run, $adapter, $actor, $fresh_by_item );
        // Probe due-ness and the last-packet rule (TR-02b F1, TR-25 S5).
        $before = 0;
        foreach ( $run['units'] as $unit ) if ( ! in_array( $unit['status'], [ 'pending', 'problem' ], true ) ) $before++;
        $open_probes = [];
        foreach ( (array) ( $run['probes'] ?? [] ) as $probe ) {
            if ( 'pending' === ( $probe['status'] ?? '' ) ) $open_probes[] = $probe;
        }
        $build_probe = function ( array $probe ) use ( $adapter, $manifest, &$run ): ?array {
            try {
                return [ 'probe' => $probe, 'unit' => $adapter->build_unit( $manifest, (string) $probe['id'], (string) $probe['english'], (string) $probe['format'], (array) $probe['about'], (string) $probe['current'], null ) ];
            } catch ( InvalidArgumentException|TypeError $error ) {
                $run['probes_voided'] = true;
                return null;
            }
        };
        $due = [];
        $probe_units = [];
        $selected = [];
        $used_bytes = 1024;
        $reached_end = $planning_exhausted;
        foreach ( $planned as $entry ) {
            $entry_order = (int) ( $run['units'][ $entry['unit_key'] ]['order'] ?? 0 );
            foreach ( $open_probes as $probe ) {
                if ( isset( $due[ $probe['id'] ] ) ) continue;
                if ( (int) $probe['place'] > $entry_order ) continue;
                // Never beside its target or donor: if either is already selected, the probe waits.
                $selected_ids = array_map( static fn( $e ) => $e['unit']['unit_id'], $selected );
                if ( in_array( (string) $probe['target_unit'], $selected_ids, true ) || in_array( (string) $probe['donor_unit'], $selected_ids, true ) ) continue;
                $built = $build_probe( $probe );
                if ( null === $built ) continue;
                $due[ $probe['id'] ] = $probe;
                $probe_units[] = $built;
                $used_bytes += IARF_Translation_Contract_V1::unit_bytes( $built['unit'] );
            }
            $held_ids = [];
            foreach ( $due as $probe ) { $held_ids[ (string) $probe['target_unit'] ] = true; $held_ids[ (string) $probe['donor_unit'] ] = true; }
            if ( isset( $held_ids[ $entry['unit']['unit_id'] ] ) ) continue;
            $entry_bytes = IARF_Translation_Contract_V1::unit_bytes( $entry['unit'] );
            if ( count( $selected ) + count( $probe_units ) + 1 > $max_units || $used_bytes + $entry_bytes > $max_packet ) {
                $reached_end = false;
                break;
            }
            $selected[] = $entry;
            $used_bytes += $entry_bytes;
        }
        if ( $reached_end ) {
            foreach ( $open_probes as $probe ) {
                if ( isset( $due[ $probe['id'] ] ) ) continue;
                $built = $build_probe( $probe );
                if ( null === $built ) continue;
                $due[ $probe['id'] ] = $probe;
                $probe_units[] = $built;
            }
            if ( [] !== $due ) {
                $held = [];
                foreach ( $due as $probe ) { $held[ (string) $probe['target_unit'] ] = true; $held[ (string) $probe['donor_unit'] ] = true; }
                $selected = array_values( array_filter( $selected, static fn( $entry ) => ! isset( $held[ $entry['unit']['unit_id'] ] ) ) );
            }
        }
        // Budget: drop real units from the tail, then probes, until the packet fits.
        $unit_bytes = static fn( array $units ): int => array_sum( array_map( static fn( $u ) => IARF_Translation_Contract_V1::unit_bytes( $u ), $units ) );
        while ( true ) {
            $all_units = array_merge( array_map( static fn( $e ) => $e['unit'], $selected ), array_map( static fn( $e ) => $e['unit'], $probe_units ) );
            $fits_count = count( $all_units ) <= $max_units;
            $fits_bytes = $unit_bytes( $all_units ) + 1024 <= $max_packet;
            if ( $fits_count && $fits_bytes ) break;
            if ( [] !== $selected ) { array_pop( $selected ); continue; }
            if ( [] !== $probe_units ) { array_pop( $probe_units ); continue; }
            break;
        }
        // A unit that cannot fit alone ends too_large instead of stranding the packet.
        if ( [] === $selected && [] === $probe_units && [] === $due ) {
            foreach ( $planned as $entry ) {
                try {
                    IARF_Translation_Contract_V1::fit_packet( $manifest, [ $entry['unit'] ], [], false );
                    $selected = [ $entry ];
                    break;
                } catch ( InvalidArgumentException $error ) {
                    $unit = $run['units'][ $entry['unit_key'] ];
                    $this->end_unit( $unit, 'failed', 'too_large' );
                    $run['units'][ $entry['unit_key'] ] = $unit;
                }
            }
        }
        $selected_keys = array_map( static fn( $entry ) => $entry['unit_key'], $selected );
        $probe_ids = array_map( static fn( $entry ) => (string) $entry['probe']['id'], $probe_units );
        $final_units = array_merge( array_map( static fn( $e ) => $e['unit'], $selected ), array_map( static fn( $e ) => $e['unit'], $probe_units ) );
        // Spread probes through the packet by their stored place among the selected reals.
        $units_out = [];
        $probe_index = 0;
        foreach ( $selected as $position => $entry ) {
            while ( $probe_index < count( $probe_units ) && (int) $probe_units[ $probe_index ]['probe']['place'] <= $before + $position ) {
                $units_out[] = $probe_units[ $probe_index ]['unit'];
                $probe_index++;
            }
            $units_out[] = $entry['unit'];
        }
        while ( $probe_index < count( $probe_units ) ) { $units_out[] = $probe_units[ $probe_index ]['unit']; $probe_index++; }
        $context = [];
        $context_refs = [];
        foreach ( $selected as $entry ) {
            $item_key = $entry['item_key'];
            foreach ( (array) ( $fresh_by_item[ $item_key ]['context'] ?? [] ) as $item ) {
                $ref = $adapter->context_ref( $item );
                $hash = self::hash( $ref );
                if ( isset( $context_refs[ $hash ] ) ) continue;
                $context_refs[ $hash ] = $ref;
                $context[] = self::context_entry( $item );
            }
        }
        return [
            'units' => $units_out,
            'probes' => array_map( static fn( $e ) => $e['unit'], $probe_units ),
            'unit_keys' => $selected_keys,
            'probe_ids' => $probe_ids,
            'context' => $context,
            'context_refs' => $context_refs,
            'bindings' => $bindings,
        ];
    }

    private function too_large( array $fresh, array $spec, array $limits ): bool {
        $bytes = strlen( (string) ( $fresh['english'][ $spec['passage'] ] ?? '' ) );
        if ( 'check' === $spec['checked_text'] || isset( $spec['current'] ) ) $bytes += strlen( (string) ( $spec['current'] ?? '' ) );
        return $bytes > (int) $limits['max_source_bytes'];
    }

    /** Build one planned packet unit from a spec. */
    private function build_planned_unit( array $run, IARF_Translation_Source_Adapter $adapter, array $manifest, array $fresh, array $spec ): array {
        $passage = (string) $spec['passage'];
        $unit_id = $adapter->unit_id_for( (string) $fresh['item_key'], $passage );
        if ( 'check' === $run['pass'] ) {
            return $adapter->build_unit( $manifest, $unit_id, (string) $fresh['english'][ $passage ], (string) $spec['format'], (array) $spec['about'], (string) $spec['current'], null );
        }
        $current = $this->translate_current( $fresh, $passage, $adapter->store_kind() );
        return $adapter->build_unit( $manifest, $unit_id, (string) $fresh['english'][ $passage ], (string) $spec['format'], (array) $spec['about'], null, $current );
    }

    /** A translate unit's current: the text it had before the English changed. */
    private function translate_current( array $fresh, string $passage, string $store_kind ): ?string {
        $head = $fresh['head'];
        $definition = IARF_Translation_Record::passages( $store_kind )[ $passage ] ?? null;
        if ( null === $definition ) return null;
        $fp = IARF_Translation_Record::fingerprint( $definition['format'], (string) ( $fresh['english'][ $passage ] ?? '' ) );
        $live = $head['live'] ?? null;
        if ( is_array( $live ) ) {
            $text = (string) ( IARF_Translation_Record::texts( $store_kind, $live )[ $passage ] ?? '' );
            $stored = IARF_Translation_Record::hash_map( $live['unit_hashes'] ?? null );
            if ( '' !== $text && ( ! isset( $stored[ $passage ] ) || ! hash_equals( (string) $stored[ $passage ], $fp ) ) ) return $text;
            return null;
        }
        $working = $head['working'] ?? null;
        if ( is_array( $working ) ) {
            $text = (string) ( IARF_Translation_Record::texts( $store_kind, $working )[ $passage ] ?? '' );
            $stored = IARF_Translation_Record::hash_map( $working['unit_hashes'] ?? null );
            if ( '' !== $text && ( ! isset( $stored[ $passage ] ) || ! hash_equals( (string) $stored[ $passage ], $fp ) ) ) return $text;
        }
        return null;
    }

    /** One read-only context entry: the earlier post's text, never its lease material. */
    private static function context_entry( array $item ): array {
        return [ 'activity_id' => (int) ( $item['activity_id'] ?? 0 ), 'html' => (string) ( $item['html'] ?? '' ) ];
    }

    private function batch_action( string $action, array $run, array $args, IARF_Translation_Source_Adapter $adapter, array $manifest ): array|WP_Error {
        if ( ! self::uuid_valid( $args['batch_id'] ?? null ) ) return self::error( 'invalid_batch', 400 );
        $batch = $this->read_batch( (string) $args['batch_id'], $run['id'] );
        if ( is_wp_error( $batch ) ) return $batch;
        $key = self::key( $args );
        if ( is_wp_error( $key ) ) return $key;
        $token = $args['lease_token'] ?? null;
        if ( ! is_string( $token ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $token ) || ! hash_equals( (string) ( $batch['lease_hash'] ?? '' ), hash( 'sha256', $token ) ) ) return self::error( 'lease_lost', 409 );
        if ( ! hash_equals( (string) $batch['lease_hash'], hash( 'sha256', $this->lease_token( $batch ) ) ) ) return self::error( 'lease_recovery_required', 409 );
        $payload = $args;
        unset( $payload['lease_token'], $payload['idempotency_key'] );
        $hash = self::hash( $payload );
        $receipt = $batch['ledger'][ $action ][ $key ] ?? null;
        if ( null !== $receipt ) {
            if ( ! hash_equals( (string) $receipt['hash'], $hash ) ) return self::error( 'idempotency_conflict', 409 );
            if ( (int) $receipt['generation'] !== (int) $batch['generation'] ) return self::error( 'stale_retry', 409 );
            if ( 'get_batch' === $action ) return $this->packet_for_batch( $run, $batch, $adapter, $manifest, true, (int) $run['actor_id'] );
            return (array) ( $receipt['response'] ?? [] );
        }
        if ( (string) $run['current_batch'] !== (string) $batch['id'] || 'leased' !== $batch['status'] || (int) $batch['expires_at'] <= time() ) return self::error( 'lease_lost', 409 );
        if ( 'submit' === $action ) return self::error( 'lease_lost', 409 );
        if ( 'get_batch' === $action ) {
            $response = $this->packet_for_batch( $run, $batch, $adapter, $manifest, true, (int) $run['actor_id'] );
            if ( is_wp_error( $response ) ) return $response;
            $batch['ledger'][ $action ][ $key ] = [ 'hash' => $hash, 'generation' => $batch['generation'], 'response' => null ];
            $saved = $this->save_batch( $batch );
            return is_wp_error( $saved ) ? $saved : $response;
        }
        if ( 'renew' === $action ) {
            $batch['expires_at'] = max( (int) $batch['expires_at'], time() + (int) $run['lease_seconds'] );
            $run['current_lease_expires_at'] = $batch['expires_at'];
            $response = [ 'run_id' => $run['id'], 'batch_id' => $batch['id'], 'expires_at' => $batch['expires_at'], 'status' => 'leased' ];
        } else {
            $batch['status'] = 'available';
            foreach ( (array) ( $batch['unit_keys'] ?? [] ) as $unit_key ) {
                if ( isset( $run['units'][ $unit_key ] ) && 'leased' === $run['units'][ $unit_key ]['status'] ) {
                    $run['units'][ $unit_key ]['status'] = ( (int) ( $run['units'][ $unit_key ]['problems'] ?? 0 ) > 0 ) ? 'problem' : 'pending';
                }
            }
            foreach ( (array) ( $run['probes'] ?? [] ) as $index => $probe ) {
                if ( 'leased' === ( $probe['status'] ?? '' ) && in_array( $probe['id'], (array) ( $batch['probe_ids'] ?? [] ), true ) ) $run['probes'][ $index ]['status'] = 'pending';
            }
            $run['current_batch'] = $batch['id'];
            $run['current_lease_expires_at'] = 0;
            $response = [ 'run_id' => $run['id'], 'batch_id' => $batch['id'], 'status' => 'released', 'next_action' => 'claim' ];
        }
        $batch['ledger'][ $action ][ $key ] = [ 'hash' => $hash, 'generation' => $batch['generation'], 'response' => $response ];
        $saved = $this->save_batch( $batch );
        if ( is_wp_error( $saved ) ) return $saved;
        $saved = $this->save_run( $run );
        return is_wp_error( $saved ) ? $saved : $response;
    }

    /** Rebuild a leased packet from its bindings; probes rebuild from their stored units. */
    private function packet_for_batch( array $run, array $batch, IARF_Translation_Source_Adapter $adapter, array $manifest, bool $with_manifest, int $actor ): array|WP_Error {
        if ( ! hash_equals( (string) $batch['lease_hash'], hash( 'sha256', $this->lease_token( $batch ) ) ) ) return self::error( 'lease_recovery_required', 409 );
        $item_keys = [];
        foreach ( (array) ( $batch['unit_keys'] ?? [] ) as $unit_key ) {
            if ( isset( $run['units'][ $unit_key ] ) ) $item_keys[ (string) $run['units'][ $unit_key ]['item_key'] ] = $run['units'][ $unit_key ]['identity'] ?? 0;
        }
        $fresh_by_item = [];
        if ( [] !== $item_keys ) {
            $identities = 'cal_event' === $adapter->kind() ? array_keys( $item_keys ) : array_values( $item_keys );
            $data = $adapter->item_data( $identities, $run['source_language'], $run['target_language'], $actor );
            if ( is_wp_error( $data ) ) return $data;
            $fresh_by_item = $data['items'];
            foreach ( $data['errors'] as $key => $error ) return self::error( 'source_drift', 409 );
        }
        $units = [];
        $context_by_ref = [];
        foreach ( (array) ( $batch['unit_keys'] ?? [] ) as $unit_key ) {
            $unit = $run['units'][ $unit_key ] ?? null;
            if ( null === $unit ) return self::error( 'source_drift', 409 );
            $fresh = $fresh_by_item[ (string) $unit['item_key'] ] ?? null;
            if ( null === $fresh ) return self::error( 'source_drift', 409 );
            $passage = (string) $unit['passage'];
            $fp = IARF_Translation_Record::fingerprint( (string) $unit['format'], (string) ( $fresh['english'][ $passage ] ?? '' ) );
            if ( ! hash_equals( (string) ( $unit['source_fingerprint'] ?? '' ), $fp ) ) return self::error( 'source_drift', 409 );
            foreach ( (array) ( $fresh['context'] ?? [] ) as $item ) {
                $ref = $adapter->context_ref( $item );
                $context_by_ref[ self::hash( $ref ) ] = self::context_entry( $item );
            }
            try {
                if ( 'check' === $run['pass'] ) {
                    $current = (string) ( $fresh['english'][ $passage ] ?? '' );
                    $candidate = $this->text_under_check( $fresh );
                    if ( null === $candidate ) return self::error( 'source_drift', 409 );
                    $current = (string) ( $candidate['texts'][ $passage ] ?? '' );
                    $units[] = $adapter->build_unit( $manifest, (string) $unit['unit_id'], (string) $fresh['english'][ $passage ], (string) $unit['format'], $this->about_for( $fresh, $passage ), $current, null );
                } else {
                    $units[] = $adapter->build_unit( $manifest, (string) $unit['unit_id'], (string) $fresh['english'][ $passage ], (string) $unit['format'], $this->about_for( $fresh, $passage ), null, $this->translate_current( $fresh, $passage, $adapter->store_kind() ) );
                }
            } catch ( InvalidArgumentException|TypeError $error ) {
                return self::error( 'packet_too_large', 409 );
            }
        }
        foreach ( (array) ( $batch['probe_ids'] ?? [] ) as $probe_id ) {
            $probe = null;
            foreach ( (array) ( $run['probes'] ?? [] ) as $candidate_probe ) if ( (string) $candidate_probe['id'] === (string) $probe_id ) $probe = $candidate_probe;
            if ( null === $probe ) return self::error( 'source_drift', 409 );
            try {
                $units[] = $adapter->build_unit( $manifest, (string) $probe['id'], (string) $probe['english'], (string) $probe['format'], (array) $probe['about'], (string) $probe['current'], null );
            } catch ( InvalidArgumentException|TypeError $error ) {
                return self::error( 'packet_too_large', 409 );
            }
        }
        $context = [];
        foreach ( (array) ( $batch['context'] ?? [] ) as $ref ) {
            $entry = $context_by_ref[ self::hash( (array) $ref ) ] ?? null;
            if ( null === $entry ) return self::error( 'source_drift', 409 );
            $context[] = $entry;
        }
        try {
            $lean = IARF_Translation_Contract_V1::fit_packet( $manifest, $units, $context, $with_manifest );
        } catch ( InvalidArgumentException $error ) {
            return self::error( 'packet_too_large', 409 );
        }
        return [
            'run_id' => $run['id'], 'batch_id' => $batch['id'], 'lease_token' => $this->lease_token( $batch ),
            'expires_at' => (int) $batch['expires_at'],
        ] + $lean;
    }

    /* ---------------- submit ---------------- */

    private function submit_action( array $args, int $actor, string $resource ): array|WP_Error {
        $run0 = $this->read_run( (string) ( $args['run_id'] ?? '' ), $actor, $resource, false );
        if ( is_wp_error( $run0 ) ) return $run0;
        if ( 'cancelled' === (string) ( $run0['status'] ?? '' ) ) return self::error( 'cancelled', 409 );
        if ( ! self::uuid_valid( $args['batch_id'] ?? null ) ) return self::error( 'invalid_batch', 400 );
        $adapter = $this->adapter( (string) $run0['source_kind'] );
        if ( is_wp_error( $adapter ) ) return $adapter;
        $batch0 = $this->read_batch( (string) $args['batch_id'], $run0['id'] );
        if ( is_wp_error( $batch0 ) ) return $batch0;
        $key = self::key( $args );
        if ( is_wp_error( $key ) ) return $key;
        $worker = self::worker_label( $args );
        if ( is_wp_error( $worker ) ) return $worker;
        $token = $args['lease_token'] ?? null;
        if ( ! is_string( $token ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $token ) || ! hash_equals( (string) ( $batch0['lease_hash'] ?? '' ), hash( 'sha256', $token ) ) ) return self::error( 'lease_lost', 409 );
        if ( ! hash_equals( (string) $batch0['lease_hash'], hash( 'sha256', $this->lease_token( $batch0 ) ) ) ) return self::error( 'lease_recovery_required', 409 );
        $payload = $args;
        unset( $payload['lease_token'], $payload['idempotency_key'] );
        $hash = self::hash( $payload );
        $receipt = $batch0['ledger']['submit'][ $key ] ?? null;
        if ( null !== $receipt ) {
            if ( ! hash_equals( (string) $receipt['hash'], $hash ) ) return self::error( 'idempotency_conflict', 409 );
            if ( (int) $receipt['generation'] !== (int) $batch0['generation'] ) return self::error( 'stale_retry', 409 );
            return (array) ( $receipt['response'] ?? [] );
        }
        if ( 'cancelled' === (string) ( $run0['status'] ?? '' ) ) return self::error( 'cancelled', 409 );
        if ( (string) $run0['current_batch'] !== (string) $batch0['id'] || 'leased' !== $batch0['status'] || (int) $batch0['expires_at'] <= time() ) return self::error( 'lease_lost', 409 );
        $manifest = $this->manifest_for_run( $run0, $adapter );
        if ( is_wp_error( $manifest ) ) return $manifest;
        $result = $args['result'] ?? null;
        if ( is_array( $result ) && 1 === count( $result ) && is_array( $result['result'] ?? null ) ) $result = $result['result'];
        if ( strlen( self::json( $result ) ) > (int) ( $run0['limits']['max_output_bytes'] ?? 0 ) ) return self::error( 'output_budget_exceeded', 413 );
        $expected_kind = (string) ( $manifest['response_schema']['properties']['result']['properties']['kind']['const'] ?? '' );
        if ( ! is_array( $result ) || array_diff( array_keys( $result ), [ 'kind', 'items' ] ) || ( $result['kind'] ?? null ) !== $expected_kind || ! is_array( $result['items'] ?? null ) || ! array_is_list( $result['items'] ) ) return self::error( 'invalid_result', 400 );
        $expected_ids = [];
        foreach ( (array) ( $batch0['unit_keys'] ?? [] ) as $unit_key ) if ( isset( $run0['units'][ $unit_key ] ) ) $expected_ids[] = (string) $run0['units'][ $unit_key ]['unit_id'];
        foreach ( (array) ( $batch0['probe_ids'] ?? [] ) as $probe_id ) $expected_ids[] = (string) $probe_id;
        if ( count( $result['items'] ) !== count( $expected_ids ) ) return self::error( 'invalid_result', 400 );
        $items = [];
        foreach ( $result['items'] as $item ) {
            if ( ! is_array( $item ) || ! is_string( $item['unit_id'] ?? null ) || ! in_array( $item['unit_id'], $expected_ids, true ) || isset( $items[ $item['unit_id'] ] ) ) return self::error( 'invalid_result', 400 );
            $items[ $item['unit_id'] ] = $item;
        }
        // Decide outside the journal guard: each item writes in its own store transaction.
        $run = $run0;
        $problems = $this->decide_submit( $run, $batch0, $items, $manifest, $adapter, $actor, $worker );
        if ( is_wp_error( $problems ) ) return $problems;
        $counts = $this->census( $run );
        $response = [ 'run_id' => $run['id'], 'batch_id' => $batch0['id'], 'status' => 'accepted', 'counts' => $counts ];
        if ( [] !== $problems ) $response['problems'] = $problems;
        $generation = (int) $batch0['generation'];
        // Apply to the journal inside the store guard.
        $apply = $adapter->guard( (array) $run0['ids'], function () use ( $run, $batch0, $actor, $resource, $key, $hash, $response, $generation ) {
            $locked = $this->read_run( $run['id'], $actor, $resource, true );
            if ( is_wp_error( $locked ) ) return $locked;
            if ( 'cancelled' === (string) ( $locked['status'] ?? '' ) ) return self::error( 'cancelled', 409 );
            $batch = $this->read_batch( (string) $batch0['id'], $locked['id'] );
            if ( is_wp_error( $batch ) ) return $batch;
            if ( (string) $locked['current_batch'] !== (string) $batch['id'] || (int) $batch['generation'] !== $generation || 'leased' !== $batch['status'] ) return self::error( 'lease_lost', 409 );
            $locked['units'] = $run['units'];
            $locked['items'] = $run['items'];
            $locked['probes'] = $run['probes'] ?? $locked['probes'];
            $locked['workers'] = $run['workers'] ?? [];
            $locked['checks_voided'] = $run['checks_voided'] ?? null;
            $batch['status'] = 'submitted';
            $batch['ledger']['submit'][ $key ] = [ 'hash' => $hash, 'generation' => $generation, 'response' => $response ];
            $locked['current_batch'] = null;
            $locked['current_lease_expires_at'] = 0;
            $saved = $this->save_batch( $batch );
            if ( is_wp_error( $saved ) ) return $saved;
            $saved = $this->save_run( $locked );
            return is_wp_error( $saved ) ? $saved : $response;
        } );
        return $apply;
    }

    /** The current text a planned check unit carries, recovered by the bound fingerprint after a replay. */
    private function planned_current_text( array $fresh, array $unit, array $returned ): string {
        $passage = (string) $unit['passage'];
        $candidate = $this->text_under_check( $fresh );
        if ( null !== $candidate ) return (string) ( $candidate['texts'][ $passage ] ?? '' );
        $head = $fresh['head'];
        $store_kind = isset( $fresh['english']['body'] ) ? 'activity' : 'cal_event';
        foreach ( [ $head['live'] ?? null, $head['working'] ?? null ] as $slot ) {
            if ( ! is_array( $slot ) ) continue;
            $text = (string) ( IARF_Translation_Record::texts( $store_kind, $slot )[ $passage ] ?? '' );
            if ( '' !== $text && hash_equals( (string) ( $unit['current_fingerprint'] ?? '' ), IARF_Translation_Record::fingerprint( (string) $unit['format'], $text ) ) ) return $text;
        }
        // Our own publish already landed: the live text is the corrected text returned.
        if ( 'corrected' === ( $returned['verdict'] ?? '' ) && is_array( $head['live'] ?? null ) ) {
            $text = (string) ( IARF_Translation_Record::texts( $store_kind, $head['live'] )[ $passage ] ?? '' );
            if ( '' !== $text && $text === (string) ( $returned['text'] ?? '' ) ) return $text;
        }
        return '';
    }

    /**
     * Hand in one packet against a working copy of the run, writing each settled
     * item through its store. Returns the packet's problems, or a WP_Error.
     *
     * @param array<string,array<string,mixed>> $items Unit id to returned item.
     * @return list<array{unit_id:string,reason:string}>|WP_Error
     */
    private function decide_submit( array &$run, array $batch, array $items, array $manifest, IARF_Translation_Source_Adapter $adapter, int $actor, string $worker ): array|WP_Error {
        $problems = [];
        $touched_items = [];
        $item_keys = [];
        foreach ( (array) ( $batch['unit_keys'] ?? [] ) as $unit_key ) {
            if ( isset( $run['units'][ $unit_key ] ) ) $item_keys[ (string) $run['units'][ $unit_key ]['item_key'] ] = $run['units'][ $unit_key ]['identity'] ?? 0;
        }
        $fresh_by_item = [];
        $errors_by_item = [];
        if ( [] !== $item_keys ) {
            $identities = 'cal_event' === $adapter->kind() ? array_keys( $item_keys ) : array_values( $item_keys );
            foreach ( array_chunk( $identities, 100 ) as $chunk ) {
                $data = $adapter->item_data( $chunk, $run['source_language'], $run['target_language'], $actor );
                if ( is_wp_error( $data ) ) {
                    // A server failure goes back to the worker, who sends the same submit again: it costs no try.
                    if ( self::infrastructure( $data ) ) return $data;
                    $edata = (array) ( $data->get_error_data() ?? [] );
                    $retryable = true === ( $edata['retryable'] ?? false ) || 'translation_source_read_conflict' === $data->get_error_code();
                    if ( ! $retryable ) return $data;
                    foreach ( $chunk as $identity ) $errors_by_item[ (string) $identity ] = 'server_error';
                    continue;
                }
                foreach ( $data['items'] as $key => $fresh ) $fresh_by_item[ $key ] = $fresh;
                foreach ( $data['errors'] as $key => $error ) $errors_by_item[ (string) $key ] = ( (int) $error['status'] >= 500 || 'translation_source_read_conflict' === $error['code'] ) ? 'server_error' : 'unsupported';
            }
        }
        foreach ( (array) ( $batch['unit_keys'] ?? [] ) as $unit_key ) {
            $unit = $run['units'][ $unit_key ];
            $item_key = (string) $unit['item_key'];
            $returned = $items[ (string) $unit['unit_id'] ];
            if ( isset( $errors_by_item[ $item_key ] ) ) {
                $reason = $errors_by_item[ $item_key ];
                if ( 'server_error' === $reason ) {
                    $problems[] = $this->register_problem( $run, $unit_key, 'server_error' );
                } else {
                    $this->end_unit( $unit, 'skipped', 'unsupported' );
                    $run['units'][ $unit_key ] = $unit;
                    $touched_items[ $item_key ] = true;
                }
                continue;
            }
            $fresh = $fresh_by_item[ $item_key ] ?? null;
            if ( null === $fresh ) {
                $problems[] = $this->register_problem( $run, $unit_key, 'server_error' );
                continue;
            }
            $passage = (string) $unit['passage'];
            $fp_now = IARF_Translation_Record::fingerprint( (string) $unit['format'], (string) ( $fresh['english'][ $passage ] ?? '' ) );
            if ( ! hash_equals( (string) ( $unit['source_fingerprint'] ?? '' ), $fp_now ) ) {
                $this->end_unit( $unit, 'skipped', 'source_changed' );
                $run['units'][ $unit_key ] = $unit;
                $touched_items[ $item_key ] = true;
                continue;
            }
            $planned_current = null;
            if ( 'check' === $run['pass'] ) {
                $planned_current = $this->planned_current_text( $fresh, $unit, $returned );
                if ( '' === $planned_current ) {
                    $this->end_unit( $unit, 'skipped', 'current_changed' );
                    $run['units'][ $unit_key ] = $unit;
                    $touched_items[ $item_key ] = true;
                    continue;
                }
            }
            try {
                $planned = 'check' === $run['pass']
                    ? $adapter->build_unit( $manifest, (string) $unit['unit_id'], (string) $fresh['english'][ $passage ], (string) $unit['format'], $this->about_for( $fresh, $passage ), $planned_current, null )
                    : $adapter->build_unit( $manifest, (string) $unit['unit_id'], (string) $fresh['english'][ $passage ], (string) $unit['format'], $this->about_for( $fresh, $passage ), null, $this->translate_current( $fresh, $passage, $adapter->store_kind() ) );
            } catch ( InvalidArgumentException|TypeError $error ) {
                $this->end_unit( $unit, 'skipped', 'unsupported' );
                $run['units'][ $unit_key ] = $unit;
                $touched_items[ $item_key ] = true;
                continue;
            }
            $problem = IARF_Translation_Contract_V1::result_problem( $manifest, $returned, $planned );
            if ( null !== $problem ) {
                $problems[] = $this->register_problem( $run, $unit_key, $problem );
                continue;
            }
            $handed = $this->validate_handed( $run, $fresh, $unit, $returned, $adapter );
            if ( isset( $handed['reason'] ) ) {
                $problems[] = $this->register_problem( $run, $unit_key, (string) $handed['reason'] );
                continue;
            }
            $run['units'][ $unit_key ]['handed_text'] = $handed['text'];
            $run['units'][ $unit_key ]['verdict'] = $handed['verdict'];
            $run['units'][ $unit_key ]['note'] = $handed['note'];
            $run['units'][ $unit_key ]['status'] = 'handed';
            $run['units'][ $unit_key ]['ending'] = null;
            if ( '' !== $worker && ! in_array( $worker, $run['workers'] ?? [], true ) ) $run['workers'][] = $worker;
            $touched_items[ $item_key ] = true;
        }
        // Probes in this packet.
        foreach ( (array) ( $batch['probe_ids'] ?? [] ) as $probe_id ) {
            $index = null;
            foreach ( (array) ( $run['probes'] ?? [] ) as $i => $probe ) if ( (string) $probe['id'] === (string) $probe_id ) $index = $i;
            if ( null === $index ) continue;
            $probe = $run['probes'][ $index ];
            $returned = $items[ (string) $probe_id ];
            try {
                $planned = $adapter->build_unit( $manifest, (string) $probe['id'], (string) $probe['english'], (string) $probe['format'], (array) $probe['about'], (string) $probe['current'], null );
            } catch ( InvalidArgumentException|TypeError $error ) {
                $planned = null;
            }
            if ( null === $planned ) {
                $run['probes_voided'] = true;
                $probe['status'] = 'dropped';
                $probe['answered'] = false;
                $probe['english'] = '';
                $probe['current'] = '';
                $probe['about'] = [];
                $run['probes'][ $index ] = $probe;
                continue;
            }
            $problem = IARF_Translation_Contract_V1::result_problem( $manifest, $returned, $planned );
            if ( null !== $problem ) {
                $probe['problems'] = (int) ( $probe['problems'] ?? 0 ) + 1;
                $probe['reason'] = $problem;
                if ( $probe['problems'] >= 3 ) {
                    $probe['status'] = 'dropped';
                    $probe['answered'] = false;
                    $probe['english'] = '';
                    $probe['current'] = '';
                    $probe['about'] = [];
                } else {
                    $probe['status'] = 'pending';
                }
                $run['probes'][ $index ] = $probe;
                $problems[] = [ 'unit_id' => (string) $probe_id, 'reason' => $problem ];
                continue;
            }
            if ( '' !== $worker && ! in_array( $worker, $run['workers'] ?? [], true ) ) $run['workers'][] = $worker;
            $verdict = (string) ( $returned['verdict'] ?? '' );
            $probe['english'] = '';
            $probe['current'] = '';
            $probe['about'] = [];
            if ( 'right' === $verdict ) {
                $run['checks_voided'] = 'probe_right';
                $probe['status'] = 'dropped';
                $probe['answered'] = true;
                $probe['reason'] = 'probe_right';
            } else {
                $probe['status'] = 'dropped';
                $probe['answered'] = true;
                $probe['reason'] = null;
            }
            $run['probes'][ $index ] = $probe;
        }
        foreach ( array_keys( $touched_items ) as $item_key ) {
            $settle_problems = $this->settle_item( $run, (string) $item_key, $fresh_by_item[ $item_key ] ?? null, $adapter, $actor );
            foreach ( $settle_problems as $problem ) $problems[] = $problem;
        }
        // Handed texts leave the journal once their unit has ended.
        foreach ( $run['units'] as $unit_key => $unit ) {
            if ( null !== ( $unit['ending'] ?? null ) ) $run['units'][ $unit_key ]['handed_text'] = null;
        }
        return $problems;
    }

    /**
     * Validate one handed unit against the contract, then the store's whole-text rules.
     *
     * @return array{text:?string,verdict:?string,note:?string,reason?:string}
     */
    private function validate_handed( array $run, array $fresh, array $unit, array $returned, IARF_Translation_Source_Adapter $adapter ): array {
        $passage = (string) $unit['passage'];
        $note = isset( $returned['note'] ) && is_string( $returned['note'] ) && '' !== $returned['note'] ? (string) $returned['note'] : null;
        if ( 'translate' === $run['pass'] ) {
            $text = (string) ( $returned['text'] ?? '' );
            $candidate = $this->candidate_texts( $fresh, $this->handed_sent( $run, $unit, $text ), 'publish' === $run['ending'] ? 'publish_model' : 'save', $adapter, true );
            if ( is_wp_error( $candidate ) ) return [ 'text' => null, 'verdict' => null, 'note' => $note, 'reason' => $this->validate_reason( $candidate ) ];
            return [ 'text' => (string) $candidate[ $passage ], 'verdict' => null, 'note' => $note ];
        }
        $verdict = (string) ( $returned['verdict'] ?? '' );
        $candidate_text = $this->text_under_check( $fresh );
        $current_text = null !== $candidate_text ? (string) ( $candidate_text['texts'][ $passage ] ?? '' ) : '';
        if ( 'corrected' === $verdict ) {
            $text = (string) ( $returned['text'] ?? '' );
            $bound_fp = (string) ( $unit['current_fingerprint'] ?? '' );
            $still_bound = '' === $bound_fp || hash_equals( $bound_fp, IARF_Translation_Record::fingerprint( (string) $unit['format'], $current_text ) );
            if ( $text === $current_text && $still_bound ) {
                return [ 'text' => null, 'verdict' => 'right', 'note' => $note ];
            }
            $candidate = $this->candidate_texts( $fresh, $this->handed_sent( $run, $unit, $text ), 'publish' === $run['ending'] ? 'publish_model' : 'save', $adapter, true );
            if ( is_wp_error( $candidate ) ) return [ 'text' => null, 'verdict' => 'corrected', 'note' => $note, 'reason' => $this->validate_reason( $candidate ) ];
            return [ 'text' => (string) $candidate[ $passage ], 'verdict' => 'corrected', 'note' => $note ];
        }
        return [ 'text' => null, 'verdict' => $verdict, 'note' => $note ];
    }

    /** Sent passages for validation: this unit's text over its handed siblings'. */
    private function handed_sent( array $run, array $unit, string $text ): array {
        $sent = [];
        foreach ( (array) ( $run['units'] ?? [] ) as $other ) {
            if ( (string) ( $other['item_key'] ?? '' ) === (string) ( $unit['item_key'] ?? '' ) && 'handed' === ( $other['status'] ?? '' ) && null !== ( $other['handed_text'] ?? null ) ) {
                $sent[ (string) $other['passage'] ] = (string) $other['handed_text'];
            }
        }
        $sent[ (string) $unit['passage'] ] = $text;
        return $sent;
    }

    /**
     * The whole texts a write would lay down: the base texts with sent passages over them.
     * With $fill_english, passages neither sent nor based take the English text, so one
     * passage can be validated before its siblings are handed in.
     */
    private function candidate_texts( array $fresh, array $sent, string $purpose, IARF_Translation_Source_Adapter $adapter, bool $fill_english = false ): array|WP_Error {
        $store_kind = $adapter->store_kind();
        $head = $fresh['head'];
        $base = IARF_Translation_Record::base( $store_kind, is_array( $head['working'] ?? null ) ? $head['working'] : [], is_array( $head['live'] ?? null ) ? $head['live'] : null, $fresh['english'], $purpose );
        $texts = array_merge( $base, $sent );
        foreach ( IARF_Translation_Record::passages( $store_kind ) as $passage => $definition ) {
            if ( ! isset( $texts[ $passage ] ) ) $texts[ $passage ] = $fill_english ? (string) ( $fresh['english'][ $passage ] ?? '' ) : '';
        }
        return $adapter->validate_texts( $fresh, $texts );
    }

    private function validate_reason( WP_Error $error ): string {
        $data = $error->get_error_data();
        if ( is_array( $data ) ) {
            $reason = $data['passages'][0]['reason'] ?? null;
            if ( is_string( $reason ) ) {
                $map = [ 'not_plain' => 'markup', 'markup_changed' => 'skeleton', 'invalid_text' => 'control', 'unknown_passage' => 'unsupported' ];
                $reason = $map[ $reason ] ?? $reason;
                if ( 1 === preg_match( '/^[a-z][a-z0-9_]{1,47}$/D', $reason ) && in_array( $reason, IARF_Translation_Contract_V1::REASONS, true ) ) return $reason;
                if ( in_array( $reason, [ 'empty', 'too_long' ], true ) ) return $reason;
            }
        }
        $code = $error->get_error_code();
        if ( str_contains( $code, 'empty' ) ) return 'empty';
        if ( str_contains( $code, 'limit' ) ) return 'too_long';
        return 'skeleton';
    }

    /** Record one problem against a unit; the third ends it failed. */
    private function register_problem( array &$run, string $unit_key, string $reason ): array {
        $unit = $run['units'][ $unit_key ];
        $unit['problems'] = (int) ( $unit['problems'] ?? 0 ) + 1;
        $unit['reason'] = $reason;
        $unit['handed_text'] = null;
        $unit['verdict'] = null;
        if ( $unit['problems'] >= 3 ) {
            $unit['status'] = 'failed';
            $unit['ending'] = 'failed';
        } else {
            $unit['status'] = 'problem';
            $unit['ending'] = null;
        }
        $run['units'][ $unit_key ] = $unit;
        return [ 'unit_id' => (string) $unit['unit_id'], 'reason' => $reason ];
    }

    private function end_unit( array &$unit, string $ending, string $reason ): void {
        $unit['status'] = $ending;
        $unit['ending'] = $ending;
        $unit['reason'] = $reason;
        $unit['handed_text'] = null;
        $unit['verdict'] = null;
    }

    /** Whether a unit has not ended. */
    private function unit_open( array $unit ): bool {
        return in_array( $unit['status'] ?? 'pending', [ 'pending', 'leased', 'problem', 'handed' ], true );
    }

    /** Flavour text sent to a write for the given passages. */
    private function sent_passages( array $fresh, array $by_passage ): array {
        $sent = [];
        foreach ( $by_passage as $passage => $text ) {
            $definition = null;
            foreach ( [ 'activity', 'cal_event' ] as $kind ) {
                if ( isset( IARF_Translation_Record::passages( $kind )[ $passage ] ) ) { $definition = IARF_Translation_Record::passages( $kind )[ $passage ]; break; }
            }
            if ( null === $definition ) continue;
            $sent[] = [
                'key' => $passage,
                'fingerprint' => IARF_Translation_Record::fingerprint( $definition['format'], (string) ( $fresh['english'][ $passage ] ?? '' ) ),
                'text' => (string) $text,
            ];
        }
        return $sent;
    }

    /** Strict whole-text equality, key order aside: numeric strings are different texts. */
    private static function same_texts( array $a, array $b ): bool {
        // A missing passage key reads as the empty text the store carries for it.
        foreach ( array_keys( $a + $b ) as $key ) {
            $a[$key] = (string) ( $a[$key] ?? '' );
            $b[$key] = (string) ( $b[$key] ?? '' );
        }
        ksort( $a, SORT_STRING );
        ksort( $b, SORT_STRING );
        return $a === $b;
    }

    /** Whether the store already holds exactly the texts and state a write would produce. */
    private function already_written( array $fresh, array $candidate, string $desired, IARF_Translation_Source_Adapter $adapter ): bool {
        $store_kind = $adapter->store_kind();
        $head = $fresh['head'];
        $normalize = static function ( array $texts ) use ( $store_kind ): array {
            $out = [];
            foreach ( IARF_Translation_Record::passages( $store_kind ) as $passage => $definition ) $out[ $passage ] = (string) ( $texts[ $passage ] ?? '' );
            return $out;
        };
        $candidate = $normalize( $candidate );
        if ( 'published' === $desired ) {
            $live = $head['live'] ?? null;
            return is_array( $live ) && 'model' === (string) ( $head['live_mode'] ?? '' )
                && (string) ( $live['source_hash'] ?? '' ) === (string) ( $fresh['source_hash'] ?? '' )
                && $normalize( IARF_Translation_Record::texts( $store_kind, $live ) ) === $candidate;
        }
        $working = $head['working'] ?? null;
        if ( ! is_array( $working ) || 'model' !== (string) ( $head['working_written_as'] ?? '' ) ) return false;
        if ( (string) ( $working['source_hash'] ?? '' ) !== (string) ( $fresh['source_hash'] ?? '' ) ) return false;
        if ( $normalize( IARF_Translation_Record::texts( $store_kind, $working ) ) !== $candidate ) return false;
        if ( 'in_review' === $desired ) return 'in_review' === (string) ( $head['working_status'] ?? '' );
        return 'in_review' !== (string) ( $head['working_status'] ?? '' );
    }

    /** Settle every item with no open unit left, reading fresh data where needed. */
    private function settle_ready_items( array &$run, IARF_Translation_Source_Adapter $adapter, int $actor, array $fresh_by_item = [] ): array {
        $problems = [];
        $item_keys = [];
        foreach ( $run['units'] as $unit ) $item_keys[ (string) $unit['item_key'] ] = $unit['identity'] ?? 0;
        foreach ( array_keys( $item_keys ) as $item_key ) {
            $open = false;
            $handed = false;
            foreach ( $run['units'] as $unit ) {
                if ( (string) $unit['item_key'] !== (string) $item_key ) continue;
                if ( in_array( $unit['status'], [ 'pending', 'leased', 'problem' ], true ) ) $open = true;
                if ( 'handed' === $unit['status'] ) $handed = true;
            }
            if ( $open || ! $handed ) continue;
            $fresh = $fresh_by_item[ $item_key ] ?? null;
            if ( is_array( $fresh ) && isset( $fresh['error'] ) ) {
                // A read failure is not a deletion: leave the handed units alone (R5).
                if ( (int) ( $fresh['error']['status'] ?? 503 ) >= 500 ) continue;
                $fresh = null;
            }
            if ( null === $fresh && ! array_key_exists( $item_key, $fresh_by_item ) ) {
                $identities = 'cal_event' === $adapter->kind() ? [ $item_key ] : [ (int) $item_keys[ $item_key ] ];
                try {
                    $data = $adapter->item_data( $identities, $run['source_language'], $run['target_language'], $actor );
                } catch ( Throwable $error ) {
                    continue;
                }
                if ( is_wp_error( $data ) ) continue;
                if ( isset( $data['errors'][ $item_key ] ) && (int) $data['errors'][ $item_key ]['status'] >= 500 ) continue;
                $fresh = $data['items'][ $item_key ] ?? null;
            }
            foreach ( $this->settle_item( $run, (string) $item_key, $fresh, $adapter, $actor ) as $problem ) $problems[] = $problem;
        }
        return $problems;
    }

    /**
     * Write one settled item, or end its units where the rules say so.
     *
     * @return list<array{unit_id:string,reason:string}>
     */
    private function settle_item( array &$run, string $item_key, ?array $fresh, IARF_Translation_Source_Adapter $adapter, int $actor ): array {
        $problems = [];
        $item_units = [];
        foreach ( $run['units'] as $unit_key => $unit ) if ( (string) $unit['item_key'] === $item_key ) $item_units[ $unit_key ] = $unit;
        $open = false;
        foreach ( $item_units as $unit ) if ( in_array( $unit['status'], [ 'pending', 'leased', 'problem' ], true ) ) $open = true;
        if ( $open ) return [];
        $handed_keys = [];
        foreach ( $item_units as $unit_key => $unit ) if ( 'handed' === $unit['status'] ) $handed_keys[] = $unit_key;
        if ( [] === $handed_keys ) {
            $run['items'][ $item_key ]['settled'] = true;
            return [];
        }
        if ( null === $fresh ) {
            // The item is gone: its handed units end where they stand.
            foreach ( $handed_keys as $unit_key ) {
                $unit = $run['units'][ $unit_key ];
                $this->end_unit( $unit, 'skipped', 'unsupported' );
                $run['units'][ $unit_key ] = $unit;
            }
            $run['items'][ $item_key ]['settled'] = true;
            return [];
        }
        $head = $fresh['head'];
        $store_kind = $adapter->store_kind();
        $target = (string) $run['target_language'];
        $worker = self::join_workers( (array) ( $run['workers'] ?? [] ) );
        $person_working = null !== ( $head['working'] ?? null ) && 'person' === (string) ( $head['working_written_as'] ?? '' );
        $replace_write = 'translate' === $run['pass'] && (bool) $run['replace_person_version'];

        // English or current changed under a handed unit?
        $candidate = 'check' === $run['pass'] ? $this->text_under_check( $fresh ) : null;
        if ( 'check' === $run['pass'] && null !== $candidate && $this->english_changed_since( $candidate['slot'], $fresh['english'], $store_kind ) ) {
            foreach ( $handed_keys as $unit_key ) {
                $unit = $run['units'][ $unit_key ];
                $this->end_unit( $unit, 'skipped', 'source_changed' );
                $run['units'][ $unit_key ] = $unit;
            }
            $run['items'][ $item_key ]['settled'] = true;
            return [];
        }
        $still_handed = [];
        foreach ( $handed_keys as $unit_key ) {
            $unit = $run['units'][ $unit_key ];
            $passage = (string) $unit['passage'];
            $fp_now = IARF_Translation_Record::fingerprint( (string) $unit['format'], (string) ( $fresh['english'][ $passage ] ?? '' ) );
            if ( ! hash_equals( (string) ( $unit['source_fingerprint'] ?? '' ), $fp_now ) ) {
                $this->end_unit( $unit, 'skipped', 'source_changed' );
                $run['units'][ $unit_key ] = $unit;
                continue;
            }
            if ( 'check' === $run['pass'] ) {
                if ( null === $candidate ) {
                    // A replay after our own publish landed: the live text is the corrected text.
                    $live = $head['live'] ?? null;
                    $live_text = is_array( $live ) ? (string) ( IARF_Translation_Record::texts( $store_kind, $live )[ $passage ] ?? '' ) : '';
                    $live_fp = IARF_Translation_Record::fingerprint( (string) $unit['format'], $live_text );
                    $own_publish = 'corrected' === ( $unit['verdict'] ?? '' ) && null !== ( $unit['handed_text'] ?? null )
                        && hash_equals( $live_fp, IARF_Translation_Record::fingerprint( (string) $unit['format'], (string) $unit['handed_text'] ) )
                        && 'model' === (string) ( $head['live_mode'] ?? '' );
                    $unchanged_live = hash_equals( (string) ( $unit['current_fingerprint'] ?? '' ), $live_fp );
                    if ( $own_publish || $unchanged_live ) {
                        $candidate = [ 'kind' => 'live', 'texts' => IARF_Translation_Record::texts( $store_kind, (array) $live ), 'slot' => $live ];
                    } else {
                        $this->end_unit( $unit, 'skipped', 'current_changed' );
                        $run['units'][ $unit_key ] = $unit;
                        continue;
                    }
                }
                $current_fp = IARF_Translation_Record::fingerprint( (string) $unit['format'], (string) ( $candidate['texts'][ $passage ] ?? '' ) );
                if ( ! hash_equals( (string) ( $unit['current_fingerprint'] ?? '' ), $current_fp ) ) {
                    $own_publish = 'corrected' === ( $unit['verdict'] ?? '' ) && null !== ( $unit['handed_text'] ?? null )
                        && hash_equals( $current_fp, IARF_Translation_Record::fingerprint( (string) $unit['format'], (string) $unit['handed_text'] ) )
                        && 'model' === (string) ( $head['live_mode'] ?? '' ) && ( $head['live'] ?? null ) !== null
                        && (string) ( $candidate['texts'][ $passage ] ?? '' ) === (string) ( IARF_Translation_Record::texts( $store_kind, $head['live'] )[ $passage ] ?? '' );
                    $own_saved = 'corrected' === ( $unit['verdict'] ?? '' ) && null !== ( $unit['handed_text'] ?? null )
                        && 'working' === $candidate['kind']
                        && (string) ( $candidate['texts'][ $passage ] ?? '' ) === (string) $unit['handed_text']
                        && 'model' === (string) ( $head['working_written_as'] ?? '' )
                        && (string) ( $head['working']['source_hash'] ?? '' ) === (string) ( $fresh['source_hash'] ?? '' );
                    if ( $own_saved ) $own_publish = true;
                    if ( ! $own_publish ) {
                        $this->end_unit( $unit, 'skipped', 'current_changed' );
                        $run['units'][ $unit_key ] = $unit;
                        continue;
                    }
                }
            }
            $still_handed[] = $unit_key;
        }
        $handed_keys = $still_handed;
        // A passage that became a person's between lease and hand-in is not overwritten (S10).
        if ( ! $replace_write ) {
            $person_now = array_values( (array) ( $fresh['person_passages'] ?? [] ) );
            $kept = [];
            foreach ( $handed_keys as $unit_key ) {
                $unit = $run['units'][ $unit_key ];
                if ( in_array( (string) $unit['passage'], $person_now, true ) ) {
                    $this->end_unit( $unit, 'skipped', 'person_version' );
                    $run['units'][ $unit_key ] = $unit;
                } else {
                    $kept[] = $unit_key;
                }
            }
            $handed_keys = $kept;
        }
        if ( [] === $handed_keys ) {
            $run['items'][ $item_key ]['settled'] = true;
            return [];
        }

        $any_ended_badly = false;
        foreach ( $run['units'] as $unit ) {
            if ( (string) $unit['item_key'] === $item_key && in_array( $unit['status'], [ 'skipped', 'failed', 'refused', 'cancelled' ], true ) ) $any_ended_badly = true;
        }

        $write = function ( string $intent, array $sent, array $extra = [] ) use ( $adapter, $fresh, $item_key, $target, $actor ) {
            $args = array_merge( [
                'source_hash' => (string) $fresh['source_hash'],
                'revision' => (int) ( $fresh['head']['revision'] ?? ( (int) ( $fresh['head']['working_revision'] ?? 0 ) + (int) ( $fresh['head']['live_revision'] ?? 0 ) ) ),
                'passages' => $sent,
                'for_run' => true,
            ], $extra );
            return $adapter->write_review( $intent, $item_key, $target, $args, $actor );
        };
        $revision_of = static fn( $result ): int => (int) ( $result['working_revision'] ?? 0 ) + (int) ( $result['active_revision'] ?? $result['published_revision'] ?? 0 );
        $live_version_of = static function ( $result ) use ( $store_kind ) {
            $slot = $store_kind === 'activity' ? ( $result['state']['active'] ?? null ) : ( $result['state']['published'] ?? null );
            return is_array( $slot ) && isset( $slot['version_id'] ) ? (int) $slot['version_id'] : null;
        };
        $problem_outcome = function ( array $keys, string $reason ) use ( &$run, &$problems ) {
            foreach ( $keys as $unit_key ) $problems[] = $this->register_problem( $run, $unit_key, $reason );
        };
        // A model's working text that publishing has overtaken does not remain (round 5.1).
        $discard_stale_working = function () use ( &$run, $adapter, $item_key, $target, $actor, $store_kind, $write ) {
            try {
                $identities = 'cal_event' === $adapter->kind() ? [ $item_key ] : [ (int) ( $run['items'][ $item_key ]['identity'] ?? 0 ) ];
                $data = $adapter->item_data( $identities, $run['source_language'] ?? IARF_Translation_Language_Policy::source_language(), $target, $actor );
            } catch ( Throwable $error ) {
                return;
            }
            if ( is_wp_error( $data ) ) return;
            $fresh2 = $data['items'][ $item_key ] ?? null;
            if ( null === $fresh2 ) return;
            $working2 = $fresh2['head']['working'] ?? null;
            if ( ! is_array( $working2 ) || 'model' !== (string) ( $fresh2['head']['working_written_as'] ?? '' ) ) return;
            $live2 = $fresh2['head']['live'] ?? null;
            if ( ! is_array( $live2 ) ) return;
            if ( IARF_Translation_Record::texts( $store_kind, $working2 ) === IARF_Translation_Record::texts( $store_kind, $live2 ) ) return;
            $write( 'discard', [], [ 'source_hash' => (string) $fresh2['source_hash'], 'revision' => (int) ( $fresh2['head']['working_revision'] ?? 0 ) + (int) ( $fresh2['head']['live_revision'] ?? 0 ) ] );
        };

        if ( 'translate' === $run['pass'] ) {
            if ( $person_working && ! $replace_write && 'publish' !== $run['ending'] ) {
                foreach ( $handed_keys as $unit_key ) {
                    $unit = $run['units'][ $unit_key ];
                    $this->end_unit( $unit, 'skipped', 'person_version' );
                    $run['units'][ $unit_key ] = $unit;
                }
                $run['items'][ $item_key ]['settled'] = true;
                return $problems;
            }
            $by_passage = [];
            foreach ( $handed_keys as $unit_key ) $by_passage[ $run['units'][ $unit_key ]['passage'] ] = (string) $run['units'][ $unit_key ]['handed_text'];
            $sent = $this->sent_passages( $fresh, $by_passage );
            $candidate_now = $this->candidate_texts( $fresh, $by_passage, 'publish' === $run['ending'] && ! $any_ended_badly ? 'publish_model' : 'save', $adapter );
            $desired = $any_ended_badly ? 'saved' : ( 'draft' === $run['ending'] ? 'saved' : ( 'review' === $run['ending'] ? 'in_review' : 'published' ) );
            if ( ! is_wp_error( $candidate_now ) && $this->already_written( $fresh, $candidate_now, $desired, $adapter ) ) {
                if ( 'published' === $desired ) { $discard_stale_working(); $run['items'][ $item_key ]['published_version'] = $head['live_version_id'] ?? null; }
                foreach ( $handed_keys as $unit_key ) {
                    $unit = $run['units'][ $unit_key ];
                    $unit['status'] = $desired; $unit['ending'] = $desired; $unit['reason'] = null;
                    $unit['written_fingerprint'] = IARF_Translation_Record::fingerprint( (string) $unit['format'], (string) $by_passage[ $unit['passage'] ] );
                    $run['units'][ $unit_key ] = $unit;
                }
                $run['items'][ $item_key ]['settled'] = true;
                return $problems;
            }
            if ( ! $replace_write && 'in_review' === (string) ( $head['working_status'] ?? '' ) ) {
                foreach ( $handed_keys as $unit_key ) {
                    $unit = $run['units'][ $unit_key ];
                    $this->end_unit( $unit, 'skipped', 'awaiting_review' );
                    $run['units'][ $unit_key ] = $unit;
                }
                $run['items'][ $item_key ]['settled'] = true;
                return $problems;
            }
            if ( $any_ended_badly ) {
                $saved = $write( 'save', $sent, [ 'replace_person_version' => $replace_write, 'may_accept' => $replace_write ] );
                if ( is_wp_error( $saved ) ) {
                    $this->settle_write_error( $run, $handed_keys, $saved, $problems );
                } else {
                    foreach ( $handed_keys as $unit_key ) {
                        $unit = $run['units'][ $unit_key ];
                        $unit['status'] = 'saved'; $unit['ending'] = 'saved'; $unit['reason'] = null;
                        $unit['written_fingerprint'] = IARF_Translation_Record::fingerprint( (string) $unit['format'], (string) $by_passage[ $unit['passage'] ] );
                        $run['units'][ $unit_key ] = $unit;
                    }
                }
                $run['items'][ $item_key ]['settled'] = true;
                return $problems;
            }
            if ( 'draft' === $run['ending'] ) {
                $saved = $write( 'save', $sent, [ 'replace_person_version' => $replace_write, 'may_accept' => $replace_write ] );
                if ( is_wp_error( $saved ) ) {
                    $this->settle_write_error( $run, $handed_keys, $saved, $problems );
                } else {
                    foreach ( $handed_keys as $unit_key ) {
                        $unit = $run['units'][ $unit_key ];
                        $unit['status'] = 'saved'; $unit['ending'] = 'saved'; $unit['reason'] = null;
                        $unit['written_fingerprint'] = IARF_Translation_Record::fingerprint( (string) $unit['format'], (string) $by_passage[ $unit['passage'] ] );
                        $run['units'][ $unit_key ] = $unit;
                    }
                }
            } elseif ( 'review' === $run['ending'] ) {
                $saved = $write( 'save', $sent, [ 'replace_person_version' => $replace_write, 'may_accept' => $replace_write ] );
                if ( is_wp_error( $saved ) ) {
                    $this->settle_write_error( $run, $handed_keys, $saved, $problems );
                } else {
                    $submitted = $write( 'submit', $sent, [ 'replace_person_version' => $replace_write, 'may_accept' => $replace_write, 'worker' => $worker, 'revision' => $revision_of( $saved ) ] );
                    if ( is_wp_error( $submitted ) ) {
                        $this->settle_write_error( $run, $handed_keys, $submitted, $problems );
                    } else {
                        foreach ( $handed_keys as $unit_key ) {
                            $unit = $run['units'][ $unit_key ];
                            $unit['status'] = 'in_review'; $unit['ending'] = 'in_review'; $unit['reason'] = null;
                            $unit['written_fingerprint'] = IARF_Translation_Record::fingerprint( (string) $unit['format'], (string) $by_passage[ $unit['passage'] ] );
                            $run['units'][ $unit_key ] = $unit;
                        }
                    }
                }
            } else {
                $live_texts_now = is_array( $head['live'] ?? null ) ? IARF_Translation_Record::texts( $store_kind, $head['live'] ) : null;
                if ( null !== $live_texts_now && ! is_wp_error( $candidate_now ) && self::same_texts( $candidate_now, $live_texts_now ) ) {
                    foreach ( $handed_keys as $unit_key ) {
                        $unit = $run['units'][ $unit_key ];
                        $this->end_unit( $unit, 'skipped', 'same_text' );
                        $run['units'][ $unit_key ] = $unit;
                    }
                    $run['items'][ $item_key ]['settled'] = true;
                    return $problems;
                }
                $published = $write( 'publish', $sent, [ 'as' => 'model', 'worker' => $worker, 'replace_person_version' => $replace_write, 'may_accept' => $replace_write ] );
                if ( is_wp_error( $published ) ) {
                    $code = $published->get_error_code();
                    if ( 'review_person_version_present' === $code ) {
                        foreach ( $handed_keys as $unit_key ) {
                            $unit = $run['units'][ $unit_key ];
                            $this->end_unit( $unit, 'refused', 'publication_refused' );
                            $run['units'][ $unit_key ] = $unit;
                        }
                        if ( ! $person_working || $replace_write ) {
                            $write( 'save', $sent, [ 'replace_person_version' => $replace_write, 'may_accept' => $replace_write ] );
                        }
                    } elseif ( 'review_source_changed' === $code ) {
                        foreach ( $handed_keys as $unit_key ) {
                            $unit = $run['units'][ $unit_key ];
                            $this->end_unit( $unit, 'skipped', 'source_changed' );
                            $run['units'][ $unit_key ] = $unit;
                        }
                    } elseif ( self::infrastructure( $published ) || 'review_conflict' === $code ) {
                        $problem_outcome( $handed_keys, 'server_error' );
                    } else {
                        // A publication the live text already equals counts as published (TR-02b S8/P8).
                        $candidate = $this->candidate_texts( $fresh, $by_passage, 'publish_model', $adapter );
                        $live_texts = is_array( $head['live'] ?? null ) ? IARF_Translation_Record::texts( $store_kind, $head['live'] ) : [];
                        if ( ! is_wp_error( $candidate ) && [] !== $live_texts && self::same_texts( $candidate, $live_texts ) ) {
                            foreach ( $handed_keys as $unit_key ) {
                                $unit = $run['units'][ $unit_key ];
                                $this->end_unit( $unit, 'skipped', 'same_text' );
                                $run['units'][ $unit_key ] = $unit;
                            }
                        } else {
                            foreach ( $handed_keys as $unit_key ) {
                                $unit = $run['units'][ $unit_key ];
                                $this->end_unit( $unit, 'refused', 'publication_refused' );
                                $run['units'][ $unit_key ] = $unit;
                            }
                            if ( ! $person_working || $replace_write ) {
                                $write( 'save', $sent, [ 'replace_person_version' => $replace_write, 'may_accept' => $replace_write ] );
                            }
                        }
                    }
                } else {
                    $discard_stale_working();
                    $run['items'][ $item_key ]['published_version'] = $live_version_of( $published );
                    foreach ( $handed_keys as $unit_key ) {
                        $unit = $run['units'][ $unit_key ];
                        $unit['status'] = 'published'; $unit['ending'] = 'published'; $unit['reason'] = null;
                        $unit['written_fingerprint'] = IARF_Translation_Record::fingerprint( (string) $unit['format'], (string) $by_passage[ $unit['passage'] ] );
                        $run['units'][ $unit_key ] = $unit;
                    }
                }
            }
            $run['items'][ $item_key ]['settled'] = true;
            return $problems;
        }

        // Check pass.
        $verdict_ending = static fn( string $verdict ): string => 'right' === $verdict ? 'confirmed' : ( 'corrected' === $verdict ? 'corrected' : 'doubted' );
        $corrected_keys = [];
        $by_passage = [];
        foreach ( $handed_keys as $unit_key ) {
            $unit = $run['units'][ $unit_key ];
            if ( 'corrected' === ( $unit['verdict'] ?? '' ) ) {
                $corrected_keys[] = $unit_key;
                $by_passage[ $unit['passage'] ] = (string) $unit['handed_text'];
            }
        }
        $apply_verdicts = function () use ( &$run, $handed_keys, $verdict_ending ) {
            foreach ( $handed_keys as $unit_key ) {
                if ( 'handed' !== $run['units'][ $unit_key ]['status'] ) continue;
                $unit = $run['units'][ $unit_key ];
                $ending = $verdict_ending( (string) ( $unit['verdict'] ?? 'right' ) );
                $unit['status'] = $ending;
                $unit['ending'] = $ending;
                $unit['reason'] = null;
                if ( 'corrected' === ( $unit['verdict'] ?? '' ) && null !== ( $unit['handed_text'] ?? null ) ) {
                    $unit['written_fingerprint'] = IARF_Translation_Record::fingerprint( (string) $unit['format'], (string) $unit['handed_text'] );
                }
                $run['units'][ $unit_key ] = $unit;
            }
        };
        $run['items'][ $item_key ]['checked_version'] = 'live' === $candidate['kind'] ? ( $head['live_version_id'] ?? null ) : null;
        $run['items'][ $item_key ]['checked_kind'] = $candidate['kind'];
        if ( [] !== $corrected_keys ) {
            $check_candidate = $this->candidate_texts( $fresh, $by_passage, 'publish' === $run['ending'] ? 'publish_model' : 'save', $adapter, true );
            $check_desired = 'draft' === $run['ending'] ? 'saved' : ( 'review' === $run['ending'] ? 'in_review' : 'published' );
            if ( ! is_wp_error( $check_candidate ) && $this->already_written( $fresh, $check_candidate, $check_desired, $adapter ) ) {
                if ( 'published' === $check_desired ) { $discard_stale_working(); $run['items'][ $item_key ]['published_version'] = $head['live_version_id'] ?? null; }
                $apply_verdicts();
                $run['items'][ $item_key ]['settled'] = true;
                return $problems;
            }
            if ( 'working' === $candidate['kind'] && 'in_review' === (string) ( $head['working_status'] ?? '' ) ) {
                foreach ( $corrected_keys as $unit_key ) {
                    $unit = $run['units'][ $unit_key ];
                    $this->end_unit( $unit, 'skipped', 'awaiting_review' );
                    $run['units'][ $unit_key ] = $unit;
                }
                $apply_verdicts();
                $run['items'][ $item_key ]['settled'] = true;
                return $problems;
            }
        }
        if ( $any_ended_badly ) {
            if ( [] !== $corrected_keys ) {
                if ( $person_working ) {
                    foreach ( $corrected_keys as $unit_key ) {
                        $unit = $run['units'][ $unit_key ];
                        $this->end_unit( $unit, 'skipped', 'person_version' );
                        $run['units'][ $unit_key ] = $unit;
                    }
                    $apply_verdicts();
                } else {
                    $sent = $this->sent_passages( $fresh, $by_passage );
                    $saved = $write( 'save', $sent, [ 'replace_person_version' => false ] );
                    if ( is_wp_error( $saved ) ) {
                        if ( 'review_person_version_present' === $saved->get_error_code() ) {
                            foreach ( $corrected_keys as $unit_key ) {
                                $unit = $run['units'][ $unit_key ];
                                $this->end_unit( $unit, 'skipped', 'person_version' );
                                $run['units'][ $unit_key ] = $unit;
                            }
                            $apply_verdicts();
                        } elseif ( 'review_source_changed' === $saved->get_error_code() ) {
                            foreach ( $handed_keys as $unit_key ) {
                                $unit = $run['units'][ $unit_key ];
                                $this->end_unit( $unit, 'skipped', 'source_changed' );
                                $run['units'][ $unit_key ] = $unit;
                            }
                        } else {
                            $problem_outcome( $handed_keys, 'server_error' );
                        }
                    } else {
                        $apply_verdicts();
                    }
                }
            } else {
                $apply_verdicts();
            }
            $run['items'][ $item_key ]['settled'] = true;
            return $problems;
        }
        $sent_corrected = $this->sent_passages( $fresh, $by_passage );
        if ( 'draft' === $run['ending'] ) {
            if ( [] !== $corrected_keys ) {
                $saved = $write( 'save', $sent_corrected, [ 'replace_person_version' => false ] );
                if ( is_wp_error( $saved ) ) {
                    if ( 'review_person_version_present' === $saved->get_error_code() ) {
                        foreach ( $corrected_keys as $unit_key ) {
                            $unit = $run['units'][ $unit_key ];
                            $this->end_unit( $unit, 'skipped', 'person_version' );
                            $run['units'][ $unit_key ] = $unit;
                        }
                        $apply_verdicts();
                    } elseif ( 'review_source_changed' === $saved->get_error_code() ) {
                        foreach ( $handed_keys as $unit_key ) {
                            $unit = $run['units'][ $unit_key ];
                            $this->end_unit( $unit, 'skipped', 'source_changed' );
                            $run['units'][ $unit_key ] = $unit;
                        }
                    } else {
                        $problem_outcome( $handed_keys, 'server_error' );
                    }
                } else {
                    $apply_verdicts();
                }
            } else {
                $apply_verdicts();
            }
        } elseif ( 'review' === $run['ending'] ) {
            if ( [] !== $corrected_keys ) {
                $saved = $write( 'save', $sent_corrected, [ 'replace_person_version' => false ] );
                if ( is_wp_error( $saved ) ) {
                    if ( 'review_person_version_present' === $saved->get_error_code() ) {
                        foreach ( $corrected_keys as $unit_key ) {
                            $unit = $run['units'][ $unit_key ];
                            $this->end_unit( $unit, 'skipped', 'person_version' );
                            $run['units'][ $unit_key ] = $unit;
                        }
                        $apply_verdicts();
                    } elseif ( 'review_source_changed' === $saved->get_error_code() ) {
                        foreach ( $handed_keys as $unit_key ) {
                            $unit = $run['units'][ $unit_key ];
                            $this->end_unit( $unit, 'skipped', 'source_changed' );
                            $run['units'][ $unit_key ] = $unit;
                        }
                    } else {
                        $problem_outcome( $handed_keys, 'server_error' );
                    }
                } else {
                    $submitted = $write( 'submit', $sent_corrected, [ 'worker' => $worker, 'replace_person_version' => false, 'revision' => $revision_of( $saved ) ] );
                    if ( is_wp_error( $submitted ) ) {
                        if ( self::infrastructure( $submitted ) || 'review_conflict' === $submitted->get_error_code() ) {
                            $problem_outcome( $handed_keys, 'server_error' );
                        } else {
                            // The save stands as a draft, but the hand-in was refused: no correction is in review.
                            foreach ( $corrected_keys as $unit_key ) {
                                $unit = $run['units'][ $unit_key ];
                                $this->end_unit( $unit, 'refused', 'publication_refused' );
                                $run['units'][ $unit_key ] = $unit;
                            }
                            $apply_verdicts();
                        }
                    } else {
                        $apply_verdicts();
                    }
                }
            } elseif ( 'working' === $candidate['kind'] ) {
                if ( 'in_review' === (string) ( $head['working_status'] ?? '' ) ) {
                    $apply_verdicts();
                } else {
                    $submitted = $write( 'submit', [], [ 'worker' => $worker, 'replace_person_version' => false ] );
                    if ( is_wp_error( $submitted ) ) {
                        if ( 'review_state_invalid' === $submitted->get_error_code() && 'in_review' === (string) ( $head['working_status'] ?? '' ) ) {
                            $apply_verdicts();
                        } elseif ( self::infrastructure( $submitted ) || 'review_conflict' === $submitted->get_error_code() ) {
                            $problem_outcome( $handed_keys, 'server_error' );
                        } else {
                            $apply_verdicts();
                        }
                    } else {
                        $apply_verdicts();
                    }
                }
            } else {
                $apply_verdicts();
            }
        } else {
            // publish
            if ( [] !== $corrected_keys ) {
                $published = $write( 'publish', $sent_corrected, [ 'as' => 'model', 'worker' => $worker, 'replace_person_version' => false ] );
                if ( is_wp_error( $published ) ) {
                    $code = $published->get_error_code();
                    if ( 'review_person_version_present' === $code ) {
                        foreach ( $handed_keys as $unit_key ) {
                            $unit = $run['units'][ $unit_key ];
                            $this->end_unit( $unit, 'refused', 'publication_refused' );
                            $run['units'][ $unit_key ] = $unit;
                        }
                        if ( ! $person_working ) $write( 'save', $sent_corrected, [ 'replace_person_version' => false ] );
                    } elseif ( 'review_source_changed' === $code ) {
                        foreach ( $handed_keys as $unit_key ) {
                            $unit = $run['units'][ $unit_key ];
                            $this->end_unit( $unit, 'skipped', 'source_changed' );
                            $run['units'][ $unit_key ] = $unit;
                        }
                    } elseif ( self::infrastructure( $published ) || 'review_conflict' === $code ) {
                        $problem_outcome( $handed_keys, 'server_error' );
                    } else {
                        foreach ( $handed_keys as $unit_key ) {
                            $unit = $run['units'][ $unit_key ];
                            $this->end_unit( $unit, 'refused', 'publication_refused' );
                            $run['units'][ $unit_key ] = $unit;
                        }
                        if ( ! $person_working ) $write( 'save', $sent_corrected, [ 'replace_person_version' => false ] );
                    }
                } else {
                    $discard_stale_working();
                    $run['items'][ $item_key ]['published_version'] = $live_version_of( $published );
                    foreach ( $corrected_keys as $unit_key ) {
                        $run['units'][ $unit_key ]['written_fingerprint'] = IARF_Translation_Record::fingerprint( (string) $run['units'][ $unit_key ]['format'], (string) $by_passage[ $run['units'][ $unit_key ]['passage'] ] );
                    }
                    $apply_verdicts();
                }
            } elseif ( 'working' === $candidate['kind'] ) {
                $working_texts = IARF_Translation_Record::texts( $store_kind, (array) $head['working'] );
                $live_texts = is_array( $head['live'] ?? null ) ? IARF_Translation_Record::texts( $store_kind, $head['live'] ) : null;
                if ( null !== $live_texts && $working_texts === $live_texts ) {
                    // Already the live text: nothing published, the check lands on the live version (P8).
                    $run['items'][ $item_key ]['published_version'] = $head['live_version_id'] ?? null;
                    $apply_verdicts();
                } else {
                    $published = $write( 'publish', [], [ 'as' => 'model', 'worker' => $worker, 'replace_person_version' => false ] );
                    if ( is_wp_error( $published ) ) {
                        if ( self::infrastructure( $published ) || 'review_conflict' === $published->get_error_code() ) {
                            $problem_outcome( $handed_keys, 'server_error' );
                        } elseif ( 'review_person_version_present' === $published->get_error_code() || 'review_source_changed' === $published->get_error_code() ) {
                            foreach ( $handed_keys as $unit_key ) {
                                $unit = $run['units'][ $unit_key ];
                                $this->end_unit( $unit, 'skipped', str_contains( $published->get_error_code(), 'person' ) ? 'person_version' : 'source_changed' );
                                $run['units'][ $unit_key ] = $unit;
                            }
                        } else {
                            $apply_verdicts();
                        }
                    } else {
                        $discard_stale_working();
                        $run['items'][ $item_key ]['published_version'] = $live_version_of( $published );
                        $apply_verdicts();
                    }
                }
            } else {
                $apply_verdicts();
            }
        }
        $run['items'][ $item_key ]['settled'] = true;
        return $problems;
    }

    /** End or re-offer handed units after a write refusal. */
    private function settle_write_error( array &$run, array $keys, WP_Error $error, array &$problems ): void {
        $code = $error->get_error_code();
        if ( 'review_person_version_present' === $code ) {
            foreach ( $keys as $unit_key ) {
                $unit = $run['units'][ $unit_key ];
                $this->end_unit( $unit, 'skipped', 'person_version' );
                $run['units'][ $unit_key ] = $unit;
            }
            return;
        }
        if ( 'review_source_changed' === $code ) {
            foreach ( $keys as $unit_key ) {
                $unit = $run['units'][ $unit_key ];
                $this->end_unit( $unit, 'skipped', 'source_changed' );
                $run['units'][ $unit_key ] = $unit;
            }
            return;
        }
        // Infrastructure faults, review conflicts and any other refusal all leave the units as problems to offer again.
        foreach ( $keys as $unit_key ) $problems[] = $this->register_problem( $run, $unit_key, 'server_error' );
    }

    /* ---------------- machine checks ---------------- */

    /** Record a finished check run's machine checks, once, when its probes are settled. */
    private function maybe_finish_checks( string $run_id, int $actor, string $resource ): void {
        try {
            $run = $this->read_run( $run_id, $actor, $resource, false );
            if ( is_wp_error( $run ) || empty( $run['v2'] ) || 'check' !== ( $run['pass'] ?? '' ) ) return;
            if ( ! empty( $run['checks_recorded'] ) ) return;
            foreach ( $run['units'] as $unit ) if ( $this->unit_open( $unit ) ) return;
            $adapter = $this->adapter( (string) $run['source_kind'] );
            if ( is_wp_error( $adapter ) ) return;
            $dirty = false;
            $probes_answered = true;
            foreach ( (array) ( $run['probes'] ?? [] ) as $probe ) {
                if ( 'dropped' !== ( $probe['status'] ?? '' ) ) { $probes_answered = false; break; }
                if ( empty( $probe['answered'] ) ) { $probes_answered = false; break; }
            }
            $recordable = ( ! empty( $run['checks_voided'] ) || ! empty( $run['probes_voided'] ) ) ? false : $probes_answered;
            $failed_503 = false;
            if ( $recordable ) {
                foreach ( (array) ( $run['items'] ?? [] ) as $item_key => $item ) {
                    if ( ! empty( $item['check_recorded'] ) ) continue;
                    $units = [];
                    foreach ( $run['units'] as $unit ) if ( (string) $unit['item_key'] === (string) $item_key ) $units[] = $unit;
                    $all_verdict = [] !== $units;
                    foreach ( $units as $unit ) if ( ! in_array( $unit['ending'] ?? $unit['status'], [ 'confirmed', 'corrected', 'doubted' ], true ) ) $all_verdict = false;
                    if ( ! $all_verdict ) continue;
                    $version = $item['published_version'] ?? null;
                    if ( null === $version ) {
                        // The live text only when it was the text under check and nothing was corrected (README, Endings).
                        $corrected = false;
                        foreach ( $units as $unit ) if ( 'corrected' === ( $unit['ending'] ?? '' ) ) $corrected = true;
                        if ( $corrected ) continue;
                        $version = $item['checked_version'] ?? null;
                    }
                    if ( null === $version || (int) $version < 1 ) continue;
                    $identity = 'cal_event' === $adapter->kind() ? (string) $item_key : [ (int) $item['identity'] ];
                    $data = $adapter->item_data( is_array( $identity ) ? $identity : [ $identity ], $run['source_language'], $run['target_language'], $actor );
                    if ( is_wp_error( $data ) || isset( $data['errors'][ (string) $item_key ] ) ) {
                        if ( ( is_wp_error( $data ) && self::infrastructure( $data ) ) || ( ! is_wp_error( $data ) && (int) $data['errors'][ (string) $item_key ]['status'] >= 500 ) ) $failed_503 = true;
                        continue;
                    }
                    $fresh = $data['items'][ (string) $item_key ] ?? null;
                    if ( null === $fresh ) continue;
                    if ( null !== ( $item['published_version'] ?? null ) ) {
                        $live_texts = is_array( $fresh['head']['live'] ?? null ) ? IARF_Translation_Record::texts( $adapter->store_kind(), $fresh['head']['live'] ) : [];
                        $still = true;
                        foreach ( $units as $unit ) {
                            if ( empty( $unit['written_fingerprint'] ) ) continue;
                            $fp = IARF_Translation_Record::fingerprint( (string) $unit['format'], (string) ( $live_texts[ $unit['passage'] ] ?? '' ) );
                            if ( ! hash_equals( (string) $unit['written_fingerprint'], $fp ) ) $still = false;
                        }
                        if ( ! $still ) continue;
                    }
                    $doubts = [];
                    $lines = [];
                    $ordered = $units;
                    usort( $ordered, static fn( $a, $b ) => ( (int) ( $a['order'] ?? 0 ) ) <=> ( (int) ( $b['order'] ?? 0 ) ) );
                    foreach ( $ordered as $unit ) {
                        if ( 'doubted' === ( $unit['ending'] ?? '' ) && ! in_array( $unit['passage'], $doubts, true ) && count( $doubts ) < 200 ) $doubts[] = (string) $unit['passage'];
                        if ( isset( $unit['note'] ) && is_string( $unit['note'] ) && '' !== $unit['note'] ) {
                            $label = (string) ( $unit['about']['field'] ?? match ( $unit['passage'] ) { 'title' => 'Title', 'description' => 'Description', default => 'Text' } );
                            $lines[] = $label . ': ' . $unit['note'];
                        }
                    }
                    $note = $this->cut_check_note( $lines );
                    $result = $adapter->write_review( 'check', (string) $item_key, (string) $run['target_language'], [
                        'source_hash' => (string) $fresh['source_hash'],
                        'version' => (int) $version,
                        'doubts' => $doubts,
                        'note' => $note,
                        'worker' => self::join_workers( (array) ( $run['workers'] ?? [] ) ),
                        'run_guard_check' => true,
                    ], $actor );
                    if ( is_wp_error( $result ) ) {
                        if ( self::infrastructure( $result ) ) $failed_503 = true;
                        continue;
                    }
                    $run['items'][ $item_key ]['check_recorded'] = true;
                    $dirty = true;
                }
            }
            // Still-open probes are dropped unanswered now every real unit has ended.
            foreach ( (array) ( $run['probes'] ?? [] ) as $index => $probe ) {
                if ( in_array( $probe['status'] ?? '', [ 'pending', 'leased' ], true ) ) {
                    $run['probes'][ $index ]['status'] = 'dropped';
                    $run['probes'][ $index ]['answered'] = false;
                    $run['probes'][ $index ]['reason'] = 'unanswered';
                    $dirty = true;
                }
            }
            if ( ! $failed_503 && $recordable ) {
                $run['checks_recorded'] = true;
                $dirty = true;
            }
            if ( ! $dirty ) return;
            $saved = $adapter->guard( (array) $run['ids'], function () use ( $run, $actor, $resource ) {
                $locked = $this->read_run( $run['id'], $actor, $resource, true );
                if ( is_wp_error( $locked ) ) return $locked;
                $locked['items'] = $run['items'];
                $locked['probes'] = $run['probes'] ?? [];
                $locked['checks_recorded'] = $run['checks_recorded'] ?? false;
                return $this->save_run( $locked );
            } );
            if ( is_wp_error( $saved ) ) return;
        } catch ( Throwable $error ) {
            return;
        }
    }

    /** Lines kept whole while the note with a last line "…" fits in 2,000 characters. */
    private function cut_check_note( array $lines ): string {
        $note = '';
        foreach ( $lines as $line ) {
            $candidate = '' === $note ? $line : $note . "\n" . $line;
            if ( mb_strlen( $candidate ) + 1 > 2000 && '' !== $note ) {
                $with_ellipsis = $note . "\n" . '…';
                return mb_strlen( $with_ellipsis ) <= 2000 ? $with_ellipsis : mb_substr( $note, 0, 1999 ) . '…';
            }
            $note = $candidate;
            if ( mb_strlen( $note ) >= 2000 ) break;
        }
        if ( mb_strlen( $note ) > 2000 ) $note = mb_substr( $note, 0, 1999 ) . '…';
        return $note;
    }

    /* ---------------- recovery, summaries, legacy ---------------- */

    /** Return an expired lease's units to their open pool. Probes keep their stored units. */
    private function recover_expired( array &$run ): void {
        if ( empty( $run['current_batch'] ) ) return;
        $batch = $this->read_batch( (string) $run['current_batch'], $run['id'] );
        if ( is_wp_error( $batch ) || 'leased' !== $batch['status'] || (int) $batch['expires_at'] > time() ) return;
        foreach ( (array) ( $batch['unit_keys'] ?? [] ) as $unit_key ) {
            if ( isset( $run['units'][ $unit_key ] ) && 'leased' === $run['units'][ $unit_key ]['status'] ) {
                $run['units'][ $unit_key ]['status'] = ( (int) ( $run['units'][ $unit_key ]['problems'] ?? 0 ) > 0 ) ? 'problem' : 'pending';
            }
        }
        foreach ( (array) ( $run['probes'] ?? [] ) as $index => $probe ) {
            if ( 'leased' === ( $probe['status'] ?? '' ) && in_array( $probe['id'], (array) ( $batch['probe_ids'] ?? [] ), true ) ) $run['probes'][ $index ]['status'] = 'pending';
        }
        $batch['status'] = 'available';
        $this->save_batch( $batch );
        $run['_dirty'] = true;
    }

    private function save_run_if_dirty( array &$run ): true|WP_Error {
        if ( empty( $run['_dirty'] ) ) return true;
        unset( $run['_dirty'] );
        return $this->save_run( $run );
    }

    private function manifest_for_run( array $run, IARF_Translation_Source_Adapter $adapter ): array|WP_Error {
        $lean = $run['lean'] ?? null;
        $stored = $run['protocol_hash'] ?? null;
        if ( ! is_array( $lean ) || ! is_string( $stored ) ) return self::error( 'protocol_changed', 409 );
        try {
            $manifest = $adapter->manifest_for_pass( (string) ( $run['pass'] ?? ( $lean['pass'] ?? 'translate' ) ), $lean );
        } catch ( InvalidArgumentException|TypeError $error ) {
            return self::error( 'protocol_changed', 409 );
        }
        if ( ! is_string( $manifest['protocol_hash'] ?? null ) || ! hash_equals( $stored, $manifest['protocol_hash'] ) ) return self::error( 'protocol_changed', 409 );
        return $manifest;
    }

    /** The reply a start, a status and a cancel share. */
    private function summary( array $run, bool $detail = false ): array {
        $counts = $this->census( $run );
        $status = $this->run_status( $run, $counts );
        $reply = [
            'run_id' => $run['id'],
            'status' => $status,
            'counts' => $counts,
            'left' => $this->open_count( $counts ),
            'next_action' => $this->next_action( $run, $counts, $status ),
            'batch_id' => $run['current_batch'] ?? null,
            'protocol_hash' => is_string( $run['protocol_hash'] ?? null ) ? $run['protocol_hash'] : null,
            'pass' => (string) ( $run['pass'] ?? 'translate' ),
            'ending' => (string) ( $run['ending'] ?? 'draft' ),
            'target_language' => (string) ( $run['target_language'] ?? '' ),
            'checks_voided' => $run['checks_voided'] ?? null,
            'checks_withheld' => self::checks_withheld( $run ),
        ];
        if ( $detail ) {
            $reply['units'] = [];
            foreach ( $run['units'] as $unit ) {
                $entry = [ 'unit_id' => (string) $unit['unit_id'], 'status' => $this->display_status( $unit ) ];
                if ( is_string( $unit['reason'] ?? null ) ) $entry['reason'] = (string) $unit['reason'];
                $reply['units'][] = $entry;
            }
        }
        return $reply;
    }

    private function display_status( array $unit ): string {
        $status = (string) ( $unit['status'] ?? 'pending' );
        if ( 'handed' === $status ) return 'pending';
        return $status;
    }

    private function start_reply( array $run ): array {
        $reply = $this->summary( $run );
        $outcome = is_array( $run['start_outcome'] ?? null ) ? $run['start_outcome'] : null;
        if ( null !== $outcome ) {
            $reply['selected'] = (int) ( $outcome['selected'] ?? 0 );
            $reply['skipped'] = (array) ( $outcome['skipped'] ?? [] );
            $reply['skipped_count'] = (int) ( $outcome['skipped_count'] ?? count( $reply['skipped'] ) );
            $reply['more'] = (bool) ( $outcome['more'] ?? false );
            $reply['cursor'] = $outcome['cursor'] ?? null;
        } else {
            $reply['selected'] = count( (array) ( $run['items'] ?? [] ) );
            $reply['skipped'] = [];
            $reply['skipped_count'] = 0;
            $reply['more'] = false;
            $reply['cursor'] = null;
        }
        return $reply;
    }

    /** @return array<string,int> Every ending and open state, probes never counted. */
    private function census( array $run ): array {
        $counts = [];
        foreach ( array_merge( IARF_Translation_Contract_V1::UNIT_ENDINGS, IARF_Translation_Contract_V1::UNIT_OPEN ) as $state ) $counts[ $state ] = 0;
        foreach ( (array) ( $run['units'] ?? [] ) as $unit ) {
            $status = (string) ( $unit['status'] ?? 'pending' );
            if ( 'handed' === $status ) $status = 'pending';
            if ( ! array_key_exists( $status, $counts ) ) $status = 'pending';
            $counts[ $status ]++;
        }
        return $counts;
    }

    private function open_count( array $counts ): int {
        $left = 0;
        foreach ( IARF_Translation_Contract_V1::UNIT_OPEN as $state ) $left += (int) ( $counts[ $state ] ?? 0 );
        return $left;
    }

    private function run_status( array $run, array $counts ): string {
        if ( 'cancelled' === (string) ( $run['status'] ?? '' ) ) return 'cancelled';
        if ( $this->open_count( $counts ) > 0 ) return 'open';
        if ( (int) ( $counts['failed'] ?? 0 ) > 0 || (int) ( $counts['refused'] ?? 0 ) > 0 || (int) ( $counts['cancelled'] ?? 0 ) > 0 ) return 'partial';
        return 'completed';
    }

    private function next_action( array $run, array $counts, string $status ): string {
        if ( 'cancelled' === $status ) return 'none';
        if ( 0 === $this->open_count( $counts ) ) return 'partial' === $status ? 'reconcile' : 'none';
        $batch_id = $run['current_batch'] ?? null;
        if ( $batch_id ) {
            $batch = $this->read_batch( (string) $batch_id, $run['id'] );
            if ( ! is_wp_error( $batch ) && 'leased' === $batch['status'] && (int) $batch['expires_at'] > time() ) return 'get_batch';
        }
        return 'claim';
    }

    /** Why no machine check will be recorded for this run, as an owner value, or null. */
    private static function checks_withheld( array $run ): ?string {
        if ( ! empty( $run['probes_voided'] ) ) return 'probe_unavailable';
        foreach ( (array) ( $run['probes'] ?? [] ) as $probe ) {
            if ( 'dropped' === ( $probe['status'] ?? '' ) && empty( $probe['answered'] ) ) return 'probe_unanswered';
        }
        return null;
    }

    /** A retired run's status and cancel, projected onto the new endings. */
    private function legacy_action( string $action, array $run, array $args, IARF_Translation_Source_Adapter $adapter ): array|WP_Error {
        if ( 'cancel' === $action ) {
            $counts = $this->legacy_counts( $run )['counts'];
            if ( 'cancelled' !== (string) ( $run['status'] ?? '' ) && 'completed' === $this->legacy_status( $run, $counts ) ) {
                return $this->legacy_summary( $run, ! empty( $args['detail'] ) );
            }
            if ( 'cancelled' !== (string) ( $run['status'] ?? '' ) ) {
                $run['status'] = 'cancelled';
                $saved = $this->save_run( $run );
                if ( is_wp_error( $saved ) ) return $saved;
            }
            return $this->legacy_summary( $run, ! empty( $args['detail'] ) );
        }
        return $this->legacy_summary( $run, ! empty( $args['detail'] ) );
    }

    private function legacy_summary( array $run, bool $detail = false ): array {
        $projected = $this->legacy_counts( $run );
        $counts = $projected['counts'];
        $reply = [
            'run_id' => $run['id'],
            'status' => $this->legacy_status( $run, $counts ),
            'counts' => $counts,
            'left' => $this->open_count( $counts ),
            'next_action' => 'none',
            'batch_id' => null,
            'protocol_hash' => is_string( $run['protocol_hash'] ?? null ) ? $run['protocol_hash'] : null,
            'pass' => 'translate',
            'ending' => 'activate_private' === (string) ( $run['intent'] ?? 'draft' ) ? 'publish' : 'draft',
            'target_language' => (string) ( $run['target_language'] ?? '' ),
            'checks_voided' => null,
            'checks_withheld' => null,
        ];
        if ( $detail ) $reply['units'] = $projected['units'];
        return $reply;
    }

    /** @return array{counts:array<string,int>,units:list<array<string,string>>} */
    private function legacy_counts( array $run ): array {
        $counts = [];
        foreach ( array_merge( IARF_Translation_Contract_V1::UNIT_ENDINGS, IARF_Translation_Contract_V1::UNIT_OPEN ) as $state ) $counts[ $state ] = 0;
        $units = [];
        foreach ( (array) ( $run['units'] ?? [] ) as $unit ) {
            $status = (string) ( $unit['status'] ?? 'pending' );
            $reason = isset( $unit['reason'] ) && is_string( $unit['reason'] ) ? $unit['reason'] : ( isset( $unit['outcome']['reason'] ) && is_string( $unit['outcome']['reason'] ) ? $unit['outcome']['reason'] : null );
            $mapped = 'pending';
            $mapped_reason = null;
            if ( 'accepted' === $status ) {
                if ( ! empty( $unit['outcome']['activated'] ) ) $mapped = 'published';
                elseif ( ! empty( $unit['outcome']['saved'] ) ) $mapped = 'saved';
                elseif ( null !== $reason ) {
                    if ( str_contains( $reason, 'publish' ) ) { $mapped = 'refused'; $mapped_reason = 'publication_refused'; }
                    else { $mapped = 'failed'; $mapped_reason = 1 === preg_match( '/^[a-z][a-z0-9_]{1,47}$/D', $reason ) ? $reason : 'server_error'; }
                } else $mapped = 'saved';
            } elseif ( 'unavailable' === $status ) {
                if ( in_array( $reason, [ 'unit_budget_exceeded', 'packet_too_large' ], true ) ) { $mapped = 'failed'; $mapped_reason = 'too_large'; }
                else { $mapped = 'skipped'; $mapped_reason = null !== $reason && 1 === preg_match( '/^[a-z][a-z0-9_]{1,47}$/D', $reason ) ? $reason : 'unsupported'; }
            }
            $counts[ $mapped ]++;
            $entry = [ 'unit_id' => (string) ( $unit['unit_id'] ?? '' ), 'status' => $mapped ];
            if ( null !== $mapped_reason ) $entry['reason'] = $mapped_reason;
            elseif ( null !== $reason && 'pending' !== $mapped ) $entry['reason'] = $reason;
            $units[] = $entry;
        }
        return [ 'counts' => $counts, 'units' => $units ];
    }

    private function legacy_status( array $run, array $counts ): string {
        if ( 'cancelled' === (string) ( $run['status'] ?? '' ) ) return 'cancelled';
        if ( $this->open_count( $counts ) > 0 ) return 'open';
        if ( (int) ( $counts['failed'] ?? 0 ) > 0 || (int) ( $counts['refused'] ?? 0 ) > 0 || (int) ( $counts['cancelled'] ?? 0 ) > 0 ) return 'partial';
        return 'completed';
    }

    /**
     * Hand out the next packet after start or submit, as a separate claim
     * action so each step keeps its own guarded transaction.
     */
    private function follow_up( string $action, array $args, array $primary, int $actor, string $resource ): array {
        $run_id = (string) ( $primary['run_id'] ?? '' );
        if ( '' === $run_id ) return $primary;
        $wants_claim = (bool) ( 'start' === $action ? ( $args['claim'] ?? true ) : ( $args['claim_next'] ?? true ) );
        if ( ! $wants_claim ) {
            if ( 'submit' === $action ) {
                $status = $this->execute( 'status', [ 'run_id' => $run_id ], $actor, $resource );
                if ( ! is_wp_error( $status ) ) {
                    $primary['run_status'] = $status['status'];
                    $primary['counts'] = $status['counts'];
                }
            }
            return $primary;
        }
        $claim_args = [ 'run_id' => $run_id, 'idempotency_key' => $this->follow_up_key( $action, $args, $primary ) ];
        if ( isset( $args['worker'] ) ) $claim_args['worker'] = $args['worker'];
        if ( 'submit' === $action ) {
            $protocol_hash = $this->stored_protocol_hash( $run_id, $actor, $resource );
            if ( null !== $protocol_hash ) $claim_args['known_manifest_hash'] = $protocol_hash;
        }
        $claim = $this->execute( 'claim', $claim_args, $actor, $resource );
        $status = $this->execute( 'status', [ 'run_id' => $run_id, 'detail' => true ], $actor, $resource );
        if ( is_wp_error( $status ) ) return $primary;
        if ( 'start' === $action ) {
            $primary['status'] = $status['status'];
            $primary['counts'] = $status['counts'];
            $primary['left'] = $status['left'] ?? 0;
            $primary['batch_id'] = $status['batch_id'] ?? null;
            $refused = [];
            foreach ( (array) ( $status['units'] ?? [] ) as $unit ) {
                if ( is_array( $unit ) && in_array( $unit['status'] ?? '', [ 'skipped', 'failed', 'refused' ], true ) ) {
                    $refused[] = [ 'unit_id' => (string) ( $unit['unit_id'] ?? '' ), 'reason' => (string) ( $unit['reason'] ?? $unit['status'] ) ];
                }
            }
            if ( [] === $refused ) unset( $primary['refused'] );
            else $primary['refused'] = $refused;
        } else {
            $primary['run_status'] = $status['status'];
            $primary['counts'] = $status['counts'];
            $primary['left'] = $status['left'] ?? 0;
        }
        if ( is_wp_error( $claim ) ) {
            $reason = (string) ( $claim->get_error_data()['reason'] ?? '' );
            if ( ! in_array( $reason, [ 'stale_retry', 'lease_held' ], true ) ) $primary['next_error'] = $claim->get_error_code();
        } elseif ( isset( $claim['units'] ) ) {
            unset( $claim['run_id'], $primary['next_action'], $primary['next_error'] );
            $primary['next'] = $claim;
            return $primary;
        }
        $primary['next_action'] = (string) ( $status['next_action'] ?? 'none' );
        return $primary;
    }

    private function follow_up_key( string $action, array $args, array $primary ): string {
        $raw = (string) ( $args['idempotency_key'] ?? '' );
        return 'start' === $action ? 'start-claim:' . hash( 'sha256', $raw ) : 'submit-next:' . hash( 'sha256', (string) ( $primary['batch_id'] ?? '' ) . ':' . $raw );
    }

    private function stored_protocol_hash( string $run_id, int $actor, string $resource ): ?string {
        $run = $this->read_run( $run_id, $actor, $resource, false );
        if ( is_wp_error( $run ) || ! is_string( $run['protocol_hash'] ?? null ) ) return null;
        return (string) $run['protocol_hash'];
    }

    /* ---------------- journal ---------------- */

    private function read_run( string $id, int $actor, string $resource, bool $locked ): array|WP_Error {
        $sql = 'SELECT * FROM %i WHERE id = %s AND actor_id = %d AND resource_key = %s' . ( $locked ? ' FOR UPDATE' : '' );
        $row = $this->row( $this->prepare( $sql, $this->tables['runs'], $id, $actor, $resource ) );
        return is_wp_error( $row ) ? $row : ( null === $row ? self::error( 'not_found', 404 ) : $this->decode_run( $row ) );
    }

    private function decode_run( array $row ): array|WP_Error {
        $state = json_decode( (string) $row['state_json'], true, 64, JSON_THROW_ON_ERROR );
        if ( ! is_array( $state ) || ( $state['id'] ?? null ) !== $row['id'] || (int) ( $state['actor_id'] ?? 0 ) !== (int) $row['actor_id'] || ( $state['resource_key'] ?? null ) !== $row['resource_key'] || (int) ( $state['revision'] ?? 0 ) !== (int) $row['revision'] || ! is_array( $state['ids'] ?? null ) || ! is_array( $state['units'] ?? null ) ) return self::error( 'journal_corrupt', 503 );
        if ( ! isset( $state['source_kind'] ) ) $state['source_kind'] = 'activity';
        foreach ( $state['units'] as $run_key => $unit ) {
            if ( ! is_array( $unit ) || array_key_exists( 'other_revision', $unit ) ) continue;
            $state['units'][ $run_key ]['other_revision'] = (int) ( $unit['active_revision'] ?? 0 );
            unset( $state['units'][ $run_key ]['active_revision'] );
        }
        return $state;
    }

    private function read_batch( string $id, string $run_id ): array|WP_Error {
        $row = $this->row( $this->prepare( 'SELECT * FROM %i WHERE id = %s AND run_id = %s FOR UPDATE', $this->tables['batches'], $id, $run_id ) );
        if ( is_wp_error( $row ) ) return $row;
        if ( null === $row ) return self::error( 'batch_not_found', 404 );
        $state = json_decode( (string) $row['state_json'], true, 64, JSON_THROW_ON_ERROR );
        if ( ! is_array( $state ) || ( $state['id'] ?? null ) !== $id || ( $state['run_id'] ?? null ) !== $run_id || (int) ( $state['ordinal'] ?? 0 ) !== (int) $row['ordinal'] ) return self::error( 'journal_corrupt', 503 );
        return $state;
    }

    private function prepare( string $sql, ...$args ): string {
        $this->database->last_error = '';
        $prepared = $this->database->prepare( $sql, ...$args );
        if ( ! is_string( $prepared ) || '' === $prepared || ! self::clean_error( $this->database->last_error ) ) throw new RuntimeException( 'Journal query unavailable.' );
        return $prepared;
    }

    private function row( string $sql ): array|WP_Error|null {
        $this->database->last_error = '';
        $row = $this->database->get_row( $sql, ARRAY_A );
        if ( ! self::clean_error( $this->database->last_error ) ) return self::error( 'storage_failed', 503 );
        if ( null !== $row && ! is_array( $row ) ) return self::error( 'storage_failed', 503 );
        return $row;
    }

    /** Once nothing is open, handed texts and notes leave the journal; ended probes lose their texts at any save. */
    private function scrub_ended_texts( array &$run ): void {
        foreach ( (array) ( $run['probes'] ?? [] ) as $index => $probe ) {
            if ( 'dropped' === ( $probe['status'] ?? '' ) ) {
                $run['probes'][ $index ]['english'] = '';
                $run['probes'][ $index ]['current'] = '';
                $run['probes'][ $index ]['about'] = [];
            }
        }
        if ( empty( $run['v2'] ) ) return;
        foreach ( (array) ( $run['units'] ?? [] ) as $unit ) {
            if ( $this->unit_open( $unit ) ) return;
        }
        // Notes stay until the machine check is recorded (or can no longer be).
        $keep_notes = false;
        if ( 'check' === ( $run['pass'] ?? '' ) && empty( $run['checks_recorded'] ) && empty( $run['checks_voided'] ) && empty( $run['probes_voided'] ) ) {
            $keep_notes = true;
            foreach ( (array) ( $run['probes'] ?? [] ) as $probe ) {
                if ( 'dropped' !== ( $probe['status'] ?? '' ) || empty( $probe['answered'] ) ) { $keep_notes = false; break; }
            }
        }
        foreach ( $run['units'] as $unit_key => $unit ) {
            $run['units'][ $unit_key ]['handed_text'] = null;
            if ( ! $keep_notes ) $run['units'][ $unit_key ]['note'] = null;
        }
    }

    /** The cancel itself: open units and pending probes close, and their copies of post text go with them. */
    private function cancel_locked_run( array $locked ): array|WP_Error {
        foreach ( $locked['units'] as $key => $unit ) {
            if ( $this->unit_open( $unit ) ) {
                $locked['units'][ $key ]['status'] = 'cancelled';
                $locked['units'][ $key ]['ending'] = 'cancelled';
                $locked['units'][ $key ]['reason'] = 'cancelled';
                unset( $locked['units'][ $key ]['handed_text'], $locked['units'][ $key ]['verdict'] );
            }
        }
        foreach ( (array) ( $locked['probes'] ?? [] ) as $index => $probe ) {
            if ( in_array( $probe['status'] ?? '', [ 'pending', 'leased' ], true ) ) {
                $locked['probes'][ $index ]['status'] = 'dropped';
                $locked['probes'][ $index ]['answered'] = false;
                $locked['probes'][ $index ]['reason'] = 'cancelled';
                $locked['probes'][ $index ]['english'] = '';
                $locked['probes'][ $index ]['current'] = '';
                $locked['probes'][ $index ]['about'] = [];
            }
        }
        if ( ! empty( $locked['current_batch'] ) ) {
            $batch = $this->read_batch( $locked['current_batch'], $locked['id'] );
            if ( ! is_wp_error( $batch ) ) {
                $batch['status'] = 'available';
                $saved_batch = $this->save_batch( $batch );
                if ( is_wp_error( $saved_batch ) ) return $saved_batch;
            }
        }
        $locked['current_batch'] = null;
        $locked['status'] = 'cancelled';
        $saved = $this->save_run( $locked );
        return is_wp_error( $saved ) ? $saved : $this->summary( $locked );
    }

    /** Ends open check runs last saved before $cutoff. A dry run only counts them. */
    public function end_idle_check_runs( string $cutoff, bool $apply ): array|WP_Error {
        $rows = $this->database->get_results( $this->prepare( 'SELECT id FROM %i WHERE updated_at < %s AND state_json LIKE %s ORDER BY updated_at, id LIMIT 100', $this->tables['runs'], $cutoff, '%"pass":"check"%' ), ARRAY_A );
        if ( ! is_array( $rows ) ) return self::error( 'storage_failed', 503 );
        $counts = [ 'idle' => 0, 'ended' => 0 ];
        foreach ( $rows as $row ) {
            $id = (string) $row['id'];
            $outcome = $this->with_run_lock( $id, fn() => $this->end_idle_check_run( $id, $cutoff, $apply ) );
            if ( is_wp_error( $outcome ) ) {
                // A run another request holds is busy, not idle; the next day's pass looks again.
                if ( 'translation_run_busy' === $outcome->get_error_code() ) continue;
                return $outcome;
            }
            if ( 'skip' === $outcome['outcome'] ) continue;
            ++$counts['idle'];
            if ( 'ended' === $outcome['outcome'] ) {
                ++$counts['ended'];
                $this->maybe_finish_checks( $id, $outcome['actor'], $outcome['resource'] );
            }
        }
        return $counts;
    }

    /** One run under its lock: an open check run that nobody has saved since the cutoff is ended. */
    private function end_idle_check_run( string $id, string $cutoff, bool $apply ): array|WP_Error {
        $row = $this->row( $this->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', $this->tables['runs'], $id ) );
        if ( is_wp_error( $row ) ) return $row;
        if ( null === $row || (string) $row['updated_at'] >= $cutoff ) return [ 'outcome' => 'skip' ];
        $run = $this->decode_run( $row );
        if ( is_wp_error( $run ) ) return $run;
        if ( 'check' !== ( $run['pass'] ?? '' ) || 'open' !== $this->summary( $run )['status'] ) return [ 'outcome' => 'skip' ];
        if ( ! $apply ) return [ 'outcome' => 'idle' ];
        $adapter = $this->adapter( (string) ( $run['source_kind'] ?? 'activity' ) );
        if ( is_wp_error( $adapter ) ) return $adapter;
        $ended = $adapter->guard( (array) $run['ids'], fn() => $this->cancel_locked_run( $run ) );
        if ( is_wp_error( $ended ) ) return $ended;
        return [ 'outcome' => 'ended', 'actor' => (int) $run['actor_id'], 'resource' => (string) $run['resource_key'] ];
    }

    /** Ends check runs idle for $days, or only counts them when $apply is false. */
    public static function sweep_idle_check_runs( bool $apply, int $days = self::IDLE_CHECK_DAYS ): array|WP_Error {
        global $wpdb;
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
        return ( new self( $wpdb, null ) )->end_idle_check_runs( $cutoff, $apply );
    }

    /** The daily clean-up, and the WP-CLI command that counts unless it is given --apply. */
    public static function register_hooks(): void {
        add_action( self::IDLE_CHECK_HOOK, [ __CLASS__, 'run_idle_check_cleanup' ] );
        if ( ! wp_next_scheduled( self::IDLE_CHECK_HOOK ) ) wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::IDLE_CHECK_HOOK );
        if ( defined( 'WP_CLI' ) && WP_CLI ) WP_CLI::add_command( 'iarf-network idle-check-runs', [ __CLASS__, 'cli_idle_check_runs' ] );
    }

    public static function run_idle_check_cleanup(): void {
        $result = self::sweep_idle_check_runs( true );
        if ( is_wp_error( $result ) ) error_log( 'iarf-network: idle check run clean-up failed: ' . $result->get_error_code() );
    }

    public static function cli_idle_check_runs( array $args, array $assoc ): void {
        $days = isset( $assoc['days'] ) ? max( 1, (int) $assoc['days'] ) : self::IDLE_CHECK_DAYS;
        $apply = array_key_exists( 'apply', $assoc );
        $counts = self::sweep_idle_check_runs( $apply, $days );
        if ( is_wp_error( $counts ) ) WP_CLI::error( $counts->get_error_message() );
        WP_CLI::line( sprintf( '%d check run(s) untouched for %d days.', $counts['idle'], $days ) );
        if ( $apply ) {
            WP_CLI::success( sprintf( '%d check run(s) ended; their copies of post text are gone.', $counts['ended'] ) );
            return;
        }
        WP_CLI::line( 'Nothing changed. Add --apply to end them.' );
    }

    private function save_run( array &$run ): true|WP_Error {
        $this->scrub_ended_texts( $run );
        $previous = $run['revision'];
        $run['revision']++;
        unset( $run['_dirty'] );
        $this->database->last_error = '';
        $changed = $this->database->update( $this->tables['runs'], [ 'state_json' => self::json( $run ), 'revision' => $run['revision'], 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $run['id'], 'revision' => $previous ] );
        return 1 === $changed && self::clean_error( $this->database->last_error ) ? true : self::error( 'storage_failed', 503 );
    }

    private function save_batch( array $batch ): true|WP_Error {
        $row = $this->row( $this->prepare( 'SELECT * FROM %i WHERE id = %s AND run_id = %s FOR UPDATE', $this->tables['batches'], $batch['id'], $batch['run_id'] ) );
        if ( is_wp_error( $row ) ) return $row;
        $data = [ 'state_json' => self::json( $batch ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ];
        if ( null === $row ) return $this->insert( $this->tables['batches'], [ 'id' => $batch['id'], 'run_id' => $batch['run_id'], 'ordinal' => $batch['ordinal'] ] + $data );
        $this->database->last_error = '';
        $changed = $this->database->update( $this->tables['batches'], $data, [ 'id' => $batch['id'], 'run_id' => $batch['run_id'] ] );
        return in_array( $changed, [ 0, 1 ], true ) && self::clean_error( $this->database->last_error ) ? true : self::error( 'storage_failed', 503 );
    }

    private function insert( string $table, array $data ): true|WP_Error {
        $this->database->last_error = '';
        $changed = $this->database->insert( $table, $data );
        return 1 === $changed && self::clean_error( $this->database->last_error ) ? true : self::error( 'storage_failed', 503 );
    }

    private function lease_token( array $batch ): string {
        $salt = wp_salt( 'auth' );
        if ( strlen( $salt ) < 32 ) throw new RuntimeException( 'Lease key unavailable.' );
        return hash_hmac( 'sha256', 'translation-v1:' . $batch['manifest_hash'] . ':' . $batch['run_id'] . ':' . $batch['id'] . ':' . $batch['generation'] . ':' . $batch['nonce'], $salt );
    }

    private static function infrastructure( WP_Error $error ): bool {
        $data = $error->get_error_data();
        return ! is_array( $data ) || (int) ( $data['status'] ?? 500 ) >= 500;
    }

    private static function key( array $args ): string|WP_Error {
        $key = $args['idempotency_key'] ?? null;
        return is_string( $key ) && strlen( $key ) >= 1 && strlen( $key ) <= 128 && 1 === preg_match( '/^[\x21-\x7e]+$/D', $key ) ? hash( 'sha256', $key ) : self::error( 'invalid_idempotency_key', 400 );
    }

    private static function clean_error( $value ): bool { return is_string( $value ) && '' === $value; }
    private static function json( $value ): string { return json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ); }
    private static function hash( array $value ): string { return IARF_Translation_Contract_V1::fingerprint( $value ); }
    private static function utf8( string $value ): bool { return 1 === preg_match( '//u', $value ); }
    private static function uuid_valid( $value ): bool { return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $value ); }
    private static function uuid(): string {
        $bytes = random_bytes( 16 );
        $bytes[6] = chr( ( ord( $bytes[6] ) & 15 ) | 64 );
        $bytes[8] = chr( ( ord( $bytes[8] ) & 63 ) | 128 );
        $hex = bin2hex( $bytes );
        return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
    }
    private static function error( string $reason, int $status ): WP_Error { return new WP_Error( 'translation_run_' . $reason, 'Translation run operation failed.', [ 'status' => $status, 'reason' => $reason ] ); }
}
