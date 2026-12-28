<?php
/** Isolated SQL fixture for the real meeting draft store. */

if ( PHP_SAPI !== 'cli' ) exit( 1 );
define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function __( string $text, string $domain = 'default' ): string { return $text; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function wp_kses_post( $value ) { return strip_tags( (string) $value, '<p><br><strong><em><a><ul><ol><li>' ); }
function esc_url_raw( $value ) { return preg_match( '/^\s*(?:javascript|data):/i', (string) $value ) ? '' : filter_var( trim( (string) $value ), FILTER_SANITIZE_URL ); }
function iarf_is_valid_iana_timezone( $timezone ) {
    return is_string( $timezone ) && ( 'UTC' === $timezone || in_array( $timezone, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true ) );
}
function iarf_meetings_sanitize_audience( $audience ) { return $audience; }
function iarf_meetings_sanitize_artifact_kind( $kind ) { return $kind; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function get_option( $key, $default = false ) { return $GLOBALS['meeting_draft_options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) {
    if ( ( $GLOBALS['meeting_draft_options'][ $key ] ?? null ) === $value ) return false;
    $GLOBALS['meeting_draft_options'][ $key ] = $value;
    return true;
}
function dbDelta( $sql ) {
    $GLOBALS['meeting_draft_dbdelta_calls']++;
    $GLOBALS['wpdb']->schema_table = $GLOBALS['wpdb']->prefix . 'iarf_group_meeting_drafts';
    $GLOBALS['wpdb']->schema_columns = $GLOBALS['meeting_draft_schema_complete']
        ? [ 'id', 'group_id', 'revision', 'payload_schema_version', 'payload_json', 'state', 'publication_operation_id', 'published_meeting_id', 'created_by', 'updated_by', 'created_at', 'updated_at' ]
        : [ 'id', 'group_id', 'revision', 'state' ];
}

final class Meeting_Draft_Test_Wpdb {
    public $prefix = 'wp_';
    public $last_error = '';
    public $insert_id = 0;
    public $rows = [];
    public $next_id = 1;
    public $statements = [];
    public $select_count = 0;
    public $query_count = 0;
    public $insert_count = 0;
    public $table_exists = true;
    public $schema_table = null;
    public $schema_columns = [];
    public $fail_insert = false;
    public $fail_query = false;
    public $fail_read = false;
    public $hide_next_read = false;
    public $hide_after_insert = false;
    public $hide_after_write = false;

    public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
    public function esc_like( $value ) { return addcslashes( (string) $value, '_%\\' ); }

    public function prepare( $sql, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $index = 0;
        return preg_replace_callback( '/(?<!%)%([dfsi])/', function( $match ) use ( $args, &$index ) {
            $value = $args[ $index ] ?? null;
            $index++;
            if ( 'i' === $match[1] ) return (string) $value;
            if ( 'd' === $match[1] ) return (string) (int) $value;
            if ( 'f' === $match[1] ) return (string) (float) $value;
            return "'" . addslashes( (string) $value ) . "'";
        }, (string) $sql );
    }

    public function insert( $table, $data, $formats = [] ) {
        $this->statements[] = [ 'insert', (string) $table ];
        $this->insert_count++;
        $this->last_error = '';
        if ( $this->fail_insert ) return false;
        if ( ! $this->table_exists ) {
            $this->last_error = "Table '{$table}' doesn't exist";
            return false;
        }
        $id = $this->next_id++;
        $this->insert_id = $id;
        $this->rows[ $id ] = (object) array_merge( [ 'id' => $id ], $data );
        if ( $this->hide_after_insert ) $this->hide_next_read = true;
        return 1;
    }

    public function get_row( $sql ) {
        $sql = (string) $sql;
        $this->statements[] = [ 'get_row', $sql ];
        $this->select_count++;
        $this->last_error = '';
        if ( $this->fail_read ) {
            $this->last_error = 'fixture database read failure';
            return null;
        }
        if ( ! $this->table_exists ) {
            $this->last_error = "Table '{$this->prefix}iarf_group_meeting_drafts' doesn't exist";
            return null;
        }
        if ( $this->hide_next_read ) {
            $this->hide_next_read = false;
            return null;
        }
        if ( ! preg_match( '/WHERE id = (\d+) AND group_id = (\d+)/', $sql, $matches ) ) {
            $this->last_error = 'fixture rejected unscoped SELECT';
            return null;
        }
        $row = $this->rows[ (int) $matches[1] ] ?? null;
        return $row && (int) $row->group_id === (int) $matches[2] ? clone $row : null;
    }

    public function get_results( $sql ) {
        $sql = (string) $sql;
        $this->statements[] = [ 'get_results', $sql ];
        $this->last_error = '';
        if ( stripos( $sql, 'SHOW COLUMNS FROM ' ) === 0 ) {
            return array_map( static fn( $field ) => (object) [ 'Field' => $field ], $this->schema_columns );
        }
        if ( $this->fail_read ) {
            $this->last_error = 'fixture database read failure';
            return null;
        }
        if ( ! $this->table_exists ) {
            $this->last_error = "Table '{$this->prefix}iarf_group_meeting_drafts' doesn't exist";
            return null;
        }
        if ( ! preg_match( '/WHERE group_id = (\d+) AND state IN \(\'draft\',\'publishing\'\).*LIMIT (\d+) OFFSET (\d+)/', $sql, $matches ) ) {
            $this->last_error = 'fixture rejected unbounded or unscoped page query';
            return null;
        }
        $group_id = (int) $matches[1];
        $limit = (int) $matches[2];
        $offset = (int) $matches[3];
        $rows = array_values( array_filter( $this->rows, static fn( $row ) => (int) $row->group_id === $group_id && in_array( $row->state, [ 'draft', 'publishing' ], true ) ) );
        usort( $rows, static function( $left, $right ) {
            $time = strcmp( (string) $right->updated_at, (string) $left->updated_at );
            return 0 !== $time ? $time : ( (int) $right->id <=> (int) $left->id );
        } );
        $this->select_count++;
        return array_map( static fn( $row ) => clone $row, array_slice( $rows, $offset, $limit ) );
    }

    public function get_var( $sql ) {
        $sql = (string) $sql;
        $this->statements[] = [ 'get_var', $sql ];
        $this->last_error = '';
        if ( ! $this->table_exists ) return null;
        if ( preg_match( '/SHOW TABLES LIKE/', $sql ) ) return $this->schema_table;
        return null;
    }

    public function query( $sql ) {
        $sql = (string) $sql;
        $this->statements[] = [ 'query', $sql ];
        $this->query_count++;
        $this->last_error = '';
        if ( $this->fail_query ) return false;
        if ( ! $this->table_exists ) {
            $this->last_error = "Table '{$this->prefix}iarf_group_meeting_drafts' doesn't exist";
            return false;
        }

        if ( preg_match( "/^UPDATE .* SET payload_json = '((?:\\\\.|[^'])*)', updated_by = (\d+), updated_at = '([^']+)', revision = revision \\+ 1 WHERE id = (\d+) AND group_id = (\d+) AND state = 'draft' AND revision = (\d+) AND publication_operation_id IS NULL AND published_meeting_id IS NULL$/", $sql, $match ) ) {
            $row = $this->matching_row( (int) $match[4], (int) $match[5] );
            if ( ! $row || 'draft' !== $row->state || (int) $row->revision !== (int) $match[6] || null !== $row->publication_operation_id || null !== $row->published_meeting_id ) return 0;
            $row->payload_json = stripcslashes( $match[1] );
            $row->updated_by = (int) $match[2];
            $row->updated_at = $match[3];
            $row->revision = (int) $row->revision + 1;
            if ( $this->hide_after_write ) $this->hide_next_read = true;
            return 1;
        }
        if ( preg_match( "/^UPDATE .* SET state = 'publishing', publication_operation_id = (\d+), updated_by = (\d+), updated_at = '([^']+)' WHERE id = (\d+) AND group_id = (\d+) AND state = 'draft' AND revision = (\d+) AND publication_operation_id IS NULL AND published_meeting_id IS NULL$/", $sql, $match ) ) {
            $row = $this->matching_row( (int) $match[4], (int) $match[5] );
            if ( ! $row || 'draft' !== $row->state || (int) $row->revision !== (int) $match[6] || null !== $row->publication_operation_id || null !== $row->published_meeting_id ) return 0;
            $row->state = 'publishing';
            $row->publication_operation_id = (int) $match[1];
            $row->updated_by = (int) $match[2];
            $row->updated_at = $match[3];
            if ( $this->hide_after_write ) $this->hide_next_read = true;
            return 1;
        }
        if ( preg_match( "/^UPDATE .* SET state = 'published', published_meeting_id = (\d+), updated_at = '([^']+)' WHERE id = (\d+) AND group_id = (\d+) AND state = 'publishing' AND publication_operation_id = (\d+) AND published_meeting_id IS NULL$/", $sql, $match ) ) {
            $row = $this->matching_row( (int) $match[3], (int) $match[4] );
            if ( ! $row || 'publishing' !== $row->state || (int) $row->publication_operation_id !== (int) $match[5] || null !== $row->published_meeting_id ) return 0;
            $row->state = 'published';
            $row->published_meeting_id = (int) $match[1];
            $row->updated_at = $match[2];
            if ( $this->hide_after_write ) $this->hide_next_read = true;
            return 1;
        }
        if ( preg_match( "/^DELETE FROM .* WHERE id = (\d+) AND group_id = (\d+) AND state = 'draft' AND revision = (\d+) AND publication_operation_id IS NULL AND published_meeting_id IS NULL$/", $sql, $match ) ) {
            $row = $this->matching_row( (int) $match[1], (int) $match[2] );
            if ( ! $row || 'draft' !== $row->state || (int) $row->revision !== (int) $match[3] || null !== $row->publication_operation_id || null !== $row->published_meeting_id ) return 0;
            unset( $this->rows[ (int) $match[1] ] );
            return 1;
        }
        $this->last_error = 'fixture rejected unsupported SQL';
        return false;
    }

    private function matching_row( int $id, int $groupId ) {
        $row = $this->rows[ $id ] ?? null;
        return $row && (int) $row->group_id === $groupId ? $row : null;
    }
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-meeting-draft-store.php';

function meeting_draft_store_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

function meeting_draft_store_error( $result, string $code, int $status, string $message ): void {
    meeting_draft_store_assert( is_wp_error( $result ), "Expected {$code}." );
    meeting_draft_store_assert( $code === $result->get_error_code(), "Expected error code {$code}." );
    meeting_draft_store_assert( $status === ( $result->get_error_data()['status'] ?? null ), "Expected HTTP status {$status} for {$code}." );
    meeting_draft_store_assert( $message === $result->get_error_message(), "Expected error message for {$code}." );
}

$GLOBALS['meeting_draft_options'] = [];
$GLOBALS['meeting_draft_dbdelta_calls'] = 0;
$GLOBALS['meeting_draft_schema_complete'] = false;
$GLOBALS['wpdb'] = new Meeting_Draft_Test_Wpdb();
$store = new IARF_Meeting_Draft_Store();
$table = 'wp_iarf_group_meeting_drafts';

meeting_draft_store_assert( $table === IARF_Meeting_Draft_Store::table(), 'The store must use the independent draft table.' );
$schema = IARF_Meeting_Draft_Store::install_schema();
meeting_draft_store_error( $schema, 'meeting_draft_storage_unavailable', 503, 'Meeting draft storage is unavailable.' );
meeting_draft_store_assert( ! isset( $GLOBALS['meeting_draft_options']['iarf_meeting_drafts_db_version'] ), 'A failed schema verification must not write the version marker.' );
$GLOBALS['meeting_draft_schema_complete'] = true;
meeting_draft_store_assert( true === IARF_Meeting_Draft_Store::install_schema(), 'A verified additive schema install should succeed.' );
meeting_draft_store_assert( '1.0.0' === $GLOBALS['meeting_draft_options']['iarf_meeting_drafts_db_version'], 'The schema version marker must be written after verification.' );
$install_count = $GLOBALS['meeting_draft_dbdelta_calls'];
meeting_draft_store_assert( true === IARF_Meeting_Draft_Store::install_schema() && $install_count === $GLOBALS['meeting_draft_dbdelta_calls'], 'An already verified schema must not mutate on later calls.' );

$created = $store->create( 21, 71, [] );
meeting_draft_store_assert( ! is_wp_error( $created ), 'An empty incomplete draft should persist.' );
meeting_draft_store_assert( 1 === $created['revision'] && 'draft' === $created['state'] && [] === $created['payload']['artifacts'], 'Create should return a decoded revision-one draft.' );
meeting_draft_store_assert( '2026-' === substr( $created['created_at'], 0, 5 ) && '+00:00' === substr( $created['created_at'], -6 ), 'UTC MySQL timestamps should be projected as ISO-8601.' );

$draft = $store->create( 21, 71, [ 'title' => 'Council planning', 'participant_user_ids' => [ 8, 11 ] ] );
meeting_draft_store_assert( ! is_wp_error( $draft ), 'A populated draft should persist.' );
$saved = $store->save( 21, $draft['id'], 1, 72, [ 'description' => '<p>Agenda notes</p>' ] );
meeting_draft_store_assert( ! is_wp_error( $saved ), 'A current partial update should save.' );
meeting_draft_store_assert( 2 === $saved['revision'] && 'Council planning' === $saved['payload']['title'] && '<p>Agenda notes</p>' === $saved['payload']['description'], 'Save should preserve omitted content and advance the revision once.' );
meeting_draft_store_assert( [ 8, 11 ] === $saved['payload']['participant_user_ids'] && 72 === $saved['updated_by'], 'Save should preserve collections and record the current editor.' );
$stale = $store->save( 21, $draft['id'], 1, 73, [ 'title' => 'Lost update' ] );
meeting_draft_store_error( $stale, 'meeting_draft_conflict', 409, 'This draft changed. Reload it before saving.' );
meeting_draft_store_assert( 2 === ( $stale->get_error_data()['current_revision'] ?? null ), 'A stale save should expose the current revision.' );
$reloaded = $store->get( 21, $draft['id'] );
meeting_draft_store_assert( 'Council planning' === $reloaded['payload']['title'] && '<p>Agenda notes</p>' === $reloaded['payload']['description'], 'A reload should preserve the latest partial roundtrip, and a stale save must not overwrite it.' );

$scoped = $store->get( 99, $draft['id'] );
meeting_draft_store_error( $scoped, 'meeting_draft_not_found', 404, 'Meeting draft not found.' );
$last_read = end( $GLOBALS['wpdb']->statements );
meeting_draft_store_assert( 'get_row' === $last_read[0] && false !== strpos( $last_read[1], 'WHERE id = ' . $draft['id'] . ' AND group_id = 99' ), 'A guessed draft ID must still be scoped by group.' );

$before_claim_revision = $saved['revision'];
$claimed = $store->claim_publication( 21, $draft['id'], $before_claim_revision, 73, 901 );
meeting_draft_store_assert( ! is_wp_error( $claimed ), 'A draft at the expected revision should be claimable.' );
meeting_draft_store_assert( 'publishing' === $claimed['state'] && 901 === $claimed['publication_operation_id'] && $before_claim_revision === $claimed['revision'], 'Claim should freeze state without changing content revision.' );
meeting_draft_store_error( $store->save( 21, $draft['id'], $before_claim_revision, 72, [ 'title' => 'Locked' ] ), 'meeting_draft_locked', 409, 'This draft is being published.' );
meeting_draft_store_error( $store->discard( 21, $draft['id'], $before_claim_revision ), 'meeting_draft_locked', 409, 'This draft is being published.' );
meeting_draft_store_error( $store->claim_publication( 21, $draft['id'], $before_claim_revision, 72, 902 ), 'meeting_draft_locked', 409, 'This draft is being published.' );
$completed = $store->complete_publication( 21, $draft['id'], 901, 4401 );
meeting_draft_store_assert( ! is_wp_error( $completed ) && 'published' === $completed['state'] && 4401 === $completed['published_meeting_id'], 'Completion should persist the meeting receipt.' );
$updates_after_completion = $GLOBALS['wpdb']->query_count;
$duplicate = $store->complete_publication( 21, $draft['id'], 901, 4401 );
meeting_draft_store_assert( ! is_wp_error( $duplicate ) && $duplicate['published_meeting_id'] === $completed['published_meeting_id'], 'Matching duplicate completion should return the original receipt.' );
meeting_draft_store_assert( $updates_after_completion === $GLOBALS['wpdb']->query_count, 'Idempotent completion should not issue a second write.' );
meeting_draft_store_error( $store->complete_publication( 21, $draft['id'], 901, 4402 ), 'meeting_draft_locked', 409, 'This draft is being published.' );

$discard_draft = $store->create( 21, 71, [ 'title' => 'Discard me' ] );
$discard_saved = $store->save( 21, $discard_draft['id'], 1, 72, [ 'title' => 'Discard me later' ] );
meeting_draft_store_error( $store->discard( 21, $discard_draft['id'], 1 ), 'meeting_draft_conflict', 409, 'This draft changed. Reload it before saving.' );
meeting_draft_store_assert( true === $store->discard( 21, $discard_draft['id'], $discard_saved['revision'] ), 'A current idle draft should be deleted by one compare-and-delete.' );
meeting_draft_store_error( $store->get( 21, $discard_draft['id'] ), 'meeting_draft_not_found', 404, 'Meeting draft not found.' );

$db = $GLOBALS['wpdb'];
$failed_create_db = new Meeting_Draft_Test_Wpdb();
$failed_create_db->fail_insert = true;
$GLOBALS['wpdb'] = $failed_create_db;
meeting_draft_store_error( ( new IARF_Meeting_Draft_Store() )->create( 21, 71, [] ), 'meeting_draft_write_failed', 500, 'Could not save the meeting draft.' );

$GLOBALS['wpdb'] = new Meeting_Draft_Test_Wpdb();
$GLOBALS['wpdb']->hide_after_insert = true;
meeting_draft_store_error( ( new IARF_Meeting_Draft_Store() )->create( 21, 71, [] ), 'meeting_draft_write_failed', 500, 'Could not save the meeting draft.' );

$GLOBALS['wpdb'] = new Meeting_Draft_Test_Wpdb();
$readback_store = new IARF_Meeting_Draft_Store();
$readback_draft = $readback_store->create( 21, 71, [ 'title' => 'Readback check' ] );
$GLOBALS['wpdb']->hide_after_write = true;
meeting_draft_store_error( $readback_store->save( 21, $readback_draft['id'], 1, 72, [ 'title' => 'Saved but unreadable' ] ), 'meeting_draft_write_failed', 500, 'Could not save the meeting draft.' );
meeting_draft_store_assert( 2 === (int) $GLOBALS['wpdb']->rows[ $readback_draft['id'] ]->revision, 'A failed readback must not be reported as a successful save.' );

$GLOBALS['wpdb'] = new Meeting_Draft_Test_Wpdb();
$GLOBALS['wpdb']->fail_read = true;
meeting_draft_store_error( ( new IARF_Meeting_Draft_Store() )->get( 21, 1 ), 'meeting_draft_storage_unavailable', 503, 'Meeting draft storage is unavailable.' );
$GLOBALS['wpdb'] = new Meeting_Draft_Test_Wpdb();
$GLOBALS['wpdb']->table_exists = false;
meeting_draft_store_error( ( new IARF_Meeting_Draft_Store() )->get( 21, 1 ), 'meeting_draft_storage_unavailable', 503, 'Meeting draft storage is unavailable.' );

$GLOBALS['wpdb'] = new Meeting_Draft_Test_Wpdb();
$page_store = new IARF_Meeting_Draft_Store();
for ( $index = 1; $index <= 4; $index++ ) {
    meeting_draft_store_assert( ! is_wp_error( $page_store->create( 31, 81, [ 'title' => 'Draft ' . $index ] ) ), 'Pagination fixtures should persist.' );
}
$published_fixture = $page_store->create( 31, 81, [ 'title' => 'Published receipt' ] );
meeting_draft_store_assert( ! is_wp_error( $published_fixture ), 'A consumed draft fixture should persist before publication.' );
$published_claim = $page_store->claim_publication( 31, $published_fixture['id'], 1, 81, 777 );
meeting_draft_store_assert( ! is_wp_error( $published_claim ), 'The pagination fixture should be claimable.' );
meeting_draft_store_assert( ! is_wp_error( $page_store->complete_publication( 31, $published_fixture['id'], 777, 7700 ) ), 'The consumed draft fixture should be completable.' );
meeting_draft_store_assert( ! is_wp_error( $page_store->create( 32, 82, [ 'title' => 'Other group' ] ) ), 'A different group fixture should persist.' );
$page_db = $GLOBALS['wpdb'];
$selects_before_page = $page_db->select_count;
$page_one = $page_store->page( 31, 1, 2 );
meeting_draft_store_assert( ! is_wp_error( $page_one ), 'A bounded page should load.' );
meeting_draft_store_assert( $page_db->select_count === $selects_before_page + 1, 'Pagination should use one database read and no count or per-row provider lookup.' );
meeting_draft_store_assert( true === $page_one['has_more'] && 1 === $page_one['page'] && 2 === $page_one['per_page'] && 2 === count( $page_one['items'] ), 'Pagination should return one bounded page and a has-more indicator.' );
meeting_draft_store_assert( ! array_key_exists( 'payload', $page_one['items'][0] ) && isset( $page_one['items'][0]['title'], $page_one['items'][0]['schedule_mode'] ) && array_key_exists( 'start_at', $page_one['items'][0] ), 'Page entries should expose summary fields, not payloads.' );
meeting_draft_store_assert( 'Draft 4' === $page_one['items'][0]['title'], 'Page ordering should use updated_at descending, then ID descending.' );
meeting_draft_store_assert( ! in_array( 'Published receipt', array_column( $page_one['items'], 'title' ), true ), 'Published receipt rows must not appear in active draft pages.' );
$page_two = $page_store->page( 31, 2, 2 );
meeting_draft_store_assert( ! is_wp_error( $page_two ) && false === $page_two['has_more'] && [ 'Draft 2', 'Draft 1' ] === array_column( $page_two['items'], 'title' ), 'Later pages should remain group-scoped and ordered.' );
$selects_before_cap = $page_db->select_count;
$capped = $page_store->page( 31, 1, 1000 );
meeting_draft_store_assert( ! is_wp_error( $capped ) && 100 === $capped['per_page'] && $page_db->select_count === $selects_before_cap + 1, 'Page size must be capped at 100 with one bounded read.' );

$selects_before_overflow = $page_db->select_count;
$overflow = $page_store->page( 31, PHP_INT_MAX, 100 );
meeting_draft_store_error( $overflow, 'meeting_draft_invalid', 400, 'Invalid meeting draft.' );
meeting_draft_store_assert( '/page' === ( $overflow->get_error_data()['path'] ?? null ) && $selects_before_overflow === $page_db->select_count, 'An overflowing page is rejected before multiplication or SQL.' );

foreach ( $GLOBALS['wpdb']->statements as $statement ) {
    if ( 'get_row' === $statement[0] && false !== strpos( $statement[1], 'SELECT *' ) ) {
        meeting_draft_store_assert( preg_match( '/WHERE id = \d+ AND group_id = \d+/', $statement[1] ) === 1, 'Every individual read must include the group and draft identifiers.' );
    }
    if ( 'query' === $statement[0] ) {
        meeting_draft_store_assert( preg_match( '/WHERE id = \d+ AND group_id = \d+/', $statement[1] ) === 1, 'Every state-changing query must include the group and draft identifiers.' );
    }
}

fwrite( STDOUT, "meeting_draft_store_test: PASS\n" );
