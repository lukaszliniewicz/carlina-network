<?php
/**
 * Editing an activity poll through the real activity update method.
 *
 * The poll editor sends the poll's topic, theme and tags as it prefilled them,
 * and every poll setting it shows. A field the request leaves out keeps its
 * stored value. Options are replaced only when the list changes, so an unchanged
 * poll keeps its option rows. A theme the poll already carries does not have to
 * be configured again to save. Storage and BuddyPress are small stand-ins; the
 * update method and the poll writes it makes are the real code.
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
    return 42;
}

// The author is neither a site nor a group administrator here, so a theme change touches only the post.
function current_user_can( string $capability ): bool {
    unset( $capability );
    return false;
}

function groups_is_user_admin( int $user_id, int $group_id ): bool {
    unset( $user_id, $group_id );
    return false;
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

function iarf_recalculate_topic_index( string $title, int $group_id = 0 ): bool {
    unset( $title, $group_id );
    return true;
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
final class Poll_Edit_Database {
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
            return $this->has_rows( $m[1], (int) $m[2] ) ? '1' : null;
        }
        return null;
    }

    public function get_row( string $query, $output = null ) {
        if ( preg_match( '/FROM \S*iarf_activity_polls WHERE id = (\d+)/', $query, $m ) ) {
            $row = $GLOBALS['poll_edit_polls'][ (int) $m[1] ] ?? null;
            if ( null === $row ) {
                return null;
            }
            return ARRAY_A === $output ? $row : (object) $row;
        }
        return null;
    }

    public function get_col( string $query ): array {
        if ( preg_match( '/SELECT text FROM \S*iarf_activity_poll_options WHERE poll_id = (\d+)/', $query, $m ) ) {
            return array_column( $this->option_rows( (int) $m[1] ), 'text' );
        }
        return [];
    }

    public function insert( string $table, array $data, $format = null ): int {
        unset( $format );
        if ( str_ends_with( $table, 'iarf_activity_poll_options' ) ) {
            $GLOBALS['poll_edit_options'][] = [ 'id' => $GLOBALS['poll_edit_next_option_id']++, 'vote_count' => 0 ] + $data;
            $GLOBALS['poll_edit_log'][] = [ 'option_insert', $data['text'] ];
            return 1;
        }
        $GLOBALS['poll_edit_log'][] = [ 'insert', $table ];
        return 1;
    }

    public function update( string $table, array $data, array $where, $format = null, $where_format = null ): int {
        unset( $format, $where_format );
        if ( str_ends_with( $table, 'iarf_activity_polls' ) ) {
            $id = (int) $where['id'];
            $GLOBALS['poll_edit_polls'][ $id ] = array_merge( $GLOBALS['poll_edit_polls'][ $id ] ?? [], $data );
            $GLOBALS['poll_edit_log'][] = [ 'poll_update', $id ];
            return 1;
        }
        $GLOBALS['poll_edit_log'][] = [ 'update', $table ];
        return 1;
    }

    public function delete( string $table, array $where, $where_format = null ): int {
        unset( $where_format );
        if ( str_ends_with( $table, 'iarf_activity_poll_options' ) ) {
            $poll_id = (int) $where['poll_id'];
            $GLOBALS['poll_edit_options'] = array_values( array_filter(
                $GLOBALS['poll_edit_options'],
                static fn( array $row ): bool => (int) $row['poll_id'] !== $poll_id
            ) );
            $GLOBALS['poll_edit_log'][] = [ 'option_delete', $poll_id ];
            return 1;
        }
        return 0;
    }

    public function query( string $query ): int {
        $GLOBALS['poll_edit_log'][] = [ 'query', $query ];
        return 0;
    }

    private function has_rows( string $table, int $poll_id ): bool {
        $rows = 'votes' === $table ? $GLOBALS['poll_edit_votes'] : [];
        foreach ( $rows as $row ) {
            if ( (int) $row['poll_id'] === $poll_id ) {
                return true;
            }
        }
        return false;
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

$wpdb = new Poll_Edit_Database();

/** The coordinator's locking has its own tests; this one covers the update's own writes. */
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

final class Poll_Edit_Harness {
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

    /** Mirrors the configured-theme rule: a slug that is not configured is refused. */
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
function poll_edit_unchanged_body(): array {
    return [
        'content'     => '<p>Which day suits the review?</p>',
        'attachments' => [],
        'topic'       => 'Budget review',
        'tags'        => [ 'policy', 'budget' ],
        'theme'       => 'governance',
        'poll'        => [
            'question'          => 'Which day suits the review?',
            'options'           => [ 'Monday', 'Tuesday', 'Friday' ],
            'is_anonymous'      => false,
            'is_multiple'       => true,
            'max_choices'       => 2,
            'allow_vote_change' => true,
        ],
    ];
}

function poll_edit_state(): array {
    return [
        'content' => $GLOBALS['poll_edit_activities'][5001]['content'],
        'meta'    => $GLOBALS['poll_edit_meta'][5001],
        'poll'    => $GLOBALS['poll_edit_polls'][9001],
        'options' => $GLOBALS['poll_edit_options'],
    ];
}

function poll_edit_option_texts(): array {
    return array_column( array_values( array_filter(
        $GLOBALS['poll_edit_options'],
        static fn( array $row ): bool => 9001 === (int) $row['poll_id']
    ) ), 'text' );
}

function poll_edit_logged( string $kind ): bool {
    foreach ( $GLOBALS['poll_edit_log'] as $entry ) {
        if ( $kind === $entry[0] ) {
            return true;
        }
    }
    return false;
}

function poll_edit_succeeded( $response ): bool {
    return $response instanceof WP_REST_Response && true === ( $response->get_data()['success'] ?? false );
}

$harness = new Poll_Edit_Harness();

// 1. A poll saved as the editor prefilled it changes nothing: same meta, same poll row, same option rows.
poll_edit_reset();
$before = poll_edit_state();
$response = $harness->edit( 5001, poll_edit_unchanged_body() );
poll_edit_assert( poll_edit_succeeded( $response ), 'an unchanged poll save is refused' );
poll_edit_assert( poll_edit_state() === $before, 'an unchanged poll save changes the stored poll, its meta or its options' );
poll_edit_assert( ! poll_edit_logged( 'topic_rename' ), 'an unchanged topic is renamed' );

// 2. Option rows that are the same texts in the same order keep their ids, even with a blank entry in the request.
poll_edit_reset();
$body = poll_edit_unchanged_body();
$body['poll']['options'] = [ 'Monday', ' ', 'Tuesday', 'Friday' ];
$response = $harness->edit( 5001, $body );
poll_edit_assert( poll_edit_succeeded( $response ), 'options with a blank entry are refused' );
poll_edit_assert( array_column( $GLOBALS['poll_edit_options'], 'id' ) === [ 701, 702, 703 ], 'an unchanged option list replaces its rows' );

// 3. Fields a request leaves out keep their stored values, and so do options it does not send.
poll_edit_reset();
$before = poll_edit_state();
$response = $harness->edit( 5001, [
    'content' => '<p>Which day suits the review?</p>',
    'poll'    => [ 'question' => 'Which day suits the review?' ],
] );
poll_edit_assert( poll_edit_succeeded( $response ), 'a poll edit without its settings is refused' );
poll_edit_assert( poll_edit_state() === $before, 'fields left out of an edit were rewritten or cleared' );

// 4. A stored theme that is no longer configured does not block an unchanged save.
poll_edit_reset();
$GLOBALS['poll_edit_meta'][5001]['iarf_theme_slug'] = 'retired-theme';
$body = poll_edit_unchanged_body();
$body['theme'] = 'retired-theme';
$response = $harness->edit( 5001, $body );
poll_edit_assert( poll_edit_succeeded( $response ), 'an unchanged retired theme blocks the save' );
poll_edit_assert( 'retired-theme' === ( $GLOBALS['poll_edit_meta'][5001]['iarf_theme_slug'] ?? null ), 'an unchanged retired theme was removed' );

// 5. A changed theme still has to be configured.
poll_edit_reset();
$body = poll_edit_unchanged_body();
$body['theme'] = 'retired-theme';
$response = $harness->edit( 5001, $body );
poll_edit_assert( is_wp_error( $response ) && 400 === ( $response->get_error_data()['status'] ?? null ), 'a changed, unconfigured theme is accepted' );
poll_edit_assert( 'governance' === ( $GLOBALS['poll_edit_meta'][5001]['iarf_theme_slug'] ?? null ), 'a refused theme change still changed the theme' );

// 6. Changes that are sent are stored, and changed options replace the old rows.
poll_edit_reset();
$response = $harness->edit( 5001, [
    'content'     => '<p>Which day suits the review?</p>',
    'attachments' => [],
    'topic'       => 'Budget review',
    'tags'        => [ 'policy' ],
    'theme'       => 'budget',
    'poll'        => [
        'question'          => 'Which day suits the review?',
        'options'           => [ 'Monday', 'Thursday' ],
        'is_anonymous'      => false,
        'is_multiple'       => false,
        'max_choices'       => 0,
        'allow_vote_change' => false,
    ],
] );
poll_edit_assert( poll_edit_succeeded( $response ), 'a changed poll is refused' );
poll_edit_assert( poll_edit_option_texts() === [ 'Monday', 'Thursday' ], 'changed options were not stored' );
poll_edit_assert( 0 === $GLOBALS['poll_edit_polls'][9001]['is_multiple'] && 0 === $GLOBALS['poll_edit_polls'][9001]['max_choices'], 'changed choice settings were not stored' );
poll_edit_assert( 'budget' === ( $GLOBALS['poll_edit_meta'][5001]['iarf_theme_slug'] ?? null ), 'a changed theme was not stored' );
poll_edit_assert( '2027-01-31 18:00:00' === $GLOBALS['poll_edit_polls'][9001]['expires_at'], 'the closing date changed on an edit' );
poll_edit_assert( ! poll_edit_logged( 'topic_rename' ), 'an unchanged topic was renamed in the topic access records' );

// 7. Explicit empty values clear the topic, theme and tags.
poll_edit_reset();
$response = $harness->edit( 5001, [
    'content' => '<p>Which day suits the review?</p>',
    'topic'   => '',
    'tags'    => [],
    'theme'   => '',
] );
poll_edit_assert( poll_edit_succeeded( $response ), 'explicit empty values are refused' );
poll_edit_assert( '' === bp_activity_get_meta( 5001, 'iarf_topic_title' ), 'an explicit empty topic did not clear the topic' );
poll_edit_assert( '' === bp_activity_get_meta( 5001, 'iarf_theme_slug' ), 'an explicit empty theme did not clear the theme' );
poll_edit_assert( '' === bp_activity_get_meta( 5001, 'iarf_activity_tags' ), 'explicit empty tags did not clear the tags' );

// 8. A poll with fewer than two options is refused before anything is written.
poll_edit_reset();
$before = poll_edit_state();
$body = poll_edit_unchanged_body();
$body['content'] = '<p>Changed text</p>';
$body['poll']['options'] = [ 'Only one', ' ' ];
$response = $harness->edit( 5001, $body );
poll_edit_assert( is_wp_error( $response ) && 400 === ( $response->get_error_data()['status'] ?? null ), 'a poll with one option is accepted' );
poll_edit_assert( poll_edit_state() === $before, 'a refused poll edit wrote something before it was refused' );

// 9. A poll with no question is refused before anything is written.
poll_edit_reset();
$before = poll_edit_state();
$body = poll_edit_unchanged_body();
$body['poll']['question'] = '   ';
$response = $harness->edit( 5001, $body );
poll_edit_assert( is_wp_error( $response ) && 400 === ( $response->get_error_data()['status'] ?? null ), 'a poll with no question is accepted' );
poll_edit_assert( poll_edit_state() === $before, 'a poll with no question wrote something before it was refused' );

// 10. An anonymous ballot never allows vote changes, whatever the request says.
poll_edit_reset();
$body = poll_edit_unchanged_body();
$body['poll']['is_anonymous'] = true;
$body['poll']['allow_vote_change'] = true;
$response = $harness->edit( 5001, $body );
poll_edit_assert( poll_edit_succeeded( $response ), 'an anonymous poll edit is refused' );
poll_edit_assert( 1 === $GLOBALS['poll_edit_polls'][9001]['is_anonymous'] && 0 === $GLOBALS['poll_edit_polls'][9001]['allow_vote_change'], 'an anonymous poll allows vote changes' );

// 11. A change to a poll that has votes is refused by name and writes nothing, whichever part it touches.
foreach ( [ [ 'question', 'A changed question' ], [ 'options', [ 'Yes', 'No', 'Later' ] ], [ 'is_anonymous', true ] ] as [ $field, $value ] ) {
    poll_edit_reset();
    $GLOBALS['poll_edit_votes'][] = [ 'poll_id' => 9001, 'user_id' => 7 ];
    $before = poll_edit_state();
    $body = poll_edit_unchanged_body();
    $body['poll'][ $field ] = $value;
    $response = $harness->edit( 5001, $body );
    poll_edit_assert( is_wp_error( $response ) && 'poll_has_votes' === $response->get_error_code() && 409 === ( $response->get_error_data()['status'] ?? null ), "a changed {$field} of a poll with votes was not refused" );
    poll_edit_assert( $before === poll_edit_state(), "a refused change of {$field} still wrote something" );
}

// 11b. The post around a poll with votes can still be edited when the poll itself is sent back unchanged.
poll_edit_reset();
$GLOBALS['poll_edit_votes'][] = [ 'poll_id' => 9001, 'user_id' => 7 ];
$before = poll_edit_state();
$response = $harness->edit( 5001, poll_edit_unchanged_body() );
poll_edit_assert( poll_edit_succeeded( $response ), 'an edit that leaves a poll with votes as it is was refused' );
poll_edit_assert( $before['poll'] === $GLOBALS['poll_edit_polls'][9001] && $before['options'] === $GLOBALS['poll_edit_options'], 'an edit changed a poll that has votes' );

// 12. An edit that does not send the body keeps the stored body.
poll_edit_reset();
$response = $harness->edit( 5001, [ 'topic' => 'Budget review' ] );
poll_edit_assert( poll_edit_succeeded( $response ), 'an edit without a body is refused' );
poll_edit_assert( '<p>Which day suits the review?</p>' === $GLOBALS['poll_edit_activities'][5001]['content'], 'an edit without a body replaced the stored body' );

// Topics. A discussion (a post in a theme) keeps its title: clearing it is refused with the create form's wording.
// An ordinary post may clear its topic, and an edit that leaves the topic as it was changes nothing.
function __( string $text, string $domain = 'default' ): string {
    unset( $domain );
    return $text;
}

function poll_edit_topic_post( int $id, string $theme, string $topic ): void {
    $GLOBALS['poll_edit_activities'][ $id ] = [
        'id'        => $id,
        'type'      => 'activity_update',
        'component' => 'groups',
        'item_id'   => 10,
        'user_id'   => 42,
        'content'   => '<p>Our next step?</p>',
    ];
    $GLOBALS['poll_edit_meta'][ $id ] = [ 'iarf_topic_title' => $topic, 'iarf_theme_slug' => $theme ];
}

function poll_edit_topic_body( string $topic, ?string $theme = null ): array {
    $body = [ 'content' => '<p>Our next step?</p>', 'attachments' => [], 'topic' => $topic ];
    if ( null !== $theme ) {
        $body['theme'] = $theme;
    }
    return $body;
}

// 7. Clearing the topic of a discussion is refused before anything is written.
poll_edit_reset();
poll_edit_topic_post( 5002, 'governance', 'Budget review' );
$response = $harness->edit( 5002, poll_edit_topic_body( '' ) );
poll_edit_assert( is_wp_error( $response ) && 'missing_topic' === $response->get_error_code() && 400 === ( $response->get_error_data()['status'] ?? null ), 'clearing the topic of a discussion was not refused' );
poll_edit_assert( 'Topic title is required for posts in a theme.' === $response->get_error_message(), 'the refusal does not use the wording of the create form' );
poll_edit_assert( 'Budget review' === ( $GLOBALS['poll_edit_meta'][5002]['iarf_topic_title'] ?? null ), 'a refused topic clear still removed the topic' );
poll_edit_assert( ! poll_edit_logged( 'topic_rename' ), 'a refused topic clear still renamed the topic' );

// 8. A discussion whose topic is kept, or which never had one, is saved as before.
poll_edit_reset();
poll_edit_topic_post( 5002, 'governance', 'Budget review' );
$response = $harness->edit( 5002, poll_edit_topic_body( 'Budget review', 'governance' ) );
poll_edit_assert( poll_edit_succeeded( $response ), 'a discussion with its topic kept is refused' );
poll_edit_assert( 'Budget review' === ( $GLOBALS['poll_edit_meta'][5002]['iarf_topic_title'] ?? null ), 'a discussion with its topic kept lost the topic' );
poll_edit_reset();
poll_edit_topic_post( 5002, 'governance', '' );
$response = $harness->edit( 5002, poll_edit_topic_body( '', 'governance' ) );
poll_edit_assert( poll_edit_succeeded( $response ), 'a discussion that never had a topic is refused an edit that leaves it empty' );

// 9. An ordinary post clears its topic, and the topic is removed.
poll_edit_reset();
poll_edit_topic_post( 5003, '', 'Budget review' );
$response = $harness->edit( 5003, poll_edit_topic_body( '' ) );
poll_edit_assert( poll_edit_succeeded( $response ), 'an ordinary post could not clear its topic' );
poll_edit_assert( ! isset( $GLOBALS['poll_edit_meta'][5003]['iarf_topic_title'] ), 'an ordinary post kept its cleared topic' );

// 10. A discussion moved out of its theme may clear its topic.
poll_edit_reset();
poll_edit_topic_post( 5002, 'governance', 'Budget review' );
$response = $harness->edit( 5002, poll_edit_topic_body( '', 'general' ) );
poll_edit_assert( poll_edit_succeeded( $response ), 'a discussion moved out of its theme could not clear its topic' );
poll_edit_assert( ! isset( $GLOBALS['poll_edit_meta'][5002]['iarf_topic_title'] ), 'a discussion moved out of its theme kept its topic' );

fwrite( STDOUT, "Activity poll edit: {$GLOBALS['poll_edit_assertions']} assertions passed\n" );
