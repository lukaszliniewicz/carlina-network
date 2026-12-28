<?php

declare(strict_types=1);

require_once __DIR__ . '/fixture-cli-case.php';
global $argv;
$visibility_test_mode = iarf_test_fixture_case(
	array_slice( $argv, 1 ),
	'public_fallback',
	array( 'public_fallback', 'no_visibility_api' )
);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['member_visibility_reads'] = [];
$GLOBALS['member_visibility_hooks'] = [];

final class MemberVisibilityWpdb {
    public array $args = [];
    public array $fields = [
        'Country' => 15,
        'Chapter' => 17,
        'Member Organisation' => 27,
        'Function' => 14,
        'Biography' => 13,
    ];
    public function prepare( $query, ...$args ) {
        $this->args = $args;
        return (string) $query;
    }
    public function get_var( $query ) {
        foreach ( $this->args as $name ) {
            if ( isset( $this->fields[ $name ] ) ) return $this->fields[ $name ];
        }
        return null;
    }
}

$GLOBALS['wpdb'] = new MemberVisibilityWpdb();
function buddypress() {
    return (object) [ 'profile' => (object) [ 'table_name_fields' => 'wp_bp_xprofile_fields' ] ];
}
function add_filter( ...$args ) { return true; }
function add_action( $hook, $callback ) {
    $GLOBALS['member_visibility_hooks'][ $hook ] = $callback;
    return true;
}
function get_current_user_id() { return 7; }
function iarf_user_is_site_administrator( $user_id ) { return (int) $user_id === 99; }
function xprofile_get_field_data( $field, $user_id ) {
    $GLOBALS['member_visibility_reads'][] = [ $field, (int) $user_id ];
    return is_numeric( $field ) ? 'value-' . (int) $field : 'fallback-' . $field;
}
if ( 'no_visibility_api' !== $visibility_test_mode ) {
    function xprofile_get_field_visibility_level( $field_id, $user_id ) {
        return in_array( (int) $field_id, [ 15, 13 ], true ) ? 'public' : 'loggedin';
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/helpers.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php';

function member_visibility_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Member directory visibility test failed: {$message}\n" );
        exit( 1 );
    }
}

member_visibility_assert( ! function_exists( 'bp_xprofile_get_hidden_fields_for_user' ), 'test must exercise the missing BuddyPress visibility API path' );

$viewer = ( new ReflectionFunction( 'iarf_get_extended_member_data' ) )->getParameters()[1];
member_visibility_assert( ! $viewer->isOptional() && ! $viewer->allowsNull(), 'profile values can be read without naming a viewer' );
$self = iarf_get_extended_member_data( 8, 8 );
member_visibility_assert( $self['chapter'] === 'value-17', 'self viewer was redacted' );
$admin = iarf_get_extended_member_data( 8, 99 );
member_visibility_assert( $admin['organisation'] === 'value-27', 'site administrator was redacted' );

$stranger = iarf_get_extended_member_data( 8, 7 );
if ( 'no_visibility_api' === $visibility_test_mode ) {
    member_visibility_assert(
        $stranger === [
            'country' => false,
            'chapter' => false,
            'organisation' => false,
            'function' => false,
            'bio' => false,
        ],
        'extended values were exposed without either visibility API'
    );
} else {
    member_visibility_assert( $stranger['country'] === 'value-15', 'explicitly public field was not retained as the documented fallback' );
    member_visibility_assert( $stranger['bio'] === 'value-13', 'explicitly public biography was not retained as the documented fallback' );
    member_visibility_assert(
        $stranger['chapter'] === false && $stranger['organisation'] === false && $stranger['function'] === false,
        'non-public fields were exposed by the explicit-public fallback'
    );
}

final class MemberVisibilityResponse {
    public function __construct( private array $data ) {}
    public function get_data() { return $this->data; }
    public function set_data( $data ) { $this->data = $data; }
}
function bp_get_user_has_avatar( $user_id ) { return true; }

$response = new MemberVisibilityResponse( [ 'id' => 8 ] );
IARF_API_Enrichment::instance()->enrich_member( $response, new stdClass(), (object) [ 'ID' => 8 ] );
$enriched = $response->get_data()['iarf_extended'];
if ( 'no_visibility_api' === $visibility_test_mode ) {
    member_visibility_assert( $enriched['country'] === false, 'member enrichment omitted the current viewer and exposed a field' );
} else {
    member_visibility_assert( $enriched['country'] === 'value-15' && $enriched['chapter'] === false, 'member enrichment did not apply the current viewer visibility' );
}

member_visibility_assert( $GLOBALS['member_visibility_reads'] !== [], 'profile values were not read through BuddyPress field data' );
member_visibility_assert(
    ! array_filter( $GLOBALS['member_visibility_reads'], static function( $read ) { return ! is_numeric( $read[0] ); } ),
    'an authoritative field lookup miss caused unsafe name fallback reads'
);

echo "Member directory visibility test passed ({$visibility_test_mode}).\n";
