<?php
require __DIR__ . '/directory_runtime_fixture.php';

$catalogue = new DirectoryRuntimeCatalogue();
$reader = new IARF_Directory_Member_Values( $catalogue );
$region = dr_field( 'community.region', 15 );
$bio = dr_field( 'community.bio', 16 );
$bio['kind'] = 'textarea';

$GLOBALS['dr_queries'] = [];
$values = $reader->values_for( [ 1, 2 ], [ 'community.region' => $region, 'community.bio' => $bio ] );
dr_assert( [ 'Alpha' ] === $values[1]['community.region'] && [ '<b>Visible biography</b>' ] === $values[1]['community.bio'], 'Visible batched values changed' );
dr_assert( [] === $values[2]['community.region'] && [] === $values[2]['community.bio'], 'Hidden owner received values' );
$data_queries = array_values( array_filter( $GLOBALS['dr_queries'], static fn( $entry ) => str_contains( $entry['sql'], 'FROM wp_bp_xprofile_data d' ) ) );
dr_assert( 1 === count( $data_queries ), 'Value reader did not batch fields into one query' );
dr_assert( ! in_array( 2, $data_queries[0]['args'], true ) && in_array( 1, $data_queries[0]['args'], true ), 'Hidden owner was included in the value query' );

$multi = dr_field( 'community.tags', 20 );
$multi['kind'] = 'multi_choice';
$GLOBALS['dr_values'][20] = [ 1 => serialize( [ 'First', 'Second', '', 7 ] ), 2 => serialize( [ 'Hidden' ] ), 3 => serialize( [ 'x' => 'Bad' ] ) ];
$values = $reader->values_for( [ 1, 2, 3 ], [ 'community.tags' => $multi ] );
dr_assert( [ 'First', 'Second' ] === $values[1]['community.tags'] && [ 'Hidden' ] === $values[2]['community.tags'] && [ 'Bad' ] === $values[3]['community.tags'], 'Multi-choice decoding or filtering changed' );

$filter = static function( $value, $field_id, $owner ) {
    return 15 === (int) $field_id && 'Alpha' === $value ? 'Filtered Alpha' : $value;
};
add_filter( 'xprofile_get_field_data', $filter, 10, 3 );
$values = $reader->values_for( [ 1 ], [ 'community.region' => $region ] );
remove_filter( 'xprofile_get_field_data', $filter, 10 );
dr_assert( [ 'Filtered Alpha' ] === $values[1]['community.region'], 'xprofile_get_field_data filter was not applied' );

$biography = dr_field( 'community.wp_bio', 22 );
$biography['kind'] = 'textarea';
$biography['wp_user_key'] = 'description';
$GLOBALS['dr_user_meta'][1]['description'] = 'WordPress biography';
$GLOBALS['dr_values'][22] = [];
$values = $reader->values_for( [ 1 ], [ 'community.wp_bio' => $biography ] );
dr_assert( [ 'WordPress biography' ] === $values[1]['community.wp_bio'], 'WordPress-backed field was not read from user meta' );
$GLOBALS['dr_values'][22][1] = 'Legacy profile row';
$values = $reader->values_for( [ 1 ], [ 'community.wp_bio' => $biography ] );
dr_assert( [ 'Legacy profile row' ] === $values[1]['community.wp_bio'], 'Legacy xprofile row did not win over WordPress backing' );
$website = dr_field( 'community.website', 23 );
$website['kind'] = 'url';
$website['wp_user_key'] = 'user_url';
$GLOBALS['dr_values'][23] = [];
$values = $reader->values_for( [ 1 ], [ 'community.website' => $website ] );
dr_assert( [ 'https://alice.example' ] === $values[1]['community.website'], 'WordPress user_url value changed' );

$missing_for_owner = static function( $hidden, $owner, $viewer ) {
    return 2 === (int) $owner ? null : $hidden;
};
add_filter( 'bp_xprofile_get_hidden_fields_for_user', $missing_for_owner, 10, 3 );
$GLOBALS['dr_queries'] = [];
$values = $reader->values_for( [ 1, 2 ], [ 'community.region' => $region, 'community.bio' => $bio ] );
remove_filter( 'bp_xprofile_get_hidden_fields_for_user', $missing_for_owner, 10 );
dr_assert( [] === $values[2]['community.region'] && [] === $values[2]['community.bio'], 'Missing hidden-field answer did not leave fields out' );
dr_assert( [ 'Alpha' ] === $values[1]['community.region'], 'A missing answer for one member hid another member' );
$data_queries = array_values( array_filter( $GLOBALS['dr_queries'], static fn( $entry ) => str_contains( $entry['sql'], 'FROM wp_bp_xprofile_data d' ) ) );
dr_assert( 1 === count( $data_queries ) && ! in_array( 2, $data_queries[0]['args'], true ), 'Missing hidden-field answer still queried that member' );

$catalogue->applicability['community.region:1'] = false;
$GLOBALS['dr_queries'] = [];
$values = $reader->values_for( [ 1 ], [ 'community.region' => $region ] );
dr_assert( [] === $values[1]['community.region'] && [] === $GLOBALS['dr_queries'], 'Inapplicable field was queried' );
$catalogue->applicability = [];

$GLOBALS['dr_wp_cache'] = [];
$type_queries = $GLOBALS['dr_member_type_queries'];
$values = $reader->values_for( [ 1, 3, 5 ], [ 'community.region' => $region ] );
dr_assert( $type_queries + 1 === $GLOBALS['dr_member_type_queries'], 'Member types were not read in one batch' );
dr_assert( [ 'Alpha' ] === $values[1]['community.region'] && [ 'Pending' ] === $values[3]['community.region'] && [ 'Individual member' ] === $values[5]['community.region'], 'Batched values changed after member type read' );

echo "Directory member values test passed.\n";
