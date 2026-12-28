<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
}

final class Projection_Field {
    public object $data;

    public function __construct(
        public int $id,
        public string $name,
        public string $description,
        public string $type,
        public bool $is_required,
        string $raw_value
    ) {
        $this->data = (object) [ 'value' => $raw_value ];
    }

    public function get_children(): array {
        return [ (object) [ 'name' => 'Private option' ] ];
    }
}

$GLOBALS['projection_users'] = [
    2 => (object) [
        'ID' => 2,
        'display_name' => 'Approved Member',
        'user_nicename' => 'approved-member',
        'user_email' => 'private@example.test',
    ],
    3 => (object) [
        'ID' => 3,
        'display_name' => 'Pending Member',
        'user_nicename' => 'pending-member',
        'user_email' => 'pending@example.test',
    ],
];
$GLOBALS['projection_current_user'] = 0;
$GLOBALS['projection_admins'] = [ 99 => true ];
$GLOBALS['projection_approved'] = [ 2 => true, 3 => false, 7 => true, 99 => true ];
$GLOBALS['projection_hidden'] = [ 2, 4 ];
$GLOBALS['projection_profile_emails'] = [
    2 => 'visible-profile@example.test',
    3 => 'pending-profile@example.test',
];
$GLOBALS['projection_rendered'] = [
    1 => 'Visible biography',
    2 => 'Private field',
    3 => 'Visible location',
    4 => 'Secret organisation',
];
$GLOBALS['projection_field_data_calls'] = [];
$GLOBALS['projection_profile_email_calls'] = [];
$GLOBALS['projection_groups'] = [
    (object) [
        'id' => 1,
        'name' => 'Profile',
        'fields' => [
            new Projection_Field( 1, 'Bio', '', 'textarea', false, 'Visible biography' ),
            new Projection_Field( 2, 'Private notes', '', 'textbox', false, 'Private field' ),
            new Projection_Field( 3, 'Location', '', 'textbox', false, 'Visible location' ),
            new Projection_Field( 4, 'Organisation', '', 'textbox', false, 'Secret organisation' ),
        ],
    ],
];

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = 'iarf-network' ): string { return (string) $text; }
function get_current_user_id(): int { return (int) $GLOBALS['projection_current_user']; }
function get_user_by( $field, $value ) {
    foreach ( $GLOBALS['projection_users'] as $user ) {
        if ( $field === 'slug' && $user->user_nicename === $value ) return $user;
    }
    return false;
}
function get_user_meta( $user_id, $key, $single = false ) { return $GLOBALS['projection_meta'][ (int) $user_id ][ $key ] ?? ''; }
function bp_is_active( $component ): bool { return false; }
function get_userdata( $id ) { return $GLOBALS['projection_users'][(int) $id] ?? false; }
function iarf_user_is_site_administrator( $id ): bool { return ! empty( $GLOBALS['projection_admins'][(int) $id] ); }
function iarf_user_is_approved( $id ): bool { return ! empty( $GLOBALS['projection_approved'][(int) $id] ); }
function bp_xprofile_get_hidden_fields_for_user( $target_id, $viewer_id ): array {
    $hidden = $GLOBALS['projection_hidden'];
    if ( (int) $viewer_id <= 0 ) $hidden[] = 73;
    return $hidden;
}
function bp_xprofile_get_groups( $args ): array { return $GLOBALS['projection_groups']; }
function iarf_get_xprofile_field_id( $names ): int {
    foreach ( (array) $names as $name ) {
        if ( in_array( $name, [ 'Email', 'Public Email', 'Contact Email' ], true ) ) return 73;
    }
    return 0;
}
function xprofile_get_field_data( $field_id, $user_id ) {
    $GLOBALS['projection_profile_email_calls'][] = [ (int) $field_id, (int) $user_id ];
    return (int) $field_id === 73 ? ( $GLOBALS['projection_profile_emails'][(int) $user_id] ?? '' ) : '';
}
function sanitize_email( $value ): string { return filter_var( (string) $value, FILTER_VALIDATE_EMAIL ) ?: ''; }
function maybe_unserialize( $value ) { return $value; }
function bp_get_profile_field_data( $args ): string {
    $GLOBALS['projection_field_data_calls'][] = [ (int) $args['field'], (int) $args['user_id'] ];
    return $GLOBALS['projection_rendered'][(int) $args['field']] ?? '';
}
function bp_get_user_has_avatar( $user_id ): bool { return true; }
function get_avatar_url( $user_id, $args = [] ): string { return "https://example.test/avatar/{$user_id}.jpg"; }
function rest_ensure_response( $value ) { return $value; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function iarf_get_entity_url_by_name( $name ): string { return 'https://example.test/entity/' . rawurlencode( (string) $name ); }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-service.php';
require __DIR__ . '/fixtures/member_projection_manager_stub.php';

function projection_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

function projection_fields( array $profile ): array {
    $fields = [];
    foreach ( $profile['xprofile_groups'] as $group ) {
        foreach ( $group['fields'] as $field ) $fields[(int) $field['id']] = $field;
    }
    return $fields;
}

if ( ! defined( 'IARF_MEMBER_PROJECTION_FIXTURE_ONLY' ) ) {
$projection_stub = new MemberProjectionServiceStub();
$service = new IARF_Member_Service( new IARF_Profile_Manager_Module( $projection_stub ) );

$GLOBALS['projection_current_user'] = 0;
$anonymous = $service->get_full_profile( [ 'slug' => 'approved-member' ] );
projection_assert( is_array( $anonymous ), 'anonymous viewer receives approved public profile' );
projection_assert( ! array_key_exists( 'profile_email', $anonymous ), 'logged-in-only XProfile email is absent for anonymous viewers' );
projection_assert( ! array_key_exists( 'account_email', $anonymous ) && ! array_key_exists( 'email', $anonymous ), 'account email is absent for anonymous viewers' );

$GLOBALS['projection_current_user'] = 7;
$stranger = $service->get_full_profile( [ 'slug' => 'approved-member' ] );
projection_assert( is_array( $stranger ), 'stranger receives approved public profile' );
projection_assert( ! array_key_exists( 'email', $stranger ) && ! array_key_exists( 'account_email', $stranger ), 'account email is absent for strangers' );
projection_assert( ($stranger['profile_email'] ?? '') === 'visible-profile@example.test', 'logged-in member sees visibility-authorized XProfile email even when BuddyPress omits it from grouped fields' );
$stranger_fields = projection_fields( $stranger );
projection_assert( isset( $stranger_fields[1], $stranger_fields[3] ), 'public fields remain visible' );
projection_assert( ! isset( $stranger_fields[2], $stranger_fields[4] ), 'hidden fields are removed even if group loader returns them' );
projection_assert( ! array_key_exists( 'raw_value', $stranger_fields[1] ), 'raw field values are absent for strangers' );
projection_assert( ! array_key_exists( 'options', $stranger_fields[1] ), 'field options are absent for strangers' );
projection_assert( $stranger['xprofile']['bio'] === 'Visible biography', 'bio derives from a visible field' );
projection_assert( $stranger['entity_links']['organisation'] === null, 'private organisation does not feed entity links' );

$GLOBALS['projection_current_user'] = 2;
$owner = $service->get_full_profile( [ 'slug' => 'me' ] );
$owner_fields = projection_fields( $owner );
projection_assert( $owner['email'] === 'private@example.test' && $owner['account_email'] === 'private@example.test', 'owner sees canonical account email and compatibility alias' );
projection_assert( ($owner['profile_email'] ?? '') === 'visible-profile@example.test', 'owner sees XProfile contact email independently of grouped-field hydration' );
projection_assert( isset( $owner_fields[2]['raw_value'], $owner_fields[4]['options'] ), 'owner retains editable raw fields and options' );

$GLOBALS['projection_current_user'] = 99;
$administrator = $service->get_full_profile( [ 'slug' => 'approved-member' ] );
projection_assert( $administrator['email'] === 'private@example.test' && $administrator['account_email'] === 'private@example.test', 'administrator sees canonical account email and compatibility alias for support' );
projection_assert( ($administrator['profile_email'] ?? '') === 'visible-profile@example.test', 'administrator sees XProfile contact email even when BuddyPress omits it from grouped fields' );

$GLOBALS['projection_current_user'] = 7;
$pending_hidden = $service->get_full_profile( [ 'slug' => 'pending-member' ] );
projection_assert( is_wp_error( $pending_hidden ) && $pending_hidden->get_error_code() === 'not_found', 'pending profile is hidden from other members' );

$GLOBALS['projection_current_user'] = 3;
$pending_self = $service->get_full_profile( [ 'slug' => 'me' ] );
projection_assert(
    is_array( $pending_self )
        && $pending_self['email'] === 'pending@example.test'
        && $pending_self['account_email'] === 'pending@example.test'
        && $pending_self['profile_email'] === 'pending-profile@example.test',
    'pending user can inspect both of their own email identities'
);

projection_assert( count( $projection_stub->calls ) === 5, 'successful legacy-mode projection runs once for each visible profile and not for a rejected pending profile' );
projection_assert( $anonymous['profile_catalogue_available'] === true && $anonymous['profile_semantics_managed'] === false, 'legacy fixture uses a successful projection with label semantics retained' );

echo "Stage 1 member projection tests passed.\n";
}
