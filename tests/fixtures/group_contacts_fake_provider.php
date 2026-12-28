<?php
/**
 * A provider of official records that answers exactly the shapes of the
 * provider contract, version 1, from records a test sets up, and records
 * every call it receives with its arguments.
 *
 * Like the real provider, its people are `contact` records and its
 * organisations `entity` records, with ids as decimal strings. An
 * organisation it holds brings the people listed in `brings`, with `via`
 * naming the organisation. Any method can be made to fail through `faults`:
 * a WP_Error is returned, a Throwable thrown, and a Closure receives the
 * correct answer and returns what to send instead.
 *
 * Each call notes whether a database transaction was open: the Network must
 * never call a provider inside one.
 *
 * Group_Contacts_Fake_Writable_Provider adds the writes of contract 3d. It
 * asserts the types of what the Network sends, as the real provider
 * will receive them, and keeps every fault in $argument_faults.
 */
require_once __DIR__ . '/../../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-provider.php';

class Group_Contacts_Fake_Provider implements IARF_Group_Contacts_Provider {
    public string $provider_key;
    /** Thrown by key(), for a provider that fails while registering. */
    public ?Throwable $key_fault = null;
    /** @var list<array{method:string,args:array}> */
    public array $calls = [];
    /** @var list<string> Methods called while a transaction was open. */
    public array $in_transaction = [];
    /** @var array<string,array{id:string,label:string,description:string}> */
    public array $scope_list = [];
    /** @var array<string,array<string,mixed>> "type:id" to the record as records() answers it. */
    public array $records = [];
    /** @var array<string,list<string>> "type:id" to the scope ids that hold it directly. */
    public array $in_scopes = [];
    /** @var array<string,list<string>> Organisation "type:id" to the people "type:id" it brings. */
    public array $brings = [];
    /** @var array<string,mixed> Method to a WP_Error, a Throwable or a Closure. */
    public array $faults = [];
    /** @var list<array<string,mixed>> What search() answers, cut to the limit. */
    public array $hits = [];

    public function __construct( string $key = 'fake' ) {
        $this->provider_key = $key;
    }

    public function key(): string {
        if ( null !== $this->key_fault ) throw $this->key_fault;
        return $this->provider_key;
    }

    public function labels(): array {
        $this->note( 'labels', [] );
        return $this->answer( 'labels', [ 'name' => 'Fake records', 'badge' => 'Fake record' ] );
    }

    public function scopes(): array|WP_Error {
        $this->note( 'scopes', [] );
        $scopes = array_values( $this->scope_list );
        usort( $scopes, static fn( $a, $b ) => strcmp( $a['label'], $b['label'] ) );
        return $this->answer( 'scopes', $scopes );
    }

    public function index( array $scope_ids, array $refs ): array|WP_Error {
        $this->note( 'index', [ $scope_ids, $refs ] );
        $known = array_keys( $this->scope_list );
        $unknown = array_values( array_diff( $scope_ids, $known ) );
        $asked = [];
        foreach ( $refs as $ref ) $asked[ $ref['type'] . ':' . $ref['id'] ] = $ref;

        $items = [];
        foreach ( $this->records as $key => $record ) {
            $scopes = array_values( array_intersect( $this->in_scopes[ $key ] ?? [], $scope_ids, $known ) );
            if ( ! $scopes && ! isset( $asked[ $key ] ) ) continue;
            $items[ $key ] = [ 'type' => $record['type'], 'id' => $record['id'], 'revision' => $record['revision'], 'scopes' => $scopes, 'via' => null ];
        }
        foreach ( $items as $key => $item ) {
            if ( null !== $item['via'] || 'organisation' !== $this->records[ $key ]['kind'] ) continue;
            foreach ( $this->brings[ $key ] ?? [] as $person ) {
                if ( isset( $items[ $person ] ) || ! isset( $this->records[ $person ] ) ) continue;
                $record = $this->records[ $person ];
                $items[ $person ] = [ 'type' => $record['type'], 'id' => $record['id'], 'revision' => $record['revision'], 'scopes' => $item['scopes'], 'via' => [ 'type' => $item['type'], 'id' => $item['id'] ] ];
            }
        }
        ksort( $items, SORT_STRING );
        $missing = [];
        foreach ( $asked as $key => $ref ) {
            if ( ! isset( $this->records[ $key ] ) ) $missing[] = $ref;
        }
        return $this->answer( 'index', [ 'items' => array_values( $items ), 'unknown_scopes' => $unknown, 'missing' => $missing ] );
    }

    public function records( array $refs, array $actor ): array|WP_Error {
        $this->note( 'records', [ $refs, $actor ] );
        if ( ! $refs || count( $refs ) > 100 ) {
            return new WP_Error( 'provider_invalid_request', 'Between 1 and 100 refs.', [ 'status' => 400 ] );
        }
        $items = $missing = [];
        foreach ( $refs as $ref ) {
            $key = $ref['type'] . ':' . $ref['id'];
            if ( isset( $this->records[ $key ] ) ) $items[] = $this->records[ $key ];
            else $missing[] = $ref;
        }
        return $this->answer( 'records', [ 'items' => $items, 'missing' => $missing ] );
    }

    public function search( string $text, string $kind, array $actor, int $limit ): array|WP_Error {
        $this->note( 'search', [ $text, $kind, $actor, $limit ] );
        return $this->answer( 'search', array_slice( $this->hits, 0, $limit ) );
    }

    public function record_url( array $ref, int $user_id ): string {
        $this->note( 'record_url', [ $ref, $user_id ] );
        return $this->answer( 'record_url', '' );
    }

    // --- Setting up records ----------------------------------------------

    /** A person (a `contact`), held directly by these scopes. Returns "contact:<id>". */
    public function person( string $id, string $name, array $fields = [], array $scopes = [], int $revision = 1 ): string {
        return $this->record( 'contact', $id, 'person', $name, $fields + [ 'languages' => [] ], $scopes, $revision );
    }

    /** An organisation (an `entity`), held directly by these scopes. Returns "entity:<id>". */
    public function organisation( string $id, string $name, array $fields = [], array $scopes = [], int $revision = 1 ): string {
        return $this->record( 'entity', $id, 'organisation', $name, $fields, $scopes, $revision );
    }

    public function record( string $type, string $id, string $kind, string $name, array $fields, array $scopes, int $revision ): string {
        $key = $type . ':' . $id;
        $this->records[ $key ] = [
            'type'       => $type,
            'id'         => $id,
            'kind'       => $kind,
            'revision'   => $revision,
            'admin_only' => false,
            'fields'     => $fields + [
                'display_name'   => $name,
                'emails'         => [],
                'phones'         => [],
                'website'        => '',
                'web_profiles'   => [],
                'country'        => '',
                'languages'      => null,
                'verified_month' => '',
                'organisation'   => null,
                'parent'         => null,
            ],
        ];
        $this->in_scopes[ $key ] = $scopes;
        return $key;
    }

    /** Change a record's fields (or its kind) as the provider would: its revision moves. */
    public function change( string $key, array $fields, ?string $kind = null ): void {
        $this->records[ $key ]['fields'] = $fields + $this->records[ $key ]['fields'];
        if ( null !== $kind ) $this->records[ $key ]['kind'] = $kind;
        $this->records[ $key ]['revision']++;
    }

    /** @return list<array> The arguments of every call of one method, in order. */
    public function calls_of( string $method ): array {
        return array_values( array_map( static fn( $call ) => $call['args'], array_filter( $this->calls, static fn( $call ) => $method === $call['method'] ) ) );
    }

    protected function note( string $method, array $args ): void {
        $this->calls[] = [ 'method' => $method, 'args' => $args ];
        if ( isset( $GLOBALS['wpdb'] ) && $GLOBALS['wpdb']->pdo->inTransaction() ) $this->in_transaction[] = $method;
    }

    protected function answer( string $method, $answer ) {
        $fault = $this->faults[ $method ] ?? null;
        if ( $fault instanceof Throwable ) throw $fault;
        if ( $fault instanceof WP_Error ) return $fault;
        if ( $fault instanceof Closure ) return $fault( $answer );
        return $answer;
    }
}

/**
 * The fake with the writes of contract 3d: update() and create() keep the
 * records as the read methods answer them, and check every argument's type.
 * An error code in $refuse answers that code instead, with the data the
 * contract gives it.
 */
final class Group_Contacts_Fake_Writable_Provider extends Group_Contacts_Fake_Provider implements IARF_Group_Contacts_Writable_Provider {
    private const WRITE_KEYS = [ 'display_name', 'emails', 'phones', 'website', 'web_profiles', 'country', 'languages', 'verified_month' ];

    /** @var list<string> Every argument the Network sent that breaks contract 3d. */
    public array $argument_faults = [];
    /** @var array<string,array{code:string,data:array<string,mixed>,message:string}> Method to the error it answers. */
    public array $refuse = [];
    /** @var list<array<string,mixed>> Hits create() answers as likely duplicates, unless confirm_new. */
    public array $duplicates = [];
    public int $next_id = 900;

    public function update( array $ref, array $fields, int $expected_revision, array $actor ): array|WP_Error {
        $this->note( 'update', [ $ref, $fields, $expected_revision, $actor ] );
        $this->check_ref( 'update', $ref );
        $this->check_fields( 'update', $fields );
        $this->check_actor( 'update', $actor );
        if ( ! $fields ) $this->argument_faults[] = 'update: no fields';
        if ( isset( $this->refuse['update'] ) ) return $this->refusal( 'update' );
        $key = $ref['type'] . ':' . $ref['id'];
        if ( 'system' === ( $actor['role'] ?? '' ) ) return new WP_Error( 'provider_forbidden', 'The system does not write.', [ 'status' => 403 ] );
        if ( ! isset( $this->records[ $key ] ) ) return new WP_Error( 'provider_not_found', 'No such record.', [ 'status' => 404 ] );
        if ( 'steward' === ( $actor['role'] ?? '' ) && $this->records[ $key ]['admin_only'] ) return new WP_Error( 'provider_forbidden', 'Not for stewards.', [ 'status' => 403 ] );
        if ( $this->records[ $key ]['revision'] !== $expected_revision ) {
            return new WP_Error( 'provider_conflict', 'Changed since.', [ 'status' => 409, 'current_revision' => $this->records[ $key ]['revision'] ] );
        }
        $changed = false;
        foreach ( $fields as $field => $value ) {
            if ( $this->records[ $key ]['fields'][ $field ] === $value ) continue;
            $this->records[ $key ]['fields'][ $field ] = $value;
            $changed = true;
        }
        if ( $changed ) $this->records[ $key ]['revision']++;
        return $this->answer( 'update', $this->records[ $key ] );
    }

    /**
     * Every update() the Network sent, in order, by name.
     *
     * @return list<array{ref:array,fields:array,expected_revision:int,actor:array}>
     */
    public function updates(): array {
        return array_map( static fn( $args ) => [ 'ref' => $args[0], 'fields' => $args[1], 'expected_revision' => $args[2], 'actor' => $args[3] ], $this->calls_of( 'update' ) );
    }

    /**
     * Set a record as the source holds it, without the Network knowing: its
     * fields, its revision exactly, and whether only a site administrator
     * may share it.
     */
    public function set( string $key, array $fields = [], ?int $revision = null, ?bool $admin_only = null ): void {
        $this->records[ $key ]['fields'] = $fields + $this->records[ $key ]['fields'];
        if ( null !== $revision ) $this->records[ $key ]['revision'] = $revision;
        if ( null !== $admin_only ) $this->records[ $key ]['admin_only'] = $admin_only;
    }

    public function create( string $kind, array $fields, string $scope_id, array $actor, bool $confirm_new ): array|WP_Error {
        $this->note( 'create', [ $kind, $fields, $scope_id, $actor, $confirm_new ] );
        if ( ! in_array( $kind, [ 'person', 'organisation' ], true ) ) $this->argument_faults[] = "create: kind {$kind}";
        $this->check_fields( 'create', $fields );
        $this->check_actor( 'create', $actor );
        if ( ! is_string( $fields['display_name'] ?? null ) ) $this->argument_faults[] = 'create: no display_name';
        if ( ! is_bool( $confirm_new ) ) $this->argument_faults[] = 'create: confirm_new is not a boolean';
        if ( isset( $this->refuse['create'] ) ) return $this->refusal( 'create' );
        if ( 'system' === ( $actor['role'] ?? '' ) ) return new WP_Error( 'provider_forbidden', 'The system does not write.', [ 'status' => 403 ] );
        if ( ! isset( $this->scope_list[ $scope_id ] ) ) return new WP_Error( 'provider_unknown_scope', 'No such scope.', [ 'status' => 400 ] );
        if ( ! $confirm_new && $this->duplicates ) {
            return new WP_Error( 'provider_duplicate', 'Maybe a duplicate.', [ 'status' => 409, 'matches' => $this->duplicates ] );
        }
        $id = (string) $this->next_id++;
        $values = $fields;
        if ( 'person' === $kind ) $values += [ 'languages' => [] ];
        else unset( $values['languages'] );
        $key = $this->record( 'person' === $kind ? 'contact' : 'entity', $id, $kind, (string) ( $fields['display_name'] ?? '' ), $values, [ $scope_id ], 1 );
        return $this->answer( 'create', $this->records[ $key ] );
    }

    private function refusal( string $method ): WP_Error {
        $refuse = $this->refuse[ $method ];
        return new WP_Error( $refuse['code'], $refuse['message'] ?? 'Refused.', $refuse['data'] ?? [] );
    }

    private function check_ref( string $method, array $ref ): void {
        if ( [ 'type', 'id' ] !== array_keys( $ref ) || ! is_string( $ref['type'] ) || ! is_string( $ref['id'] ) ) $this->argument_faults[] = "{$method}: ref " . json_encode( $ref );
    }

    private function check_actor( string $method, array $actor ): void {
        $role = $actor['role'] ?? null;
        $user_id = $actor['user_id'] ?? null;
        if ( [ 'role', 'user_id' ] !== array_keys( $actor ) || ! in_array( $role, [ 'site_admin', 'steward' ], true ) || ! is_int( $user_id ) || $user_id <= 0 ) {
            $this->argument_faults[] = "{$method}: actor " . json_encode( $actor );
        }
    }

    /** Only contract 3d section 2 keys, each in the shape records() gives it. */
    private function check_fields( string $method, array $fields ): void {
        foreach ( $fields as $field => $value ) {
            $ok = match ( $field ) {
                'display_name' => is_string( $value ) && '' !== trim( $value ),
                'website', 'country', 'verified_month' => is_string( $value ),
                'emails', 'languages' => is_array( $value ) && array_is_list( $value ) && ! array_filter( $value, static fn( $item ) => ! is_string( $item ) ),
                'phones' => is_array( $value ) && array_is_list( $value ) && ! array_filter( $value, static fn( $item ) => ! is_array( $item ) || [ 'number', 'label' ] !== array_keys( $item ) || ! is_string( $item['number'] ) || ! is_string( $item['label'] ) ),
                'web_profiles' => is_array( $value ) && array_is_list( $value ) && ! array_filter( $value, static fn( $item ) => ! is_array( $item ) || [ 'url', 'label' ] !== array_keys( $item ) || ! is_string( $item['url'] ) || ! is_string( $item['label'] ) ),
                default => false,
            };
            if ( ! is_string( $field ) || ! in_array( $field, self::WRITE_KEYS, true ) || ! $ok ) $this->argument_faults[] = "{$method}: field {$field} " . json_encode( $value );
        }
    }
}
