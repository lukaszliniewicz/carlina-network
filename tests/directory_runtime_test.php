<?php
require __DIR__ . '/directory_runtime_fixture.php';
$settings = new DirectoryRuntimeSettings();
$catalogue = new DirectoryRuntimeCatalogue();
$query = new IARF_Directory_Member_Query();
$values = new IARF_Directory_Member_Values( $catalogue );
$service = new IARF_Directory_Service( $settings, $catalogue, $values, null, $query );

if ( 'missing_wp_user_query' === $GLOBALS['dr_mode'] ) {
    $failure = $query->members( [ 'search' => 'Bob' ], [] );
    dr_assert( is_wp_error( $failure ) && 'member_identity_search_unavailable' === $failure->get_error_code() && 503 === $failure->get_error_data()['status'], 'Missing identity-query authority did not fail closed' );
    dr_assert( 0 === $GLOBALS['dr_status_sql_calls'] && [] === $GLOBALS['dr_uid_clauses'], 'Missing identity-query authority reached status or query clauses' );
    $request = new WP_REST_Request( 'GET', '/buddypress/v1/members' );
    $request->set_param( 'search', 'Bob' );
    $legacy = IARF_Member_Query_Privacy_Service::instance()->filter_member_query_args( [], $request );
    dr_assert( false === $legacy['search_terms'] && [ 0 ] === $legacy['include'], 'Legacy member search did not fail closed' );
    echo "Directory runtime test passed (missing_wp_user_query).\n";
    exit;
}

if ( 'missing_status_sql' === $GLOBALS['dr_mode'] ) {
    $failure = $query->members( [], [] );
    dr_assert( is_wp_error( $failure ) && 'directory_read_unavailable' === $failure->get_error_code() && 503 === $failure->get_error_data()['status'], 'Missing native status authority did not fail closed' );
    dr_assert( 0 === $GLOBALS['dr_status_sql_calls'] && [] === $GLOBALS['dr_uid_clauses'], 'Missing native status authority ran a query' );
    dr_assert( empty( $GLOBALS['dr_hooks']['bp_user_query_uid_clauses'] ), 'Missing native status authority leaked a query hook' );
    echo "Directory runtime test passed (missing_status_sql).\n";
    exit;
}

if ( 'normal' !== $GLOBALS['dr_mode'] ) {
    $schema = $service->schema();
    dr_assert( is_wp_error( $schema ) || [] === $schema['filters'], 'Unavailable visibility authority widened the filter schema' );
    $failure = $service->members( [ 'filters' => [ 'community.region' => 'Alpha' ] ] );
    dr_assert( is_wp_error( $failure ) && 'directory_filter_unavailable' === $failure->get_error_code(), 'Unavailable filter accepted' );
    $read = $values->values_for( [ 1, 2 ], [ 'community.region' => dr_field() ] );
    $expected = 'no_visibility' === $GLOBALS['dr_mode'] ? [] : [ 'Alpha' ];
    dr_assert( $expected === $read[1]['community.region'] && [] === $read[2]['community.region'], 'Visibility fallback read changed' );
    $before = count( $GLOBALS['dr_queries'] );
    $read_hidden = $values->values_for( [ 2 ], [ 'community.region' => dr_field() ] );
    dr_assert( [] === $read_hidden[2]['community.region'] && $before === count( $GLOBALS['dr_queries'] ), 'Fallback visibility still queried a hidden owner' );
    echo 'Directory runtime test passed (' . $GLOBALS['dr_mode'] . ").\n";
    exit;
}

$original = $settings->context;
$schema = $service->schema();
dr_assert( ! is_wp_error( $schema ), 'Schema failed' );
dr_assert( [ 'Alpha', 'Not a member museum' ] === array_column( $schema['filters'][0]['options'], 'value' ), 'Private/pending/inactive/excluded options escaped' );
dr_assert( 'Declared Alpha' === $schema['filters'][0]['options'][0]['label'] && 'Museum' === $schema['filters'][0]['options'][1]['label'], 'Option labels were not resolved from declaration and rule' );
dr_assert( 'Registered member' === $schema['member_types'][0]['label'], 'Member type label inheritance failed' );
dr_assert( null === $schema['filters'][0]['url_alias'], 'Generic field invented semantic alias' );
dr_assert( $original === $settings->context, 'Read mutated configuration' );
dr_assert( false === strpos( json_encode( $schema ), 'field_id' ) && ! isset( $schema['value_rules'] ), 'Public schema exposed configuration metadata' );

$reads = $settings->reads;
$page = $service->members( [ 'filters' => [ 'community.region' => 'Alpha' ], 'per_page' => 1, 'member_type' => 'member' ] );
dr_assert( $settings->reads === $reads + 1, 'Member query read more than one settings context' );
dr_assert( 1 === $page['total'] && 1 === $page['total_pages'] && [ 1 ] === array_column( $page['items'], 'id' ), 'Filtered native totals or member IDs changed' );
dr_assert( ! array_key_exists( 'schema', $page ), 'A request without include returned a schema' );
dr_assert( 'alice-alpha' === $page['items'][0]['slug'], 'Member slug did not use canonical nicename' );
dr_assert( 'Alice Alpha' === $page['items'][0]['name'] && 'Visible biography' === $page['items'][0]['directory_summary'], 'Projection changed' );
dr_assert( ! isset( $page['items'][0]['xprofile'] ) && false === strpos( json_encode( $page ), 'SECRET' ), 'Raw profile leaked' );
$last_args = end( $GLOBALS['dr_bp_user_query_calls'] );
dr_assert( false === $last_args['populate_extras'] && 'member' === $last_args['member_type'] && false === $last_args['search_terms'], 'Lean member query args changed' );
dr_assert( in_array( 2, $last_args['exclude'], true ) && in_array( 3, $last_args['exclude'], true ), 'Privacy and approval exclusions were not passed to BP_User_Query' );
dr_assert( ! in_array( 4, $last_args['exclude'], true ) && ! in_array( 8, $last_args['exclude'], true ), 'Inactive accounts were still excluded by ID list' );
$clauses = end( $GLOBALS['dr_uid_clauses'] );
dr_assert( ! empty( $clauses[0]['where'] ) && str_contains( implode( ' ', $clauses[0]['where'] ), 'IN (SELECT u.ID FROM wp_users u WHERE u.user_status = 0' ), 'Active accounts were not constrained by a status subquery' );
dr_assert( empty( $GLOBALS['dr_hooks']['bp_user_query_uid_clauses'] ) && empty( $GLOBALS['dr_hooks']['bp_pre_user_query_construct'] ), 'Status query hooks were not removed' );
dr_assert( count( $GLOBALS['dr_cache_users'] ) >= 1 && count( $GLOBALS['dr_media_primed'] ) >= 1, 'Accounts or photos were not batched' );

$without_include_queries = $GLOBALS['dr_queries'];
$GLOBALS['dr_queries'] = [];
$all = $service->members( [ 'per_page' => 2 ] );
$no_filter_queries = $GLOBALS['dr_queries'];
foreach ( $no_filter_queries as $logged ) dr_assert( ! str_contains( $logged['sql'], 'ORDER BY d.field_id ASC' ), 'Request without include computed filter options' );
dr_assert( 4 === $all['total'] && 2 === $all['total_pages'] && 2 === count( $all['items'] ), 'Unfiltered totals or page size changed' );
dr_assert( ! array_intersect( [ 4, 8 ], array_column( $all['items'], 'id' ) ), 'Inactive member appeared on an unfiltered page' );
$second = $service->members( [ 'page' => 2, 'per_page' => 2 ] );
dr_assert( 4 === $second['total'] && [ 5, 6 ] === array_column( $second['items'], 'id' ), 'Later page changed order or totals' );
dr_assert( [ [ 'id' => 'individual', 'label' => 'Individual', 'icon' => 'user' ] ] === $second['items'][0]['directory_badges'], 'Later page lost visible excluded-value badge' );
dr_assert( [] === $second['items'][0]['directory_details'], 'Excluded sentinel appeared as detail' );

$with_schema = $service->members( [ 'page' => 1, 'per_page' => 2, 'include' => 'schema' ] );
dr_assert( isset( $with_schema['schema'] ) && json_encode( $with_schema['schema'] ) === json_encode( $service->schema() ), 'include=schema did not return the schema route object' );
$option_queries = array_filter( $GLOBALS['dr_queries'], static fn( $entry ) => str_contains( $entry['sql'], 'ORDER BY d.field_id ASC' ) );
dr_assert( count( $option_queries ) >= 1, 'include=schema did not observe filter options' );
dr_assert( is_wp_error( $service->members( [ 'include' => 'other' ] ) ), 'Invalid include parameter accepted' );

$all_second_page = $service->members( [ 'page' => 2, 'per_page' => 2 ] );
dr_assert( 4 === $all_second_page['total'] && 2 === $all_second_page['total_pages'], 'Unfiltered later-page totals changed' );
$individual = $all_second_page['items'][0];
dr_assert( 5 === $individual['id'] && 'individual-member' === $individual['slug'] && [ [ 'id' => 'individual', 'label' => 'Individual', 'icon' => 'user' ] ] === $individual['directory_badges'], 'Later-page member lost slug or badge' );

$expected_identity_args = static fn( string $term ): array => [
    'search' => '*' . $term . '*', 'search_columns' => [ 'display_name', 'user_login', 'user_nicename' ],
    'fields' => 'ID', 'number' => 10001, 'count_total' => false, 'cache_results' => false, 'orderby' => 'ID', 'order' => 'ASC',
];
$assert_identity_args = static function( string $term ) use ( $expected_identity_args ): void {
    dr_assert( $expected_identity_args( $term ) === end( $GLOBALS['dr_user_query_calls'] ), 'Identity search used unexpected query args' );
};
$identity_calls = count( $GLOBALS['dr_user_query_calls'] );
$partial = $service->members( [ 'search' => '  lic  ', 'filters' => [ 'community.region' => 'Alpha' ], 'member_type' => 'member', 'per_page' => 10 ] );
dr_assert( ! is_wp_error( $partial ) && 1 === $partial['total'] && [ 1 ] === array_column( $partial['items'], 'id' ), 'Partial public name search failed' );
dr_assert( count( $GLOBALS['dr_user_query_calls'] ) === $identity_calls + 1, 'Search did not use one identity query' );
$assert_identity_args( 'lic' );
$last_args = end( $GLOBALS['dr_bp_user_query_calls'] );
dr_assert( false === $last_args['search_terms'] && [ 1 ] === $last_args['include'] && 'member' === $last_args['member_type'], 'Directory identity search did not constrain include or exposed search to BP' );
$username = $service->members( [ 'search' => 'alice_login', 'per_page' => 10 ] );
dr_assert( ! is_wp_error( $username ) && [ 1 ] === array_column( $username['items'], 'id' ), 'Username search failed' );
$private_owner = $service->members( [ 'search' => 'Bob', 'per_page' => 10 ] );
dr_assert( ! is_wp_error( $private_owner ) && [ 2 ] === array_column( $private_owner['items'], 'id' ) && [] === $private_owner['items'][0]['directory_details'] && '' === $private_owner['items'][0]['directory_summary'], 'Private field leaked on public identity match' );
foreach ( [ 'Private', 'emailonly88', 'not-an-identity-match' ] as $term ) {
    $none = $service->members( [ 'search' => $term ] );
    dr_assert( ! is_wp_error( $none ) && 0 === $none['total'] && [] === $none['items'] && [ 0 ] === end( $GLOBALS['dr_bp_user_query_calls'] )['include'], 'Private or email-only search broadened: ' . $term );
}
$identity_calls = count( $GLOBALS['dr_user_query_calls'] );
$blank = $service->members( [ 'search' => '   ' ] );
dr_assert( ! is_wp_error( $blank ) && 4 === $blank['total'] && $identity_calls === count( $GLOBALS['dr_user_query_calls'] ), 'Blank search queried identities' );

foreach ( [ 'throw_constructor', 'throw', 'null', 'associative', 'malformed_id', 'over_cap', 'after_error' ] as $mode ) {
    $GLOBALS['dr_user_query_mode'] = $mode;
    $failure = $query->members( [ 'search' => 'Bob' ], [] );
    dr_assert( is_wp_error( $failure ) && 'member_identity_search_unavailable' === $failure->get_error_code() && 503 === $failure->get_error_data()['status'], 'Identity query failure did not return shared 503: ' . $mode );
    dr_assert( empty( $GLOBALS['dr_hooks']['bp_user_query_uid_clauses'] ), 'Identity failure leaked hook: ' . $mode );
    $GLOBALS['wpdb']->last_error = '';
}
$GLOBALS['dr_user_query_mode'] = 'normal';
$GLOBALS['wpdb']->last_error = 'Synthetic preexisting database failure';
$before_queries = count( $GLOBALS['dr_user_query_calls'] );
dr_assert( is_wp_error( $query->members( [ 'search' => 'Bob' ], [] ) ) && $before_queries === count( $GLOBALS['dr_user_query_calls'] ), 'Preexisting database error allowed search' );
$GLOBALS['wpdb']->last_error = '';

// Malformed parameters and unavailable filters fail closed.
foreach ( [ [ 'filters' => [ 'unknown.key' => 'Alpha' ] ], [ 'filters' => [ 'community.region' => 'Individual member' ] ], [ 'filters' => [ 'community.region' => [ [ 'Alpha' ] ] ] ], [ 'filters' => 'bad' ], [ 'filters' => [ 'community.region' => str_repeat( 'x', 201 ) ] ], [ 'filters' => [ 'community.region' => array_fill( 0, 21, 'Alpha' ) ] ] ] as $invalid ) {
    dr_assert( 'directory_filter_unavailable' === $service->members( $invalid )->get_error_code(), 'Malformed or unavailable filter did not fail closed' );
}
$unknown = $service->members( [ 'filters' => [ 'community.region' => 'Unobserved' ] ] );
dr_assert( ! is_wp_error( $unknown ) && 0 === $unknown['total'] && [] === $unknown['items'], 'Unknown answer was refused instead of matching nobody' );
$duplicate_answers = $service->members( [ 'filters' => [ 'community.region' => [ 'Alpha', 'Alpha' ] ] ] );
dr_assert( ! is_wp_error( $duplicate_answers ) && [ 1 ] === array_column( $duplicate_answers['items'], 'id' ), 'Repeated filter answers were not dropped' );
$several = $service->members( [ 'filters' => [ 'community.region' => [ 'Not a member museum', 'Alpha' ] ] ] );
dr_assert( ! is_wp_error( $several ) && [ 1, 6 ] === array_column( $several['items'], 'id' ), 'Several answers in one filter were not combined with OR' );
$numbered = $service->members( [ 'filters' => [ 'community.region' => [ 0 => 'Not a member museum', 1 => 'Alpha' ] ] ] );
dr_assert( ! is_wp_error( $numbered ) && [ 1, 6 ] === array_column( $numbered['items'], 'id' ), 'Numbered filter answers were not accepted' );
foreach ( [ [ 'page' => 0 ], [ 'page' => [] ], [ 'per_page' => 101 ], [ 'sort' => 'random' ], [ 'search' => str_repeat( 'x', 201 ) ], [ 'search' => [] ], [ 'member_type' => 'staff' ] ] as $invalid ) {
    dr_assert( is_wp_error( $service->members( $invalid ) ), 'Malformed parameter accepted' );
}

$alias_settings = new DirectoryRuntimeSettings();
$alias_settings->context['catalogue']['fields']['community.region']['semantic_role'] = 'country';
$alias_service = new IARF_Directory_Service( $alias_settings, $catalogue );
dr_assert( 'directory_filter_unavailable' === $alias_service->members( [ 'filters' => [ 'country' => 'Alpha' ] ] )->get_error_code(), 'Friendly alias was accepted without include=schema' );
$alias_page = $alias_service->members( [ 'filters' => [ 'country' => 'Alpha' ], 'per_page' => 10, 'include' => 'schema' ] );
dr_assert( ! is_wp_error( $alias_page ) && [ 1 ] === array_column( $alias_page['items'], 'id' ), 'Friendly filter alias was not accepted on the opening request' );
$alias_schema = $alias_service->schema();
dr_assert( 'country' === $alias_schema['filters'][0]['url_alias'], 'Unique role did not create friendly alias' );

// Four fields combined with AND before pagination.
$GLOBALS['dr_values'][17] = [ 1 => 'Work', 6 => 'Museum' ];
$GLOBALS['dr_meta'][17] = [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ];
$category = dr_field( 'community.category', 17 );
$category['choices'] = [ [ 'value' => 'Work', 'label' => 'Work' ], [ 'value' => 'Museum', 'label' => 'Museum' ] ];
$settings->context['catalogue']['fields']['community.category'] = $category;
$settings->context['composition']['filters'][] = [ 'field_key' => 'community.category', 'label' => '' ];
$intersection = $service->members( [ 'filters' => [ 'community.region' => 'Alpha', 'community.category' => 'Museum' ] ] );
dr_assert( 0 === $intersection['total'] && [] === $intersection['items'], 'Configured filters used OR or post-pagination matching' );
$settings->context = $original;
unset( $GLOBALS['dr_values'][17], $GLOBALS['dr_meta'][17] );

$GLOBALS['dr_inactive_ids'] = array_merge( range( 1000, 11000 ), [ 4, 8 ] );
$many_inactive = $service->members( [ 'per_page' => 10 ] );
dr_assert( 4 === $many_inactive['total'], 'More than 10000 inactive accounts broke the directory' );
$GLOBALS['dr_inactive_ids'] = [ 4, 8 ];

foreach ( [ 'malformed', 'throw' ] as $mode ) {
    $GLOBALS['dr_status_sql_mode'] = $mode;
    $failure = $query->members( [], [] );
    dr_assert( is_wp_error( $failure ) && 'directory_read_unavailable' === $failure->get_error_code() && 503 === $failure->get_error_data()['status'], 'Bad native status predicate did not fail closed' );
    dr_assert( empty( $GLOBALS['dr_hooks']['bp_user_query_uid_clauses'] ) && empty( $GLOBALS['dr_hooks']['bp_pre_user_query_construct'] ), 'Bad status predicate leaked hook' );
}
$GLOBALS['dr_status_sql_mode'] = 'normal';
$GLOBALS['wpdb']->last_error = 'Synthetic preexisting database failure';
$before_status = $GLOBALS['dr_status_sql_calls'];
dr_assert( is_wp_error( $query->members( [], [] ) ) && $before_status === $GLOBALS['dr_status_sql_calls'], 'Preexisting database error still queried members' );
$GLOBALS['wpdb']->last_error = '';
$GLOBALS['dr_query_error_after'] = true;
dr_assert( is_wp_error( $query->members( [], [] ) ), 'Database error after query did not fail closed' );
$GLOBALS['dr_query_error_after'] = false;
$GLOBALS['wpdb']->last_error = '';

$GLOBALS['dr_native_slug'] = 'conflicting-source-slug';
$slug_page = $service->members( [ 'page' => 1, 'per_page' => 20 ] );
dr_assert( 'alice-alpha' === $slug_page['items'][0]['slug'], 'Native slug overrode canonical user_nicename' );
unset( $GLOBALS['dr_native_slug'] );
foreach ( [ 'missing', 'empty_nicename' ] as $mode ) {
    $GLOBALS['dr_userdata_mode'] = $mode;
    $failure = $query->members( [ 'page' => 1, 'per_page' => 20 ], [] );
    dr_assert( is_wp_error( $failure ) && 'directory_read_unavailable' === $failure->get_error_code() && 503 === $failure->get_error_data()['status'], 'Missing canonical identity did not fail closed' );
}
$GLOBALS['dr_userdata_mode'] = 'normal';

// Schema eligibility, metadata drift and visibility fallbacks.
$settings->context['catalogue']['fields']['community.region']['policy']['enabled'] = false;
dr_assert( 'directory_filter_unavailable' === $service->members( [ 'filters' => [ 'community.region' => 'Alpha' ] ] )->get_error_code(), 'Disabled filter widened query' );
$settings->context = $original;
$settings->context['catalogue']['fields']['community.region']['member_types'] = [ 'member' ];
dr_assert( [] === $service->schema()['filters'] && [] === $service->members( [] )['items'][0]['directory_badges'], 'Member-type restriction appeared in schema or badges' );
$settings->context = $original;
$settings->context['catalogue']['fields']['community.region']['visibility']['default_visibility'] = 'adminsonly';
dr_assert( [] === $service->schema()['filters'], 'Private-default filter appeared' );
$settings->context = $original;
$GLOBALS['dr_meta'][15]['default_visibility'] = 'adminsonly';
dr_assert( [] === $service->schema()['filters'], 'Native metadata drift was ignored' );
$GLOBALS['dr_meta'][15]['default_visibility'] = 'public';

$GLOBALS['dr_queries'] = [];
$catalogue->applicability['community.region:1'] = false;
$read = $values->values_for( [ 1 ], [ 'community.region' => dr_field() ] );
dr_assert( [] === $read[1]['community.region'] && [] === $GLOBALS['dr_queries'], 'Inapplicable field was queried' );
$catalogue->applicability = [];
$GLOBALS['dr_queries'] = [];
$values->values_for( [ 2 ], [ 'community.region' => dr_field() ] );
dr_assert( [] === $GLOBALS['dr_queries'], 'Hidden field owner was queried' );

$hide = static function( $hidden, $owner, $viewer ) { return [ 15, 16 ]; };
add_filter( 'bp_xprofile_get_hidden_fields_for_user', $hide, 10, 3 );
dr_assert( [] === $service->schema()['filters'], 'Foreign hidden-field hook allowed options' );
$hidden_page = $service->members( [] );
dr_assert( [] === $hidden_page['items'][0]['directory_details'] && '' === $hidden_page['items'][0]['directory_summary'], 'Foreign hidden hook allowed values in projection' );
remove_filter( 'bp_xprofile_get_hidden_fields_for_user', $hide, 10 );

$GLOBALS['dr_field_list_error'] = true;
dr_fire_action( 'xprofile_fields_saved_field' );
$blocked = $values->values_for( [ 1 ], [ 'community.region' => dr_field() ] );
dr_assert( [] === $blocked[1]['community.region'], 'Missing hidden-fields answer exposed fields' );
$GLOBALS['dr_field_list_error'] = false;
$GLOBALS['wpdb']->last_error = '';
dr_fire_action( 'xprofile_fields_saved_field' );

// Admin retains native visibility and search boundaries while inactive accounts stay out.
$GLOBALS['dr_viewer'] = 99;
dr_assert( in_array( 'Private', array_column( $service->schema()['filters'][0]['options'], 'value' ), true ), 'Admin lost native filter option privileges' );
$admin = $service->members( [ 'page' => 1, 'per_page' => 10 ] );
dr_assert( 5 === $admin['total'] && 1 === $admin['total_pages'] && 5 === count( $admin['items'] ) && ! array_intersect( [ 4, 8 ], array_column( $admin['items'], 'id' ) ), 'Admin totals were wrong' );
$admin_filtered = $service->members( [ 'filters' => [ 'community.region' => 'Alpha' ] ] );
dr_assert( 1 === $admin_filtered['total'] && [ 1 ] === array_column( $admin_filtered['items'], 'id' ), 'Admin filtered result changed' );
dr_assert( 0 === $service->members( [ 'search' => 'Private' ] )['total'], 'Admin search exposed private profile value' );
$settings->context['catalogue']['fields']['community.region']['visibility']['default_visibility'] = 'adminsonly';
dr_assert( [] === $service->schema()['filters'], 'An administrator was offered a filter on a field that is private by default' );
$settings->context = $original;
$GLOBALS['dr_viewer'] = 7;

$settings->context['composition'] = IARF_Directory_Configuration::empty();
dr_assert( [] === $service->schema()['filters'] && [] === $service->members( [] )['items'][0]['directory_details'], 'Explicit empty directory was not authoritative' );
// Value rules own badge ordering and exclusion checks for directory and profile readers.
$value_rules = [
    'first' => [ 'excluded_values' => [ 'All one', 'All two' ], 'badges' => [
        [ 'value' => 'All one', 'id' => 'shared', 'label' => 'Shared', 'icon' => 'user' ],
        [ 'value' => 'All two', 'id' => 'second', 'label' => 'Second', 'icon' => 'heart' ],
    ] ],
    'second' => [ 'excluded_values' => [ 'Other' ], 'badges' => [
        [ 'value' => 'Other', 'id' => 'shared', 'label' => 'Shared', 'icon' => 'user' ],
    ] ],
];
$shared_badges = IARF_Directory_Value_Rules::badges( $value_rules, [ 'first' => [ 'All two', 'All one' ], 'second' => [ 'Other' ] ], new IARF_Profile_Label_Localiser( 'en_US' ) );
dr_assert( [ [ 'id' => 'shared', 'label' => 'Shared', 'icon' => 'user' ], [ 'id' => 'second', 'label' => 'Second', 'icon' => 'heart' ] ] === $shared_badges, 'Shared value-rule badges lost rule order or duplicate-ID collapse' );
dr_assert( true === IARF_Directory_Value_Rules::is_status( $value_rules['first'], [ 'All one', 'All two' ] ) && false === IARF_Directory_Value_Rules::is_status( $value_rules['first'], [ 'All one', 'Outside' ] ) && false === IARF_Directory_Value_Rules::is_status( $value_rules['first'], [] ), 'Value-rule status detection did not require every stored value to be excluded' );
// Multiple-choice answers, counts, aliases, mention targets and picker fields.
$rich_settings = new DirectoryRuntimeSettings();
$rich_catalogue = new DirectoryRuntimeCatalogue();
$rich_settings->context['catalogue']['fields']['community.region']['semantic_role'] = 'country';
$tags = dr_field( 'community.tags', 20 );
$tags['kind'] = 'multi_choice';
$tags['choices'] = [
    [ 'value' => 'Norwegian', 'label' => 'Norwegian' ],
    [ 'value' => 'Norwegian Nynorsk', 'label' => 'Norwegian Nynorsk' ],
    [ 'value' => "O'Hara", 'label' => "O'Hara" ],
    [ 'value' => 'R&amp;D', 'label' => 'R&D' ],
    [ 'value' => '日本語', 'label' => '日本語' ],
];
$rich_settings->context['catalogue']['fields']['community.tags'] = $tags;
$rich_settings->context['composition']['filters'][] = [ 'field_key' => 'community.tags', 'label' => 'Tags' ];
$rich_settings->context['composition']['details'][] = [ 'field_key' => 'community.tags', 'label' => '', 'icon' => 'tag' ];
$GLOBALS['dr_meta'][20] = [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ];
dr_fire_action( 'xprofile_fields_saved_field' );
$GLOBALS['dr_values'][20] = [
    1 => serialize( [ 'Norwegian', '日本語' ] ),
    5 => serialize( [ 'Norwegian Nynorsk' ] ),
    6 => serialize( [ "O'Hara", 'R&amp;D' ] ),
    2 => serialize( [ 'Secret', 'Norwegian' ] ),
];
$GLOBALS['dr_visibility_levels'][2][20] = 'adminsonly';
$GLOBALS['dr_has_avatar'][6] = false;
$rich_values = new IARF_Directory_Member_Values( $rich_catalogue );
$rich_service = new IARF_Directory_Service( $rich_settings, $rich_catalogue, $rich_values, null, new IARF_Directory_Member_Query() );

$rich_schema = $rich_service->schema();
dr_assert( ! is_wp_error( $rich_schema ) && 'Tags' === $rich_schema['filters'][1]['label'], 'Multiple-choice filter did not enter the schema' );
$tag_options = array_column( $rich_schema['filters'][1]['options'], null, 'value' );
dr_assert( ! isset( $tag_options['Secret'] ) && ! isset( $tag_options['Hidden'] ), 'Hidden multiple-choice answer appeared as an option' );
dr_assert( 1 === $tag_options['Norwegian']['count'] && 1 === $tag_options['Norwegian Nynorsk']['count'] && 1 === $tag_options['日本語']['count'] && 1 === $tag_options['R&amp;D']['count'], 'Option member counts were wrong or counted a hidden answer' );
$tag_labels = array_column( $rich_schema['filters'][1]['options'], 'label' );
$sorted_labels = $tag_labels;
usort( $sorted_labels, static fn( $a, $b ) => IARF_Directory_Schema::compare_labels( $a, $b, 'en_US' ) );
dr_assert( $tag_labels === $sorted_labels, 'Options were not sorted by shown label' );

foreach ( [
    [ [ 'Norwegian' ], [ 1 ] ],
    [ [ 'Norwegian Nynorsk' ], [ 5 ] ],
    [ [ 'Norwegian', 'Norwegian Nynorsk' ], [ 1, 5 ] ],
    [ [ "O'Hara" ], [ 6 ] ],
    [ [ 'O&#039;Hara' ], [ 6 ] ],
    [ [ 'R&D' ], [ 6 ] ],
    [ [ 'R&amp;D' ], [ 6 ] ],
    [ [ '日本語' ], [ 1 ] ],
] as [ $answers, $expected_ids ] ) {
    $matched = $rich_service->members( [ 'filters' => [ 'community.tags' => $answers ], 'per_page' => 10 ] );
    dr_assert( ! is_wp_error( $matched ) && $expected_ids === array_column( $matched['items'], 'id' ), 'Multiple-choice filter did not match exact answers: ' . json_encode( $answers ) );
}
$hidden_only = $rich_service->members( [ 'filters' => [ 'community.tags' => 'Secret' ] ] );
$nobody_holds = $rich_service->members( [ 'filters' => [ 'community.tags' => 'Nobody' ] ] );
dr_assert( ! is_wp_error( $hidden_only ) && ! is_wp_error( $nobody_holds ) && [] === $hidden_only['items'] && 0 === $hidden_only['total'] && $hidden_only === $nobody_holds, 'Hidden answer did not give the same empty page as an answer nobody holds' );
$intersection = $rich_service->members( [ 'filters' => [ 'community.region' => 'Not a member museum', 'community.tags' => [ 'Norwegian' ] ] ] );
dr_assert( ! is_wp_error( $intersection ) && [] === $intersection['items'], 'Different filters were not combined with AND' );

// A friends-only answer is hidden from a member and visible to a friend.
$GLOBALS['dr_visibility_levels'][5][20] = 'friends';
$hidden_from_member = $rich_service->members( [ 'filters' => [ 'community.tags' => 'Norwegian Nynorsk' ] ] );
$hidden_schema = $rich_service->schema();
dr_assert( ! is_wp_error( $hidden_from_member ) && [] === $hidden_from_member['items'], 'Friends-only answer matched a non-friend' );
dr_assert( ! in_array( 'Norwegian Nynorsk', array_column( $hidden_schema['filters'][1]['options'], 'value' ), true ), 'Friends-only answer appeared as an option to a non-friend' );
$GLOBALS['dr_friends'][7] = [ 5 ];
$visible_to_friend = $rich_service->members( [ 'filters' => [ 'community.tags' => 'Norwegian Nynorsk' ] ] );
$friend_schema = $rich_service->schema();
dr_assert( ! is_wp_error( $visible_to_friend ) && [ 5 ] === array_column( $visible_to_friend['items'], 'id' ), 'Friends-only answer did not match a friend' );
dr_assert( in_array( 'Norwegian Nynorsk', array_column( $friend_schema['filters'][1]['options'], 'value' ), true ), 'Friends-only answer did not count for a friend' );
unset( $GLOBALS['dr_friends'][7], $GLOBALS['dr_visibility_levels'][5][20] );

// Any unique role gets its short address, except link roles and page parameters.
dr_assert( 'country' === $rich_schema['filters'][0]['url_alias'], 'Country role lost its short address' );
$rich_settings->context['catalogue']['fields']['community.tags']['semantic_role'] = 'languages';
$language_schema = $rich_service->schema();
dr_assert( 'languages' === $language_schema['filters'][1]['url_alias'], 'Another unique role did not get its short address' );
dr_assert( 'directory_filter_unavailable' === $rich_service->members( [ 'filters' => [ 'languages' => 'Norwegian' ] ] )->get_error_code(), 'Short address was accepted without include=schema' );
$language_page = $rich_service->members( [ 'filters' => [ 'languages' => [ 'Norwegian' ] ], 'include' => 'schema' ] );
dr_assert( ! is_wp_error( $language_page ) && [ 1 ] === array_column( $language_page['items'], 'id' ), 'Short address did not resolve for another role on the opening request' );
foreach ( [ 'link.website', 'filter', 'search', 'sort', 'member_type', 'page', 'view', 'include', 'filters' ] as $blocked_role ) {
    $rich_settings->context['catalogue']['fields']['community.tags']['semantic_role'] = $blocked_role;
    dr_assert( null === $rich_service->schema()['filters'][1]['url_alias'], 'Blocked role became a short address: ' . $blocked_role );
}
$rich_settings->context['catalogue']['fields']['community.tags']['semantic_role'] = null;

// Mention targets come from configured filter options and badges, for administrators only.
$member_schema = $rich_service->schema();
dr_assert( ! isset( $member_schema['mention_targets'] ), 'Ordinary member received mention targets' );
$GLOBALS['dr_viewer'] = 99;
$admin_schema = $rich_service->schema();
dr_assert( isset( $admin_schema['mention_targets'] ) && is_array( $admin_schema['mention_targets'] ), 'Administrator lost mention targets' );
$targets_by_id = array_column( $admin_schema['mention_targets'], null, 'id' );
dr_assert( isset( $targets_by_id['country:Alpha'] ) && [ 'id' => 'country:Alpha', 'label' => 'Declared Alpha', 'kind' => 'country', 'icon' => 'globe' ] === $targets_by_id['country:Alpha'], 'Country mention target was wrong' );
dr_assert( isset( $targets_by_id['badge:individual'] ) && [ 'id' => 'badge:individual', 'label' => 'Individual', 'kind' => 'badge', 'icon' => 'user' ] === $targets_by_id['badge:individual'], 'Badge mention target was wrong or missed configured badges' );
dr_assert( ! isset( $targets_by_id['badge:not-configured'] ), 'Unconfigured badge was offered as a mention target' );
$GLOBALS['dr_viewer'] = 7;

// The member picker reads the same route, up to 100 per page, with mention names and avatars.
$picker = $rich_service->members( [ 'per_page' => 100, 'sort' => 'alphabetical' ] );
dr_assert( ! is_wp_error( $picker ) && count( $picker['items'] ) > 0, 'Member picker page failed' );
foreach ( $picker['items'] as $picker_member ) {
    foreach ( [ 'id', 'name', 'slug', 'avatar_urls', 'mention_name' ] as $key ) {
        dr_assert( array_key_exists( $key, $picker_member ), 'Picker member lacked ' . $key );
    }
    dr_assert( is_array( $picker_member['avatar_urls'] ), 'Picker member avatar_urls was not an array' );
}
$picker_by_id = array_column( $picker['items'], null, 'id' );
dr_assert( 'alice-alpha' === $picker_by_id[1]['mention_name'] && [] === $picker_by_id[6]['avatar_urls'], 'Picker mention name or empty avatar list was wrong' );
dr_assert( is_wp_error( $rich_service->members( [ 'per_page' => 101 ] ) ), 'Member picker accepted more than 100 members per page' );

unset( $GLOBALS['dr_values'][20], $GLOBALS['dr_meta'][20], $GLOBALS['dr_visibility_levels'][2][20], $GLOBALS['dr_has_avatar'][6] );
echo "Directory runtime test passed (normal).\n";
