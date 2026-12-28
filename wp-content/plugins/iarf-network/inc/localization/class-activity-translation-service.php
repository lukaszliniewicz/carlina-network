<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-activity-translation-content.php';
require_once __DIR__ . '/class-activity-translation-source.php';
require_once __DIR__ . '/class-activity-translation-schema.php';
require_once __DIR__ . '/class-translation-record.php';
require_once __DIR__ . '/class-translation-language-policy.php';

/** Native administrator commands and ordinary-audience reads share frozen guards. */
final class IARF_Activity_Translation_Service {
    private $db;
    private $source;
    private $control;
    private array $owned_ids = [];
    private bool $write_failed = false;
    private bool $transaction_owned = false;

    public function __construct( $database = null, $source = null ) {
        global $wpdb;
        $this->db = $database ?? $wpdb;
        $this->source = $source ?? new IARF_Activity_Translation_Source( $this->db );
        $this->control = new IARF_Database_Transaction_Control( $this->db );
    }

    public function guard( array $ids, callable $callback ) {
        if ( count( $ids ) > 100 ) return self::error( 'translation_invalid_ids', 400 );
        foreach ( $ids as $id ) if ( ! is_int( $id ) || $id <= 0 ) return self::error( 'translation_invalid_ids', 400 );
        $ids = array_values( array_unique( $ids ) ); sort( $ids, SORT_NUMERIC );
        if ( $this->transaction_owned ) {
            if ( array_diff( $ids, $this->owned_ids ) || true !== $this->control->transaction_state() ) return self::error( 'translation_transaction_unavailable', 503 );
            try { return $callback(); } catch ( Throwable $error ) { $this->write_failed = true; return self::error( 'translation_database_unavailable', 503 ); }
        }
        return $this->source->with_locks( $ids, function () use ( $ids, $callback ) {
            if ( ! $this->transactional_storage() ) return self::error( 'translation_transaction_unavailable', 503 );
            if ( false !== $this->control->transaction_state() ) return self::error( 'translation_transaction_unavailable', 503 );
            [ $started, $active ] = $this->control->run_control_and_observe( 'START TRANSACTION' );
            if ( ! $started || true !== $active ) {
                if ( true === $active ) $this->control->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
                return self::error( 'translation_transaction_unavailable', 503 );
            }
            $this->owned_ids = $ids; $this->transaction_owned = true; $this->write_failed = false;
            try {
                try { $result = $callback(); } catch ( Throwable $error ) { $result = self::error( 'translation_database_unavailable', 503 ); }
                if ( is_wp_error( $result ) || $this->has_failed_write() ) {
                    [ $rolled, $idle ] = $this->control->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
                    if ( ! $rolled || false !== $idle ) return self::reconcile();
                    return is_wp_error( $result ) ? $result : self::error( 'translation_database_unavailable', 503 );
                }
                [ $committed, $idle ] = $this->control->run_control_and_observe( 'COMMIT AND NO CHAIN NO RELEASE' );
                if ( ! $committed || false !== $idle ) {
                    if ( true === $idle ) $this->control->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
                    return self::reconcile();
                }
                return $result;
            } finally { $this->owned_ids = []; $this->transaction_owned = false; $this->write_failed = false; }
        } );
    }

    public function execute( string $action, array $args, int $actor ): array|WP_Error {
        if ( $actor <= 0 || $actor !== (int) get_current_user_id() || ! user_can( $actor, 'manage_options' ) ) return self::error( 'translation_administrator_required', 403 );
        $status = IARF_Activity_Translation_Schema::status( $this->db );
        if ( ! $status['ready'] || ! $status['enabled'] ) return self::error( 'translation_feature_unavailable', 503 );
        try {
            $language = IARF_Translation_Contract_V1::normalize_language( $args['source_language'] ?? IARF_Translation_Language_Policy::source_language() );
            $target = IARF_Translation_Contract_V1::normalize_language( $args['target_language'] ?? IARF_Translation_Language_Policy::default_target() );
            if ( 'sources' === $action ) {
                $ids = $args['activity_ids'] ?? [];
                if ( ! is_array( $ids ) ) return self::error( 'translation_invalid_ids', 400 );
                $locked = $this->transaction_owned && ! array_diff( $ids, $this->owned_ids );
                $collected = $this->source->snapshots_with_errors( $ids, $language, $actor, $locked, true === ( $args['for_run'] ?? false ) );
                if ( is_wp_error( $collected ) ) return $collected;
                $snapshots = $collected['units'];
                $heads = $snapshots ? $this->heads( array_keys( $snapshots ), null, $locked ) : [];
                foreach ( $snapshots as $id => $snapshot ) $snapshots[$id] = $this->reply( $snapshot, $heads[$id] ?? [], $target );
                return [ 'units' => $snapshots, 'errors' => $collected['errors'] ];
            }
            $id = $args['activity_id'] ?? null;
            if ( ! is_int( $id ) || $id <= 0 ) return self::error( 'translation_invalid_ids', 400 );
            if ( in_array( $action, [ 'source', 'list' ], true ) ) {
                $locked = $this->transaction_owned && in_array( $id, $this->owned_ids, true );
                $snapshot = $this->source->snapshot( $id, $language, $actor, $locked );
                if ( is_wp_error( $snapshot ) ) return $snapshot;
                $heads = $this->heads( [ $id ], null, $locked );
                return $this->reply( $snapshot, $heads[$id] ?? [], $target );
            }
            if ( $this->transaction_owned && ! in_array( $id, $this->owned_ids, true ) ) return self::error( 'translation_transaction_unavailable', 503 );
            if ( ! in_array( $action, [ 'save_draft', 'transition' ], true ) || $language === $target ) return self::error( 'translation_action_invalid', 400 );
            return $this->guard( [ $id ], function () use ( $action, $args, $actor, $id, $language, $target ) {
                $snapshot = $this->source->snapshot( $id, $language, $actor, true );
                if ( is_wp_error( $snapshot ) ) return $snapshot;
                foreach ( [ 'source_hash', 'binding_hash', 'context_hash' ] as $key ) {
                    $matches = 'binding_hash' === $key ? self::binding_matches( $snapshot, $args[$key] ?? null ) : ( is_string( $args[$key] ?? null ) && hash_equals( $snapshot[$key], $args[$key] ) );
                    if ( ! $matches ) return self::error( 'translation_source_conflict', 409 );
                }
                $heads = $this->heads( [ $id ], $target, true );
                $head = $heads[$id][$target] ?? [ 'working_revision' => 0, 'active_revision' => 0, 'state' => [ 'working' => null, 'active' => null, 'receipts' => [] ] ];
                $key = $args['idempotency_key'] ?? null;
                if ( ! is_string( $key ) || '' === trim( $key ) || strlen( $key ) > 128 || ! preg_match( '/^[\x21-\x7e]+$/D', $key ) ) return self::error( 'translation_idempotency_invalid', 400 );
                $receipt_key = IARF_Translation_Contract_V1::fingerprint( [ $actor, $action, $key ] );
                $payload_hash = IARF_Translation_Contract_V1::fingerprint( [ $action, $args, $actor ] );
                $receipt = $head['state']['receipts'][$receipt_key] ?? null;
                if ( $receipt ) {
                    if ( $receipt['payload_hash'] !== $payload_hash || $receipt['working_revision'] !== $head['working_revision'] || $receipt['active_revision'] !== $head['active_revision'] ) return self::error( 'translation_idempotency_conflict', 409 );
                    return $this->reply( $snapshot, [ $target => $head ], $target );
                }
                if ( ! is_int( $args['expected_working_revision'] ?? null ) || $head['working_revision'] !== $args['expected_working_revision'] ) return self::error( 'translation_working_conflict', 409 );
                if ( 'transition' === $action && ( ! is_int( $args['expected_active_revision'] ?? null ) || $head['active_revision'] !== $args['expected_active_revision'] ) ) return self::error( 'translation_active_conflict', 409 );
                $state = $head['state'];
                if ( 'save_draft' === $action ) {
                    if ( ! is_string( $args['html'] ?? null ) || strlen( $args['html'] ) > 262144 ) return self::error( 'translation_content_limit', 400 );
                    $html = IARF_Activity_Translation_Content::validate( $snapshot['source_html'], $args['html'] );
                    if ( is_wp_error( $html ) ) return $html;
                    $english = self::english( $snapshot );
                    $sent_title = null;
                    if ( array_key_exists( 'title', $args ) && null !== $args['title'] ) {
                        if ( ! is_string( $args['title'] ) || ! isset( $english['title'] ) || null !== self::title_reason( $english['title'], trim( $args['title'] ) ) ) return self::error( 'translation_title_invalid', 400 );
                        $sent_title = trim( $args['title'] );
                    }
                    $carried_title = (string) ( IARF_Translation_Record::base( 'activity', is_array( $state['working'] ?? null ) ? $state['working'] : [], is_array( $state['active'] ?? null ) ? $state['active'] : null, $english, 'save' )['title'] ?? '' );
                    $title = $sent_title ?? $carried_title;
                    // An identical save writes nothing only while every stored guard still matches.
                    if ( is_array( $state['working'] ?? null )
                        && (string) ( $state['working']['html'] ?? '' ) === $html
                        && (string) ( $state['working']['title'] ?? '' ) === $title
                        && ( $state['working']['source_language'] ?? null ) === $language
                        && ( $state['working']['source_hash'] ?? null ) === $snapshot['source_hash']
                        && self::binding_matches( $snapshot, $state['working']['binding_hash'] ?? null )
                        && ( $state['working']['context_hash'] ?? null ) === $snapshot['context_hash'] ) return $this->reply( $snapshot, [ $target => $head ], $target );
                    $person = IARF_Translation_Record::is_person();
                    if ( ! $person && ! $this->replacement( $args ) && is_array( $state['working'] ?? null ) && IARF_Translation_Record::working_is_person( $state['working'] ) ) {
                        $changed = [];
                        if ( (string) ( $state['working']['html'] ?? '' ) !== $html ) $changed[] = 'body';
                        if ( null !== $sent_title && $sent_title !== (string) ( $state['working']['title'] ?? '' ) ) $changed[] = 'title';
                        return self::person_error( [] !== $changed ? $changed : [ 'body' ] );
                    }
                    // A slot with no title text does not claim to cover the English title:
                    // its hashes and digest cover only the passages it carries, so a
                    // later run still selects the post for its missing title.
                    $slot_hashes = IARF_Translation_Record::unit_hashes( 'activity', $english );
                    if ( '' === $title ) unset( $slot_hashes['title'] );
                    $slot_digest = IARF_Translation_Record::activity_digest( (string) $english['body'], isset( $slot_hashes['title'] ) ? (string) $english['title'] : '' );
                    $state['working'] = [ 'html' => $html, 'title' => $title, 'status' => 'draft', 'source_language' => $language, 'source_hash' => $snapshot['source_hash'], 'binding_hash' => $snapshot['binding_hash'], 'context_hash' => $snapshot['context_hash'], 'actor_id' => $actor, 'provenance' => $this->provenance( $args, $actor ), 'written_as' => $person ? 'person' : 'model', 'written_by' => $person ? $actor : null, 'unit_hashes' => $slot_hashes, 'source_digest' => $slot_digest ];
                    ++$head['working_revision'];
                } else {
                    $transition = $args['status'] ?? '';
                    if ( ! in_array( $transition, [ 'draft', 'in_review', 'approved', 'activate', 'unpublish' ], true ) ) return self::error( 'translation_status_invalid', 400 );
                    $person = IARF_Translation_Record::is_person();
                    if ( 'unpublish' === $transition ) {
                        if ( ! $person && ! $this->replacement( $args ) ) {
                            $protected = $this->live_person_passages( $id, $target, $snapshot );
                            if ( $protected ) return self::person_error( $protected );
                        }
                        $state['active'] = null; ++$head['active_revision'];
                    } else {
                        if ( ! is_array( $state['working'] ?? null ) ) return self::error( 'translation_working_missing', 409 );
                        foreach ( [ 'source_hash', 'context_hash' ] as $guard ) if ( ( $state['working'][$guard] ?? null ) !== $snapshot[$guard] ) return self::error( 'translation_source_conflict', 409 );
                        if ( ! self::binding_matches( $snapshot, $state['working']['binding_hash'] ?? null ) ) return self::error( 'translation_source_conflict', 409 );
                        if ( ( $state['working']['source_language'] ?? null ) !== $language ) return self::error( 'translation_source_conflict', 409 );
                        $html = IARF_Activity_Translation_Content::validate( $snapshot['source_html'], $state['working']['html'] );
                        if ( is_wp_error( $html ) ) return $html;
                        $working_title = (string) ( $state['working']['title'] ?? '' );
                        $english_now = self::english( $snapshot );
                        if ( '' !== $working_title && isset( $english_now['title'] ) && null !== self::title_reason( $english_now['title'], $working_title ) ) return self::error( 'translation_title_invalid', 400 );
                        if ( 'activate' === $transition ) {
                            $requested = $args['activation_policy'] ?? null;
                            if ( ! $person && ! $this->replacement( $args ) ) {
                                $protected = $this->live_person_passages( $id, $target, $snapshot );
                                $replacement_texts = IARF_Translation_Record::texts( 'activity', $state['working'] );
                                $live_texts = is_array( $state['active'] ?? null ) ? IARF_Translation_Record::texts( 'activity', $state['active'] ) : [];
                                $changed = [];
                                foreach ( $protected as $key ) if ( ( $replacement_texts[$key] ?? '' ) !== ( $live_texts[$key] ?? '' ) ) $changed[] = $key;
                                if ( $changed ) return self::person_error( $changed );
                            }
                            if ( $person ) $policy = 'human_approved';
                            elseif ( 'validated_private_run' === $requested ) $policy = 'validated_private_run';
                            else $policy = 'model_direct';
                            if ( in_array( $policy, [ 'human_approved', 'model_direct' ], true ) && 'approved' !== $state['working']['status'] ) return self::error( 'translation_approval_required', 409 );
                            $provenance = $this->provenance( $args, $actor );
                            if ( 'validated_private_run' === $policy && ( empty( $provenance['run_id'] ) || empty( $provenance['batch_id'] ) ) ) return self::error( 'translation_run_provenance_required', 400 );
                            $state['active'] = $state['working'];
                            $state['active']['activation_policy'] = $policy;
                            $state['active']['provenance'] = $provenance;
                            $state['active']['active_working_revision'] = $head['working_revision'];
                            $state['active']['mode'] = $person ? 'review' : 'model';
                            $state['active']['written_by'] = $person ? ( $state['working']['written_by'] ?? null ) : null;
                            $state['active']['accepted_by'] = $person ? $actor : null;
                            $state['active']['accepted_via'] = $person ? 'person' : null;
                            $state['active']['accepted_at'] = $person ? gmdate( 'Y-m-d H:i:s' ) : null;
                            $state['active']['unit_hashes'] = $state['working']['unit_hashes'] ?? null;
                            $state['active']['source_digest'] = $state['working']['source_digest'] ?? null;
                            $state['active_working_revision'] = $head['working_revision'];
                            ++$head['active_revision'];
                        } else {
                            $state['working']['status'] = $transition; ++$head['working_revision'];
                        }
                    }
                }
                $state['receipts'][$receipt_key] = [ 'payload_hash' => $payload_hash, 'working_revision' => $head['working_revision'], 'active_revision' => $head['active_revision'] ];
                if ( count( $state['receipts'] ) > 32 ) $state['receipts'] = array_slice( $state['receipts'], -32, null, true );
                if ( 'transition' === $action && in_array( $transition, [ 'activate', 'unpublish' ], true ) ) {
                    $at = gmdate( 'Y-m-d H:i:s' );
                    IARF_Translation_Record::close_live_version( $this->db, 'activity', (string) $id, $target, $at );
                    if ( 'activate' === $transition ) $state['active']['version_id'] = IARF_Translation_Record::insert_version( $this->db, 'activity', (string) $id, $target, $state['active'], $actor, $at );
                }
                $head['state'] = $state;
                $this->store( $id, $target, $head );
                return $this->reply( $snapshot, [ $target => $head ], $target );
            } );
        } catch ( InvalidArgumentException|TypeError $error ) { return self::error( 'translation_input_invalid', 400 );
        } catch ( Throwable $error ) { $this->write_failed = $this->transaction_owned; return self::error( 'translation_database_unavailable', 503 ); }
    }

    /**
     * One review-contract intent, inside the same lock, fences and store().
     *
     * The transport decides who may act; this method owns the text, the state,
     * the person rule and the version history.
     *
     * @param array<string,mixed> $args `source_hash`, `revision`, `passages`, `as`, `note`, `worker`, `check`, `doubts`, `version`, `replace_person_version`, `may_accept`.
     * @return array{result:string,working_revision:int,active_revision:int,state:array<string,mixed>}|WP_Error
     */
    public function review_write( string $intent, int $id, string $language, array $args, int $actor ): array|WP_Error {
        if ( $actor <= 0 || $actor !== (int) get_current_user_id() ) return self::review_error( 'review_forbidden', 403 );
        $status = IARF_Activity_Translation_Schema::status( $this->db );
        if ( empty( $status['ready'] ) ) return self::review_error( 'review_unavailable', 503 );
        if ( ! in_array( $intent, [ 'save', 'mark_reviewed', 'submit', 'publish', 'check', 'accept', 'return', 'withdraw', 'discard', 'restore' ], true ) ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'intent' ] ] );
        $target = IARF_Translation_Contract_V1::normalize_language( $language );
        if ( '' === $target || IARF_Translation_Language_Policy::source_language() === $target || is_wp_error( IARF_Translation_Language_Policy::target( $target ) ) ) return self::review_error( 'review_language_unknown', 400 );
        $source_hash = $args['source_hash'] ?? null;
        if ( ! is_string( $source_hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $source_hash ) ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'source_hash' ] ] );
        if ( 'check' === $intent ) {
            if ( ! is_int( $args['version'] ?? null ) || $args['version'] < 1 ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'version' ] ] );
        } elseif ( ! is_int( $args['revision'] ?? null ) || $args['revision'] < 0 ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'revision' ] ] );
        $person = IARF_Translation_Record::is_person();
        return $this->guard( [ $id ], function () use ( $intent, $id, $target, $args, $actor, $person, $source_hash ) {
            $snapshot = $this->source->snapshot( $id, IARF_Translation_Language_Policy::source_language(), 0, true, true === ( $args['for_run'] ?? false ) );
            if ( is_wp_error( $snapshot ) ) return self::review_source_error( $snapshot );
            if ( ! hash_equals( (string) $snapshot['source_hash'], $source_hash ) ) return self::review_error( 'review_source_changed', 409 );
            $heads = $this->heads( [ $id ], $target, true );
            $head = $heads[$id][$target] ?? [ 'working_revision' => 0, 'active_revision' => 0, 'state' => [ 'working' => null, 'active' => null, 'receipts' => [] ] ];
            $state = $head['state'];
            $revision = (int) $head['working_revision'] + (int) $head['active_revision'];
            $working = is_array( $state['working'] ?? null ) ? $state['working'] : null;
            $live = is_array( $state['active'] ?? null ) ? $state['active'] : null;
            if ( 'check' === $intent ) {
                if ( null === $live || (int) ( $live['version_id'] ?? 0 ) !== (int) $args['version'] ) return self::review_error( 'review_conflict', 409 );
            } elseif ( $revision !== (int) $args['revision'] ) return self::review_error( 'review_conflict', 409 );

            $english = self::english( $snapshot );
            $hashes = IARF_Translation_Record::unit_hashes( 'activity', $english );
            $digest = self::digest( $snapshot );
            // A slot stamps only the passages it carries text for: a body-only slot
            // (empty title) keeps the title out of its hashes and digest, so the
            // post stays selectable for its missing title instead of reading as
            // covered (and only `unchecked`) after a title unit fails.
            $stamp = static function ( array $texts ) use ( $hashes, $english ): array {
                $covered = $hashes;
                if ( '' === (string) ( $texts['title'] ?? '' ) ) unset( $covered['title'] );
                return [ $covered, IARF_Translation_Record::activity_digest( (string) $english['body'], isset( $covered['title'] ) ? (string) $english['title'] : '' ) ];
            };
            $sent = is_array( $args['passages'] ?? null ) ? array_values( $args['passages'] ) : [];
            $replace = true === ( $args['replace_person_version'] ?? false );
            $may_accept = true === ( $args['may_accept'] ?? false );
            $submitted = 'in_review' === ( $working['status'] ?? '' );
            $note = is_string( $args['note'] ?? null ) ? (string) $args['note'] : '';
            $result = 'saved';

            /** Lay the sent passages over the right text and validate both passages. A missing title is a body-only text (decision 6), never a refusal. */
            $lay = function ( string $purpose ) use ( $english, $sent, $working, $live, $snapshot ): array|WP_Error {
                $placed = IARF_Translation_Record::place( 'activity', $english, $sent );
                if ( [] !== $placed['refused'] ) return self::review_passages_error( $placed['refused'] );
                $texts = array_merge( IARF_Translation_Record::base( 'activity', $working ?? [], $live, $english, $purpose ), $placed['placed'] );
                $refused = [];
                $body = (string) ( $texts['body'] ?? '' );
                $valid = IARF_Activity_Translation_Content::validate( (string) $snapshot['source_html'], $body );
                if ( is_wp_error( $valid ) ) $refused[] = [ 'key' => 'body', 'reason' => self::review_reason( $valid->get_error_code() ), 'text' => $body, 'placed' => 'body' ];
                $title = (string) ( $texts['title'] ?? '' );
                if ( isset( $english['title'] ) && '' !== $title ) {
                    $reason = self::title_reason( $english['title'], $title );
                    if ( null !== $reason ) $refused[] = [ 'key' => 'title', 'reason' => $reason, 'text' => $title, 'placed' => 'title' ];
                }
                if ( [] !== $refused ) return self::review_passages_error( $refused );
                return [ 'title' => $title, 'body' => (string) $valid ];
            };
            /** Rule 1 on the result: a model's write may not replace a person's live passage. */
            $guard_live = function ( array $texts ) use ( $live, $replace, $person, $id, $target, $snapshot ): array|WP_Error {
                if ( $person || $replace || null === $live ) return $texts;
                $live_texts = IARF_Translation_Record::texts( 'activity', $live );
                $refused = [];
                foreach ( $this->live_person_passages( $id, $target, $snapshot ) as $key ) {
                    if ( (string) ( $texts[ $key ] ?? '' ) !== (string) ( $live_texts[ $key ] ?? '' ) ) $refused[] = [ 'key' => $key, 'reason' => 'person_passage', 'text' => $texts[ $key ] ?? null, 'placed' => $key ];
                }
                return [] === $refused ? $texts : self::review_person_error( $refused );
            };
            /** A fresh working text written by this request. */
            $work = function ( array $texts, string $working_status, ?array $handed = null ) use ( $working, $snapshot, $stamp, $actor, $person ): array {
                [ $slot_hashes, $slot_digest ] = $stamp( $texts );
                $slot = array_merge( $working ?? [], [
                    'html' => (string) $texts['body'], 'title' => (string) ( $texts['title'] ?? '' ), 'status' => $working_status, 'source_language' => IARF_Translation_Language_Policy::source_language(), 'source_hash' => (string) $snapshot['source_hash'],
                    'binding_hash' => (string) $snapshot['binding_hash'], 'context_hash' => (string) $snapshot['context_hash'],
                    'actor_id' => $actor, 'provenance' => [ 'actor_id' => $actor ], 'unit_hashes' => $slot_hashes, 'source_digest' => $slot_digest,
                    'written_as' => $person ? 'person' : 'model', 'written_by' => $person ? $actor : null,
                ] );
                if ( null !== $handed ) $slot['handed_in'] = $handed;
                return $slot;
            };
            /** The live slot a publication or acceptance records. */
            $publish = function ( array $texts, string $mode, string $policy, ?array $base ) use ( $live, $snapshot, $stamp, $actor, $person, $args, $working ): array {
                [ $slot_hashes, $slot_digest ] = $stamp( $texts );
                $slot = array_merge( $base ?? $live ?? [], [
                    'html' => (string) $texts['body'], 'title' => (string) ( $texts['title'] ?? '' ), 'status' => 'approved', 'source_language' => IARF_Translation_Language_Policy::source_language(), 'source_hash' => (string) $snapshot['source_hash'],
                    'binding_hash' => (string) $snapshot['binding_hash'], 'context_hash' => (string) $snapshot['context_hash'],
                    'actor_id' => $actor, 'provenance' => [ 'actor_id' => $actor ], 'unit_hashes' => $slot_hashes, 'source_digest' => $slot_digest,
                    'activation_policy' => $policy, 'mode' => 'review' === $mode ? 'review' : 'model',
                    'written_by' => 'review' === $mode ? ( 'person' === ( $working['written_as'] ?? '' ) ? ( $working['written_by'] ?? null ) : null ) : null,
                    'accepted_by' => 'review' === $mode ? $actor : null,
                    'accepted_via' => 'review' === $mode ? ( $person ? 'person' : 'agent' ) : null,
                    'accepted_at' => 'review' === $mode ? gmdate( 'Y-m-d H:i:s' ) : null,
                ] );
                // A publication records its own second-model facts or none, never the previous live text's.
                unset( $slot['worker'], $slot['machine_check'] );
                if ( 'model' === $mode && is_string( $args['worker'] ?? null ) && '' !== $args['worker'] ) $slot['worker'] = $args['worker'];
                if ( 'model' === $mode && is_array( $args['check'] ?? null ) ) $slot['machine_check'] = self::review_check( $args['check'], $actor, $args['worker'] ?? null );
                return $slot;
            };

            switch ( $intent ) {
                case 'save':
                    if ( $submitted && ! $may_accept ) return self::review_error( 'review_state_invalid', 409 );
                    $texts = $lay( 'save' );
                    if ( is_wp_error( $texts ) ) return $texts;
                    if ( is_array( $working ) && IARF_Translation_Record::working_is_person( $working ) && ! $person && ! $replace ) {
                        $changed = [];
                        $working_texts = IARF_Translation_Record::texts( 'activity', $working );
                        foreach ( [ 'title', 'body' ] as $passage_key ) if ( (string) ( $working_texts[$passage_key] ?? '' ) !== $texts[$passage_key] ) $changed[] = [ 'key' => $passage_key, 'reason' => 'person_passage', 'text' => $texts[$passage_key], 'placed' => $passage_key ];
                        if ( [] !== $changed ) return self::review_person_error( $changed );
                    }
                    if ( is_array( $working ) && IARF_Translation_Record::texts( 'activity', $working ) === $texts && ( $working['source_hash'] ?? null ) === $snapshot['source_hash'] && self::binding_matches( $snapshot, $working['binding_hash'] ?? null ) && ( $working['context_hash'] ?? null ) === $snapshot['context_hash'] && ( $working['source_language'] ?? null ) === 'en' ) break;
                    // An acceptor's save changes the texts of a hand-in; its status, writer and hand-in stay.
                    if ( $submitted ) {
                        $state['working'] = array_merge( $working, array_intersect_key( $work( $texts, 'in_review' ), array_flip( [ 'title', 'html', 'source_hash', 'binding_hash', 'context_hash', 'source_language', 'unit_hashes', 'source_digest' ] ) ) );
                        ++$head['working_revision'];
                        break;
                    }
                    $state['working'] = $work( $texts, 'draft' );
                    unset( $state['working']['handed_in'], $state['working']['returned'] );
                    ++$head['working_revision'];
                    break;
                case 'mark_reviewed':
                    if ( null === $live ) return self::review_error( 'review_state_invalid', 409 );
                    if ( IARF_Translation_Record::has_draft( 'activity', [ 'state' => [ 'working' => $working, 'active' => $live ] ] ) ) return self::review_error( 'review_state_invalid', 409 );
                    // A live text whose present English changed cannot be vouched
                    // for, derived per passage as the run service derives it: a
                    // removed passage does not block confirmation, a missing
                    // fingerprint for a present passage does. No fingerprints at
                    // all falls back to the digest, missing fails closed.
                    $live_hashes = IARF_Translation_Record::hash_map( $live['unit_hashes'] ?? null );
                    if ( [] === $live_hashes ) {
                        if ( ! is_string( $live['source_digest'] ?? null ) || ! hash_equals( (string) $live['source_digest'], $digest ) ) return self::review_error( 'review_state_invalid', 409 );
                    } else {
                        if ( ! is_string( $live['source_digest'] ?? null ) ) return self::review_error( 'review_state_invalid', 409 );
                        foreach ( $english as $passage_key => $english_text ) {
                            if ( '' === $english_text ) continue;
                            if ( ! isset( $live_hashes[ $passage_key ] ) || ! hash_equals( (string) $live_hashes[ $passage_key ], IARF_Translation_Record::fingerprint( IARF_Translation_Record::passages( 'activity' )[ $passage_key ]['format'] ?? 'html', $english_text ) ) ) return self::review_error( 'review_state_invalid', 409 );
                        }
                    }
                    if ( 'model' !== ( $live['mode'] ?? '' ) ) return self::review_error( 'review_state_invalid', 409 );
                    $version_id = (int) ( $live['version_id'] ?? 0 );
                    if ( $version_id < 1 ) { $current = IARF_Translation_Record::current_version( $this->db, 'activity', (string) $id, $target ); $version_id = (int) ( $current['id'] ?? 0 ); }
                    if ( $version_id < 1 ) return self::review_error( 'review_unavailable', 503 );
                    // Confirming re-stamps the slot by the passages it carries, so a
                    // removed passage stops reading as changed in the queue digests.
                    // Its text goes too: kept unfingerprinted, it would read as
                    // current against some later title and be served for it.
                    $live_texts = IARF_Translation_Record::texts( 'activity', $live );
                    foreach ( IARF_Translation_Record::passages( 'activity' ) as $passage_key => $definition ) {
                        if ( '' === (string) ( $english[ $passage_key ] ?? '' ) ) {
                            $live_texts[ $passage_key ] = '';
                            $state['active'][ $definition['field'] ] = '';
                        }
                    }
                    [ $stamped_hashes, $stamped_digest ] = $stamp( $live_texts );
                    $state['active']['unit_hashes'] = array_intersect_key( $stamped_hashes, $english );
                    $state['active']['source_digest'] = $stamped_digest;
                    // The person has read the reply in its present thread: the live text now belongs to that context.
                    if ( isset( $snapshot['context_hash'] ) ) $state['active']['context_hash'] = (string) $snapshot['context_hash'];
                    $state['active']['mode'] = 'review';
                    $state['active']['accepted_by'] = $actor;
                    $state['active']['accepted_via'] = $person ? 'person' : 'agent';
                    $state['active']['accepted_at'] = gmdate( 'Y-m-d H:i:s' );
                    IARF_Translation_Record::annotate_version( $this->db, $version_id, [ 'by' => $actor, 'at' => gmdate( 'Y-m-d H:i:s' ), 'via' => $person ? 'person' : 'agent' ], null );
                    ++$head['working_revision'];
                    $result = 'confirmed';
                    break;
                case 'submit':
                    if ( $submitted ) return self::review_error( 'review_state_invalid', 409 );
                    $texts = $lay( 'save' );
                    if ( is_wp_error( $texts ) ) return $texts;
                    if ( null !== $live && IARF_Translation_Record::texts( 'activity', $live ) === $texts && [] === $sent && null !== $working && IARF_Translation_Record::texts( 'activity', $working ) === $texts ) return self::review_error( 'review_state_invalid', 409 );
                    $state['working'] = $work( $texts, 'in_review', [ 'by' => $actor, 'via' => $person ? 'person' : 'agent', 'worker' => is_string( $args['worker'] ?? null ) && '' !== $args['worker'] ? $args['worker'] : null, 'at' => gmdate( 'Y-m-d H:i:s' ), 'note' => $note ] );
                    unset( $state['working']['returned'] );
                    ++$head['working_revision'];
                    $result = 'handed_in';
                    break;
                case 'publish':
                    $as = (string) ( $args['as'] ?? 'model' );
                    if ( 'person' === $as ) {
                        if ( $submitted && (int) ( $working['handed_in']['by'] ?? 0 ) !== $actor ) return self::review_error( 'review_state_invalid', 409 );
                        if ( null === $working && [] === $sent ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'passages' ] ] );
                        $texts = $lay( 'save' );
                        if ( is_wp_error( $texts ) ) return $texts;
                        $texts = $guard_live( $texts );
                        if ( is_wp_error( $texts ) ) return $texts;
                        $state['active'] = $publish( $texts, 'review', 'human_approved', $working ?? $live );
                    } else {
                        $texts = $lay( 'publish_model' );
                        if ( is_wp_error( $texts ) ) return $texts;
                        if ( null !== $live && IARF_Translation_Record::texts( 'activity', $live ) === $texts ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'passages' ] ] );
                        $texts = $guard_live( $texts );
                        if ( is_wp_error( $texts ) ) return $texts;
                        $state['active'] = $publish( $texts, 'model', 'model_direct', $live );
                    }
                    ++$head['active_revision'];
                    $result = 'published';
                    break;
                case 'check':
                    // Runs record a check once, on a version a model published; the review route may re-check.
                    if ( true === ( $args['run_guard_check'] ?? false ) ) {
                        $version_row = IARF_Translation_Record::version( $this->db, 'activity', (string) $id, $target, (int) $args['version'] );
                        $already = ( is_array( $version_row ) && ! empty( $version_row['machine_check'] ?? null ) ) || ! empty( $live['machine_check'] ?? null );
                        $mode = is_array( $version_row ) && isset( $version_row['mode'] ) ? (string) $version_row['mode'] : (string) ( $live['mode'] ?? '' );
                        if ( $already || 'model' !== $mode ) return self::review_error( 'review_state_invalid', 409 );
                    }
                    $doubts = [];
                    foreach ( (array) ( $args['doubts'] ?? [] ) as $key ) if ( is_string( $key ) && isset( $hashes[ $key ] ) && ! in_array( $key, $doubts, true ) && count( $doubts ) < 200 ) $doubts[] = $key;
                    IARF_Translation_Record::annotate_version( $this->db, (int) $args['version'], null, [ 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'by' => $actor, 'worker' => is_string( $args['worker'] ?? null ) ? $args['worker'] : null, 'note' => $note, 'doubts' => $doubts ] );
                    $result = 'checked';
                    break;
                case 'withdraw':
                    if ( null === $live ) return self::review_error( 'review_state_invalid', 409 );
                    if ( ! $person && ! $replace ) {
                        $protected = $this->live_person_passages( $id, $target, $snapshot );
                        if ( [] !== $protected ) return self::review_person_error( array_map( static fn( $key ) => [ 'key' => $key, 'reason' => 'person_passage', 'text' => null, 'placed' => $key ], $protected ) );
                    }
                    $state['active'] = null;
                    ++$head['active_revision'];
                    $result = 'withdrawn';
                    break;
                case 'discard':
                    if ( null === $working ) return self::review_error( 'review_state_invalid', 409 );
                    if ( $submitted && ! $may_accept ) return self::review_error( 'review_state_invalid', 409 );
                    if ( ! $person && 'model' !== ( $working['written_as'] ?? '' ) ) return self::review_error( 'review_forbidden', 403 );
                    $state['working'] = null;
                    ++$head['working_revision'];
                    $result = 'discarded';
                    break;
                case 'accept':
                    if ( ! $submitted ) return self::review_error( 'review_state_invalid', 409 );
                    $texts = $lay( 'save' );
                    if ( is_wp_error( $texts ) ) return $texts;
                    $writer = (int) ( $working['handed_in']['by'] ?? 0 );
                    $state['active'] = $publish( $texts, 'review', 'human_approved', $working );
                    $state['active']['written_by'] = $writer > 0 ? $writer : ( 'person' === ( $working['written_as'] ?? '' ) ? ( $working['written_by'] ?? null ) : null );
                    ++$head['active_revision'];
                    ++$head['working_revision'];
                    $result = 'accepted';
                    break;
                case 'return':
                    if ( ! $submitted ) return self::review_error( 'review_state_invalid', 409 );
                    if ( '' === trim( $note ) ) return self::review_error( 'review_invalid_request', 400, [ 'fields' => [ 'note' ] ] );
                    $state['working']['status'] = 'draft';
                    unset( $state['working']['handed_in'] );
                    $state['working']['returned'] = [ 'by' => $actor, 'via' => $person ? 'person' : 'agent', 'at' => gmdate( 'Y-m-d H:i:s' ), 'note' => $note ];
                    ++$head['working_revision'];
                    $result = 'returned';
                    break;
                case 'restore':
                    $version = IARF_Translation_Record::version( $this->db, 'activity', (string) $id, $target, (int) ( $args['version'] ?? 0 ) );
                    if ( null === $version ) return self::review_error( 'review_not_found', 404 );
                    $restored = IARF_Translation_Record::carry( 'activity', $english, IARF_Translation_Record::texts( 'activity', $version ), IARF_Translation_Record::hash_map( $version['unit_hashes'] ?? null ) );
                    if ( ! isset( $restored['body'] ) ) return self::review_passages_error( [ [ 'key' => 'body', 'reason' => 'unknown_passage', 'text' => null, 'placed' => null ] ] );
                    $valid = IARF_Activity_Translation_Content::validate( (string) $snapshot['source_html'], (string) $restored['body'] );
                    if ( is_wp_error( $valid ) ) return self::review_passages_error( [ [ 'key' => 'body', 'reason' => self::review_reason( $valid->get_error_code() ), 'text' => (string) $restored['body'], 'placed' => 'body' ] ] );
                    $restored_title = (string) ( $restored['title'] ?? '' );
                    if ( '' !== $restored_title && isset( $english['title'] ) && null !== self::title_reason( $english['title'], $restored_title ) ) return self::review_passages_error( [ [ 'key' => 'title', 'reason' => self::title_reason( $english['title'], $restored_title ), 'text' => $restored_title, 'placed' => 'title' ] ] );
                    $state['working'] = $work( [ 'title' => $restored_title, 'body' => $valid ], 'draft' );
                    unset( $state['working']['handed_in'], $state['working']['returned'] );
                    ++$head['working_revision'];
                    $result = 'restored';
                    break;
            }

            $at = gmdate( 'Y-m-d H:i:s' );
            // A publication or an acceptance ends the working text it was made from. A model's publication
            // leaves a person's working text as it is, since the model did not publish it.
            if ( 'accept' === $intent || ( 'publish' === $intent && ( 'person' === ( $args['as'] ?? 'model' ) || 'model' === ( $state['working']['written_as'] ?? null ) ) ) ) $state['working'] = null;
            if ( in_array( $intent, [ 'publish', 'accept' ], true ) ) {
                IARF_Translation_Record::close_live_version( $this->db, 'activity', (string) $id, $target, $at );
                if ( is_array( $state['active'] ?? null ) ) $state['active']['version_id'] = IARF_Translation_Record::insert_version( $this->db, 'activity', (string) $id, $target, $state['active'], $actor, $at );
            } elseif ( 'withdraw' === $intent ) {
                IARF_Translation_Record::close_live_version( $this->db, 'activity', (string) $id, $target, $at );
            }
            $head['state'] = $state;
            $this->store( $id, $target, $head );
            return [ 'result' => $result, 'working_revision' => $head['working_revision'], 'active_revision' => $head['active_revision'], 'state' => $head['state'] ];
        } );
    }

    /**
     * The contract's machine check for a publication that is itself a second model's pass.
     *
     * @param array<string,mixed> $check  `note`, `doubts`.
     * @param int                 $actor  The caller.
     * @param mixed               $worker The model's label.
     * @return array<string,mixed>
     */
    private static function review_check( array $check, int $actor, $worker ): array {
        $doubts = [];
        foreach ( (array) ( $check['doubts'] ?? [] ) as $key ) if ( is_string( $key ) && ! in_array( $key, $doubts, true ) && count( $doubts ) < 200 ) $doubts[] = $key;
        return [ 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'by' => $actor, 'worker' => is_string( $worker ) && '' !== $worker ? $worker : null, 'note' => is_string( $check['note'] ?? null ) ? $check['note'] : '', 'doubts' => $doubts ];
    }

    /** A content refusal's reason in the contract's vocabulary. */
    private static function review_reason( string $code ): string {
        $map = [ 'translation_content_empty' => 'empty', 'translation_content_limit' => 'too_long', 'translation_content_unavailable' => 'invalid_text', 'translation_structure_changed' => 'markup_changed', 'translation_markup_invalid' => 'markup_changed', 'translation_markup_unsafe' => 'markup_changed' ];
        return $map[ $code ] ?? 'markup_changed';
    }

    /** The English passages of one snapshot: the body, plus the topic title on a root post. */
    private static function english( array $snapshot ): array {
        $english = [ 'body' => (string) ( $snapshot['source_html'] ?? '' ) ];
        if ( isset( $snapshot['title'] ) && is_string( $snapshot['title'] ) && '' !== $snapshot['title'] ) $english = [ 'title' => $snapshot['title'] ] + $english;
        return $english;
    }

    /** The source digest of one snapshot, over its body and any title. */
    private static function digest( array $snapshot ): string {
        return IARF_Translation_Record::activity_digest( (string) ( $snapshot['source_html'] ?? '' ), (string) ( $snapshot['title'] ?? '' ) );
    }

    /**
     * Whether a stored binding hash still binds this snapshot.
     *
     * Pre-TR-51 slots carry a hash over the whole binding, topic identity
     * included; the current hash excludes it. Both name the same binding while
     * the title is unchanged, so an older slot is not staled by the change of
     * formula alone. A title edit moves neither: the new hash ignores the
     * identity, and the old one disagrees only for that moved slot.
     */
    private static function binding_matches( array $snapshot, $stored ): bool {
        if ( ! is_string( $stored ) || ! is_string( $snapshot['binding_hash'] ?? null ) ) return false;
        if ( hash_equals( $snapshot['binding_hash'], $stored ) ) return true;
        return is_array( $snapshot['binding'] ?? null ) && hash_equals( IARF_Translation_Contract_V1::fingerprint( $snapshot['binding'] ), $stored );
    }

    /**
     * The review reason a topic title text fails the contract's plain rules at
     * the stored-title limit, or null. Unchanged English (the fill of a missing
     * passage) keeping a source markup, entity or control fault is no new fault.
     */
    private static function title_reason( string $english_title, string $text ): ?string {
        // Each fault category is excused independently, as result_problem's
        // source_faults does: a category the English has is passed over and
        // the next one is still checked. Unchanged English is the fill.
        if ( $text !== $english_title ) {
            $map = [ 'control' => 'invalid_text', 'markup' => 'not_plain', 'entity' => 'not_plain' ];
            foreach ( array_keys( $map ) as $category ) {
                if ( self::fault_present( $category, $text ) && ! self::fault_present( $category, $english_title ) ) return $map[ $category ];
            }
            if ( '' === preg_replace( '/[\p{Z}\t\r\n\p{Cf}\p{M}]/u', '', $text ) ) return 'empty';
        }
        // Length is counted on its own and never excused by a fault category:
        // only the English verbatim (the fill) may exceed the cap.
        $count = preg_match_all( '/./us', $text );
        if ( ( false === $count || $count > 200 ) && $text !== $english_title ) return 'too_long';
        return null;
    }

    /** Whether a text carries the given plain-format fault, by the contract's own patterns. */
    private static function fault_present( string $problem, string $english ): bool {
        $utf8 = 1 === preg_match( '//u', $english );
        return match ( $problem ) {
            'control' => ! $utf8 || 1 === preg_match( '/\r(?!\n)/', $english ) || 1 === preg_match( '/(?![\t\n\r])[\p{Cc}]/u', $english ) || 1 === preg_match( '/[\x{2028}\x{2029}\x{202A}-\x{202E}]/u', $english ) || 1 === preg_match( '/[\r\n]/', $english ),
            'markup' => 1 === preg_match( '/<(?:[A-Za-z][^<>]*>|\/[A-Za-z]|!--|![A-Za-z]|\?)/', $english ),
            'entity' => 1 === preg_match( '/&(?:[A-Za-z][A-Za-z0-9]{1,31}|#[0-9]{1,7}|#[Xx][0-9A-Fa-f]{1,6});/', $english ),
            default => false,
        };
    }

    /** A refusal listing the passages that could not be accepted. */
    private static function review_passages_error( array $refused ): WP_Error {
        return self::review_error( 'review_passages_invalid', 422, [ 'passages' => array_values( $refused ) ] );
    }

    /** A refusal because a model's write would replace a person's text (README 3.7, rule 1). */
    private static function review_person_error( array $passages ): WP_Error {
        return self::review_error( 'review_person_version_present', 409, [ 'passages' => array_values( $passages ) ] );
    }

    /** A source refusal in the contract's vocabulary. */
    private static function review_source_error( WP_Error $error ): WP_Error {
        $status = (int) ( $error->get_error_data()['status'] ?? 503 );
        if ( $status >= 500 ) return self::review_error( 'review_unavailable', 503 );
        if ( 404 === $status ) return self::review_error( 'review_not_found', 404 );
        return self::review_error( 'review_state_invalid', 409 );
    }

    private static function review_error( string $code, int $status, array $data = [] ): WP_Error {
        return new WP_Error( $code, 'Translation review operation was refused.', array_merge( [ 'status' => $status ], $data ) );
    }

    /**
     * The ids among these whose source an anonymous visitor may read, by the source's rule
     * that the review routes use too (IARF_Activity_Translation_Source::publicly_readable).
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public function publicly_readable( array $ids ): array {
        try {
            return array_map( 'intval', array_keys( $this->source->publicly_readable( $ids ) ) );
        } catch ( Throwable $error ) {
            return [];
        }
    }

    public function resolve_for_view( array $ids, string $language, int $actor ): array|WP_Error {
        $status = IARF_Activity_Translation_Schema::status( $this->db );
        if ( ! $status['ready'] || ! $status['enabled'] ) return [];
        try {
            $language = IARF_Translation_Contract_V1::normalize_language( $language );
            // Source language is stored per active snapshot. Fetch targets once,
            // then native snapshots once for the IDs that have an active target;
            // HTML authority is language-independent. An ID without one carries
            // no target text, so it needs no source snapshot or native view check.
            $heads = $this->heads( $ids, $language, false );
            $served = array_values( array_filter( $ids, static fn( $id ) => is_array( $heads[$id][$language]['state']['active'] ?? null ) ) );
            return IARF_Activity_Translation_Content::with_analysis_cache( function () use ( $ids, $language, $actor, $heads, $served ) {
                $collected = $served ? $this->source->snapshots_with_errors( $served, IARF_Translation_Language_Policy::source_language(), $actor ) : [ 'units' => [], 'errors' => [] ];
                if ( is_wp_error( $collected ) ) return $collected;
                foreach ( $collected['errors'] as $error ) {
                    if ( ! is_array( $error ) || ! is_int( $error['status'] ?? null ) || $error['status'] >= 500 ) return self::error( 'translation_source_unavailable', 503 );
                }
                $result = [];
                foreach ( $ids as $id ) {
                    $head = $heads[$id][$language] ?? null;
                    $active = $head['state']['active'] ?? null;
                    $entry = [ 'status' => 'unavailable', 'language' => $language, 'source_language' => $active['source_language'] ?? IARF_Translation_Language_Policy::source_language(), 'active_revision' => $head['active_revision'] ?? 0, 'reason' => 'no_active_translation' ];
                    if ( ! is_array( $active ) ) {
                        $result[$id] = $entry;
                        continue;
                    }
                    $source = $collected['units'][$id] ?? null;
                    if ( isset( $collected['errors'][$id] ) || ! is_array( $source ) ) {
                        $entry['reason'] = 'source_unavailable';
                        $result[$id] = $entry;
                        continue;
                    }
                    $entry['status'] = 'active'; $entry['reason'] = 'current';
                    // Only the reply's own text stales its published translation. A root or parent that moved alone keeps it served; a person's Looks right renews the context.
                    if ( ( $active['source_hash'] ?? null ) !== $source['source_hash'] ) { $entry['status'] = 'stale'; $entry['reason'] = 'source_hash_changed'; }
                    if ( 'active' === $entry['status'] && ! self::binding_matches( $source, $active['binding_hash'] ?? null ) ) { $entry['status'] = 'stale'; $entry['reason'] = 'binding_hash_changed'; }
                    if ( 'active' === $entry['status'] ) {
                        $html = IARF_Activity_Translation_Content::validate( $source['source_html'], $active['html'] ?? '' );
                        if ( is_wp_error( $html ) ) { $entry['status'] = 'unavailable'; $entry['reason'] = 'invalid_active_content'; }
                        else {
                            $entry['html'] = $html;
                            // The title is served only from this active slot, only while
                            // its fingerprint still matches the stored English title.
                            // No title, no title language: the reader falls back to the
                            // stored title with no lang of its own.
                            $english_title = (string) ( $source['title'] ?? '' );
                            $active_title = (string) ( $active['title'] ?? '' );
                            $active_hashes = IARF_Translation_Record::hash_map( $active['unit_hashes'] ?? null );
                            if ( '' !== $english_title && '' !== $active_title && isset( $active_hashes['title'] ) && hash_equals( (string) $active_hashes['title'], IARF_Translation_Record::fingerprint( 'plain', $english_title ) ) && null === self::title_reason( $english_title, $active_title ) ) $entry['title'] = $active_title;
                        }
                    }
                    $result[$id] = $entry;
                }
                return $result;
            } );
        } catch ( InvalidArgumentException|TypeError $error ) { return self::error( 'translation_input_invalid', 400 );
        } catch ( Throwable $error ) { return self::error( 'translation_database_unavailable', 503 ); }
    }

    /** Whether the request deliberately replaces a person's version. */
    private function replacement( array $args ): bool {
        return true === ( $args['replace_person_version'] ?? false );
    }

    /** Live version rows for many activities in chunked queries, for translation runs. */
    public function run_live_versions( array $ids, string $target ): array {
        return $this->run_versions( array_map( 'strval', $ids ), $target, false );
    }

    /** Newest person version rows for many activities in chunked queries, for translation runs. */
    public function run_person_versions( array $ids, string $target ): array {
        return $this->run_versions( array_map( 'strval', $ids ), $target, true );
    }

    /** @param list<string> $keys @return array<string,array<string,mixed>> */
    private function run_versions( array $keys, string $target, bool $person ): array {
        $out = [];
        foreach ( array_chunk( $keys, 100 ) as $chunk ) {
            $slots = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
            $sql = "SELECT * FROM %i WHERE source_kind='activity' AND target_language=%s AND source_key IN ($slots)" . ( $person ? ' AND ( written_by IS NOT NULL OR accepted_by IS NOT NULL )' : ' AND replaced_at IS NULL' ) . ' ORDER BY id ASC';
            $rows = $this->db->get_results( $this->prepared( $sql, array_merge( [ IARF_Translation_Record::versions_table( $this->db ), $target ], $chunk ) ), ARRAY_A );
            if ( ! is_array( $rows ) ) throw new RuntimeException();
            foreach ( $rows as $row ) if ( is_array( $row ) ) $out[ (string) $row['source_key'] ] = $row;
        }
        return $out;
    }

    /** Passage keys of the activity's live text that are still a person's. */
    private function live_person_passages( int $id, string $target, array $snapshot ): array {
        $heads = $this->heads( [ $id ], $target, true );
        $live = $heads[$id][$target]['state']['active'] ?? null;
        if ( ! is_array( $live ) ) return [];
        return IARF_Translation_Record::person_passages( $this->db, 'activity', (string) $id, $target, IARF_Translation_Record::texts( 'activity', $live ), IARF_Translation_Record::unit_hashes( 'activity', self::english( $snapshot ) ) );
    }

    private static function person_error( array $passages ): WP_Error {
        return new WP_Error( 'translation_person_version_present', 'A person\'s translation is present.', [ 'status' => 409, 'passages' => array_values( $passages ) ] );
    }

    private function provenance( array $args, int $actor ): array {
        $provenance = [ 'actor_id' => $actor ];
        foreach ( [ 'run_id', 'batch_id' ] as $key ) {
            $value = $args[$key] ?? ( $args['provenance'][$key] ?? null );
            if ( is_string( $value ) && preg_match( '/^[a-f0-9-]{36}$/D', $value ) ) $provenance[$key] = $value;
        }
        return $provenance;
    }

    private function reply( array $snapshot, array $heads, string $target ): array {
        $translations = [];
        foreach ( $heads as $language => $head ) $translations[$language] = [ 'working_revision' => $head['working_revision'], 'active_revision' => $head['active_revision'], 'active_working_revision' => $head['state']['active_working_revision'] ?? 0, 'working' => $head['state']['working'] ?? null, 'active' => $head['state']['active'] ?? null ];
        return array_merge( $snapshot, [ 'target_language' => $target, 'working_revision' => $heads[$target]['working_revision'] ?? 0, 'active_revision' => $heads[$target]['active_revision'] ?? 0, 'translations' => $translations ] );
    }

    private function transactional_storage(): bool {
        try {
            $tables = array_merge( $this->source->transactional_tables(), array_values( IARF_Activity_Translation_Schema::tables( $this->db ) ) );
            $slots = implode( ',', array_fill( 0, count( $tables ), '%s' ) );
            $sql = $this->prepared( "SELECT TABLE_NAME AS table_name,ENGINE AS table_engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($slots)", $tables );
            $rows = $this->db->get_results( $sql, ARRAY_A );
            if ( ! is_array( $rows ) || ! $this->clean( $this->db->last_error ?? null ) || count( $rows ) !== count( $tables ) ) return false;
            $found = [];
            foreach ( $rows as $row ) {
                if ( ! is_array( $row ) || ! in_array( $row['table_name'] ?? null, $tables, true ) || 'InnoDB' !== ( $row['table_engine'] ?? null ) || isset( $found[$row['table_name']] ) ) return false;
                $found[$row['table_name']] = true;
            }
            return true;
        } catch ( Throwable $error ) { return false; }
    }

    private function heads( array $ids, ?string $language, bool $locked ): array {
        if ( ! $ids || count( $ids ) > 100 ) throw new InvalidArgumentException();
        foreach ( $ids as $id ) if ( ! is_int( $id ) || $id <= 0 ) throw new InvalidArgumentException();
        sort( $ids, SORT_NUMERIC );
        $table = IARF_Activity_Translation_Schema::tables( $this->db )['translations'];
        $slots = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $format = "SELECT activity_id,target_language,working_revision,active_revision,state_json FROM %i WHERE activity_id IN ($slots)";
        $params = array_merge( [ $table ], $ids );
        if ( null !== $language ) { $format .= ' AND target_language=%s'; $params[] = $language; }
        $format .= ' ORDER BY activity_id,target_language' . ( $locked ? ' FOR UPDATE' : '' );
        $sql = $this->prepared( $format, $params );
        $rows = $this->db->get_results( $sql, ARRAY_A );
        if ( ! is_array( $rows ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
        $heads = [];
        foreach ( $rows as $row ) {
            $state = json_decode( $row['state_json'], true, 64, JSON_THROW_ON_ERROR );
            if ( ! is_array( $state ) || ! array_key_exists( 'working', $state ) || ! array_key_exists( 'active', $state ) || ! is_array( $state['receipts'] ?? null ) ) throw new RuntimeException();
            $heads[(int) $row['activity_id']][(string) $row['target_language']] = [ 'working_revision' => (int) $row['working_revision'], 'active_revision' => (int) $row['active_revision'], 'state' => $state ];
        }
        return $heads;
    }

    private function store( int $id, string $language, array $head ): void {
        $table = IARF_Activity_Translation_Schema::tables( $this->db )['translations'];
        $state = IARF_Translation_Contract_V1::canonical_json( $head['state'] );
        $columns = IARF_Translation_Record::columns( 'activity', $head );
        $names = array_keys( $columns );
        $values = [];
        $args = [ $table, $id, $language, $head['working_revision'], $head['active_revision'], $state, gmdate( 'Y-m-d H:i:s' ) ];
        foreach ( $columns as $name => $value ) {
            if ( null === $value ) { $values[] = 'NULL'; continue; }
            $values[] = in_array( $name, [ 'has_draft', 'live_version_id' ], true ) ? '%d' : '%s';
            $args[] = $value;
        }
        $updates = [];
        foreach ( [ 'working_revision', 'active_revision', 'state_json', 'updated_at' ] as $name ) $updates[] = $name . '=VALUES(' . $name . ')';
        foreach ( $names as $name ) $updates[] = $name . '=VALUES(' . $name . ')';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed developer-owned column list; every value is a placeholder.
        $sql = $this->prepared( 'INSERT INTO %i (activity_id,target_language,working_revision,active_revision,state_json,updated_at,' . implode( ',', $names ) . ') VALUES (%d,%s,%d,%d,%s,%s,' . implode( ',', $values ) . ') ON DUPLICATE KEY UPDATE ' . implode( ',', $updates ), $args );
        $result = $this->db->query( $sql );
        if ( ! is_int( $result ) || $result < 0 || ! $this->clean( $this->db->last_error ?? null ) ) { $this->write_failed = true; throw new RuntimeException(); }
        $after = $this->heads( [ $id ], $language, true );
        if ( ! isset( $after[$id][$language] ) || IARF_Translation_Contract_V1::canonical_json( $after[$id][$language] ) !== IARF_Translation_Contract_V1::canonical_json( $head ) ) { $this->write_failed = true; throw new RuntimeException(); }
    }

    private static function reconcile(): WP_Error {
        return new WP_Error( 'translation_reconciliation_required', 'Translation transaction requires reconciliation.', [ 'status' => 503, 'reconciliation_required' => true, 'retryable' => false ] );
    }

    private function has_failed_write(): bool { return $this->write_failed; }

    /** @phpstan-impure Clears diagnostics before preparing a checked statement. */
    private function prepared( string $format, array $params ): string {
        $this->db->last_error = '';
        $sql = $this->db->prepare( $format, ...$params );
        if ( ! is_string( $sql ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
        return $sql;
    }

    private function clean( $diagnostic ): bool {
        return is_string( $diagnostic ) && '' === $diagnostic;
    }

    private static function error( string $code, int $status ): WP_Error {
        return new WP_Error( $code, 'Translation operation could not be completed.', [ 'status' => $status, 'retryable' => false ] );
    }
}
