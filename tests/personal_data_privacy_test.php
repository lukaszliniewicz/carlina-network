<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
function iarf_network_name(): string { return 'IARF Network'; }
function iarf_network_short_name(): string { return 'IARF'; }
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function __( string $text, string $domain = '' ): string { return $text; }
function sanitize_key( string $value ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) ); }
function sanitize_text_field( string $value ): string { return trim( strip_tags( $value ) ); }
function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
function apply_filters( string $tag, mixed $value ): mixed { return $value; }
function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_html__( string $text, string $domain = '' ): string { return esc_html( $text ); }
function wp_kses_post( string $value ): string { return $value; }
function get_privacy_policy_url(): string { return 'https://example.test/privacy/'; }
function wp_add_privacy_policy_content( string $plugin_name, string $policy_text ): void { $GLOBALS['privacy_policy_calls'][] = [ $plugin_name, $policy_text ]; }

$GLOBALS['pd_users'] = [
    'member@example.test' => (object) [ 'ID' => 7 ],
];
$GLOBALS['pd_meta'] = [];
$GLOBALS['pd_meta_fail'] = [];
$GLOBALS['pd_meta_deletes'] = [];
$GLOBALS['pd_profile_fields'] = [];
$GLOBALS['pd_profile_values'] = [];
$GLOBALS['pd_profile_fail'] = [];
$GLOBALS['pd_profile_deletes'] = [];
$GLOBALS['pd_unscheduled'] = [];

function get_user_by( string $field, string $value ): object|false {
    if ( 'id' === $field ) return $GLOBALS['pd_accounts'][ (int) $value ] ?? false;
    return 'email' === $field ? ( $GLOBALS['pd_users'][ $value ] ?? false ) : false;
}

// Stands in for wp_update_user(): the display name, the login name and the name parts change.
function wp_update_user( array $data ): int|WP_Error {
    $id = (int) $data['ID'];
    if ( ! empty( $GLOBALS['pd_name_update_fails'] ) ) return new WP_Error( 'update_failed', 'The account could not be updated.' );
    if ( isset( $GLOBALS['pd_accounts'][ $id ] ) ) {
        $GLOBALS['pd_accounts'][ $id ]->display_name  = (string) $data['display_name'];
        $GLOBALS['pd_accounts'][ $id ]->user_nicename = (string) $data['user_nicename'];
    }
    foreach ( [ 'first_name', 'last_name', 'nickname' ] as $key ) {
        if ( '' === ( $data[ $key ] ?? '' ) ) unset( $GLOBALS['pd_meta'][ $id ][ $key ] );
        else $GLOBALS['pd_meta'][ $id ][ $key ] = (string) $data[ $key ];
    }
    return $id;
}

function get_user_meta( int $user_id, string $key = '', bool $single = false ): mixed {
    if ( '' === $key ) return $GLOBALS['pd_meta_unreadable'] ? [] : [ 'nickname' => [ 'ada' ] ];
    return $GLOBALS['pd_meta'][ $user_id ][ $key ] ?? '';
}

function delete_user_meta( int $user_id, string $key ): bool {
    $GLOBALS['pd_meta_deletes'][] = [ $user_id, $key ];
    if ( ! empty( $GLOBALS['pd_meta_fail'][ $key ] ) ) return false;
    if ( ! array_key_exists( $key, $GLOBALS['pd_meta'][ $user_id ] ?? [] ) ) return false;
    unset( $GLOBALS['pd_meta'][ $user_id ][ $key ] );
    return true;
}

function buddypress(): object {
    return (object) [ 'profile' => (object) [ 'table_name_data' => 'wp_bp_xprofile_data' ] ];
}

function bp_xprofile_fullname_field_id(): int {
    return 1;
}

function xprofile_delete_field_data( int $field_id, int $user_id ): bool {
    $GLOBALS['pd_profile_deletes'][] = [ $field_id, $user_id ];
    if ( in_array( $field_id, $GLOBALS['pd_profile_fail'], true ) ) return false;
    if ( ! array_key_exists( $field_id, $GLOBALS['pd_profile_values'][ $user_id ] ?? [] ) ) return false;
    unset( $GLOBALS['pd_profile_values'][ $user_id ][ $field_id ] );
    return true;
}

function as_unschedule_all_actions( string $hook, array $args = [], string $group = '' ): void {
    $GLOBALS['pd_unscheduled'][] = [ $hook, $args, $group ];
}

final class IARF_Personal_Calendar_Reminder_Service {
    public const ACTION_HOOK = 'iarf_personal_calendar_reminder';
    public const ACTION_GROUP = 'iarf-network';
}

final class IARF_Personal_Calendar_Event_Service {
    public static mixed $erase_result = [ 'removed' => 0, 'ids' => [] ];
    public static array $erase_calls = [];
    public static array $export_rows = [];
    public function erase_user( int $user_id ): mixed {
        self::$erase_calls[] = $user_id;
        return self::$erase_result;
    }
    public function export_rows( int $user_id, int $limit, int $offset ): array {
        unset( $user_id, $limit, $offset );
        return self::$export_rows;
    }
}

final class IARF_Events_Repository {
    public static array $personal_rows = [];
    public static array $erase_result = [ 'removed' => false, 'retained' => false ];
    public static array $last_rows_args = [];
    public static array $erase_calls = [];
    public static function personal_data_rows( int $user_id, string $email, int $limit, int $offset ): array {
        self::$last_rows_args = [ $user_id, $email, $limit, $offset ];
        return self::$personal_rows;
    }
    public static function erase_personal_data( int $user_id, string $email ): array {
        self::$erase_calls[] = [ $user_id, $email ];
        return self::$erase_result;
    }
}

final class Personal_Data_Test_Wpdb {
    public string $usermeta = 'wp_usermeta';
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $last_error = '';
    public array $tables = [];
    public array $rows = [];
    public array $fail_delete = [];
    public array $fail_results = [];
    public array $profile_fields = [];
    public bool $fail_profile_query = false;
    public bool $fail_queries = false;
    public array $deletes = [];
    public array $updates = [];
    public array $queries = [];

    public function esc_like( string $value ): string { return $value; }

    public function prepare( string $query, mixed ...$args ): array {
        return [ 'query' => $query, 'args' => $args ];
    }

    public function get_var( mixed $prepared ): mixed {
        // As in WordPress, each query starts with no error from the one before.
        $this->last_error = '';
        if ( ! is_array( $prepared ) ) return null;
        $sql = (string) $prepared['query'];
        $args = (array) $prepared['args'];
        if ( str_contains( $sql, 'SHOW TABLES LIKE %s' ) ) {
            $table = (string) ( $args[0] ?? '' );
            return in_array( $table, $this->tables, true ) ? $table : null;
        }
        // The member's meta rows, as the usermeta table would answer: a key is there when the array holds it.
        if ( str_contains( $sql, 'SELECT COUNT(*) FROM wp_usermeta' ) ) return array_key_exists( (string) $args[1], $GLOBALS['pd_meta'][ (int) $args[0] ] ?? [] ) ? '1' : '0';
        if ( str_contains( $sql, 'SELECT COUNT(*) FROM wp_iarf_chat_messages' ) ) return '0';
        return null;
    }

    public function get_results( mixed $prepared, mixed $output = null ): mixed {
        unset( $output );
        if ( ! is_array( $prepared ) ) return [];
        $sql = (string) $prepared['query'];
        $args = (array) $prepared['args'];
        if ( str_contains( $sql, 'iarf_personal_calendar_reminders' ) ) {
            // As in WordPress, a failed query answers with an empty list and leaves its error behind.
            $this->last_error = in_array( 'reminders_read', $this->fail_results, true ) ? 'read failed' : '';
            if ( '' !== $this->last_error ) return [];
            $table = $this->prefix . 'iarf_personal_calendar_reminders';
            $rows = array_values( array_filter( $this->rows[ $table ] ?? [], static fn( array $row ): bool => (int) $row['user_id'] === (int) $args[0] ) );
            if ( str_contains( $sql, 'LIMIT %d OFFSET %d' ) ) {
                $limit = (int) ( $args[1] ?? 100 );
                $offset = (int) ( $args[2] ?? 0 );
                $rows = array_slice( $rows, $offset, $limit );
            }
            if ( str_contains( $sql, 'SELECT id, revision' ) ) {
                return array_map( static fn( array $row ): object => (object) [ 'id' => $row['id'], 'revision' => $row['revision'] ], $rows );
            }
            return $rows;
        }
        if ( str_contains( $sql, "post_type = 'user_request'" ) ) {
            return array_values( array_filter( $GLOBALS['pd_user_posts'], static fn( object $post ): bool => $post->post_title === (string) $args[0] ) );
        }
        return [];
    }

    public function get_col( mixed $prepared ): mixed {
        // As in WordPress, each query starts with no error from the one before.
        $this->last_error = '';
        if ( ! is_array( $prepared ) ) return [];
        $sql = (string) $prepared['query'];
        $args = (array) $prepared['args'];
        if ( str_contains( $sql, 'bp_xprofile_data' ) ) {
            $this->last_error = $this->fail_profile_query ? 'read failed' : '';
            if ( $this->fail_profile_query ) return [];
            return array_keys( $GLOBALS['pd_profile_values'][ (int) $args[0] ] ?? [] );
        }
        return [];
    }

    public function delete( string $table, array $where, mixed $format = null ): int|false {
        unset( $format );
        $this->deletes[] = [ $table, $where ];
        if ( ! empty( $this->fail_delete[ $table ] ) ) return false;
        $count = 0;
        foreach ( $this->rows[ $table ] ?? [] as $index => $row ) {
            $matches = true;
            foreach ( $where as $key => $value ) {
                if ( ! array_key_exists( $key, $row ) || (string) $row[ $key ] !== (string) $value ) {
                    $matches = false;
                    break;
                }
            }
            if ( $matches ) {
                unset( $this->rows[ $table ][ $index ] );
                $count++;
            }
        }
        return $count;
    }

    public function update( string $table, array $data, array $where, mixed $format = null, mixed $where_format = null ): int|false {
        unset( $format, $where_format );
        $this->updates[] = [ $table, $data, $where ];
        $count = 0;
        foreach ( $this->rows[ $table ] ?? [] as $index => $row ) {
            $matches = true;
            foreach ( $where as $key => $value ) {
                if ( ! array_key_exists( $key, $row ) || (string) $row[ $key ] !== (string) $value ) {
                    $matches = false;
                    break;
                }
            }
            if ( $matches ) {
                $this->rows[ $table ][ $index ] = array_merge( $row, $data );
                $count++;
            }
        }
        return $count;
    }

    public function query( mixed $prepared ): int|false {
        $this->queries[] = $prepared;
        if ( $this->fail_queries ) return false;
        // As in WordPress, a DELETE that the database refuses answers false from query() too.
        $sql = is_array( $prepared ) ? (string) $prepared['query'] : (string) $prepared;
        if ( preg_match( '/^DELETE FROM (\S+)/', $sql, $m ) && ! empty( $this->fail_delete[ $m[1] ] ) ) return false;
        return 0;
    }
}

function personal_data_reset(): void {
    global $wpdb;
    $GLOBALS['pd_meta'] = [];
    $GLOBALS['pd_meta_fail'] = [];
    $GLOBALS['pd_meta_deletes'] = [];
    $GLOBALS['pd_profile_values'] = [];
    $GLOBALS['pd_profile_fail'] = [];
    $GLOBALS['pd_profile_deletes'] = [];
    $GLOBALS['pd_unscheduled'] = [];
    $GLOBALS['pd_meta_unreadable'] = false;
    IARF_Personal_Calendar_Event_Service::$erase_result = [ 'removed' => 0, 'ids' => [] ];
    IARF_Personal_Calendar_Event_Service::$erase_calls = [];
    IARF_Personal_Calendar_Event_Service::$export_rows = [];
    IARF_Events_Repository::$personal_rows = [];
    IARF_Events_Repository::$erase_result = [ 'removed' => false, 'retained' => false ];
    IARF_Events_Repository::$last_rows_args = [];
    IARF_Events_Repository::$erase_calls = [];
    IARF_Profile_Cover_Picture_Service::$erase_result = [ true, false ];
    IARF_Profile_Cover_Picture_Service::$erase_calls = [];
    $wpdb = new Personal_Data_Test_Wpdb();
    $GLOBALS['wpdb'] = $wpdb;
}

final class IARF_Profile_Cover_Picture_Service {
    public static array $erase_result = [ true, false ];
    public static array $erase_calls = [];
    public static function erase_picture( int $owner_id ): array {
        self::$erase_calls[] = $owner_id;
        if ( [ true, false ] === self::$erase_result && ! isset( $GLOBALS['pd_meta'][ $owner_id ]['iarf_profile_cover_picture'] ) ) return [ false, false ];
        if ( self::$erase_result[0] ) unset( $GLOBALS['pd_meta'][ $owner_id ]['iarf_profile_cover_picture'] );
        return self::$erase_result;
    }
}

// The member's requests for a copy or an erasure, as WordPress keeps them as posts.
$GLOBALS['pd_user_posts'] = [];
$GLOBALS['pd_sent'] = [];
final class PdRestRequest {
    public function __construct( private array $params ) {}
    public function get_param( string $name ): mixed { return $this->params[ $name ] ?? null; }
}
class WP_REST_Response { public function __construct( public mixed $data = null, public int $status = 200 ) {} }
function rest_ensure_response( mixed $response ): WP_REST_Response { return new WP_REST_Response( $response ); }
function wp_get_current_user(): object { return (object) [ 'ID' => 7, 'user_email' => 'member@example.test' ]; }
function get_post( int $id ): ?object { return $GLOBALS['pd_user_posts'][ $id ] ?? null; }
function wp_create_user_request( string $email, string $action, array $data ): int {
    unset( $data );
    $id = 100 + count( $GLOBALS['pd_user_posts'] );
    $GLOBALS['pd_user_posts'][ $id ] = (object) [ 'ID' => $id, 'post_title' => $email, 'post_name' => $action, 'post_status' => 'request-pending', 'post_date_gmt' => '2026-12-25 09:00:00', 'post_modified_gmt' => '2026-12-25 09:00:00' ];
    return $id;
}
function wp_send_user_request( int $id ): bool { $GLOBALS['pd_sent'][] = $id; return true; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/privacy/class-personal-data-lifecycle.php';

$assertions = 0;
function personal_data_assert( bool $condition, string $message ): void {
    global $assertions;
    $assertions++;
    if ( ! $condition ) throw new RuntimeException( $message );
}
function personal_data_export( string $group, string $email, int $page = 1 ): array { return IARF_Personal_Data_Register::export_group( $group, $email, $page ); }
function personal_data_erase( string $group, string $email, int $page = 1 ): array { return IARF_Personal_Data_Register::erase_group( $group, $email, $page ); }

personal_data_reset();
$exporters = IARF_Personal_Data_Lifecycle::register_exporters( [] );
$erasers = IARF_Personal_Data_Lifecycle::register_erasers( [] );
$expected_keys = [ 'iarf-network-profile', 'iarf-network-chat', 'iarf-network-reports', 'iarf-network-learning', 'iarf-network-collaboration', 'iarf-network-calendar', 'iarf-network-media', 'iarf-network-telemetry' ];
personal_data_assert( array_keys( $exporters ) === $expected_keys, 'Exporter registration keys stay unchanged.' );
personal_data_assert( [ 'iarf-network-social', 'iarf-network-profile', 'iarf-network-chat', 'iarf-network-reports', 'iarf-network-learning', 'iarf-network-collaboration', 'iarf-network-calendar', 'iarf-network-telemetry', 'iarf-network-registration', 'iarf-network-groups', 'iarf-network-media' ] === array_keys( $erasers ), 'Eraser registration runs the social group first and media last.' );
foreach ( $exporters as $key => $registration ) personal_data_assert( is_callable( $registration['callback'] ), 'Exporter ' . $key . ' is callable.' );
foreach ( $erasers as $key => $registration ) personal_data_assert( is_callable( $registration['callback'] ), 'Eraser ' . $key . ' is callable.' );

// Profile export and erasure.
personal_data_reset();
$GLOBALS['pd_meta'][7] = [
    'iarf_notification_prefs' => [ 'email' => true ],
    'iarf_bookmarks' => [ 3, 4 ],
    'iarf_profile_books' => [ 'level' => 'friends', 'items' => [ [ 'library_id' => 4, 'why' => '' ] ] ],
    'iarf_profile_cover' => 'tide',
    'iarf_profile_cover_picture' => [ 'uuid' => '11111111-1111-4111-8111-111111111111', 'x' => 50, 'y' => 50 ],
    'iarf_approval_status' => 'approved',
    'iarf_approved_at' => '2026-01-02 03:04:05',
    'bp_xprofile_visibility_levels' => [ 2 => 'friends', 3 => 'adminsonly' ],
    'description' => 'Biography text',
    'first_name' => 'Ada',
    'last_name' => 'Lovelace',
    'display_name' => 'Ada Lovelace',
];
$GLOBALS['pd_profile_values'][7] = [ 1 => 'Ada Lovelace', 2 => 'London', 3 => 'Mathematician', 4 => 'Analytical engine' ];
$GLOBALS['pd_accounts'][7] = (object) [ 'ID' => 7, 'display_name' => 'Ada Lovelace', 'user_nicename' => 'ada-lovelace' ];
$profile_export = personal_data_export( 'profile', 'member@example.test' );
personal_data_assert( true === $profile_export['done'] && 1 === count( $profile_export['data'] ), 'Profile export answers with one settings item.' );
$profile_item = $profile_export['data'][0];
personal_data_assert( 'iarf-network-settings' === $profile_item['group_id'] && 'user-7' === $profile_item['item_id'], 'Profile export keeps its group and item identity.' );
$profile_names = array_column( $profile_item['data'], 'name' );
personal_data_assert( in_array( 'Notification preferences', $profile_names, true ) && in_array( 'Bookmarks', $profile_names, true ), 'Profile export includes stored settings.' );
personal_data_assert( in_array( 'Recommended books', $profile_names, true ) && in_array( 'Profile cover', $profile_names, true ), 'Profile export includes the books and the cover of the profile page.' );
personal_data_assert( [ 'data' => [], 'done' => true ] === personal_data_export( 'profile', 'member@example.test', 2 ), 'Profile export later pages are empty.' );
personal_data_assert( [ 'data' => [], 'done' => true ] === personal_data_export( 'profile', 'nobody@example.test' ), 'Profile export for an unknown email is empty.' );

$profile_erase = personal_data_erase( 'profile', 'member@example.test' );
personal_data_assert( true === $profile_erase['items_removed'] && true === $profile_erase['items_retained'] && true === $profile_erase['done'], 'Profile erasure removes profile data and reports retained approval state.' );
personal_data_assert( in_array( 'The account approval or suspension state and its initial approval time were retained as security controls so erasure cannot reactivate a restricted account or advertise an existing account as newly approved.', $profile_erase['messages'], true ), 'Profile erasure keeps its approval retention message.' );
personal_data_assert( ! isset( $GLOBALS['pd_meta'][7]['iarf_notification_prefs'], $GLOBALS['pd_meta'][7]['iarf_bookmarks'] ), 'Profile erasure removes account settings.' );
personal_data_assert( ! isset( $GLOBALS['pd_meta'][7]['iarf_profile_books'] ) && ! isset( $GLOBALS['pd_meta'][7]['iarf_profile_cover'] ) && ! isset( $GLOBALS['pd_meta'][7]['iarf_profile_cover_picture'] ), 'Profile erasure removes the books and the cover.' );
personal_data_assert( [ 7 ] === IARF_Profile_Cover_Picture_Service::$erase_calls, 'Profile erasure asks for the cover picture to be removed.' );
personal_data_assert( ! isset( $GLOBALS['pd_meta'][7]['bp_xprofile_visibility_levels'] ), 'Profile erasure removes visibility levels.' );
personal_data_assert( ! isset( $GLOBALS['pd_meta'][7]['description'] ), 'Profile erasure removes the WordPress biography.' );
personal_data_assert( ! isset( $GLOBALS['pd_meta'][7]['first_name'] ) && 'Former member' === ( $GLOBALS['pd_accounts'][7]->display_name ?? '' ) && 'former-member-7' === ( $GLOBALS['pd_accounts'][7]->user_nicename ?? '' ), 'Profile erasure removes the account name; the display name becomes Former member.' );
personal_data_assert( [ 1, 2, 3, 4 ] === array_column( $GLOBALS['pd_profile_deletes'], 0 ) && [] === ( $GLOBALS['pd_profile_values'][7] ?? [] ), 'Profile erasure removes every BuddyPress profile value, the name field included.' );
$profile_page_two = personal_data_erase( 'profile', 'member@example.test', 2 );
personal_data_assert( false === $profile_page_two['items_removed'] && false === $profile_page_two['items_retained'] && true === $profile_page_two['done'], 'Profile erasure later pages are empty.' );
$profile_unknown = personal_data_erase( 'profile', 'nobody@example.test' );
personal_data_assert( false === $profile_unknown['items_removed'] && false === $profile_unknown['items_retained'] && true === $profile_unknown['done'], 'Profile erasure for an unknown email is a completed no-op.' );

personal_data_reset();
$GLOBALS['pd_meta'][7] = [ 'description' => 'Biography text', 'bp_xprofile_visibility_levels' => [ 2 => 'public' ] ];
$GLOBALS['pd_profile_values'][7] = [ 1 => 'Ada Lovelace', 2 => 'London', 3 => 'Mathematician' ];
$GLOBALS['pd_profile_fail'] = [ 3 ];
$profile_partial = personal_data_erase( 'profile', 'member@example.test' );
personal_data_assert( true === $profile_partial['items_removed'] && true === $profile_partial['items_retained'] && in_array( 'Some BuddyPress profile fields could not be erased.', $profile_partial['messages'], true ), 'A profile field that cannot be deleted is reported as retained.' );
personal_data_assert( isset( $GLOBALS['pd_meta'][7]['bp_xprofile_visibility_levels'] ), 'An answer that is still there keeps the visibility its owner chose.' );

personal_data_reset();
$GLOBALS['pd_meta'][7] = [ 'description' => 'Biography text', 'bp_xprofile_visibility_levels' => [ 5 => 'adminsonly' ] ];
$GLOBALS['pd_meta_fail']['description'] = true;
$profile_biography_failure = personal_data_erase( 'profile', 'member@example.test' );
personal_data_assert( true === $profile_biography_failure['items_retained'] && in_array( 'The WordPress biography could not be erased.', $profile_biography_failure['messages'], true ), 'A biography that cannot be deleted is reported as retained.' );
personal_data_assert( isset( $GLOBALS['pd_meta'][7]['bp_xprofile_visibility_levels'] ), 'A biography that is still there keeps the visibility its owner chose.' );

personal_data_reset();
$GLOBALS['pd_meta'][7] = [ 'bp_xprofile_visibility_levels' => [ 2 => 'adminsonly' ] ];
$GLOBALS['pd_profile_values'][7] = [ 2 => 'London' ];
$GLOBALS['wpdb']->fail_profile_query = true;
$unread_fields = personal_data_erase( 'profile', 'member@example.test' );
personal_data_assert( true === $unread_fields['items_retained'] && isset( $GLOBALS['pd_meta'][7]['bp_xprofile_visibility_levels'] ), 'Answers that could not be listed are reported, and keep the visibility their owner chose.' );
$GLOBALS['pd_meta_unreadable'] = true;
$unread_account = personal_data_erase( 'profile', 'member@example.test' );
personal_data_assert( true === $unread_account['items_retained'] && false === $unread_account['items_removed'], 'An account whose settings cannot be read is not reported as erased.' );
$GLOBALS['pd_meta_unreadable'] = false;

personal_data_reset();
$GLOBALS['pd_meta'][7] = [ 'iarf_profile_cover_picture' => [ 'uuid' => '11111111-1111-4111-8111-111111111111', 'x' => 50, 'y' => 50 ] ];
IARF_Profile_Cover_Picture_Service::$erase_result = [ false, true ];
$profile_cover_failure = personal_data_erase( 'profile', 'member@example.test' );
personal_data_assert( true === $profile_cover_failure['items_removed'] && true === $profile_cover_failure['items_retained'] && in_array( 'The cover picture could not be erased.', $profile_cover_failure['messages'], true ), 'A cover picture that cannot be erased is reported honestly, after the name has gone.' );
personal_data_assert( isset( $GLOBALS['pd_meta'][7]['iarf_profile_cover_picture'] ), 'A failed cover picture erasure does not claim success.' );

// Calendar export.
personal_data_reset();
$wpdb = $GLOBALS['wpdb'];
$wpdb->tables = [ 'wp_iarf_personal_calendar_reminders' ];
$wpdb->rows['wp_iarf_personal_calendar_reminders'] = [
    [ 'id' => 9, 'user_id' => 7, 'title' => 'Reminder' ],
    [ 'id' => 10, 'user_id' => 8, 'title' => 'Other' ],
];
IARF_Events_Repository::$personal_rows = [
    'events' => [ [ 'id' => 11, 'title' => 'Event' ] ],
    'subscriptions' => [ [ 'id' => 12, 'email' => 'member@example.test' ] ],
    'reminders' => [ [ 'id' => 13, 'email' => 'member@example.test' ] ],
    'notifications' => [ [ 'id' => 14, 'email' => 'member@example.test' ] ],
    'roster_items' => [ [ 'id' => 15, 'name' => 'Roster', 'participants' => json_encode( [ 'speaker' => [ 'id' => 7, 'name' => 'Ada' ], 'host' => [ 'id' => 9, 'name' => 'Grace' ] ] ) ] ],
];
IARF_Personal_Calendar_Event_Service::$export_rows = [ [ 'id' => 16, 'title' => 'Private event' ] ];
$calendar_export = personal_data_export( 'calendar', 'member@example.test' );
$calendar_ids = array_column( $calendar_export['data'], 'item_id' );
personal_data_assert( true === $calendar_export['done'] && [] !== $calendar_ids, 'Calendar export returns its ordinary records.' );
foreach ( [ 'calendar-event-11', 'calendar-subscription-12', 'calendar-reminder-13', 'calendar-notification-14', 'calendar-roster-item-15', 'personal-calendar-reminder-9', 'personal-calendar-event-16' ] as $expected_id ) {
    personal_data_assert( in_array( $expected_id, $calendar_ids, true ), 'Calendar export includes ' . $expected_id );
}
$roster_item = array_values( array_filter( $calendar_export['data'], static fn( array $item ): bool => 'calendar-roster-item-15' === $item['item_id'] ) )[0];
$roster_fields = [];
foreach ( $roster_item['data'] as $datum ) $roster_fields[ $datum['name'] ] = $datum['value'];
personal_data_assert( isset( $roster_fields['Participant Roles'] ) && str_contains( $roster_fields['Participant Roles'], 'Ada' ) && ! str_contains( $roster_fields['Participant Roles'], 'Grace' ), 'Calendar roster export carries only the member own role.' );
$calendar_page_two = personal_data_export( 'calendar', 'member@example.test', 2 );
personal_data_assert( [ 7, 'member@example.test', 500, 500 ] === IARF_Events_Repository::$last_rows_args && true === $calendar_page_two['done'], 'Calendar export page two uses the offset and page size.' );
IARF_Events_Repository::$last_rows_args = [];
personal_data_assert( [ 'data' => [], 'done' => true ] === personal_data_export( 'calendar', 'nobody@example.test' ) && [] === IARF_Events_Repository::$last_rows_args, 'Calendar export for an unknown email does not query records.' );

// Calendar erasure ordinary and failures.
personal_data_reset();
$wpdb = $GLOBALS['wpdb'];
$wpdb->tables = [ 'wp_iarf_personal_calendar_reminders' ];
$wpdb->rows['wp_iarf_personal_calendar_reminders'] = [
    [ 'id' => 5, 'revision' => 2, 'user_id' => 7 ],
    [ 'id' => 6, 'revision' => 1, 'user_id' => 7 ],
];
$GLOBALS['pd_meta'][7] = [
    'iarf_network_saved_calendar_events' => [ 1, 2 ],
    'iarf_network_calendar_feed' => 'feed-token',
    'iarf_network_personal_calendar_preferences' => [ 'timezone' => 'UTC' ],
];
IARF_Personal_Calendar_Event_Service::$erase_result = [ 'removed' => 2, 'ids' => [ 1, 2 ] ];
IARF_Events_Repository::$erase_result = [ 'removed' => true, 'retained' => true ];
$calendar_erase = personal_data_erase( 'calendar', 'member@example.test' );
personal_data_assert( true === $calendar_erase['items_removed'] && true === $calendar_erase['items_retained'] && true === $calendar_erase['done'], 'Calendar erasure removes personal data and reports retained shared records.' );
personal_data_assert( in_array( 'Shared public/group events and roster structure were retained; user attribution, attendee assignments, saved events, and notification/subscription identity were erased.', $calendar_erase['messages'], true ), 'Calendar erasure keeps its shared-record message.' );
personal_data_assert( [] === $GLOBALS['pd_meta'][7] && [] === $wpdb->rows['wp_iarf_personal_calendar_reminders'], 'Calendar erasure deletes preferences and reminder rows.' );
personal_data_assert( [ 7 ] === IARF_Personal_Calendar_Event_Service::$erase_calls && [ [ 7, 'member@example.test' ] ] === IARF_Events_Repository::$erase_calls, 'Calendar erasure calls personal event and repository erasure for the member.' );
personal_data_assert( 2 === count( $GLOBALS['pd_unscheduled'] ) && [ IARF_Personal_Calendar_Reminder_Service::ACTION_HOOK, [ 5, 2 ], IARF_Personal_Calendar_Reminder_Service::ACTION_GROUP ] === $GLOBALS['pd_unscheduled'][0], 'Calendar erasure unschedules each reminder row.' );
$calendar_page_two = personal_data_erase( 'calendar', 'member@example.test', 2 );
personal_data_assert( false === $calendar_page_two['items_removed'] && false === $calendar_page_two['items_retained'] && true === $calendar_page_two['done'], 'Calendar erasure later pages are empty.' );
$calendar_unknown = personal_data_erase( 'calendar', 'nobody@example.test' );
personal_data_assert( false === $calendar_unknown['items_removed'] && false === $calendar_unknown['items_retained'] && true === $calendar_unknown['done'], 'Calendar erasure for an unknown email is a completed no-op.' );

personal_data_reset();
$wpdb = $GLOBALS['wpdb'];
$wpdb->tables = [ 'wp_iarf_personal_calendar_reminders' ];
IARF_Personal_Calendar_Event_Service::$erase_result = new WP_Error( 'private_failure', 'private SQL detail' );
IARF_Events_Repository::$erase_result = [ 'removed' => false, 'retained' => false ];
$calendar_events_failed = personal_data_erase( 'calendar', 'member@example.test' );
personal_data_assert( false === $calendar_events_failed['items_removed'] && true === $calendar_events_failed['items_retained'] && true === $calendar_events_failed['done'], 'A personal events service error is reported as retained.' );
personal_data_assert( in_array( 'Private personal calendar events could not be erased.', $calendar_events_failed['messages'], true ) && ! str_contains( implode( ' ', $calendar_events_failed['messages'] ), 'private SQL detail' ), 'A personal events service error names the events without leaking the service error.' );

personal_data_reset();
$wpdb = $GLOBALS['wpdb'];
$wpdb->tables = [ 'wp_iarf_personal_calendar_reminders' ];
$wpdb->rows['wp_iarf_personal_calendar_reminders'] = [ [ 'id' => 5, 'revision' => 2, 'user_id' => 7 ] ];
$wpdb->fail_delete['wp_iarf_personal_calendar_reminders'] = true;
$calendar_reminder_failed = personal_data_erase( 'calendar', 'member@example.test' );
personal_data_assert( false === $calendar_reminder_failed['items_removed'] && true === $calendar_reminder_failed['items_retained'] && true === $calendar_reminder_failed['done'], 'A reminder table delete failure is reported as retained.' );
personal_data_assert( in_array( 'Personal calendar reminders could not be erased.', $calendar_reminder_failed['messages'], true ), 'A reminder table failure names the reminders.' );

personal_data_reset();
$wpdb = $GLOBALS['wpdb'];
$wpdb->tables = [ 'wp_iarf_personal_calendar_reminders' ];
$wpdb->rows['wp_iarf_personal_calendar_reminders'] = [ [ 'id' => 5, 'revision' => 2, 'user_id' => 7 ] ];
$wpdb->fail_results[] = 'reminders_read';
$calendar_reminder_read_failed = personal_data_erase( 'calendar', 'member@example.test' );
personal_data_assert( true === $calendar_reminder_read_failed['items_retained'] && in_array( 'Personal calendar reminders could not be erased.', $calendar_reminder_read_failed['messages'], true ), 'A reminder table read failure is also reported.' );

// Other erasers report database failures instead of claiming success.
personal_data_reset();
$wpdb = $GLOBALS['wpdb'];
$wpdb->tables = [ 'wp_iarf_chat_messages' ];
$wpdb->fail_queries = true;
$chat_failed = personal_data_erase( 'chat', 'member@example.test' );
personal_data_assert( true === $chat_failed['items_retained'] && in_array( 'Some chat data could not be erased.', $chat_failed['messages'], true ), 'Chat erasure reports a failed message update.' );

personal_data_reset();
$wpdb = $GLOBALS['wpdb'];
$wpdb->tables = [ 'wp_iarf_lms_enrollment' ];
$wpdb->fail_delete['wp_iarf_lms_enrollment'] = true;
$learning_failed = personal_data_erase( 'learning', 'member@example.test' );
personal_data_assert( true === $learning_failed['items_retained'] && in_array( 'Some learning records could not be erased.', $learning_failed['messages'], true ), 'Learning erasure reports a failed enrolment delete.' );

personal_data_reset();
$wpdb = $GLOBALS['wpdb'];
$wpdb->tables = [ 'wp_iarf_activity_poll_tracking' ];
$wpdb->fail_delete['wp_iarf_activity_poll_tracking'] = true;
$collaboration_failed = personal_data_erase( 'collaboration', 'member@example.test' );
personal_data_assert( true === $collaboration_failed['items_retained'] && in_array( 'Some collaboration records could not be erased.', $collaboration_failed['messages'], true ), 'Collaboration erasure reports a failed tracking delete.' );

personal_data_reset();
$wpdb = $GLOBALS['wpdb'];
$wpdb->tables = [ 'wp_iarf_analytics_events' ];
$wpdb->fail_delete['wp_iarf_analytics_events'] = true;
$telemetry_failed = personal_data_erase( 'telemetry', 'member@example.test' );
personal_data_assert( true === $telemetry_failed['items_retained'] && in_array( 'Some delivery and analytics records could not be erased.', $telemetry_failed['messages'], true ), 'Telemetry erasure reports a failed delete.' );

$inventory = IARF_Personal_Data_Lifecycle::inventory();
personal_data_assert( str_contains( $inventory['network-telemetry']['retention'], '13 months' ) && str_contains( $inventory['network-telemetry']['retention'], 'without a member' ), 'Telemetry inventory states the 13-month member fold and search retention.' );
personal_data_assert( str_contains( $inventory['network-learning']['retention'], '90 days' ) && str_contains( $inventory['network-learning']['retention'], 'progress and watch totals' ), 'Learning inventory states raw event retention and durable progress totals.' );

// The inventory states what erasure keeps: the eraser keeps the name field and the account name.
$profile_erase_copy = $inventory['network-profile']['erase'];
personal_data_assert( str_contains( $profile_erase_copy, 'profile fields other than the name' ) && str_contains( $profile_erase_copy, 'the name and access-control status retained' ), 'Profile inventory says the name is kept on erasure, as the profile eraser keeps it.' );

// Asking for a copy or an erasure again: a waiting request is named and not sent again unless the member asks for the email again.
$GLOBALS['pd_user_posts'] = [
    41 => (object) [ 'ID' => 41, 'post_title' => 'member@example.test', 'post_name' => 'export_personal_data', 'post_status' => 'request-pending', 'post_date_gmt' => '2026-12-20 10:00:00', 'post_modified_gmt' => '2026-12-20 10:00:00' ],
];
$GLOBALS['pd_sent'] = [];
$waiting = IARF_Personal_Data_Lifecycle::rest_create_request( new PdRestRequest( [ 'action' => 'export' ] ) );
personal_data_assert( false === $waiting->data['created'] && false === $waiting->data['sent'] && 41 === $waiting->data['request']['id'] && [] === $GLOBALS['pd_sent'], 'Asking again for a waiting copy names that request and sends nothing.' );
$resent = IARF_Personal_Data_Lifecycle::rest_create_request( new PdRestRequest( [ 'action' => 'export', 'resend' => true ] ) );
personal_data_assert( false === $resent->data['created'] && true === $resent->data['sent'] && [ 41 ] === $GLOBALS['pd_sent'], 'Sending the email again resends the waiting request, once.' );
$GLOBALS['pd_user_posts'][41]->post_status = 'request-confirmed';
$GLOBALS['pd_sent'] = [];
$confirmed = IARF_Personal_Data_Lifecycle::rest_create_request( new PdRestRequest( [ 'action' => 'export', 'resend' => true ] ) );
personal_data_assert( false === $confirmed->data['sent'] && [] === $GLOBALS['pd_sent'], 'A confirmed request waits for an administrator and is not sent again.' );
$GLOBALS['pd_user_posts'] = [];
$erasure = IARF_Personal_Data_Lifecycle::rest_create_request( new PdRestRequest( [ 'action' => 'erase' ] ) );
personal_data_assert( true === $erasure->data['created'] && true === $erasure->data['sent'] && 'remove_personal_data' === $erasure->data['request']['action_name'] && 1 === count( $GLOBALS['pd_sent'] ), 'A new erasure request is made and its email sent.' );

$policy = IARF_Personal_Data_Lifecycle::privacy_policy_text();
personal_data_assert( str_contains( $policy, '<h3>Profile</h3>' ) && str_contains( $policy, 'Consents given at sign-up: Shows which consents a member gave' ), 'The privacy policy text lists the register entries with what each is kept for.' );
personal_data_assert( ! str_contains( $policy, 'iarf_consent_records' ) && ! str_contains( $policy, 'iarf_approved_at' ), 'The privacy policy text names no meta keys.' );
$GLOBALS['privacy_policy_calls'] = [];
IARF_Personal_Data_Lifecycle::add_privacy_policy_text();
personal_data_assert( 1 === count( $GLOBALS['privacy_policy_calls'] ) && 'IARF Network' === $GLOBALS['privacy_policy_calls'][0][0] && str_contains( $GLOBALS['privacy_policy_calls'][0][1], 'Consents given at sign-up' ), 'The text is handed to WordPress once, under the Network name.' );

echo "Personal data privacy checks passed ({$assertions} assertions).\n";
