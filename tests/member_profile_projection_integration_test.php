<?php

declare(strict_types=1);

define( 'IARF_MEMBER_PROJECTION_FIXTURE_ONLY', true );
require __DIR__ . '/stage1_member_projection_test.php';

$GLOBALS['projection_locale'] = 'en_US';
$GLOBALS['projection_translations'] = [];
function determine_locale() { return $GLOBALS['projection_locale']; }
function get_locale() { return determine_locale(); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function apply_filters( $hook, $value, ...$args ) {
    if ( 'iarf_site_text' === $hook && 'pl' === ( $args[2] ?? '' ) ) return $GLOBALS['projection_translations'][ $value ] ?? $value;
    return $value;
}
function bp_get_member_type( $user_id, $single = true ) {
    return 2 === (int) $user_id ? [ 'council', 'hidden', 'unknown' ] : [];
}
function bp_get_member_type_object( $slug ) {
    if ( 'council' === $slug ) return (object) [ 'show_label' => true, 'labels' => [ 'singular_name' => 'Council Member' ] ];
    if ( 'hidden' === $slug ) return (object) [ 'show_label' => false, 'labels' => [ 'singular_name' => 'Hidden Type' ] ];
    return false;
}
function member_projection_directory_context(): array {
    $composition = IARF_Directory_Configuration::empty();
    $composition['value_rules'] = [
        [ 'field_key' => 'profile.chapter', 'excluded_values' => [ 'Chapter North' ], 'labels' => [], 'badges' => [
            [ 'value' => 'Chapter North', 'id' => 'north', 'label' => 'North', 'icon' => 'users' ],
            [ 'value' => 'Chapter South', 'id' => 'south', 'label' => 'South', 'icon' => 'users' ],
        ] ],
        [ 'field_key' => 'profile.choice', 'excluded_values' => [ 'Choice one', 'Choice two' ], 'labels' => [], 'badges' => [
            [ 'value' => 'Choice one', 'id' => 'north', 'label' => 'North', 'icon' => 'users' ],
        ] ],
        [ 'field_key' => 'profile.organisation', 'excluded_values' => [], 'labels' => [], 'badges' => [
            [ 'value' => 'Role organisation', 'id' => 'hidden', 'label' => 'Hidden', 'icon' => 'building' ],
        ] ],
    ];
    return [
        'composition' => $composition,
        'catalogue' => [ 'fields' => [
            'profile.chapter' => [ 'field_key' => 'profile.chapter', 'source' => [ 'provider' => 'buddypress', 'field_id' => 14 ] ],
            'profile.choice' => [ 'field_key' => 'profile.choice', 'source' => [ 'provider' => 'buddypress', 'field_id' => 15 ] ],
            'profile.organisation' => [ 'field_key' => 'profile.organisation', 'source' => [ 'provider' => 'buddypress', 'field_id' => 13 ] ],
        ] ],
        'member_types' => [],
    ];
}

function member_projection_fixture_field( int $id, string $name, $raw_value ): Projection_Field {
	$field = new Projection_Field( $id, $name, '', 'textbox', false, '' );
	$field->data->value = $raw_value;
	return $field;
}

$fixture_values = [
	10 => 'Role biography',
	11 => 'role-contact@example.test',
	12 => 0,
	13 => 'Role organisation',
	14 => [ 'Chapter North', 'Chapter South' ],
	15 => [ 'Choice one', 'Choice two' ],
	16 => null,
	17 => 0,
	18 => 'MISLEADING BIO',
	19 => 'MISLEADING ORGANISATION',
	20 => 'misleading-contact@example.test',
];
$fixture_names = [
	10 => 'Earlier summary label',
	11 => 'Private address label',
	12 => 'Former country label',
	13 => 'Private group label',
	14 => 'Chapter field renamed',
	15 => 'Choice list',
	16 => 'Nullable value',
	17 => 'Zero value',
	18 => 'Bio',
	19 => 'Organisation',
	20 => 'Email',
];
$projection_fields = [];
foreach ( $fixture_values as $field_id => $raw_value ) {
	$projection_fields[] = member_projection_fixture_field( $field_id, $fixture_names[ $field_id ], $raw_value );
	$GLOBALS['projection_rendered'][ $field_id ] = 'Rendered field ' . $field_id;
}
$GLOBALS['projection_groups'] = [
	(object) [
		'id' => 8,
		'name' => 'Member information',
		'fields' => $projection_fields,
	],
];
$GLOBALS['projection_hidden'] = [ 10, 11, 13 ];

$projection_stub = new MemberProjectionServiceStub();
$projection_stub->semantics_managed = true;
$projection_stub->decorate_fields = true;
$projection_stub->semantic_roles = [
	10 => 'bio',
	11 => 'profile_email',
	12 => 'country',
	13 => 'organisation',
	14 => 'chapter',
];
$service = new IARF_Member_Service( new IARF_Profile_Manager_Module( $projection_stub ) );

function member_profile_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Member profile projection integration test failed: {$message}\n" );
		exit( 1 );
	}
}

function member_profile_fields( array $profile ): array {
	$fields = [];
	foreach ( $profile['xprofile_groups'] as $group ) {
		foreach ( $group['fields'] as $field ) $fields[(int) $field['id']] = $field;
	}
	return $fields;
}

function member_projection_call_field_ids( array $call ): array {
	$ids = [];
	foreach ( $call['groups'] as $group ) {
		foreach ( $group['fields'] as $field ) $ids[] = (int) $field['id'];
	}
	return $ids;
}

$visible_ids = [ 12, 14, 15, 16, 17, 18, 19, 20 ];
$GLOBALS['projection_current_user'] = 0;
$anonymous = $service->get_full_profile( [ 'slug' => 'approved-member' ] );
member_profile_assert( is_array( $anonymous ), 'anonymous reader receives the approved public profile' );
member_profile_assert( $projection_stub->calls[0]['owner_id'] === 2 && $projection_stub->calls[0]['context'] === 'public', 'anonymous projection receives the target and public context' );
member_profile_assert( member_projection_call_field_ids( $projection_stub->calls[0] ) === $visible_ids, 'anonymous projection receives only fields that survived visibility filtering' );
$anonymous_fields = member_profile_fields( $anonymous );
member_profile_assert(
	! isset( $anonymous['email'], $anonymous['account_email'], $anonymous['profile_email'], $anonymous['profile_catalogue'] )
		&& true === $anonymous['profile_catalogue_available'],
	'anonymous response omits account/contact email and private catalogue tokens'
);
foreach ( $anonymous_fields as $field ) {
	member_profile_assert( ! array_key_exists( 'raw_value', $field ) && ! array_key_exists( 'options', $field ), 'anonymous response omits raw values and options' );
}
member_profile_assert( '' === $anonymous['xprofile']['bio'], 'visible legacy Bio label cannot replace a hidden authoritative bio role' );
member_profile_assert( null === $anonymous['entity_links']['organisation'], 'visible legacy Organisation label cannot replace a hidden authoritative organisation role' );
member_profile_assert( ! array_key_exists( 'profile_email', $anonymous ), 'visible legacy Email label cannot replace a hidden authoritative contact-email role' );
member_profile_assert( [] === $GLOBALS['projection_profile_email_calls'], 'managed semantics do not call the separate legacy profile-email getter' );

$GLOBALS['projection_current_user'] = 7;
$GLOBALS['projection_field_data_calls'] = [];
$stranger = $service->get_full_profile( [ 'slug' => 'approved-member' ] );
member_profile_assert( is_array( $stranger ), 'approved unrelated member receives the public profile' );
member_profile_assert( member_projection_call_field_ids( $projection_stub->calls[1] ) === $visible_ids, 'stranger projection receives only the authorized fields' );
member_profile_assert(
	! isset( $stranger['email'], $stranger['account_email'], $stranger['profile_email'], $stranger['profile_catalogue'] ),
	'stranger response omits account/contact email and private catalogue tokens'
);
foreach ( member_profile_fields( $stranger ) as $field ) {
	member_profile_assert( ! array_key_exists( 'raw_value', $field ) && ! array_key_exists( 'options', $field ), 'stranger response omits raw values and options' );
}
member_profile_assert( '' === $stranger['xprofile']['bio'], 'stranger legacy Bio label cannot substitute for the hidden bio role' );
member_profile_assert( null === $stranger['entity_links']['organisation'], 'stranger legacy Organisation label cannot substitute for the hidden organisation role' );
member_profile_assert( [] === $GLOBALS['projection_profile_email_calls'], 'stranger role projection does not call an additional profile-value getter' );
$expected_public_calls = array_map( static fn( int $id ): array => [ $id, 2 ], $visible_ids );
member_profile_assert( $GLOBALS['projection_field_data_calls'] === $expected_public_calls, 'role summaries use already-projected values without extra field getters' );

$GLOBALS['projection_current_user'] = 2;
$GLOBALS['projection_field_data_calls'] = [];
$owner = $service->get_full_profile( [ 'slug' => 'me' ] );
member_profile_assert( is_array( $owner ), 'owner receives the private profile' );
member_profile_assert( $projection_stub->calls[2]['owner_id'] === 2 && $projection_stub->calls[2]['context'] === 'profile', 'owner projection uses the private profile context' );
$owner_fields = member_profile_fields( $owner );
member_profile_assert(
	$owner['profile_catalogue'] === [ 'catalogue_revision' => 'fixture-revision-1', 'native_signature' => 'fixture-native-signature' ]
		&& true === $owner['profile_catalogue_available']
		&& true === $owner['profile_semantics_managed'],
	'owner receives private catalogue tokens and semantic-authority metadata'
);
member_profile_assert( $owner['email'] === 'private@example.test' && $owner['account_email'] === 'private@example.test', 'owner receives the account email' );
member_profile_assert( $owner['profile_email'] === 'role-contact@example.test', 'renamed profile-email role supplies the contact email' );
member_profile_assert( $owner['xprofile']['bio'] === 'Role biography' && $owner['xprofile']['location'] === '0', 'renamed bio and country roles drive profile summaries' );
member_profile_assert( $owner['entity_links']['chapter'] === 'https://example.test/entity/Chapter%20North%2C%20Chapter%20South', 'renamed chapter role drives the chapter entity link' );
member_profile_assert( $owner['entity_links']['organisation'] === 'https://example.test/entity/Role%20organisation', 'renamed organisation role drives the organisation entity link' );
member_profile_assert( $owner_fields[12]['raw_value'] === 0, 'zero raw values remain zero' );
member_profile_assert( $owner_fields[16]['raw_value'] === null, 'null raw values remain null' );
member_profile_assert( $owner_fields[15]['raw_value'] === [ 'Choice one', 'Choice two' ], 'list raw values remain lists' );
member_profile_assert( $owner_fields[17]['raw_value'] === 0, 'a second numeric zero raw value remains zero' );
member_profile_assert( [] === $GLOBALS['projection_profile_email_calls'], 'owner role projection does not make a separate contact-email getter call' );
$expected_owner_calls = array_map( static fn( int $id ): array => [ $id, 2 ], array_keys( $fixture_values ) );
member_profile_assert( $GLOBALS['projection_field_data_calls'] === $expected_owner_calls, 'owner role summaries use the single initial field-value projection' );

$projection_stub->exception_message = 'PROJECTION_EXCEPTION_SENTINEL';
$GLOBALS['projection_current_user'] = 7;
$GLOBALS['projection_field_data_calls'] = [];
$failed = $service->get_full_profile( [ 'slug' => 'approved-member' ] );
member_profile_assert( is_array( $failed ), 'projection failure retains the authorized public profile' );
member_profile_assert(
	false === $failed['profile_catalogue_available']
		&& true === $failed['profile_semantics_managed']
		&& ! isset( $failed['profile_catalogue'] ),
	'projection failure disables catalogue editing without exposing private tokens'
);
$failed_fields = member_profile_fields( $failed );
member_profile_assert( [] === $failed_fields, 'projection failure shows a member no field, because the retired-field rule cannot run' );
member_profile_assert( false === strpos( var_export( $failed, true ), 'PROJECTION_EXCEPTION_SENTINEL' ), 'projection exception text is not returned' );
member_profile_assert( [] === $GLOBALS['projection_profile_email_calls'], 'projection failure does not trigger a fallback contact-email getter' );
$expected_failed_calls = array_map( static fn( int $id ): array => [ $id, 2 ], $visible_ids );
member_profile_assert( $GLOBALS['projection_field_data_calls'] === $expected_failed_calls, 'failed projection does not refetch visible role values' );

// Membership badges, status fields and member types come from the same directory configuration.
$projection_stub->exception_message = null;
$projection_stub->directory_context = member_projection_directory_context();
$GLOBALS['projection_current_user'] = 0;
$badged_anonymous = $service->get_full_profile( [ 'slug' => 'approved-member' ] );
$GLOBALS['projection_current_user'] = 2;
$badged_owner = $service->get_full_profile( [ 'slug' => 'me' ] );
member_profile_assert( [ 'north', 'south' ] === array_column( $badged_anonymous['member_badges'] ?? [], 'id' ), 'a visible value yields a badge, duplicate badge IDs collapse and hidden values do not' );
member_profile_assert( [ 'north', 'south', 'hidden' ] === array_column( $badged_owner['member_badges'] ?? [], 'id' ), 'the owner sees badges from their own visible values in rule order' );
member_profile_assert( [ 'Council Member' ] === ( $badged_anonymous['member_types_display'] ?? null ), 'member types use directory-card labels and omit hidden and unknown types' );
$anonymous_fields = member_profile_fields( $badged_anonymous );
$owner_fields = member_profile_fields( $badged_owner );
member_profile_assert( true === ( $anonymous_fields[15]['value_is_status'] ?? null ), 'a field whose values are all excluded is marked as status' );
member_profile_assert( ! array_key_exists( 'value_is_status', $anonymous_fields[14] ), 'a field with another value is not marked as status' );
member_profile_assert( ! array_key_exists( 'value_is_status', $owner_fields[13] ), 'a field with no excluded values is not marked as status' );

// Labels use the reader's language through the same localiser as the directory.
$GLOBALS['projection_locale'] = 'pl_PL';
$GLOBALS['projection_translations'] = [ 'North' => 'Północ', 'South' => 'Południe', 'Council Member' => 'Członek Rady' ];
$translated_owner = $service->get_full_profile( [ 'slug' => 'me' ] );
member_profile_assert( [ 'Północ', 'Południe', 'Hidden' ] === array_column( $translated_owner['member_badges'] ?? [], 'label' ), 'badge labels are translated' );
member_profile_assert( [ 'Członek Rady' ] === ( $translated_owner['member_types_display'] ?? null ), 'member type labels are translated' );
$GLOBALS['projection_locale'] = 'en_US';

// An unreadable directory configuration leaves the profile intact without the new keys.
$projection_stub->directory_context = new WP_Error( 'directory_settings_unavailable', 'Directory settings are unavailable.', [ 'status' => 503 ] );
$without_directory = $service->get_full_profile( [ 'slug' => 'me' ] );
member_profile_assert( is_array( $without_directory ) && 'Role biography' === $without_directory['xprofile']['bio'], 'an unreadable configuration still answers the profile' );
member_profile_assert( ! array_key_exists( 'member_badges', $without_directory ) && ! array_key_exists( 'member_types_display', $without_directory ), 'an unreadable configuration omits the new top-level keys' );
foreach ( member_profile_fields( $without_directory ) as $field ) {
    member_profile_assert( ! array_key_exists( 'value_is_status', $field ), 'an unreadable configuration omits status flags' );
}

foreach ( [ 'access-context', 'resource-reference', 'projection-registry' ] as $part ) require_once dirname( __DIR__ ) . "/wp-content/plugins/iarf-network/inc/security/class-{$part}.php";

// The profile page's own parts, from the member's settings to what leaves the server.
// Declared here and not earlier: until this line the site has no Library.
eval( 'final class Free_Library {}' );
$GLOBALS['projection_meta'][2] = [
	'iarf_profile_cover' => 'tide',
	'iarf_profile_books' => [ 'level' => 'adminsonly', 'items' => [ [ 'library_id' => 4, 'why' => 'Yes.' ] ] ],
];
$projection_stub->semantic_roles[18] = 'link.website';
$GLOBALS['projection_groups'][0]->fields[8]->data->value = 'javascript:alert(1)';
$GLOBALS['projection_admins'][9] = true;
$GLOBALS['projection_approved'][9] = true;
$read_as = static function ( int $viewer_id, string $projection = 'member.viewer' ) use ( $service ): array {
	$GLOBALS['projection_current_user'] = $viewer_id;
	return ( new IARF_Projection_Registry() )->project(
		$projection,
		$service->get_full_profile( [ 'slug' => 'approved-member' ] ),
		new IARF_Access_Context( $viewer_id, $viewer_id > 0 ? 'approved' : 'anonymous', 9 === $viewer_id ? [ 'manage_options' ] : [] ),
		new IARF_Resource_Reference( 'member', 2 )
	);
};
$own = $read_as( 2 );
member_profile_assert( [ 'art' => 'tide' ] === $own['cover'], 'the chosen cover reaches its owner' );
member_profile_assert( [ [ 'library_id' => 4, 'why' => 'Yes.' ] ] === $own['recommended_books']['items'] && 'adminsonly' === $own['recommended_books']['visibility']['level'], 'the owner sees the list and who sees it' );
member_profile_assert( '' === member_profile_fields( $own )[18]['value'] && 'javascript:alert(1)' === member_profile_fields( $own )[18]['raw_value'], 'an unsafe stored address is no link, and its owner can still correct it' );
$other = $read_as( 7 );
member_profile_assert( [ 'art' => 'tide' ] === $other['cover'] && ! isset( $other['recommended_books'] ), 'another member sees the cover and not a list kept for administrators' );
member_profile_assert( '' === member_profile_fields( $other )[18]['value'], 'an unsafe stored address reaches nobody' );
member_profile_assert( false === $read_as( 9 )['recommended_books']['visibility']['can_change'], 'an administrator sees the list and its level' );
$GLOBALS['projection_groups'][0]->fields[8]->data->value = 'Example.org/About';
$older = $read_as( 7 );
member_profile_assert( 'https://example.org/About' === member_profile_fields( $older )[18]['value'], 'an older harmless address is shown the way it would be stored today' );
$GLOBALS['projection_meta'][2]['iarf_profile_books']['level'] = 'loggedin';
member_profile_assert( [ 'items' => [ [ 'library_id' => 4, 'why' => 'Yes.' ] ] ] === $read_as( 7 )['recommended_books'], 'a list for members reaches them without its level' );
foreach ( [ 'member.viewer', 'member.public' ] as $projection ) {
	$visitor = $read_as( 0, $projection );
	member_profile_assert( ! isset( $visitor['recommended_books'] ) && ! isset( $visitor['cover'] ), 'a visitor gets neither' );
}

$picture_cover = [
	'picture' => [
		'url'    => 'https://example.test/wp-json/iarf/v1/assets/11111111-1111-4111-8111-111111111111/2400?viewer=7',
		'srcset' => 'https://example.test/wp-json/iarf/v1/assets/11111111-1111-4111-8111-111111111111/640 640w',
		'width'  => 2400,
		'height' => 800,
		'x'      => 45,
		'y'      => 55.5,
	],
];
$projected_picture = IARF_Profile_Page_Projection::add( [], [ 'cover' => $picture_cover ], false );
member_profile_assert( $picture_cover === $projected_picture['cover'], 'the exact picture cover shape reaches a signed-in viewer' );
foreach ( [
	'missing field' => [ 'picture' => array_diff_key( $picture_cover['picture'], [ 'srcset' => true ] ) ],
	'extra field' => [ 'picture' => $picture_cover['picture'] + [ 'extra' => true ] ],
	'bad width' => [ 'picture' => [ 'width' => '2400' ] + $picture_cover['picture'] ],
	'position outside' => [ 'picture' => [ 'x' => 101 ] + $picture_cover['picture'] ],
	'both kinds' => $picture_cover + [ 'art' => 'tide' ],
	'unknown kind' => [ 'photo' => [] ],
] as $label => $picture ) {
	$malformed = IARF_Profile_Page_Projection::add( [], [ 'cover' => $picture ], false );
	member_profile_assert( null === $malformed['cover'], 'a cover outside the known shapes is withheld: ' . $label );
}
$malformed_art = IARF_Profile_Page_Projection::add( [], [ 'cover' => [ 'art' => 'tide', 'extra' => true ] ], false );
member_profile_assert( null === $malformed_art['cover'], 'a drawing cover with extra fields is withheld' );

echo "Member profile projection integration test passed.\n";
