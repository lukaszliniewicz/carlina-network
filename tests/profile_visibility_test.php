<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['visibility_current_user'] = 7;
$GLOBALS['visibility_friends_active'] = true;
$GLOBALS['visibility_friends'] = [
    6 => [ 5 ],
    5 => [ 6 ],
];
$GLOBALS['visibility_fields'] = [
    1  => [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'allowed' ],
    10 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ],
    11 => [ 'default_visibility' => 'loggedin', 'allow_custom_visibility' => 'disabled' ],
    12 => [ 'default_visibility' => 'friends', 'allow_custom_visibility' => 'disabled' ],
    13 => [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'disabled' ],
    14 => [ 'default_visibility' => 'mystery', 'allow_custom_visibility' => 'disabled' ],
    15 => [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'allowed' ],
    16 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ],
    17 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
    18 => [],
];
$GLOBALS['visibility_levels'] = [
    5 => [
        16 => 'adminsonly',
        17 => 'friends',
    ],
];
$GLOBALS['visibility_meta_primed'] = [];
$GLOBALS['visibility_fail_field_list'] = false;
$GLOBALS['visibility_fail_levels'] = false;
$GLOBALS['visibility_field_list_reads'] = 0;
$GLOBALS['visibility_field_query'] = '';
$GLOBALS['visibility_field_types'] = [];
$GLOBALS['visibility_field_meta'] = [];
$GLOBALS['visibility_usermeta_rows'] = [];
$GLOBALS['visibility_esc_like_calls'] = 0;
$GLOBALS['visibility_meta_prime_calls'] = 0;
$GLOBALS['visibility_meta_fallback_reads'] = 0;
$GLOBALS['visibility_friend_reads'] = 0;
$GLOBALS['visibility_hidden_calls'] = 0;
$GLOBALS['visibility_filters'] = [];
$GLOBALS['visibility_actions'] = [];
$GLOBALS['visibility_filter_id'] = 0;

// As the real class: a failed query notes its error and comes back empty.
final class VisibilityWpdb {
    public string $last_error = '';
    public string $usermeta = 'wp_usermeta';
    public bool $fail_choices = false;
    public int $choice_queries = 0;
    public string $choice_query = '';
    public array $choice_args = [];
    public function esc_like( $value ) {
        $GLOBALS['visibility_esc_like_calls']++;
        return addcslashes( (string) $value, '_%\\' );
    }
    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        return json_encode( [ 'query' => (string) $query, 'args' => $args ] );
    }
    public function get_var( $query ) {
        $this->choice_queries++;
        $data = json_decode( $query, true );
        $this->choice_query = $data['query'] ?? '';
        $this->choice_args = $data['args'] ?? [];
        if ( $this->fail_choices ) {
            $this->last_error = 'Synthetic choices failure';
            return null;
        }
        $this->last_error = '';
        $key = $this->choice_args[0] ?? '';
        $patterns = array_slice( $this->choice_args, 1 );
        $count = 0;
        foreach ( $GLOBALS['visibility_usermeta_rows'] as $row ) {
            if ( $row['meta_key'] !== $key ) continue;
            foreach ( $patterns as $pattern ) {
                if ( str_contains( $row['meta_value'], substr( $pattern, 1, -1 ) ) ) {
                    $count++;
                    break;
                }
            }
        }
        return $count;
    }
    public function get_results( $query ) {
        $GLOBALS['visibility_field_list_reads']++;
        $GLOBALS['visibility_field_query'] = (string) $query;
        $this->last_error = empty( $GLOBALS['visibility_fail_field_list'] ) ? '' : 'Synthetic field list failure';
        if ( '' !== $this->last_error ) return [];
        $rows = [];
        foreach ( $GLOBALS['visibility_fields'] as $field_id => $meta ) {
            foreach ( [] === $meta ? [ '' => null ] : $meta as $key => $value ) {
                $rows[] = (object) [ 'id' => (string) $field_id, 'type' => $GLOBALS['visibility_field_types'][ $field_id ] ?? 'textbox', 'meta_key' => $key ?: null, 'meta_value' => $value ];
            }
        }
        return $rows;
    }
}
$GLOBALS['wpdb'] = new VisibilityWpdb();

function visibility_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Profile visibility test failed: {$message}\n" );
        exit( 1 );
    }
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['visibility_filters'][ $hook ][ $priority ][] = [ $callback, $accepted_args ];
    $GLOBALS['visibility_filter_id']++;
    $GLOBALS['wp_filter'][ $hook ] ??= (object) [ 'callbacks' => [] ];
    $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ 'cb' . $GLOBALS['visibility_filter_id'] ] = [
        'function' => $callback,
        'accepted_args' => $accepted_args,
    ];
    return true;
}
function remove_filter( $hook, $callback, $priority = 10 ) {
    if ( empty( $GLOBALS['visibility_filters'][ $hook ][ $priority ] ) ) return false;
    $before = count( $GLOBALS['visibility_filters'][ $hook ][ $priority ] );
    $GLOBALS['visibility_filters'][ $hook ][ $priority ] = array_values( array_filter(
        $GLOBALS['visibility_filters'][ $hook ][ $priority ],
        static fn( $registration ) => $registration[0] !== $callback
    ) );
    foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] ?? [] as $id => $entry ) {
        if ( ( $entry['function'] ?? null ) === $callback ) {
            unset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ $id ] );
        }
    }
    if ( [] === $GLOBALS['visibility_filters'][ $hook ][ $priority ] ) unset( $GLOBALS['visibility_filters'][ $hook ][ $priority ] );
    if ( [] === $GLOBALS['visibility_filters'][ $hook ] ) unset( $GLOBALS['visibility_filters'][ $hook ] );
    return count( $GLOBALS['visibility_filters'][ $hook ][ $priority ] ?? [] ) < $before;
}
function has_filter( $hook, $callback = false ) {
    if ( empty( $GLOBALS['visibility_filters'][ $hook ] ) ) return false;
    $priorities = array_keys( $GLOBALS['visibility_filters'][ $hook ] );
    sort( $priorities );
    if ( false === $callback ) return reset( $priorities );
    foreach ( $priorities as $priority ) {
        foreach ( $GLOBALS['visibility_filters'][ $hook ][ $priority ] as [ $registered ] ) {
            if ( $registered === $callback ) return $priority;
        }
    }
    return false;
}
function apply_filters( $hook, $value, ...$args ) {
    $priorities = array_keys( $GLOBALS['visibility_filters'][ $hook ] ?? [] );
    sort( $priorities );
    foreach ( $priorities as $priority ) {
        foreach ( $GLOBALS['visibility_filters'][ $hook ][ $priority ] ?? [] as [ $callback, $accepted_args ] ) {
            $value = call_user_func_array( $callback, array_slice( array_merge( [ $value ], $args ), 0, max( 1, (int) $accepted_args ) ) );
        }
    }
    return $value;
}
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['visibility_actions'][ $hook ][] = $callback;
    return true;
}
function visibility_fire_action( string $hook ): void {
    foreach ( $GLOBALS['visibility_actions'][ $hook ] ?? [] as $callback ) {
        call_user_func( $callback );
    }
}

function get_current_user_id() {
    return (int) $GLOBALS['visibility_current_user'];
}
function iarf_user_is_site_administrator( $user_id ) {
    return 99 === (int) $user_id;
}
function bp_is_active( $component ) {
    return 'friends' === $component && ! empty( $GLOBALS['visibility_friends_active'] );
}
function bp_xprofile_get_meta( $object_id, $object_type, $meta_key = '', $single = true ) {
    if ( 'field' !== $object_type ) return false;
    $values = $GLOBALS['visibility_field_meta'][ (int) $object_id ][ $meta_key ] ?? [];
    if ( [] === $values ) return false;
    return $single ? $values[0] : $values;
}
function friends_get_friend_user_ids( $user_id ) {
    $GLOBALS['visibility_friend_reads']++;
    return $GLOBALS['visibility_friends'][ (int) $user_id ] ?? [];
}
function bp_xprofile_fullname_field_id() {
    return 1;
}
function buddypress() {
    return (object) [ 'profile' => (object) [ 'table_name_fields' => 'wp_bp_xprofile_fields', 'table_name_meta' => 'wp_bp_xprofile_meta' ] ];
}
function update_meta_cache( $meta_type, $object_ids ) {
    $GLOBALS['visibility_meta_prime_calls']++;
    foreach ( (array) $object_ids as $object_id ) {
        $GLOBALS['visibility_meta_primed'][ (int) $object_id ] = true;
    }
    return [];
}
function get_user_meta( $user_id, $meta_key = '', $single = false ) {
    // After a failed read WordPress caches an account as having nothing at all.
    $failed = ! empty( $GLOBALS['visibility_fail_levels'] );
    if ( '' === $meta_key ) return $failed ? [] : [ 'nickname' => [ 'Somebody' ] ];
    if ( $failed ) return '';
    if ( 'bp_xprofile_visibility_levels' !== $meta_key ) return '';
    $user_id = (int) $user_id;
    if ( empty( $GLOBALS['visibility_meta_primed'][ $user_id ] ) ) {
        $GLOBALS['visibility_meta_fallback_reads']++;
    }
    return $GLOBALS['visibility_levels'][ $user_id ] ?? '';
}
function bp_xprofile_get_hidden_fields_for_user( $owner_id, $viewer_id ) {
    $GLOBALS['visibility_hidden_calls']++;
    return apply_filters( 'bp_xprofile_get_hidden_fields_for_user', [ 999 ], (int) $owner_id, (int) $viewer_id );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-visibility.php';

IARF_Profile_Visibility::register_hooks();

visibility_assert( false === IARF_Profile_Visibility::has_other_filter(), 'the visibility filter reported its own callback as foreign' );
$foreign_filter = static fn( $hidden ) => $hidden;
add_filter( 'bp_xprofile_get_hidden_fields_for_user', $foreign_filter, 10, 3 );
visibility_assert( true === IARF_Profile_Visibility::has_other_filter(), 'a foreign visibility filter was not detected' );
remove_filter( 'bp_xprofile_get_hidden_fields_for_user', $foreign_filter, 10 );
visibility_assert( false === IARF_Profile_Visibility::has_other_filter(), 'removing the foreign filter was not noticed' );

foreach ( [ 0, 4, 10 ] as $priority ) {
    $hide_public = static fn( $hidden ) => array_merge( $hidden, [ 10 ] );
    add_filter( 'bp_xprofile_get_hidden_fields_for_user', $hide_public, $priority, 3 );
    visibility_assert( in_array( 10, bp_xprofile_get_hidden_fields_for_user( 5, 7 ), true ), "a field hidden by another plugin at priority {$priority} was shown" );
    remove_filter( 'bp_xprofile_get_hidden_fields_for_user', $hide_public, $priority );
}
$GLOBALS['visibility_hidden_calls'] = 0;

$owner = 5;
$administrator = 99;
$friend = 6;
$member = 7;
$visitor = 0;
$expected_hidden = [
    IARF_Profile_Visibility::OWNER => [],
    IARF_Profile_Visibility::ADMINISTRATOR => [],
    IARF_Profile_Visibility::FRIEND => [ 13, 14, 15 ],
    IARF_Profile_Visibility::MEMBER => [ 12, 13, 14, 15, 17 ],
    IARF_Profile_Visibility::VISITOR => [ 11, 12, 13, 14, 15, 17 ],
];
$viewers = [
    IARF_Profile_Visibility::OWNER => $owner,
    IARF_Profile_Visibility::ADMINISTRATOR => $administrator,
    IARF_Profile_Visibility::FRIEND => $friend,
    IARF_Profile_Visibility::MEMBER => $member,
    IARF_Profile_Visibility::VISITOR => $visitor,
];

foreach ( $viewers as $relationship => $viewer_id ) {
    visibility_assert(
        IARF_Profile_Visibility::relationship( $owner, $viewer_id ) === $relationship,
        "relationship for {$relationship} did not match"
    );
    visibility_assert(
        IARF_Profile_Visibility::hidden_fields( [ $owner ], $viewer_id )[ $owner ] === $expected_hidden[ $relationship ],
        "hidden_fields for {$relationship} was wrong"
    );
    visibility_assert(
        IARF_Profile_Visibility::hidden_fields_as( [ $owner ], $relationship )[ $owner ] === $expected_hidden[ $relationship ],
        "hidden_fields_as for {$relationship} was wrong"
    );
}
foreach ( $expected_hidden as $relationship => $hidden ) {
    visibility_assert( ! in_array( 1, $hidden, true ), 'the name field was hidden' );
}

visibility_assert( false !== strpos( $GLOBALS['visibility_field_query'], 'wp_bp_xprofile_fields' ) && false !== strpos( $GLOBALS['visibility_field_query'], 'parent_id = 0' ), 'the field list was not read from the native fields table' );
visibility_assert( IARF_Profile_Visibility::level( $owner, 10 ) === 'public', 'public level was wrong' );
visibility_assert( IARF_Profile_Visibility::level( $owner, 11 ) === 'loggedin', 'logged-in level was wrong' );
visibility_assert( IARF_Profile_Visibility::level( $owner, 12 ) === 'friends', 'friends level was wrong' );
visibility_assert( IARF_Profile_Visibility::level( $owner, 13 ) === 'adminsonly', 'admin-only level was wrong' );
visibility_assert( IARF_Profile_Visibility::level( $owner, 14 ) === 'mystery', 'unknown level was not preserved' );
visibility_assert( IARF_Profile_Visibility::level( $owner, 15 ) === 'adminsonly', 'unchanged private default was not effective' );
visibility_assert( IARF_Profile_Visibility::level( $owner, 16 ) === 'public', 'stored level on a disabled field was not ignored' );
visibility_assert( IARF_Profile_Visibility::level( $owner, 17 ) === 'friends', 'stored level on an allowed field was not effective' );
visibility_assert( IARF_Profile_Visibility::level( $owner, 18 ) === 'public', 'a field without metas did not use BuddyPress defaults' );

$GLOBALS['visibility_friends_active'] = false;
visibility_assert(
    IARF_Profile_Visibility::relationship( $owner, $friend ) === IARF_Profile_Visibility::MEMBER,
    'friends component off still produced a friend relationship'
);
visibility_assert(
    IARF_Profile_Visibility::hidden_fields( [ $owner ], $friend )[ $owner ] === $expected_hidden[ IARF_Profile_Visibility::MEMBER ],
    'friends component off did not hide the friends level from a friend'
);
visibility_assert(
    IARF_Profile_Visibility::hidden_fields_as( [ $owner ], IARF_Profile_Visibility::FRIEND )[ $owner ] === $expected_hidden[ IARF_Profile_Visibility::MEMBER ],
    'friends component off did not hide the friends level in view-as mode'
);
visibility_assert(
    IARF_Profile_Visibility::hidden_fields( [ $owner ], $owner )[ $owner ] === [] && IARF_Profile_Visibility::hidden_fields( [ $owner ], $administrator )[ $owner ] === [],
    'friends component off changed owner or administrator access'
);
$GLOBALS['visibility_friends_active'] = true;

$GLOBALS['visibility_current_user'] = $member;
visibility_assert( IARF_Profile_Visibility::relationship( $owner, 0 ) === IARF_Profile_Visibility::VISITOR, 'viewer 0 became a logged-in viewer' );
visibility_assert( IARF_Profile_Visibility::hidden_fields( [ $owner ], 0 )[ $owner ] === $expected_hidden[ IARF_Profile_Visibility::VISITOR ], 'viewer 0 saw logged-in fields' );
visibility_assert(
    bp_xprofile_get_hidden_fields_for_user( $owner, 0 ) === $expected_hidden[ IARF_Profile_Visibility::VISITOR ],
    'the BuddyPress filter did not answer for viewer 0 as a visitor'
);
visibility_assert( $GLOBALS['visibility_hidden_calls'] === 1, 'the visibility filter called BuddyPress recursively' );
visibility_assert(
    bp_xprofile_get_hidden_fields_for_user( $owner, $member ) === $expected_hidden[ IARF_Profile_Visibility::MEMBER ],
    'the BuddyPress filter did not match the member rule'
);
visibility_assert( $GLOBALS['visibility_hidden_calls'] === 2, 'the visibility filter called BuddyPress recursively' );

$GLOBALS['visibility_levels'][55] = 'broken';
$malformed = IARF_Profile_Visibility::hidden_fields( [ 55, $owner ], $member );
visibility_assert( $malformed[55] === [ 10, 11, 12, 13, 14, 15, 16, 17, 18 ], 'malformed stored levels did not hide every field for that owner' );
visibility_assert( $malformed[ $owner ] === $expected_hidden[ IARF_Profile_Visibility::MEMBER ], 'malformed stored levels hid fields for another owner' );
unset( $GLOBALS['visibility_levels'][55] );

$GLOBALS['visibility_fail_field_list'] = true;
visibility_fire_action( 'xprofile_fields_saved_field' );
$failed_fields = IARF_Profile_Visibility::hidden_fields( [ $owner ], $member );
visibility_assert( array_key_exists( $owner, $failed_fields ) && null === $failed_fields[ $owner ], 'an unreadable field list looked like nothing hidden' );
visibility_assert( null === IARF_Profile_Visibility::hidden_fields_as( [ $owner ], IARF_Profile_Visibility::MEMBER )[ $owner ], 'an unreadable field list looked like nothing hidden in view-as mode' );
$threw = false;
try {
    IARF_Profile_Visibility::filter_hidden_fields( [], $owner, $member );
} catch ( RuntimeException $error ) {
    $threw = true;
    visibility_assert( 'Profile field visibility is unavailable.' === $error->getMessage(), 'the unreadable field list did not throw a neutral error' );
}
visibility_assert( $threw, 'an unreadable field list returned a hidden-field answer instead of throwing' );
$GLOBALS['visibility_fail_field_list'] = false;

visibility_assert(
    IARF_Profile_Visibility::hidden_fields( [ $owner ], $member )[ $owner ] === $expected_hidden[ IARF_Profile_Visibility::MEMBER ],
    'one failed read was remembered after the database recovered'
);

$GLOBALS['visibility_fail_levels'] = true;
visibility_fire_action( 'xprofile_fields_saved_field' );
$failed_levels = IARF_Profile_Visibility::hidden_fields( [ $owner ], $member );
visibility_assert( [ 10, 11, 12, 13, 14, 15, 16, 17, 18 ] === $failed_levels[ $owner ], 'an unreadable level source did not hide every field except the name' );
$failed_filter = IARF_Profile_Visibility::filter_hidden_fields( [], $owner, $member );
sort( $failed_filter );
visibility_assert( $failed_filter === [ 10, 11, 12, 13, 14, 15, 16, 17, 18 ], 'an unreadable level source did not hide every field except the name' );
$GLOBALS['visibility_fail_levels'] = false;

visibility_fire_action( 'xprofile_fields_saved_field' );
$GLOBALS['visibility_field_list_reads'] = 0;
IARF_Profile_Visibility::hidden_fields( [ $owner ], $member );
visibility_assert( 1 === $GLOBALS['visibility_field_list_reads'], 'fields and settings were not read once per request' );
visibility_fire_action( 'xprofile_fields_saved_field' );
IARF_Profile_Visibility::hidden_fields( [ $owner ], $member );
visibility_assert( 2 === $GLOBALS['visibility_field_list_reads'], 'fields and settings were not read again after a field was saved' );
visibility_fire_action( 'xprofile_fields_deleted_field' );
IARF_Profile_Visibility::hidden_fields( [ $owner ], $member );
visibility_assert( 3 === $GLOBALS['visibility_field_list_reads'], 'fields and settings were not read again after a field was deleted' );

function visibility_query_counts( array $owner_ids ): array {
    visibility_fire_action( 'xprofile_fields_saved_field' );
    $GLOBALS['visibility_field_list_reads'] = 0;
        $GLOBALS['visibility_meta_prime_calls'] = 0;
    $GLOBALS['visibility_meta_fallback_reads'] = 0;
    $GLOBALS['visibility_friend_reads'] = 0;
    $GLOBALS['visibility_meta_primed'] = [];
    $GLOBALS['visibility_current_user'] = 7;
    $result = IARF_Profile_Visibility::hidden_fields( $owner_ids, 7 );
    return [
        'counts' => [
            $GLOBALS['visibility_field_list_reads'],
            $GLOBALS['visibility_meta_prime_calls'],
            $GLOBALS['visibility_meta_fallback_reads'],
            $GLOBALS['visibility_friend_reads'],
        ],
        'result' => $result,
    ];
}

$owners = range( 100, 149 );
foreach ( $owners as $owner_id ) {
    $GLOBALS['visibility_levels'][ $owner_id ] = [ 13 => 'adminsonly' ];
}
$five = visibility_query_counts( array_slice( $owners, 0, 5 ) );
$fifty = visibility_query_counts( $owners );
visibility_assert( $five['counts'] === $fifty['counts'], '5 and 50 owners did not run the same number of reads' );
visibility_assert( $fifty['counts'][1] === 1, 'levels were not primed in one read' );
visibility_assert( $fifty['counts'][2] === 0, 'levels were read per owner instead of from the primed cache' );
visibility_assert( $fifty['counts'][3] === 1, 'friendships were not read once' );
foreach ( $owners as $owner_id ) {
    visibility_assert( in_array( 13, $fifty['result'][ $owner_id ], true ), 'a private stored level was not hidden for an owner in the batch' );
}

// Reading the two settings for a field.
function visibility_settings_field( string $type, int $id, bool $supports, string $default = 'adminsonly', string $custom = 'allowed' ): object {
    return new class( $type, $id, $supports, $default, $custom ) {
        public function __construct( public string $type, public int $id, private bool $supports, private string $default, private string $custom ) {}
        public function field_type_supports( string $support ): bool { return 'allow_custom_visibility' === $support ? $this->supports : true; }
        public function get_default_visibility(): string { return $this->default; }
        public function get_allow_custom_visibility(): string { return $this->custom; }
    };
}
$GLOBALS['visibility_field_meta'] = [];
visibility_assert(
    [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ] === IARF_Profile_Visibility::settings( visibility_settings_field( 'wp-biography', 60, false ) ),
    'biography settings without stored meta must fall back to public and disabled'
);
$GLOBALS['visibility_field_meta'][61] = [ 'default_visibility' => [ 'friends' ], 'allow_custom_visibility' => [ 'allowed' ] ];
visibility_assert(
    [ 'default_visibility' => 'friends', 'allow_custom_visibility' => 'allowed' ] === IARF_Profile_Visibility::settings( visibility_settings_field( 'wp-biography', 61, false ) ),
    'biography settings must read stored meta'
);
$GLOBALS['visibility_field_meta'][62] = [ 'default_visibility' => [ 'mystery' ], 'allow_custom_visibility' => [ 'sometimes' ] ];
visibility_assert(
    [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ] === IARF_Profile_Visibility::settings( visibility_settings_field( 'wp-biography', 62, false ) ),
    'biography settings must fall back from unknown stored values'
);
$GLOBALS['visibility_field_meta'][63] = [ 'default_visibility' => [ 'loggedin' ], 'allow_custom_visibility' => [ 'allowed' ] ];
visibility_assert(
    [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ] === IARF_Profile_Visibility::settings( visibility_settings_field( 'wp-textbox', 63, false ) ),
    'wp-textbox must stay public and fixed whatever meta is stored'
);
visibility_assert(
    [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'allowed' ] === IARF_Profile_Visibility::settings( visibility_settings_field( 'textbox', 64, true ) ),
    'supported field types must keep BuddyPress answers'
);
$GLOBALS['visibility_field_meta'] = [];

// The field list agrees with the settings for WordPress-backed fields.
$GLOBALS['visibility_fields'][30] = [ 'default_visibility' => 'friends', 'allow_custom_visibility' => 'allowed' ];
$GLOBALS['visibility_field_types'][30] = 'wp-biography';
$GLOBALS['visibility_fields'][31] = [];
$GLOBALS['visibility_field_types'][31] = 'wp-biography';
$GLOBALS['visibility_fields'][32] = [ 'default_visibility' => 'loggedin', 'allow_custom_visibility' => 'allowed' ];
$GLOBALS['visibility_field_types'][32] = 'wp-biography';
$GLOBALS['visibility_fields'][33] = [ 'default_visibility' => 'mystery', 'allow_custom_visibility' => 'sometimes' ];
$GLOBALS['visibility_field_types'][33] = 'wp-biography';
$GLOBALS['visibility_fields'][34] = [ 'default_visibility' => 'loggedin', 'allow_custom_visibility' => 'allowed' ];
$GLOBALS['visibility_field_types'][34] = 'wp-textbox';
$GLOBALS['visibility_fields'][35] = [ 'default_visibility' => 'friends', 'allow_custom_visibility' => 'disabled' ];
$GLOBALS['visibility_field_types'][35] = 'wp-biography';
$GLOBALS['visibility_levels'][$owner][30] = 'adminsonly';
$GLOBALS['visibility_levels'][$owner][31] = 'adminsonly';
$GLOBALS['visibility_levels'][$owner][32] = 'adminsonly';
$GLOBALS['visibility_levels'][$owner][33] = 'adminsonly';
$GLOBALS['visibility_levels'][$owner][34] = 'adminsonly';
$GLOBALS['visibility_levels'][$owner][35] = 'adminsonly';
visibility_fire_action( 'xprofile_fields_saved_field' );
visibility_assert( str_contains( $GLOBALS['visibility_field_query'], 'f.type' ), 'the visibility field query must select the field type' );
visibility_assert( 'adminsonly' === IARF_Profile_Visibility::level( $owner, 30 ), 'an allowed biography must use a stored level' );
visibility_assert( 'public' === IARF_Profile_Visibility::level( $owner, 31 ), 'a biography without meta must be fixed at public' );
visibility_assert( 'adminsonly' === IARF_Profile_Visibility::level( $owner, 32 ), 'a biography with allowed custom visibility must use a stored level' );
visibility_assert( 'public' === IARF_Profile_Visibility::level( $owner, 33 ), 'a biography with unknown meta must fall back to public and disabled' );
visibility_assert( 'public' === IARF_Profile_Visibility::level( $owner, 34 ), 'a wp-textbox must always be public and fixed whatever is stored' );
visibility_assert( 'friends' === IARF_Profile_Visibility::level( $owner, 35 ), 'a fixed biography must use its stored default' );
foreach ( [ 30, 31, 32, 33, 34, 35 ] as $biography_field_id ) {
    unset( $GLOBALS['visibility_fields'][ $biography_field_id ], $GLOBALS['visibility_field_types'][ $biography_field_id ], $GLOBALS['visibility_levels'][ $owner ][ $biography_field_id ] );
}
visibility_fire_action( 'xprofile_fields_saved_field' );

// Counting stored levels for one field, against a default.
$GLOBALS['visibility_usermeta_rows'] = [
    [ 'meta_key' => 'bp_xprofile_visibility_levels', 'meta_value' => serialize( [ 5 => 'adminsonly' ] ) ],
    [ 'meta_key' => 'bp_xprofile_visibility_levels', 'meta_value' => serialize( [ 15 => 'adminsonly' ] ) ],
    [ 'meta_key' => 'bp_xprofile_visibility_levels', 'meta_value' => serialize( [ 5 => 'public' ] ) ],
    [ 'meta_key' => 'bp_xprofile_visibility_levels', 'meta_value' => serialize( [ 5 => 'friends', 15 => 'friends' ] ) ],
    [ 'meta_key' => 'bp_xprofile_visibility_levels', 'meta_value' => serialize( [ 5 => 'mystery' ] ) ],
    [ 'meta_key' => 'other_key', 'meta_value' => serialize( [ 5 => 'adminsonly' ] ) ],
];
$GLOBALS['visibility_esc_like_calls'] = 0;
$GLOBALS['wpdb']->choice_queries = 0;
visibility_assert( 2 === IARF_Profile_Visibility::stored_choices( 5, 'public' ), 'stored choices must count field 5 and never field 15 or unknown levels' );
visibility_assert( 1 === $GLOBALS['wpdb']->choice_queries && $GLOBALS['visibility_esc_like_calls'] > 0 && str_contains( $GLOBALS['wpdb']->choice_query, 'COUNT(*)' ) && str_contains( $GLOBALS['wpdb']->choice_query, 'wp_usermeta' ), 'stored choices must use one prepared COUNT query with escaped patterns' );
visibility_assert( 2 === IARF_Profile_Visibility::stored_choices( 15, 'public' ), 'stored choices must count field 15 without matching field 5' );
visibility_assert( 2 === IARF_Profile_Visibility::stored_choices( 5, 'adminsonly' ), 'stored choices must exclude only the matching default level' );
visibility_assert( 1 === IARF_Profile_Visibility::stored_choices( 15, 'friends' ), 'stored choices must exclude only the matching default level for field 15' );
$GLOBALS['wpdb']->fail_choices = true;
visibility_assert( null === IARF_Profile_Visibility::stored_choices( 5, 'public' ), 'stored choices must return null on a database error' );
$GLOBALS['wpdb']->fail_choices = false;
$GLOBALS['wpdb']->last_error = '';
$GLOBALS['visibility_usermeta_rows'] = [];

echo "Profile visibility test passed.\n";
