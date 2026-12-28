<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Every call the Network makes to a provider, and the one place its answers
 * are checked against the contract.
 *
 * Each method checks its own arguments first, so the Network never sends a
 * malformed call, then calls the provider inside a try, then checks the
 * whole answer: every key, every type, the ref and scope id patterns and the
 * limits the contract states. A WP_Error, a thrown exception or an answer of
 * the wrong shape all come back as provider_unavailable, with one line in
 * the log naming the provider and the first fault. Answers come back in the
 * contract's shapes, ids as strings, keys in a fixed order.
 *
 * Nothing here may run inside a database transaction: the provider opens its
 * own on the same connection, and a second START TRANSACTION would commit
 * ours. Callers: the reconcile, Admin > Contacts (scopes, search, records for
 * an include), a record's read (labels and record_url only), and stewards and
 * site administrators sharing, linking, proposing and writing through (the
 * writes, with the group's reconcile lock held).
 *
 * The writes pass a refusal through only when the contract names it for that
 * method (contract 3d, section 6), with its data checked; any other error is
 * provider_unavailable, as for the reads.
 */
final class IARF_Group_Contacts_Provider_Calls {
    public const RECORDS_CHUNK = 100;
    public const SEARCH_LIMIT = 20;
    private const KINDS = [ 'person', 'organisation' ];
    private const ROLES = [ 'site_admin', 'steward', 'system' ];
    private const FIELD_KEYS = [ 'display_name', 'emails', 'phones', 'website', 'web_profiles', 'country', 'languages', 'verified_month', 'organisation', 'parent' ];

    /** The fields a write may send (contract 3d, section 2). */
    public const WRITE_KEYS = [ 'display_name', 'emails', 'phones', 'website', 'web_profiles', 'country', 'languages', 'verified_month' ];
    public const MAX_EMAILS = 3;
    private const MATCHES_LIMIT = 5;

    /** The refusals each write passes through, and their status. */
    private const REFUSALS = [
        'update' => [ 'provider_conflict' => 409, 'provider_forbidden' => 403, 'provider_not_found' => 404, 'provider_invalid_fields' => 400 ],
        'create' => [ 'provider_forbidden' => 403, 'provider_invalid_fields' => 400, 'provider_unknown_scope' => 400, 'provider_duplicate' => 409 ],
    ];

    /** @return list<array{id:string,label:string,description:string}>|WP_Error */
    public static function scopes( IARF_Group_Contacts_Provider $p ): array|WP_Error {
        $answer = self::call( $p, 'scopes', static fn() => $p->scopes() );
        if ( is_wp_error( $answer ) ) return $answer;
        $fault = null;
        $scopes = [];
        if ( ! array_is_list( $answer ) ) {
            $fault = 'the answer is not a list';
        } else {
            foreach ( $answer as $index => $scope ) {
                $where = "scope {$index}";
                if ( ! is_array( $scope ) ) { $fault = "{$where} is not an object"; break; }
                if ( ! self::is_id( $scope['id'] ?? null ) ) { $fault = "{$where} has no valid id"; break; }
                if ( ! is_string( $scope['label'] ?? null ) ) { $fault = "{$where} has no label"; break; }
                if ( ! is_string( $scope['description'] ?? null ) ) { $fault = "{$where} has no description"; break; }
                $scopes[] = [ 'id' => $scope['id'], 'label' => $scope['label'], 'description' => $scope['description'] ];
            }
        }
        return null === $fault ? $scopes : self::unavailable( $p, 'scopes', $fault );
    }

    /**
     * What a group holds: the records of its scopes and its includes, with
     * the records the organisations among them bring.
     *
     * @param string[]                          $scope_ids
     * @param array<int,array{type:string,id:string}> $refs
     * @return array{items:list<array{type:string,id:string,revision:int,scopes:list<string>,via:array{type:string,id:string}|null}>,unknown_scopes:list<string>,missing:list<array{type:string,id:string}>}|WP_Error
     */
    public static function index( IARF_Group_Contacts_Provider $p, array $scope_ids, array $refs ): array|WP_Error {
        $scope_ids = self::checked_scope_ids( $scope_ids );
        $refs = self::checked_refs( $refs );
        if ( null === $scope_ids || null === $refs ) return self::invalid_request( $p, 'index' );

        $answer = self::call( $p, 'index', static fn() => $p->index( $scope_ids, $refs ) );
        if ( is_wp_error( $answer ) ) return $answer;

        $asked_scopes = array_fill_keys( $scope_ids, true );
        $asked = self::keyed( $refs );
        $fault = self::shape_fault( $answer, [ 'items', 'unknown_scopes', 'missing' ] );
        $items = $unknown = $missing = [];
        if ( null === $fault ) {
            foreach ( $answer['unknown_scopes'] as $index => $scope_id ) {
                if ( ! self::is_id( $scope_id ) || ! isset( $asked_scopes[ $scope_id ] ) ) { $fault = "unknown_scopes[{$index}] is not a scope that was asked"; break; }
                $unknown[ $scope_id ] = $scope_id;
            }
        }
        if ( null === $fault ) {
            foreach ( $answer['missing'] as $index => $ref ) {
                $key = self::ref_key( $ref );
                if ( null === $key || ! isset( $asked[ $key ] ) ) { $fault = "missing[{$index}] is not a ref that was asked"; break; }
                $missing[ $key ] = $asked[ $key ];
            }
        }
        if ( null === $fault ) {
            foreach ( $answer['items'] as $index => $item ) {
                $where = "items[{$index}]";
                $key = is_array( $item ) ? self::ref_key( $item ) : null;
                if ( null === $key ) { $fault = "{$where} has no valid type and id"; break; }
                if ( isset( $items[ $key ] ) || isset( $missing[ $key ] ) ) { $fault = "{$where} repeats a record"; break; }
                if ( ! self::is_revision( $item['revision'] ?? null ) ) { $fault = "{$where} has no valid revision"; break; }
                if ( ! isset( $item['scopes'] ) || ! is_array( $item['scopes'] ) || ! array_is_list( $item['scopes'] ) ) { $fault = "{$where} has no scopes list"; break; }
                $scopes = [];
                foreach ( $item['scopes'] as $scope_id ) {
                    if ( ! is_string( $scope_id ) || ! isset( $asked_scopes[ $scope_id ] ) || isset( $unknown[ $scope_id ] ) ) { $fault = "{$where} names a scope that was not asked"; break 2; }
                    $scopes[ $scope_id ] = $scope_id;
                }
                if ( ! array_key_exists( 'via', $item ) ) { $fault = "{$where} has no via"; break; }
                $via = null;
                if ( null !== $item['via'] ) {
                    $via_key = is_array( $item['via'] ) ? self::ref_key( $item['via'] ) : null;
                    if ( null === $via_key || $via_key === $key ) { $fault = "{$where} has an invalid via"; break; }
                    $via = [ 'type' => $item['via']['type'], 'id' => $item['via']['id'] ];
                }
                // A record held for its own sake is in a requested scope or
                // was asked for; anything else must say who brought it.
                if ( ! $scopes && null === $via && ! isset( $asked[ $key ] ) ) { $fault = "{$where} is held for no reason the call gave"; break; }
                $scopes = array_values( $scopes );
                sort( $scopes, SORT_STRING );
                $items[ $key ] = [ 'type' => $item['type'], 'id' => $item['id'], 'revision' => $item['revision'], 'scopes' => $scopes, 'via' => $via ];
            }
        }
        if ( null !== $fault ) return self::unavailable( $p, 'index', $fault );
        return [ 'items' => array_values( $items ), 'unknown_scopes' => array_values( $unknown ), 'missing' => array_values( $missing ) ];
    }

    /**
     * The mapped fields of these records, fetched 100 at a time.
     *
     * @param array<int,array{type:string,id:string}> $refs
     * @param array{role:string,user_id:int}          $actor
     * @return array{items:array<string,array>,missing:list<array{type:string,id:string}>}|WP_Error items keyed "type:id"
     */
    public static function records( IARF_Group_Contacts_Provider $p, array $refs, array $actor ): array|WP_Error {
        $refs = self::checked_refs( $refs );
        if ( null === $refs || ! $refs || ! self::is_actor( $actor ) ) return self::invalid_request( $p, 'records' );
        $actor = [ 'role' => $actor['role'], 'user_id' => $actor['user_id'] ];

        $items = $missing = [];
        foreach ( array_chunk( $refs, self::RECORDS_CHUNK ) as $chunk ) {
            $answer = self::call( $p, 'records', static fn() => $p->records( $chunk, $actor ) );
            if ( is_wp_error( $answer ) ) return $answer;
            $asked = self::keyed( $chunk );
            $fault = self::shape_fault( $answer, [ 'items', 'missing' ] );
            $answered = [];
            if ( null === $fault ) {
                foreach ( $answer['missing'] as $index => $ref ) {
                    $key = self::ref_key( $ref );
                    if ( null === $key || ! isset( $asked[ $key ] ) ) { $fault = "missing[{$index}] is not a ref that was asked"; break; }
                    if ( isset( $answered[ $key ] ) ) { $fault = "missing[{$index}] repeats a record"; break; }
                    $answered[ $key ] = true;
                    $missing[] = $asked[ $key ];
                }
            }
            if ( null === $fault ) {
                foreach ( $answer['items'] as $index => $item ) {
                    $checked = self::checked_record( $item, $asked, $answered, "items[{$index}]" );
                    if ( is_string( $checked ) ) { $fault = $checked; break; }
                    $key = $checked['type'] . ':' . $checked['id'];
                    $answered[ $key ] = true;
                    $items[ $key ] = $checked;
                }
            }
            if ( null !== $fault ) return self::unavailable( $p, 'records', $fault );
        }
        return [ 'items' => $items, 'missing' => $missing ];
    }

    /**
     * The provider's name and badge in the current language. Never fails:
     * the Network's own words stand in for a missing or broken answer.
     *
     * @return array{name:string,badge:string}
     */
    public static function labels( IARF_Group_Contacts_Provider $p ): array {
        $answer = self::call( $p, 'labels', static fn() => $p->labels() );
        if ( ! is_wp_error( $answer ) ) {
            $name = $answer['name'] ?? null;
            $badge = $answer['badge'] ?? null;
            if ( is_string( $name ) && '' !== trim( $name ) && is_string( $badge ) && '' !== trim( $badge ) ) {
                return [ 'name' => $name, 'badge' => $badge ];
            }
            self::unavailable( $p, 'labels', 'the answer has no name and badge' );
        }
        return self::fallback_labels();
    }

    /** The Network's own words for a provider that is missing or answers no labels. @return array{name:string,badge:string} */
    public static function fallback_labels(): array {
        return [
            'name'  => __( 'Official records', 'iarf-network' ),
            'badge' => __( 'Official record', 'iarf-network' ),
        ];
    }

    /**
     * Records a site administrator or a steward may choose to include, best
     * first.
     *
     * @param string                         $kind  'person', 'organisation' or '' for both.
     * @param array{role:string,user_id:int} $actor
     * @return list<array{type:string,id:string,kind:string,display_name:string,organisation_name:string,country:string,admin_only:bool,emails:list<string>}>|WP_Error
     */
    public static function search( IARF_Group_Contacts_Provider $p, string $text, string $kind, array $actor, int $limit ): array|WP_Error {
        $text = trim( $text );
        $length = self::length( $text );
        if ( $length < 2 || $length > 100 || ( '' !== $kind && ! in_array( $kind, self::KINDS, true ) ) || $limit < 1 || $limit > self::SEARCH_LIMIT || ! self::is_actor( $actor ) ) {
            return self::invalid_request( $p, 'search' );
        }
        $actor = [ 'role' => $actor['role'], 'user_id' => $actor['user_id'] ];

        $answer = self::call( $p, 'search', static fn() => $p->search( $text, $kind, $actor, $limit ) );
        if ( is_wp_error( $answer ) ) return $answer;
        $fault = null;
        $hits = [];
        if ( null === self::list_of( $answer, $limit ) ) {
            $fault = 'the answer is not a list of at most the hits asked';
        } else {
            $hits = self::checked_hits( $answer, $kind, $actor );
            if ( is_string( $hits ) ) $fault = $hits;
        }
        return null === $fault ? $hits : self::unavailable( $p, 'search', $fault );
    }

    /** Whether the provider accepts writes from stewards and site administrators. */
    public static function writable( IARF_Group_Contacts_Provider $p ): bool {
        return $p instanceof IARF_Group_Contacts_Writable_Provider;
    }

    /**
     * Change some of a record's writable fields, guarded by the revision the
     * editor saw. Answers the record as records() gives it after the write,
     * or provider_conflict (with current_revision), provider_forbidden,
     * provider_not_found, provider_invalid_fields (with fields),
     * provider_invalid_request or provider_unavailable.
     *
     * @param array{type:string,id:string}   $ref
     * @param array<string,mixed>            $fields Contract 3d section 2 keys only; at least one.
     * @param array{role:string,user_id:int} $actor  site_admin or steward.
     * @return array<string,mixed>|WP_Error
     */
    public static function update( IARF_Group_Contacts_Provider $p, array $ref, array $fields, int $expected_revision, array $actor ): array|WP_Error {
        if ( ! $p instanceof IARF_Group_Contacts_Writable_Provider ) return self::invalid_request( $p, 'update' );
        $key = self::ref_key( $ref );
        $fields = self::checked_fields( $fields );
        if ( null === $key || null === $fields || ! $fields || ! self::is_revision( $expected_revision ) || ! self::is_writer( $actor ) ) {
            return self::invalid_request( $p, 'update' );
        }
        $ref = [ 'type' => $ref['type'], 'id' => $ref['id'] ];
        $actor = [ 'role' => $actor['role'], 'user_id' => $actor['user_id'] ];

        $answer = self::call( $p, 'update', static fn() => $p->update( $ref, $fields, $expected_revision, $actor ), array_keys( self::REFUSALS['update'] ) );
        if ( is_wp_error( $answer ) ) return self::refusal( $p, 'update', $answer, '', $actor );
        $checked = self::checked_record( $answer, [ $key => $ref ], [], 'the answer' );
        return is_string( $checked ) ? self::unavailable( $p, 'update', $checked ) : $checked;
    }

    /**
     * Create a record in one of the provider's scopes. Answers the new record
     * as records() gives it, or provider_duplicate (with matches, the hits
     * search() would give this actor), provider_forbidden,
     * provider_invalid_fields (with fields), provider_unknown_scope,
     * provider_invalid_request or provider_unavailable.
     *
     * @param array<string,mixed>            $fields Contract 3d section 2 keys only; display_name required.
     * @param array{role:string,user_id:int} $actor  site_admin or steward.
     * @return array<string,mixed>|WP_Error
     */
    public static function create( IARF_Group_Contacts_Provider $p, string $kind, array $fields, string $scope_id, array $actor, bool $confirm_new ): array|WP_Error {
        if ( ! $p instanceof IARF_Group_Contacts_Writable_Provider ) return self::invalid_request( $p, 'create' );
        $fields = self::checked_fields( $fields );
        if ( ! in_array( $kind, self::KINDS, true ) || null === $fields || ! isset( $fields['display_name'] ) || ! self::is_id( $scope_id ) || ! self::is_writer( $actor ) ) {
            return self::invalid_request( $p, 'create' );
        }
        $actor = [ 'role' => $actor['role'], 'user_id' => $actor['user_id'] ];

        $answer = self::call( $p, 'create', static fn() => $p->create( $kind, $fields, $scope_id, $actor, $confirm_new ), array_keys( self::REFUSALS['create'] ) );
        if ( is_wp_error( $answer ) ) return self::refusal( $p, 'create', $answer, $kind, $actor );
        // Any ref the patterns allow: the record is new, so nothing was asked.
        $key = self::ref_key( $answer );
        if ( null === $key ) return self::unavailable( $p, 'create', 'the answer has no valid type and id' );
        $checked = self::checked_record( $answer, [ $key => [ 'type' => $answer['type'], 'id' => $answer['id'] ] ], [], 'the answer' );
        if ( is_string( $checked ) ) return self::unavailable( $p, 'create', $checked );
        if ( $checked['kind'] !== $kind ) return self::unavailable( $p, 'create', 'the answer is a record of another kind' );
        return $checked;
    }

    /**
     * Where this user may open the record in the provider, or ''. Never
     * fails: a broken answer is logged and reads as ''.
     *
     * @param array{type:string,id:string} $ref
     */
    public static function record_url( IARF_Group_Contacts_Provider $p, array $ref, int $user_id ): string {
        if ( null === self::ref_key( $ref ) || $user_id <= 0 ) return '';
        $ref = [ 'type' => $ref['type'], 'id' => $ref['id'] ];
        $answer = self::call( $p, 'record_url', static fn() => $p->record_url( $ref, $user_id ) );
        if ( is_wp_error( $answer ) ) return '';
        if ( '' === $answer ) return '';
        if ( ! is_string( $answer ) || ! self::is_web_address( $answer ) ) {
            self::unavailable( $p, 'record_url', 'the answer is not an http or https address' );
            return '';
        }
        return $answer;
    }

    // --- Arguments -------------------------------------------------------

    /** @return list<string>|null Each scope id once, or null when one breaks the contract. */
    private static function checked_scope_ids( array $scope_ids ): ?array {
        $checked = [];
        foreach ( $scope_ids as $scope_id ) {
            if ( ! self::is_id( $scope_id ) ) return null;
            $checked[ $scope_id ] = $scope_id;
        }
        return array_values( $checked );
    }

    /** @return list<array{type:string,id:string}>|null Each ref once, or null when one breaks the contract. */
    private static function checked_refs( array $refs ): ?array {
        $checked = [];
        foreach ( $refs as $ref ) {
            $key = is_array( $ref ) ? self::ref_key( $ref ) : null;
            if ( null === $key ) return null;
            $checked[ $key ] = [ 'type' => $ref['type'], 'id' => $ref['id'] ];
        }
        return array_values( $checked );
    }

    private static function is_actor( array $actor ): bool {
        $role = $actor['role'] ?? null;
        $user_id = $actor['user_id'] ?? null;
        if ( ! is_string( $role ) || ! in_array( $role, self::ROLES, true ) || ! is_int( $user_id ) ) return false;
        return 'system' === $role ? 0 === $user_id : $user_id > 0;
    }

    /** A person who may write: a site administrator or a steward. */
    private static function is_writer( array $actor ): bool {
        return self::is_actor( $actor ) && 'system' !== $actor['role'];
    }

    /**
     * The fields of a write in the shapes contract 3d section 2 gives, or
     * null when a key is not one of them or a value has the wrong shape. The
     * provider judges the values themselves.
     *
     * @return array<string,mixed>|null
     */
    private static function checked_fields( array $fields ): ?array {
        $checked = [];
        foreach ( $fields as $key => $value ) {
            if ( ! is_string( $key ) ) return null;
            $value = self::checked_field( $key, $value );
            if ( null === $value ) return null;
            $checked[ $key ] = $value;
        }
        return $checked;
    }

    /**
     * One field of a write as update() and create() send it (contract 3d
     * section 2: a name of 1 to 255 characters, at most three addresses, at
     * most ten phones, web profiles or languages, strings otherwise), or
     * null when the key is not one the Network writes or the value breaks
     * those rules. A caller checks a field with it before the write, so that
     * a refusal names the field.
     *
     * @return string|array<int,mixed>|null
     */
    public static function checked_field( string $key, $value ): string|array|null {
        if ( ! in_array( $key, self::WRITE_KEYS, true ) ) return null;
        if ( 'display_name' === $key ) {
            $value = is_string( $value ) ? trim( $value ) : '';
            return '' === $value || self::length( $value ) > 255 ? null : $value;
        }
        if ( 'emails' === $key ) {
            $value = self::list_of( $value, self::MAX_EMAILS );
            if ( null === $value ) return null;
            foreach ( $value as $index => $email ) {
                if ( ! is_string( $email ) ) return null;
                $value[ $index ] = strtolower( trim( $email ) );
            }
            return $value;
        }
        if ( 'languages' === $key ) {
            $value = self::list_of( $value, 10 );
            return null === $value || array_filter( $value, static fn( $code ) => ! is_string( $code ) ) ? null : $value;
        }
        if ( 'phones' === $key || 'web_profiles' === $key ) {
            [ $first, $second ] = 'phones' === $key ? [ 'number', 'label' ] : [ 'url', 'label' ];
            $list = self::list_of( $value, 10 );
            if ( null === $list ) return null;
            $value = [];
            foreach ( $list as $entry ) {
                if ( ! is_array( $entry ) || ! is_string( $entry[ $first ] ?? null ) || ! is_string( $entry[ $second ] ?? null ) ) return null;
                $value[] = [ $first => $entry[ $first ], $second => $entry[ $second ] ];
            }
            return $value;
        }
        return is_string( $value ) ? $value : null;
    }

    // --- Answers ---------------------------------------------------------

    /**
     * One record of a records() answer in the contract's shape, or the fault.
     *
     * @param array<string,array{type:string,id:string}> $asked    The refs of this call, keyed.
     * @param array<string,bool>                         $answered Refs already answered in this call.
     * @return array<string,mixed>|string
     */
    private static function checked_record( $item, array $asked, array $answered, string $where ) {
        $key = is_array( $item ) ? self::ref_key( $item ) : null;
        if ( null === $key ) return "{$where} has no valid type and id";
        if ( ! isset( $asked[ $key ] ) ) return "{$where} is a record that was not asked";
        if ( isset( $answered[ $key ] ) ) return "{$where} repeats a record";
        if ( ! in_array( $item['kind'] ?? null, self::KINDS, true ) ) return "{$where} has an unknown kind";
        if ( ! self::is_revision( $item['revision'] ?? null ) ) return "{$where} has no valid revision";
        if ( ! is_bool( $item['admin_only'] ?? null ) ) return "{$where} has no admin_only flag";
        $fields = $item['fields'] ?? null;
        if ( ! is_array( $fields ) ) return "{$where} has no fields";
        foreach ( self::FIELD_KEYS as $field ) {
            if ( ! array_key_exists( $field, $fields ) ) return "{$where}.fields has no {$field}";
        }
        $person = 'person' === $item['kind'];

        $name = $fields['display_name'];
        if ( ! is_string( $name ) || '' === trim( $name ) || self::length( $name ) > 255 ) return "{$where}.fields.display_name is not 1 to 255 characters";

        $emails = self::list_of( $fields['emails'], 3 );
        if ( null === $emails ) return "{$where}.fields.emails is not a list of at most 3";
        $addresses = [];
        foreach ( $emails as $email ) {
            $email = is_string( $email ) ? strtolower( trim( $email ) ) : '';
            if ( '' === $email || strlen( $email ) > 190 || ! is_email( $email ) ) return "{$where}.fields.emails has an invalid address";
            if ( isset( $addresses[ $email ] ) ) return "{$where}.fields.emails repeats an address";
            $addresses[ $email ] = $email;
        }

        $phones = self::list_of( $fields['phones'], 10 );
        if ( null === $phones ) return "{$where}.fields.phones is not a list of at most 10";
        $phone_list = [];
        foreach ( $phones as $phone ) {
            $number = is_array( $phone ) ? ( $phone['number'] ?? null ) : null;
            $label = is_array( $phone ) ? ( $phone['label'] ?? null ) : null;
            if ( ! is_string( $number ) || '' === trim( $number ) || self::length( $number ) > 40 ) return "{$where}.fields.phones has an invalid number";
            if ( ! is_string( $label ) || self::length( $label ) > 60 ) return "{$where}.fields.phones has an invalid label";
            $phone_list[] = [ 'number' => $number, 'label' => $label ];
        }

        $website = $fields['website'];
        if ( ! is_string( $website ) || ( '' !== $website && ! self::is_web_address( $website ) ) ) return "{$where}.fields.website is not an http or https address";

        $profiles = self::list_of( $fields['web_profiles'], 10 );
        if ( null === $profiles ) return "{$where}.fields.web_profiles is not a list of at most 10";
        $profile_list = [];
        foreach ( $profiles as $profile ) {
            $url = is_array( $profile ) ? ( $profile['url'] ?? null ) : null;
            $label = is_array( $profile ) ? ( $profile['label'] ?? null ) : null;
            if ( ! is_string( $url ) || '' === $url || ! is_string( $label ) ) return "{$where}.fields.web_profiles has an invalid profile";
            $profile_list[] = [ 'url' => $url, 'label' => $label ];
        }

        $country = $fields['country'];
        if ( ! is_string( $country ) || self::length( $country ) > 100 ) return "{$where}.fields.country is not at most 100 characters";

        $languages = $fields['languages'];
        if ( null !== $languages ) {
            if ( ! is_array( $languages ) || ! array_is_list( $languages ) ) return "{$where}.fields.languages is not a list or null";
            foreach ( $languages as $language ) {
                if ( ! is_string( $language ) ) return "{$where}.fields.languages has a value that is not a string";
            }
        }

        $month = $fields['verified_month'];
        if ( ! is_string( $month ) || ( '' !== $month && ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ) ) return "{$where}.fields.verified_month is not YYYY-MM";

        $organisation = $fields['organisation'];
        if ( null !== $organisation ) {
            if ( ! $person ) return "{$where}.fields.organisation is set on an organisation";
            if ( ! is_array( $organisation ) || null === self::ref_key( $organisation ) ) return "{$where}.fields.organisation is not a ref";
            $role = $organisation['role_title'] ?? null;
            if ( ! is_string( $role ) || self::length( $role ) > 190 ) return "{$where}.fields.organisation has an invalid role_title";
            $organisation = [ 'type' => $organisation['type'], 'id' => $organisation['id'], 'role_title' => $role ];
        }

        $parent = $fields['parent'];
        if ( null !== $parent ) {
            if ( $person ) return "{$where}.fields.parent is set on a person";
            if ( ! is_array( $parent ) || null === self::ref_key( $parent ) ) return "{$where}.fields.parent is not a ref";
            $parent = [ 'type' => $parent['type'], 'id' => $parent['id'] ];
        }

        return [
            'type'       => $item['type'],
            'id'         => $item['id'],
            'kind'       => $item['kind'],
            'revision'   => $item['revision'],
            'admin_only' => $item['admin_only'],
            'fields'     => [
                'display_name'   => trim( $name ),
                'emails'         => array_values( $addresses ),
                'phones'         => $phone_list,
                'website'        => $website,
                'web_profiles'   => $profile_list,
                'country'        => trim( $country ),
                'languages'      => $languages,
                'verified_month' => $month,
                'organisation'   => $organisation,
                'parent'         => $parent,
            ],
        ];
    }

    /**
     * Search hits in the contract's shape, each record once, or the first
     * fault. A steward's hits never carry addresses, whatever the provider
     * sent (contract 3d, section 5).
     *
     * @param list<mixed>                    $answer
     * @param string                         $kind  The kind asked, or '' for both.
     * @param array{role:string,user_id:int} $actor
     * @return list<array{type:string,id:string,kind:string,display_name:string,organisation_name:string,country:string,admin_only:bool,emails:list<string>}>|string
     */
    private static function checked_hits( array $answer, string $kind, array $actor, string $prefix = 'hit ' ) {
        $steward = 'steward' === $actor['role'];
        $hits = [];
        foreach ( $answer as $index => $hit ) {
            $where = "{$prefix}{$index}";
            $key = is_array( $hit ) ? self::ref_key( $hit ) : null;
            if ( null === $key ) return "{$where} has no valid type and id";
            if ( isset( $hits[ $key ] ) ) return "{$where} repeats a record";
            $hit_kind = $hit['kind'] ?? null;
            if ( ! in_array( $hit_kind, self::KINDS, true ) || ( '' !== $kind && $hit_kind !== $kind ) ) return "{$where} has a kind that was not asked";
            foreach ( [ 'display_name', 'organisation_name', 'country' ] as $field ) {
                if ( ! is_string( $hit[ $field ] ?? null ) ) return "{$where} has no {$field}";
            }
            if ( ! is_bool( $hit['admin_only'] ?? null ) ) return "{$where} has no admin_only";
            $emails = self::list_of( $hit['emails'] ?? null, 3 );
            if ( null === $emails || array_filter( $emails, static fn( $email ) => ! is_string( $email ) ) ) return "{$where} has an invalid emails list";
            $hits[ $key ] = [
                'type'              => $hit['type'],
                'id'                => $hit['id'],
                'kind'              => $hit_kind,
                'display_name'      => $hit['display_name'],
                'organisation_name' => $hit['organisation_name'],
                'country'           => $hit['country'],
                'admin_only'        => $hit['admin_only'],
                'emails'            => $steward ? [] : $emails,
            ];
        }
        return array_values( $hits );
    }

    /**
     * A write's refusal as the contract gives it, with its data checked and
     * its status the contract's, or provider_unavailable when the data
     * breaks the contract. Any other error is passed back as it is.
     *
     * @param string                         $kind  The kind created, or '' for an update.
     * @param array{role:string,user_id:int} $actor
     */
    private static function refusal( IARF_Group_Contacts_Provider $p, string $method, WP_Error $error, string $kind, array $actor ): WP_Error {
        $code = (string) $error->get_error_code();
        $status = self::REFUSALS[ $method ][ $code ] ?? null;
        if ( null === $status ) return $error;
        $data = $error->get_error_data();
        $data = is_array( $data ) ? $data : [];
        $message = trim( sanitize_text_field( $error->get_error_message() ) );
        if ( '' === $message ) $message = __( 'The official records could not keep this change.', 'iarf-network' );
        $checked = [ 'status' => $status ];
        if ( 'provider_conflict' === $code ) {
            if ( ! self::is_revision( $data['current_revision'] ?? null ) ) return self::unavailable( $p, $method, 'provider_conflict has no current_revision' );
            $checked['current_revision'] = $data['current_revision'];
        } elseif ( 'provider_invalid_fields' === $code ) {
            $fields = $data['fields'] ?? null;
            $named = is_array( $fields ) && array_is_list( $fields ) ? array_values( array_unique( array_filter( $fields, static fn( $field ) => is_string( $field ) && in_array( $field, self::WRITE_KEYS, true ) ) ) ) : [];
            if ( ! $named ) return self::unavailable( $p, $method, 'provider_invalid_fields names no writable field' );
            $checked['fields'] = $named;
        } elseif ( 'provider_duplicate' === $code ) {
            $matches = self::list_of( $data['matches'] ?? null, self::MATCHES_LIMIT );
            if ( null === $matches ) return self::unavailable( $p, $method, 'provider_duplicate has no list of at most ' . self::MATCHES_LIMIT . ' matches' );
            $hits = self::checked_hits( $matches, $kind, $actor, 'match ' );
            if ( is_string( $hits ) ) return self::unavailable( $p, $method, $hits );
            $checked['matches'] = $hits;
        }
        return new WP_Error( $code, $message, $checked );
    }

    /** The first fault of an answer that must be an object of lists with exactly these keys present. */
    private static function shape_fault( $answer, array $keys ): ?string {
        if ( ! is_array( $answer ) ) return 'the answer is not an object';
        foreach ( $keys as $key ) {
            if ( ! isset( $answer[ $key ] ) || ! is_array( $answer[ $key ] ) || ! array_is_list( $answer[ $key ] ) ) return "the answer has no {$key} list";
        }
        return null;
    }

    /** @return list<mixed>|null */
    private static function list_of( $value, int $max ): ?array {
        if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > $max ) return null;
        return $value;
    }

    // --- Shared shapes ---------------------------------------------------

    /** "type:id" of a well-formed ref, or null. */
    public static function ref_key( $ref ): ?string {
        if ( ! is_array( $ref ) ) return null;
        $type = $ref['type'] ?? null;
        $id = $ref['id'] ?? null;
        if ( ! is_string( $type ) || ! preg_match( IARF_Group_Contacts_Providers::KEY_PATTERN, $type ) || ! self::is_id( $id ) ) return null;
        return $type . ':' . $id;
    }

    /** A record id or scope id as the contract writes it: always a string. */
    public static function is_id( $value ): bool {
        return is_string( $value ) && 1 === preg_match( IARF_Group_Contacts_Providers::ID_PATTERN, $value );
    }

    /**
     * @param list<array{type:string,id:string}> $refs
     * @return array<string,array{type:string,id:string}>
     */
    private static function keyed( array $refs ): array {
        $keyed = [];
        foreach ( $refs as $ref ) $keyed[ $ref['type'] . ':' . $ref['id'] ] = $ref;
        return $keyed;
    }

    private static function is_revision( $value ): bool {
        return is_int( $value ) && $value >= 0;
    }

    private static function is_web_address( string $value ): bool {
        return strlen( $value ) <= 500 && 1 === preg_match( '~^https?://[^\s<>"]+$~i', $value );
    }

    private static function length( string $value ): int {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
    }

    // --- Calling ---------------------------------------------------------

    /**
     * Call the provider, turning a WP_Error or a throw into provider_unavailable.
     * An error whose code is among $passes comes back as it is, for the
     * caller to check.
     *
     * @param list<string> $passes
     * @return mixed|WP_Error
     */
    private static function call( IARF_Group_Contacts_Provider $p, string $method, callable $call, array $passes = [] ) {
        try {
            $answer = $call();
        } catch ( \Throwable $failure ) {
            return self::unavailable( $p, $method, 'it threw ' . get_class( $failure ) );
        }
        if ( is_wp_error( $answer ) ) {
            if ( in_array( $answer->get_error_code(), $passes, true ) ) return $answer;
            return self::unavailable( $p, $method, 'it answered the error ' . sanitize_key( (string) $answer->get_error_code() ) );
        }
        return $answer;
    }

    private static function unavailable( IARF_Group_Contacts_Provider $p, string $method, string $fault ): WP_Error {
        $key = self::key_of( $p );
        IARF_Group_Contacts_Providers::log_once( "call:{$key}:{$method}:{$fault}", "iarf-network: group contacts: provider {$key} {$method}() was refused: {$fault}." );
        return new WP_Error( 'provider_unavailable', __( 'The official records could not be read just now.', 'iarf-network' ), [ 'status' => 503 ] );
    }

    /** The Network's own call would break the contract: a defect here, never sent. */
    private static function invalid_request( IARF_Group_Contacts_Provider $p, string $method ): WP_Error {
        $key = self::key_of( $p );
        IARF_Group_Contacts_Providers::log_once( "request:{$key}:{$method}", "iarf-network: group contacts: a call to provider {$key} {$method}() broke the contract and was not sent." );
        return new WP_Error( 'provider_invalid_request', __( 'The official records could not be read just now.', 'iarf-network' ), [ 'status' => 400 ] );
    }

    private static function key_of( IARF_Group_Contacts_Provider $p ): string {
        try {
            $key = $p->key();
        } catch ( \Throwable $failure ) {
            return get_class( $p );
        }
        return preg_match( IARF_Group_Contacts_Providers::KEY_PATTERN, $key ) ? $key : get_class( $p );
    }
}
