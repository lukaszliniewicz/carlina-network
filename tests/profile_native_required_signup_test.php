<?php

declare(strict_types=1);

// The required profile fields of a new installation, such as BuddyPress's Name, may be used at registration. The
// installation writes that default once, with its approval cutoff. An installation that already has a cutoff keeps the
// fields it has, and a field with a stored policy keeps that policy. The catalogue and the install step run as they are.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['profile_options'] = [];

function get_option( $key, $default = false ) {
    return array_key_exists( $key, $GLOBALS['profile_options'] ) ? $GLOBALS['profile_options'][ $key ] : $default;
}
function add_option( $key, $value, $deprecated = '', $autoload = true ): bool {
    if ( array_key_exists( $key, $GLOBALS['profile_options'] ) ) {
        return false;
    }
    $GLOBALS['profile_options'][ $key ] = $value;
    return true;
}

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( string $text, string $domain = 'default' ): string { return $text; }

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles';
require $root . '/class-registration-access-policy.php';
require $root . '/class-profile-configuration-store.php';
require $root . '/class-buddypress-field-adapter.php';
require $root . '/choices/class-profile-choice-sources.php';
require $root . '/choices/class-profile-choice-policy.php';
require $root . '/class-profile-field-catalogue.php';

function native_signup_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Native required signup test failed: {$message}\n" );
        exit( 1 );
    }
}

function native_field( int $field_id, string $name, bool $required ): array {
    return [
        'source'            => [ 'provider' => 'buddypress', 'field_id' => $field_id ],
        'name'              => $name,
        'description'       => '',
        'group'             => 'Base',
        'order'             => $field_id,
        'native_type'       => 'textbox',
        'kind'              => 'text',
        'native_required'   => $required,
        'supports_required' => true,
        'supports_options'  => false,
        'choices'           => [],
        'visibility'        => 'public',
        'member_types'      => [],
        'wp_user_key'       => null,
    ];
}

/** The contexts the catalogue gives a field with no stored policy, for a site in the given option state. */
function native_signup_contexts( array $options, string $field_key, array $policies = [], array $bindings = [] ): array {
    $GLOBALS['profile_options'] = $options;
    $native = [
        'fields'          => [ native_field( 1, 'Name', true ), native_field( 2, 'Town', false ) ],
        'native_signature' => 'signature-1',
    ];
    $configuration = [
        'schema_version' => 1,
        'bindings'       => $bindings,
        'policies'       => $policies,
        'registration'   => [ 'draft' => null, 'active_revision' => null ],
    ];
    $adapter = ( new ReflectionClass( IARF_BuddyPress_Field_Adapter::class ) )->newInstanceWithoutConstructor();
    // The production site passes the stored stamp in; this reads the same stored value.
    $catalogue = new IARF_Profile_Field_Catalogue(
        new IARF_Profile_Configuration_Store( null ),
        $adapter,
        null,
        '1' === (string) get_option( 'iarf_profile_native_required_at_signup_v1', '' )
    );
    $projected = $catalogue->project_configuration( $configuration, $native, 'revision-1' );
    native_signup_assert( ! is_wp_error( $projected ), 'the configuration projects: ' . ( is_wp_error( $projected ) ? $projected->get_error_code() : '' ) );
    return $projected['fields'][ $field_key ]['policy']['edit_contexts'];
}

// The stored option name: a site writes it at installation, so the test names it literally.
$stamp = 'iarf_profile_native_required_at_signup_v1';
$established = [ IARF_Registration_Access_Policy::CUTOFF_OPTION => '2026-07-01 09:00:00' ];

native_signup_assert(
    native_signup_contexts( $established, 'buddypress.1' ) === [ 'profile', 'admin' ],
    'an established installation keeps the default contexts for its required field'
);
native_signup_assert(
    native_signup_contexts( $established + [ $stamp => '1' ], 'buddypress.1' ) === [ 'profile', 'admin', 'registration' ],
    'the stamp gives a required field the registration context'
);
native_signup_assert(
    native_signup_contexts( $established + [ $stamp => '1' ], 'buddypress.2' ) === [ 'profile', 'admin' ],
    'an optional field does not gain the registration context'
);
native_signup_assert(
    native_signup_contexts(
        $established + [ $stamp => '1' ],
        'name_field',
        [ 'name_field' => [ 'enabled' => true, 'archived' => false, 'edit_contexts' => [ 'profile' ], 'validation' => [ 'format' => 'native' ] ] ],
        [ 'name_field' => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => null ] ]
    ) === [ 'profile' ],
    'a stored policy for the field wins over the default'
);

$GLOBALS['profile_options'] = [];
native_signup_assert( true === IARF_Registration_Access_Policy::install(), 'a new installation installs' );
native_signup_assert( true === IARF_Registration_Access_Policy::native_required_at_signup(), 'the install step writes the stamp the catalogue reads' );
native_signup_assert(
    '1' === get_option( $stamp ) && is_string( get_option( IARF_Registration_Access_Policy::CUTOFF_OPTION ) ),
    'a new installation writes the cutoff and the stamp'
);

$GLOBALS['profile_options'] = $established;
native_signup_assert( true === IARF_Registration_Access_Policy::install(), 'an established installation keeps its cutoff' );
native_signup_assert( ! array_key_exists( $stamp, $GLOBALS['profile_options'] ), 'an established installation gets no stamp' );

// An older site may lack the cutoff too. A stored profile configuration marks it as established, so it gets no stamp.
$GLOBALS['profile_options'] = [ IARF_Profile_Configuration_Store::OPTION => '{"schema_version":1}' ];
native_signup_assert( true === IARF_Registration_Access_Policy::install(), 'an older site without a cutoff can still install' );
native_signup_assert(
    ! array_key_exists( $stamp, $GLOBALS['profile_options'] ) && is_string( get_option( IARF_Registration_Access_Policy::CUTOFF_OPTION ) ),
    'an older site with a stored configuration gets no stamp'
);

echo "Native required signup test passed.\n";
