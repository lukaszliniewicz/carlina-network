<?php
/**
 * An update of an activity writes what the request sends, and only what its author may change.
 *
 * A topic rename recounts the topic index under both titles. A poll is changed by its author only, and its
 * options are replaced in one transaction or not at all. An edit without a body keeps the stored body, and a
 * theme the post already carries is kept when it is no longer configured. The update method is the real trait;
 * storage and BuddyPress are small stand-ins, as in activity_poll_edit_unchanged_test.php.
 */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['poll_edit_activities'] = [];
$GLOBALS['poll_edit_meta'] = [];
$GLOBALS['poll_edit_polls'] = [];
$GLOBALS['poll_edit_options'] = [];
$GLOBALS['poll_edit_votes'] = [];
$GLOBALS['poll_edit_log'] = [];
$GLOBALS['poll_edit_next_option_id'] = 800;
$GLOBALS['poll_edit_themes'] = [ 'governance', 'budget' ];
$GLOBALS['poll_edit_assertions'] = 0;
$GLOBALS['poll_edit_current_user'] = 42;
$GLOBALS['poll_edit_fail_option_insert'] = false;
$GLOBALS['poll_edit_snapshot'] = null;
$GLOBALS['update_writes_recounted'] = [];

final class WP_Error {
    public function __construct(
        private string $code,
        private string $message = '',
        private array $data = []
    ) {}

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function __( string $text, string $domain = 'default' ): string { return $text; }

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

final class WP_REST_Response {
    public function __construct( private array $data = [], public int $status = 200 ) {}
    public function get_data(): array { return $this->data; }
}

function poll_edit_assert( bool $condition, string $message ): void {
    $GLOBALS['poll_edit_assertions']++;
    if ( ! $condition ) {
        fwrite( STDERR, "Poll edit regression failed: {$message}\n" );
        exit( 1 );
    }
}

function apply_filters( string $hook, $value, ...$args ) {
    unset( $hook, $args );
    return $value;
}

function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    unset( $hook, $callback, $priority, $accepted_args );
    return true;
}

function remove_filter( string $hook, $callback, int $priority = 10 ): bool {
    unset( $hook, $callback, $priority );
    return true;
}

function get_current_user_id(): int {
    return $GLOBALS['poll_edit_current_user'];
}

function current_user_can( string $capability ): bool {
    return 'manage_options' === $capability && (bool) ( $GLOBALS['update_writes_site_admin'] ?? false );
}

function groups_is_user_admin( int $user_id, int $group_id ): bool {
    unset( $user_id, $group_id );
    return (bool) ( $GLOBALS['update_writes_group_admin'] ?? false );
}

function sanitize_text_field( $value ): string {
    return trim( strip_tags( (string) $value ) );
}

function sanitize_key( $value ): string {
    return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $value ) );
}

function buddypress(): object {
    return (object) [
        'activity' => (object) [
            'table_name'      => 'wp_bp_activity',
            'table_name_meta' => 'wp_bp_activity_meta',
        ],
    ];
}

function bp_activity_get_meta( int $activity_id, string $key, bool $single = true ) {
    unset( $single );
    return $GLOBALS['poll_edit_meta'][ $activity_id ][ $key ] ?? '';
}

function bp_activity_update_meta( int $activity_id, string $key, $value ): bool {
    $GLOBALS['poll_edit_meta'][ $activity_id ][ $key ] = $value;
    $GLOBALS['poll_edit_log'][] = [ 'meta_update', $key ];
    return true;
}

// Production stores the guest answer in the topic access core, which this test does not load.
function iarf_topic_access_remember_guest_answer( int $activity_id, bool $granted ): void {
    if ( $granted ) bp_activity_update_meta( $activity_id, '_iarf_grant_guest_access', 1 ); else bp_activity_delete_meta( $activity_id, '_iarf_grant_guest_access' );
}
function bp_activity_delete_meta( int $activity_id, string $key ): bool {
    unset( $GLOBALS['poll_edit_meta'][ $activity_id ][ $key ] );
    $GLOBALS['poll_edit_log'][] = [ 'meta_delete', $key ];
    return true;
}

function bp_activity_get( $args = '' ): array {
    unset( $args );
    return [ 'activities' => [] ];
}

function iarf_get_activity_attachments( int $activity_id ): array {
    unset( $activity_id );
    return [];
}

function iarf_set_activity_attachments( int $activity_id, array $attachment_ids, $raw_attachments = null ): void {
    unset( $activity_id, $attachment_ids, $raw_attachments );
}

function iarf_activity_allowed_mimes(): array {
    return [];
}

function iarf_topic_access_rename_topic( int $group_id, string $old_title, string $new_title ): void {
    $GLOBALS['poll_edit_log'][] = [ 'topic_rename', $group_id, $old_title, $new_title ];
}

function iarf_notification_mark_activity_publication_quiet( int $activity_id ): void {
    unset( $activity_id );
}

final class BP_Activity_Activity {
    public int $id = 0;
    public string $type = '';
    public string $component = '';
    public int $item_id = 0;
    public int $user_id = 0;
    public string $content = '';

    public function __construct( $id = 0 ) {
        $row = $GLOBALS['poll_edit_activities'][ (int) $id ] ?? null;
        if ( null === $row ) {
            return;
        }
        foreach ( $row as $key => $value ) {
            $this->$key = $value;
        }
    }

    public function save(): bool {
        $GLOBALS['poll_edit_activities'][ $this->id ]['content'] = $this->content;
        return true;
    }
}

/** The poll tables, the option rows and the vote tables, as the update method uses them. */

function iarf_recalculate_topic_index( string $title, int $group_id = 0 ): bool {
    $GLOBALS['update_writes_recounted'][] = [ $title, $group_id ];
    return true;
}


final class Poll_Edit_Pass_Through {
    public function run_for_activity( $activity_id, callable $callback, $replacement_topic = null, $whole_topic = true, $retain_request = false ) {
        unset( $activity_id, $replacement_topic, $whole_topic, $retain_request );
        return $callback();
    }
}

final class Poll_Edit_Request implements ArrayAccess {
    public function __construct( private int $id, private array $json ) {}

    public function get_json_params(): array { return $this->json; }

    public function offsetExists( mixed $offset ): bool { return 'id' === $offset; }
    public function offsetGet( mixed $offset ): mixed { return 'id' === $offset ? $this->id : null; }
    public function offsetSet( mixed $offset, mixed $value ): void { unset( $offset, $value ); }
    public function offsetUnset( mixed $offset ): void { unset( $offset ); }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-content-tools.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-write-operations.php';

function poll_edit_reset(): void {
    $GLOBALS['poll_edit_activities'] = [
        5001 => [
            'id'        => 5001,
            'type'      => 'iarf_poll',
            'component' => 'groups',
            'item_id'   => 10,
            'user_id'   => 42,
            'content'   => '<p>Which day suits the review?</p>',
        ],
    ];
    $GLOBALS['poll_edit_meta'] = [
        5001 => [
            'iarf_topic_title'   => 'Budget review',
            'iarf_theme_slug'    => 'governance',
            'iarf_activity_tags' => 'policy,budget',
            'iarf_poll_id'       => '9001',
        ],
    ];
    $GLOBALS['poll_edit_polls'] = [
        9001 => [
            'id'                     => 9001,
            'user_id'                => 42,
            'question'               => 'Which day suits the review?',
            'is_anonymous'           => 0,
            'is_multiple'            => 1,
            'max_choices'            => 2,
            'allow_vote_change'      => 1,
            'show_results_to_voters' => 1,
            'expires_at'             => '2027-01-31 18:00:00',
            'created_at'             => '2026-12-01 09:00:00',
        ],
    ];
    $GLOBALS['poll_edit_options'] = [
        [ 'id' => 701, 'poll_id' => 9001, 'text' => 'Monday', 'vote_count' => 0, 'sort_order' => 0 ],
        [ 'id' => 702, 'poll_id' => 9001, 'text' => 'Tuesday', 'vote_count' => 0, 'sort_order' => 1 ],
        [ 'id' => 703, 'poll_id' => 9001, 'text' => 'Friday', 'vote_count' => 0, 'sort_order' => 2 ],
    ];
    $GLOBALS['poll_edit_votes'] = [];
    $GLOBALS['poll_edit_log'] = [];
}

/** The body the editor sends for a poll nobody has changed. */

/** Rows the transaction stand-in restores on ROLLBACK, so a failed poll write leaves the poll as it was. */
final class Activity_Update_Database {
    public string $prefix = 'wp_';

    public function prepare( string $query, ...$args ): string {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $index = 0;
        return (string) preg_replace_callback(
            '/%[dsi]/',
            function ( array $match ) use ( $args, &$index ): string {
                $value = $args[ $index++ ] ?? '';
                return match ( $match[0] ) {
                    '%d'    => (string) (int) $value,
                    '%i'    => '`' . $value . '`',
                    default => "'" . addslashes( (string) $value ) . "'",
                };
            },
            $query
        );
    }

    public function get_var( string $query ) {
        if ( preg_match( '/SELECT 1 FROM \S*iarf_activity_poll_(votes|tracking) WHERE poll_id = (\d+)/', $query, $m ) ) {
            foreach ( 'votes' === $m[1] ? $GLOBALS['poll_edit_votes'] : [] as $row ) {
                if ( (int) $row['poll_id'] === (int) $m[2] ) {
                    return '1';
                }
            }
        }
        return null;
    }

    public function get_row( string $query, $output = null ) {
        if ( preg_match( '/FROM \S*iarf_activity_polls WHERE id = (\d+)/', $query, $m ) ) {
            $row = $GLOBALS['poll_edit_polls'][ (int) $m[1] ] ?? null;
            return null === $row ? null : ( ARRAY_A === $output ? $row : (object) $row );
        }
        return null;
    }

    public function get_col( string $query ): array {
        if ( preg_match( '/SELECT text FROM \S*iarf_activity_poll_options WHERE poll_id = (\d+)/', $query, $m ) ) {
            return array_column( $this->option_rows( (int) $m[1] ), 'text' );
        }
        // The activities of one topic in one context, as the theme sync asks for them.
        if ( preg_match( '/a\.component = \'([a-z_]+)\' AND a\.item_id = (\d+)\s+AND m\.meta_key = \'iarf_topic_title\' AND m\.meta_value = \'([^\']*)\'/', $query, $m ) ) {
            $ids = [];
            foreach ( $GLOBALS['poll_edit_activities'] as $id => $activity ) {
                if ( $activity['component'] === $m[1] && (int) $activity['item_id'] === (int) $m[2] && ( $GLOBALS['poll_edit_meta'][ $id ]['iarf_topic_title'] ?? null ) === $m[3] ) {
                    $ids[] = (string) $id;
                }
            }
            return $ids;
        }
        return [];
    }

    public function insert( string $table, array $data, $format = null ): int|false {
        unset( $format );
        if ( str_ends_with( $table, 'iarf_activity_poll_options' ) ) {
            if ( $GLOBALS['poll_edit_fail_option_insert'] ) {
                return false;
            }
            $GLOBALS['poll_edit_options'][] = [ 'id' => $GLOBALS['poll_edit_next_option_id']++, 'vote_count' => 0 ] + $data;
            $GLOBALS['poll_edit_log'][] = [ 'option_insert', $data['text'] ];
            return 1;
        }
        return 1;
    }

    public function update( string $table, array $data, array $where, $format = null, $where_format = null ): int|false {
        unset( $format, $where_format );
        if ( str_ends_with( $table, 'iarf_activity_polls' ) ) {
            $id = (int) $where['id'];
            $GLOBALS['poll_edit_polls'][ $id ] = array_merge( $GLOBALS['poll_edit_polls'][ $id ] ?? [], $data );
            $GLOBALS['poll_edit_log'][] = [ 'poll_update', $id ];
        }
        if ( str_ends_with( $table, 'iarf_topics_index' ) ) {
            $GLOBALS['poll_edit_log'][] = [ 'topic_index_theme', $data['theme_slug'] ?? null ];
        }
        return 1;
    }

    public function delete( string $table, array $where, $where_format = null ): int|false {
        unset( $where_format );
        if ( str_ends_with( $table, 'iarf_activity_poll_options' ) ) {
            $poll_id = (int) $where['poll_id'];
            $GLOBALS['poll_edit_options'] = array_values( array_filter(
                $GLOBALS['poll_edit_options'],
                static fn( array $row ): bool => (int) $row['poll_id'] !== $poll_id
            ) );
            $GLOBALS['poll_edit_log'][] = [ 'option_delete', $poll_id ];
        }
        return 1;
    }

    public function query( string $query ): int|false {
        if ( 'START TRANSACTION' === $query ) {
            $GLOBALS['poll_edit_snapshot'] = [
                'polls'   => $GLOBALS['poll_edit_polls'],
                'options' => $GLOBALS['poll_edit_options'],
            ];
        } elseif ( 'COMMIT' === $query ) {
            $GLOBALS['poll_edit_snapshot'] = null;
        } elseif ( 'ROLLBACK' === $query && null !== $GLOBALS['poll_edit_snapshot'] ) {
            $GLOBALS['poll_edit_polls'] = $GLOBALS['poll_edit_snapshot']['polls'];
            $GLOBALS['poll_edit_options'] = $GLOBALS['poll_edit_snapshot']['options'];
            $GLOBALS['poll_edit_snapshot'] = null;
        }
        $GLOBALS['poll_edit_log'][] = [ 'query', $query ];
        return 1;
    }

    private function option_rows( int $poll_id ): array {
        $rows = array_values( array_filter(
            $GLOBALS['poll_edit_options'],
            static fn( array $row ): bool => (int) $row['poll_id'] === $poll_id
        ) );
        usort( $rows, static fn( array $a, array $b ): int => [ $a['sort_order'], $a['id'] ] <=> [ $b['sort_order'], $b['id'] ] );
        return $rows;
    }
}

$wpdb = new Activity_Update_Database();

final class Activity_Update_Harness {
    use IARF_Activity_Write_Operations_Trait;
    use IARF_Activity_Content_Tools_Trait;

    public function check_update_activity_permissions( $request ): bool {
        unset( $request );
        return true;
    }

    private function mutation_coordinator() {
        return new Poll_Edit_Pass_Through();
    }

    private function can_post_to_course_discussions( $tags, $user_id ): bool {
        unset( $tags, $user_id );
        return true;
    }

    public function validate_group_topic_mentions( $content, int $actor_id, int $group_id, $topic_title ): bool {
        unset( $content, $actor_id, $group_id, $topic_title );
        return true;
    }

    /** A slug the configuration no longer lists is refused, as resolve_activity_theme() refuses it. */
    private function resolve_activity_theme( array $params, array $context ) {
        unset( $context );
        $slug = sanitize_key( (string) ( $params['theme'] ?? '' ) );
        if ( '' === $slug || 'general' === $slug ) {
            return [ 'slug' => null ];
        }
        if ( in_array( $slug, $GLOBALS['poll_edit_themes'], true ) ) {
            return [ 'slug' => $slug ];
        }
        return new WP_Error( 'invalid_activity_theme', 'The requested theme is not configured.', [ 'status' => 400, 'path' => '/theme' ] );
    }

    public function save_activity_tags_meta( $activity_id, $tags, $delete_when_empty = false ): bool {
        $tags = is_array( $tags ) ? implode( ',', $tags ) : (string) $tags;
        if ( '' !== $tags ) {
            bp_activity_update_meta( (int) $activity_id, 'iarf_activity_tags', sanitize_text_field( $tags ) );
            return true;
        }
        if ( $delete_when_empty ) {
            bp_activity_delete_meta( (int) $activity_id, 'iarf_activity_tags' );
            return true;
        }
        return false;
    }

    public function edit( int $id, array $json ) {
        return $this->update_activity_content( new Poll_Edit_Request( $id, $json ) );
    }
}

function update_writes_assert( bool $condition, string $message ): void {
    $GLOBALS['poll_edit_assertions']++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL activity update writes: {$message}\n" );
        exit( 1 );
    }
}

function update_writes_reset(): void {
    poll_edit_reset();
    $GLOBALS['poll_edit_themes'] = [ 'governance', 'budget' ];
    $GLOBALS['poll_edit_current_user'] = 42;
    $GLOBALS['poll_edit_fail_option_insert'] = false;
    $GLOBALS['poll_edit_snapshot'] = null;
    $GLOBALS['update_writes_recounted'] = [];
    $GLOBALS['update_writes_site_admin'] = false;
    $GLOBALS['update_writes_group_admin'] = false;
}

/** Edits the poll's theme to "budget" as the signed-in member, with another post of the topic sharing its title. */
function update_writes_topic_theme_edit( int $user_id, bool $group_admin ): void {
    update_writes_reset();
    $GLOBALS['poll_edit_current_user'] = $user_id;
    $GLOBALS['update_writes_group_admin'] = $group_admin;
    $GLOBALS['poll_edit_activities'][5002] = [ 'id' => 5002, 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 10, 'user_id' => 7, 'content' => '<p>Notes</p>' ];
    $GLOBALS['poll_edit_meta'][5002] = [ 'iarf_topic_title' => 'Budget review', 'iarf_theme_slug' => 'governance' ];
    $response = ( new Activity_Update_Harness() )->edit( 5001, [ 'theme' => 'budget', 'topic' => 'Budget review' ] );
    update_writes_assert( ! is_wp_error( $response ), 'a theme change on the member\'s own post is saved' );
}

function update_writes_poll_state(): array {
    return [ 'poll' => $GLOBALS['poll_edit_polls'][9001] ?? null, 'options' => $GLOBALS['poll_edit_options'] ];
}

// 1. A rename recounts the topic index under the old title and the new one, in the activity's group.
update_writes_reset();
$response = ( new Activity_Update_Harness() )->edit( 5001, [ 'topic' => 'Budget plan' ] );
update_writes_assert( ! is_wp_error( $response ), 'a topic rename is saved' );
update_writes_assert(
    [ [ 'Budget review', 10 ], [ 'Budget plan', 10 ] ] === $GLOBALS['update_writes_recounted'],
    'a rename recounts the old and the new topic title in the group'
);

// 2. An administrator cannot change a member's poll: the request is refused before anything is written.
update_writes_reset();
$before = update_writes_poll_state();
$GLOBALS['poll_edit_current_user'] = 7;
$response = ( new Activity_Update_Harness() )->edit( 5001, [
    'poll' => [ 'question' => 'Which week suits?', 'options' => [ 'Monday', 'Tuesday' ] ],
] );
update_writes_assert( is_wp_error( $response ) && 'rest_forbidden' === $response->get_error_code(), 'an administrator poll edit is refused' );
update_writes_assert( $before === update_writes_poll_state(), 'a refused administrator poll edit changes nothing' );

// 3. A poll whose option rows cannot all be written is left as it was, with the failure reported.
update_writes_reset();
$before = update_writes_poll_state();
$GLOBALS['poll_edit_fail_option_insert'] = true;
$response = ( new Activity_Update_Harness() )->edit( 5001, [
    'poll' => [ 'question' => 'Which day suits the review?', 'options' => [ 'Monday', 'Wednesday' ] ],
] );
update_writes_assert( is_wp_error( $response ), 'a poll whose options cannot be saved is reported' );
update_writes_assert( $before === update_writes_poll_state(), 'a poll whose options cannot be saved keeps its stored options' );

// 4. An edit that does not send the body keeps the stored body.
update_writes_reset();
$response = ( new Activity_Update_Harness() )->edit( 5001, [ 'topic' => 'Budget review' ] );
update_writes_assert( ! is_wp_error( $response ), 'an edit without a body is saved' );
update_writes_assert(
    '<p>Which day suits the review?</p>' === $GLOBALS['poll_edit_activities'][5001]['content'],
    'an edit without a body keeps the stored body'
);

// 5. A theme the post already carries is kept when the configuration no longer lists it.
update_writes_reset();
$GLOBALS['poll_edit_themes'] = [ 'budget' ];
$response = ( new Activity_Update_Harness() )->edit( 5001, [ 'theme' => 'governance', 'topic' => 'Budget review' ] );
update_writes_assert( ! is_wp_error( $response ), 'a retired theme the post already carries does not block an edit' );
$response = ( new Activity_Update_Harness() )->edit( 5001, [ 'theme' => 'retired-theme' ] );
update_writes_assert( is_wp_error( $response ) && 'invalid_activity_theme' === $response->get_error_code(), 'an unconfigured theme is still refused when it is chosen' );

// 6. An author changes the theme of their own post. The rest of the topic follows only for a group or site administrator.
update_writes_topic_theme_edit( 42, false );
update_writes_assert( 'budget' === bp_activity_get_meta( 5001, 'iarf_theme_slug' ), 'an author\'s own post takes the new theme' );
update_writes_assert( 'governance' === bp_activity_get_meta( 5002, 'iarf_theme_slug' ), 'another post of the topic keeps its theme when an author changes theme' );
update_writes_assert( ! in_array( [ 'topic_index_theme', 'budget' ], $GLOBALS['poll_edit_log'], true ), 'the topic index keeps its theme when an author changes theme' );

update_writes_topic_theme_edit( 42, true );
update_writes_assert( 'budget' === bp_activity_get_meta( 5002, 'iarf_theme_slug' ), 'a group administrator moves the rest of the topic to the new theme' );
update_writes_assert( in_array( [ 'topic_index_theme', 'budget' ], $GLOBALS['poll_edit_log'], true ), 'a group administrator updates the topic index' );

echo "PASS activity update writes ({$GLOBALS['poll_edit_assertions']} assertions)\n";
