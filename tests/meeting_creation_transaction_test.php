<?php
/** Integrity admission against real SQLite transactions with MySQL metadata translation. */
require_once __DIR__ . '/fixtures/meeting_draft_backend.php';

function transaction_fixture_error( $result, $stage ): void {
    fixture_assert( is_wp_error( $result ) && 'meeting_draft_transaction_unavailable' === $result->get_error_code(), 'Transaction refusal has stable machine code.' );
    fixture_assert( 503 === $result->get_error_data()['status'] && $stage === $result->get_error_data()['stage'], 'Transaction refusal identifies engine or connection boundary.' );
    fixture_assert( 'Publication requires attention before it can continue.' === $result->get_error_message(), 'Transaction refusal uses approved message.' );
}
function transaction_fixture_no_ownership_commands( array $statements ): void {
    fixture_assert( [] === array_values( array_intersect( [ 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ], $statements ) ), 'Refusal does not begin, commit, or roll back a caller transaction.' );
}

$db = fixture_world();
fixture_assert( true === IARF_Meeting_Creation_Transaction::assert_ready( [ IARF_Meeting_Draft_Store::table(), IARF_Request_Idempotency_Store::table() ] ), 'Idle connection and actual present InnoDB tables admit owned transaction.' );
fixture_assert( ! $db->pdo->inTransaction() && ! $db->errors_suppressed, 'Successful idle probe restores error mode and starts no transaction.' );
$db->errors_suppressed = true;
fixture_assert( true === IARF_Meeting_Creation_Transaction::assert_ready( [ IARF_Meeting_Draft_Store::table() ] ) && $db->errors_suppressed, 'Caller error suppression is preserved.' );

foreach ( [ 'MyISAM', null, 'unknown-engine' ] as $engine ) {
    $db = fixture_world();
    $db->table_engines[IARF_Request_Idempotency_Store::table()] = $engine;
    $db->statements = [];
    $result = ( new IARF_Meeting_Draft_Service() )->create( 42, [ 'idempotency_key' => 'fixture-engine-draft-0001' ] );
    transaction_fixture_error( $result, 'engine' );
    fixture_assert( 0 === $db->count( 'iarf_group_meeting_drafts' ) && 0 === $db->count( 'iarf_request_idempotency' ), 'Keyed draft refuses nontransactional or unknown ledger before mutations.' );
    transaction_fixture_no_ownership_commands( $db->statements );
}

foreach ( [ 0, null, 'unknown' ] as $autocommit ) {
    $db = fixture_world();
    $db->autocommit = $autocommit;
    $result = ( new IARF_Meeting_Draft_Service() )->create( 42, [ 'idempotency_key' => 'fixture-autocommit-0001' ] );
    transaction_fixture_error( $result, 'connection' );
    fixture_assert( 0 === $db->count( 'iarf_group_meeting_drafts' ) && 0 === $db->count( 'iarf_request_idempotency' ), 'Unknown or disabled autocommit never starts keyed writes.' );
    transaction_fixture_no_ownership_commands( $db->statements );
}
$db = fixture_world();
$db->idle_release_code = 9999;
transaction_fixture_error( IARF_Meeting_Creation_Transaction::assert_ready( [ IARF_Meeting_Draft_Store::table() ] ), 'connection' );
fixture_assert( ! $db->pdo->inTransaction(), 'Only MySQL diagnostic 1305 proves idle; unknown diagnostic leaves connection untouched.' );

$db = fixture_world();
$db->pdo->beginTransaction();
fixture_ok( $db->insert( 'wp_iarf_group_meeting_types', [ 'id' => 77, 'group_id' => 42, 'name' => 'Outer sentinel', 'slug' => 'outer-sentinel' ] ) );
$db->statements = [];
transaction_fixture_error( ( new IARF_Meeting_Draft_Service() )->create( 42, [ 'idempotency_key' => 'fixture-nested-draft-0001' ] ), 'connection' );
fixture_assert( $db->pdo->inTransaction() && 1 === $db->count( 'iarf_group_meeting_types' ), 'Nested refusal retains caller transaction and uncommitted sentinel.' );
transaction_fixture_no_ownership_commands( $db->statements );
$db->pdo->rollBack();
fixture_assert( 0 === $db->count( 'iarf_group_meeting_types' ), 'Caller retains sole rollback ownership.' );

foreach ( [ 'engine', 'nested' ] as $failure ) {
    $db = fixture_world();
    $draft = fixture_ok( ( new IARF_Meeting_Draft_Service() )->create( 42, fixture_ready_payload() ) );
    $publisher = new IARF_Meeting_Draft_Publication_Service();
    $preview = fixture_ok( $publisher->preview( 42, $draft['id'], 1 ) );
    if ( 'engine' === $failure ) $db->table_engines[IARF_Meeting_Creation_Operation_Store::table()] = 'MyISAM';
    else $db->pdo->beginTransaction();
    $db->statements = [];
    $result = $publisher->publish( 42, $draft['id'], [ 'expected_revision' => 1, 'preview_hash' => $preview['preview_hash'], 'idempotency_key' => 'fixture-refused-publish-0001' ] );
    transaction_fixture_error( $result, 'engine' === $failure ? 'engine' : 'connection' );
    fixture_assert( 0 === $db->count( 'iarf_meeting_creation_operations' ) && 0 === $db->count( 'iarf_request_idempotency' ) && [] === $GLOBALS['fixture_provider_calls'], 'Publication preflight refuses before operation claim or provider effect.' );
    transaction_fixture_no_ownership_commands( $db->statements );
    if ( 'nested' === $failure ) { fixture_assert( $db->pdo->inTransaction(), 'Publish preserves caller transaction.' ); $db->pdo->rollBack(); }
}

foreach ( [ 'MyISAM', null, 'nested' ] as $failure ) {
    $db = fixture_world();
    [ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'generate_zoom' => true, 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root' ] );
    if ( 'nested' === $failure ) $db->pdo->beginTransaction();
    else $db->table_engines['wp_iarf_group_meeting_artifacts'] = $failure;
    $before = $db->get_var( 'SELECT checkpoint_json FROM wp_iarf_meeting_creation_operations' );
    $db->statements = [];
    $result = ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] );
    transaction_fixture_error( $result, 'nested' === $failure ? 'connection' : 'engine' );
    fixture_assert( [] === $GLOBALS['fixture_provider_calls'] && 0 === $GLOBALS['fixture_drive_constructors'] && 0 === $db->count( 'iarf_group_meetings' ), 'Worker refusal precedes Zoom, Drive construction and canonical mutation.' );
    fixture_assert( $before === $db->get_var( 'SELECT checkpoint_json FROM wp_iarf_meeting_creation_operations' ) && '' === $db->get_var( 'SELECT lease_token FROM wp_iarf_meeting_creation_operations' ), 'Refused worker does not acquire lease or checkpoint inside caller connection.' );
    transaction_fixture_no_ownership_commands( $db->statements );
    if ( 'nested' === $failure ) { fixture_assert( $db->pdo->inTransaction(), 'Worker preserves caller transaction.' ); $db->pdo->rollBack(); }
}

$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'schedule_mode' => 'poll', 'poll' => [ 'poll_options' => [ '2099-01-15 10:00' ] ] ] );
$db->table_engines['wp_iarf_polls'] = 'MyISAM';
transaction_fixture_error( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ), 'engine' );
fixture_assert( 0 === $db->count( 'iarf_group_meetings' ) && 0 === $db->count( 'iarf_polls' ), 'Polling transaction requires InnoDB poll table before materialization.' );

$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish();
$db->table_engines['wp_iarf_polls'] = 'MyISAM';
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'completed' === $done['state'], 'Date-only meeting flow requires no unused poll table engine.' );

$db = fixture_world();
$table = IARF_Meeting_Creation_Operation_Store::table();
$valid_indexes = $db->get_results( 'SHOW INDEX FROM "' . $table . '"', ARRAY_A );
foreach ( [ 'missing_draft', 'nonunique_request', 'composite_draft', 'missing_primary', 'wrong_primary' ] as $fault ) {
    $indexes = $valid_indexes;
    foreach ( $indexes as $index => &$entry ) {
        if ( 'draft_id' === $entry['Column_name'] && 'missing_draft' === $fault ) unset( $indexes[$index] );
        if ( 'request_hash' === $entry['Column_name'] && 'nonunique_request' === $fault ) $entry['Non_unique'] = 1;
        if ( 'PRIMARY' === $entry['Key_name'] && 'missing_primary' === $fault ) unset( $indexes[$index] );
        if ( 'PRIMARY' === $entry['Key_name'] && 'wrong_primary' === $fault ) $entry['Column_name'] = 'group_id';
        if ( 'draft_id' === $entry['Column_name'] && 'composite_draft' === $fault ) $composite = [ 'Key_name' => $entry['Key_name'], 'Non_unique' => 0, 'Seq_in_index' => 2, 'Column_name' => 'group_id' ];
    }
    unset( $entry );
    if ( 'composite_draft' === $fault ) $indexes[] = $composite;
    $db->index_overrides[$table] = array_values( $indexes );
    unset( $GLOBALS['fixture_options']['iarf_meeting_creation_operations_db_version'] );
    IARF_Meeting_Creation_Operation_Store::install_schema();
    fixture_assert( ! isset( $GLOBALS['fixture_options']['iarf_meeting_creation_operations_db_version'] ), 'Unverified uniqueness or primary index never advances readiness: ' . $fault );
}
$db->index_overrides[$table] = $valid_indexes;
IARF_Meeting_Creation_Operation_Store::install_schema();
fixture_assert( IARF_Meeting_Creation_Operation_Store::DB_VERSION === get_option( 'iarf_meeting_creation_operations_db_version' ), 'Verified individual unique keys and primary operation ID permit readiness marker.' );
echo 'Meeting creation transaction guard passed (' . $GLOBALS['fixture_assertions'] . " assertions).\n";
