<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }
require __DIR__ . '/directory_runtime_fixture.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require_once __DIR__ . '/fixtures/example-profile-preset.php';
$settings = new DirectoryRuntimeSettings();
$context = $settings->context;
$compile = static fn( $composition, $catalogue, $logged_in = true, $observed = [] ) => IARF_Directory_Schema::compile( $composition, $catalogue, $context['member_types'], $logged_in, $observed );
$schema = $compile( $context['composition'], $context['catalogue'] );
dr_assert( 'Region' === $schema['filters'][0]['label'] && 'Declared Alpha' === $schema['filters'][0]['options'][0]['label'], 'Inherited field/declared choice labels failed' );
dr_assert( [ 'Alpha' ] === array_column( $schema['filters'][0]['options'], 'value' ), 'Exact configured sentinel was not excluded' );
$observed = [ 'community.region' => [ 'Historical choice', 'Not a member museum', 'Individual member', 'Alpha', 'Alpha' ] ];
$runtime = $compile( $context['composition'], $context['catalogue'], true, $observed );
dr_assert( [ 'Alpha', 'Historical choice', 'Not a member museum' ] === array_column( $runtime['filters'][0]['options'], 'value' ), 'Observed literals were rewritten, substring-matched, or duplicated' );
dr_assert( [ 'Declared Alpha', 'Historical choice', 'Museum' ] === array_column( $runtime['filters'][0]['options'], 'label' ), 'Observed options were not sorted by shown label' );
dr_assert( 1 === $runtime['filters'][0]['options'][2]['count'], 'Observed count missing or duplicated' );
dr_assert( [] === $compile( $context['composition'], $context['catalogue'], true, [ 'community.region' => [ 'Alpha' => 0 ] ] )['filters'][0]['options'], 'Zero-count option remained' );
dr_assert( 'Museum' === $runtime['filters'][0]['options'][2]['label'], 'Exact label mapping missing' );
dr_assert( [] === $compile( $context['composition'], $context['catalogue'], true, [ 'community.region' => [] ] )['filters'][0]['options'], 'Empty observation fell back to declared choices' );
dr_assert( $runtime['revision'] !== $schema['revision'], 'Options did not change schema revision' );
dr_assert( $schema === $compile( $context['composition'], $context['catalogue'] ), 'Compiler not deterministic' );
dr_assert( [] === $GLOBALS['dr_reads'] && 0 === $GLOBALS['dr_dispatches'], 'Pure compiler read members' );

$catalogue = $context['catalogue'];
$catalogue['fields']['community.region']['visibility']['default_visibility'] = 'loggedin';
dr_assert( [] === $compile( $context['composition'], $catalogue, false )['filters'], 'Guest metadata exposed logged-in field' );
dr_assert( 1 === count( $compile( $context['composition'], $catalogue )['filters'] ), 'Logged-in audience lost logged-in field' );
$GLOBALS['dr_viewer'] = 99;
$catalogue['fields']['community.region']['visibility']['default_visibility'] = 'adminsonly';
dr_assert( [] === $compile( $context['composition'], $catalogue )['filters'], 'Administrator metadata bypass' );
$GLOBALS['dr_viewer'] = 7;
foreach ( [ [ 'policy', 'enabled', false ], [ 'policy', 'archived', true ] ] as [ $section, $key, $value ] ) {
    $catalogue = $context['catalogue']; $catalogue['fields']['community.region'][ $section ][ $key ] = $value;
    $result = $compile( $context['composition'], $catalogue );
    dr_assert( [] === $result['filters'] && 'community.bio' === $result['details'][0]['field_key'], 'Unavailable field remained projected' );
}
$catalogue = $context['catalogue'];
$catalogue['fields']['community.region']['member_types'] = [ 'member' ];
dr_assert( [] === $compile( $context['composition'], $catalogue )['filters'], 'Restricted field appeared as filter' );
$catalogue['fields']['community.region']['member_types'] = [];
$catalogue['fields']['community.region']['kind'] = 'multi_choice';
dr_assert( 1 === count( $compile( $context['composition'], $catalogue )['filters'] ) && 2 === count( $compile( $context['composition'], $catalogue )['details'] ), 'Multi-choice filter/projection boundary incorrect' );
$catalogue['fields']['community.region']['kind'] = 'text';
dr_assert( 1 === count( $compile( $context['composition'], $catalogue )['filters'] ), 'Finite choice text not supported' );
$catalogue['fields']['community.region']['choices'] = [];
dr_assert( [] === $compile( $context['composition'], $catalogue )['filters'], 'Free text accepted as finite filter' );

$catalogue = $context['catalogue'];
$catalogue['fields']['community.region']['semantic_role'] = 'country';
dr_assert( 'country' === $compile( $context['composition'], $catalogue )['filters'][0]['url_alias'], 'Unique configured role lost alias' );
$catalogue['fields']['second.country'] = dr_field( 'second.country', 18, 'country' );
dr_assert( null === $compile( $context['composition'], $catalogue )['filters'][0]['url_alias'], 'Ambiguous role exposed alias' );
$catalogue = $context['catalogue'];
$catalogue['fields']['community.region']['choices'] = [ [ 'value' => '0', 'label' => 'Zero' ] ];
dr_assert( '0' === $compile( $context['composition'], $catalogue )['filters'][0]['options'][0]['value'], 'Numeric stored literal lost string identity' );

$counted = $compile( $context['composition'], $catalogue, true, [ 'community.region' => [ '2024' => 3, '0' => 2 ] ] )['filters'][0]['options'];
dr_assert( [ [ '2024', 3 ], [ '0', 2 ] ] === array_map( static fn( $option ) => [ $option['value'], $option['count'] ], $counted ), 'A numeric answer was lost when counted' );
dr_assert( 2 === $compile( $context['composition'], $catalogue, true, [ 'community.region' => [ '0' => 2 ] ] )['filters'][0]['options'][0]['count'], 'A field whose only answer is 0 lost its option' );
dr_assert( [ '2024' ] === IARF_Directory_Answer_Match::answer_forms( [ '2024' ] ), 'A numeric answer became a number' );

// The preset's policy stays in the preset; the generic compiler only executes exact literals.
$catalogue = [ 'fields' => [ 'iarf.chapter' => dr_field( 'iarf.chapter', 15, 'chapter' ), 'iarf.organisation' => dr_field( 'iarf.organisation', 17, 'organisation' ) ] ];
$preset = Example_Profile_Preset::directory_composition( $catalogue, [] );
$sentinel = Example_Profile_Preset::membership_literals()['legacy_chapter_only'];
$result = IARF_Directory_Schema::compile( $preset, $catalogue, [], true, [ 'iarf.chapter' => [ $sentinel, $sentinel . ' museum', 'Historical Chapter' ], 'iarf.organisation' => [ "I'm an individual member", "I'm an individual member museum", 'Historical Organisation' ] ] );
dr_assert( [ 'Historical Chapter', $sentinel . ' museum' ] === array_column( $result['filters'][0]['options'], 'value' ), 'Historical chapter exactness failed or options were not sorted by label' );
dr_assert( [ 'Historical Organisation', "I'm an individual member museum" ] === array_column( $result['filters'][1]['options'], 'value' ), 'Organisation exactness failed or options were not sorted by label' );
dr_assert( is_wp_error( $compile( [ 'schema_version' => 1 ], $context['catalogue'] ) ), 'Malformed composition accepted' );
$empty = $compile( IARF_Directory_Configuration::empty(), [ 'fields' => [] ] );
dr_assert( [] === $empty['filters'] && [] === $empty['details'] && [] === $empty['member_types'], 'Generic empty schema invented fields or member types' );
echo "Directory schema test passed.\n";
