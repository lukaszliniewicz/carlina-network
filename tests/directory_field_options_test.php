<?php
require __DIR__ . '/directory_runtime_fixture.php';

$options = new IARF_Directory_Field_Options();
$region = dr_field( 'community.region', 15 );
$category = dr_field( 'community.category', 17 );
$GLOBALS['dr_queries'] = [];
$observed = $options->observed_fields( [ 'community.region' => $region, 'community.category' => $category ] );
dr_assert( [ 'Alpha', 'Individual member', 'Not a member museum' ] === $observed['community.region'], 'Observed region options did not exclude hidden, pending or inactive owners' );
dr_assert( [ 'Museum', 'Work' ] === $observed['community.category'], 'Observed category options changed' );
$data_queries = array_values( array_filter( $GLOBALS['dr_queries'], static fn( $entry ) => str_contains( $entry['sql'], 'FROM wp_bp_xprofile_data d' ) ) );
dr_assert( 1 === count( $data_queries ), 'Options were not read in one query for all filter fields' );
$sql = $data_queries[0]['sql'];
dr_assert( str_contains( $sql, 'd.field_id IN (%d,%d)' ) && str_contains( $sql, 'IN (SELECT u.ID FROM wp_users u WHERE' ), 'Options query lost the field batch or status subquery' );
dr_assert( ! str_contains( $sql, 'NOT IN' ), 'Options query embedded an exclusion ID list' );

$GLOBALS['dr_queries'] = [];
$counts = $options->observed_counts( [ 'community.region' => $region, 'community.category' => $category ] );
dr_assert( [ 'Alpha' => 1, 'Individual member' => 1, 'Not a member museum' => 1 ] === $counts['community.region'], 'Option member counts were wrong' );
dr_assert( 1 === count( array_filter( $GLOBALS['dr_queries'], static fn( $entry ) => str_contains( $entry['sql'], 'FROM wp_bp_xprofile_data d' ) ) ), 'Counts were not read in one query' );

$tags = dr_field( 'community.tags', 20 );
$tags['kind'] = 'multi_choice';
$tags['choices'] = [ [ 'value' => 'Norwegian', 'label' => 'Norwegian' ], [ 'value' => 'Norwegian Nynorsk', 'label' => 'Norwegian Nynorsk' ], [ 'value' => "O'Hara", 'label' => "O'Hara" ], [ 'value' => 'R&amp;D', 'label' => 'R&D' ], [ 'value' => '日本語', 'label' => '日本語' ] ];
$GLOBALS['dr_meta'][20] = [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ];
dr_fire_action( 'xprofile_fields_saved_field' );
$GLOBALS['dr_values'][20] = [
    1 => serialize( [ 'Norwegian', '日本語' ] ),
    5 => serialize( [ 'Norwegian', 'Norwegian Nynorsk', 'Norwegian' ] ),
    6 => serialize( [ 'Norwegian Nynorsk', "O'Hara" ] ),
    2 => serialize( [ 'Norwegian', 'Hidden' ] ),
];
$GLOBALS['dr_visibility_levels'][2][20] = 'adminsonly';
$GLOBALS['dr_queries'] = [];
$tag_counts = $options->observed_counts( [ 'community.tags' => $tags ] );
dr_assert( 2 === $tag_counts['community.tags']['Norwegian'] && 1 === $tag_counts['community.tags']['日本語'] && 2 === $tag_counts['community.tags']['Norwegian Nynorsk'] && 1 === $tag_counts['community.tags']["O'Hara"] && 4 === count( $tag_counts['community.tags'] ), 'Multiple-choice elements were not counted once per member or hidden answers counted' );
dr_assert( 1 === count( array_filter( $GLOBALS['dr_queries'], static fn( $entry ) => str_contains( $entry['sql'], 'FROM wp_bp_xprofile_data d' ) ) ), 'Multiple-choice options used more than one query' );
$tag_values = $options->observed_fields( [ 'community.tags' => $tags ] );
dr_assert( [ "O'Hara", 'Norwegian', 'Norwegian Nynorsk', '日本語' ] === $tag_values['community.tags'] || [ 'Norwegian', 'Norwegian Nynorsk', "O'Hara", '日本語' ] === $tag_values['community.tags'], 'Multiple-choice observed values lost elements' );
unset( $GLOBALS['dr_values'][20], $GLOBALS['dr_meta'][20], $GLOBALS['dr_visibility_levels'][2][20] );

$GLOBALS['dr_inactive_ids'] = array_merge( range( 1000, 11000 ), [ 4, 8 ] );
$GLOBALS['dr_queries'] = [];
$large = $options->observed_fields( [ 'community.region' => $region ] );
dr_assert( is_array( $large['community.region'] ) && [ 'Alpha', 'Individual member', 'Not a member museum' ] === $large['community.region'], 'Many inactive accounts broke option observation' );
$large_queries = array_values( array_filter( $GLOBALS['dr_queries'], static fn( $entry ) => str_contains( $entry['sql'], 'FROM wp_bp_xprofile_data d' ) ) );
dr_assert( 1 === count( $large_queries ) && 1 === count( $large_queries[0]['args'] ), 'Option query was not bounded to filter fields' );
$GLOBALS['dr_inactive_ids'] = [ 4, 8 ];

$GLOBALS['dr_viewer'] = 99;
$admin = $options->observed_fields( [ 'community.region' => $region ] );
dr_assert( in_array( 'Private', $admin['community.region'], true ) && in_array( 'Pending', $admin['community.region'], true ), 'Administrator lost native option visibility' );
$GLOBALS['dr_viewer'] = 7;

$foreign = static function( $hidden, $owner, $viewer ) {
    return [ 15, 16 ];
};
add_filter( 'bp_xprofile_get_hidden_fields_for_user', $foreign, 10, 3 );
$GLOBALS['dr_queries'] = [];
$blocked = $options->observed_fields( [ 'community.region' => $region ] );
remove_filter( 'bp_xprofile_get_hidden_fields_for_user', $foreign, 10 );
dr_assert( is_wp_error( $blocked['community.region'] ) && 'directory_filter_unavailable' === $blocked['community.region']->get_error_code(), 'Foreign hidden-field filter did not fail closed' );
dr_assert( [] === $GLOBALS['dr_queries'], 'Foreign hidden-field filter still queried options' );

echo "Directory field options test passed.\n";
