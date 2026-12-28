<?php
/**
 * Search result rows reach the search dialog in the request's language.
 *
 * The dialog prints a result's badges, meta line and fallback title as the
 * server sends them. Each first-party provider (and the calendar's events
 * adapter) now builds them from literal gettext calls, mapping stored values
 * (group visibility, course type, publication status, Drive file kind)
 * through translated labels. The test answers gettext from the shipped
 * catalogue of each launch language, runs every provider's real search over
 * fixtures and checks what a member would read, while the result `type` keys
 * that clients use stay English. It also reads every literal message in the
 * provider files and requires a translation of each in all six catalogues.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['text_catalogue'] = [];
$GLOBALS['text_wrong_domains'] = [];

function text_translate( string $key, string $domain, string $fallback ): string {
    if ( $domain !== 'iarf-network' ) {
        $GLOBALS['text_wrong_domains'][] = "{$fallback} ({$domain})";
        return $fallback;
    }
    $translation = $GLOBALS['text_catalogue'][ $key ] ?? '';
    return is_string( $translation ) && $translation !== '' ? $translation : $fallback;
}
function __( $text, $domain = 'default' ) {
    return text_translate( $text, $domain, $text );
}
function _x( $text, $context, $domain = 'default' ) {
    return text_translate( $context . "\x04" . $text, $domain, $text );
}
function _n( $single, $plural, $number, $domain = 'default' ) {
    $fallback = (int) $number === 1 ? $single : $plural;
    if ( $domain !== 'iarf-network' ) {
        $GLOBALS['text_wrong_domains'][] = "{$single} ({$domain})";
        return $fallback;
    }
    // The fixtures count one member: every catalogue's first form.
    $forms = $GLOBALS['text_catalogue'][ $single ] ?? [];
    $form = is_array( $forms ) ? ( $forms[ (int) $number === 1 ? 0 : 1 ] ?? '' ) : '';
    return $form !== '' ? $form : $fallback;
}

function is_wp_error( $value ) {
    unset( $value );
    return false;
}
function wp_unslash( $value ) {
    return is_string( $value ) ? stripslashes( $value ) : $value;
}
function wp_strip_all_tags( $value ) {
    return strip_tags( (string) $value );
}
function strip_shortcodes( $value ) {
    return (string) $value;
}
function remove_accents( $value ) {
    return (string) $value;
}
function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}
function sanitize_text_field( $value ) {
    return trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $value ) ) );
}
function wp_parse_url( $value ) {
    return parse_url( (string) $value );
}
function esc_url_raw( $value, $protocols = null ) {
    unset( $protocols );
    return trim( (string) $value );
}
function home_url( $path = '' ) {
    return 'https://example.org' . $path;
}
function apply_filters( $hook, $value ) {
    if ( $hook === 'iarf_network_trustee_drive_group_id' ) return 10;
    return $value;
}
function get_option( $name, $default = false ) {
    if ( $name === 'date_format' ) return 'j F Y';
    if ( $name === 'time_format' ) return 'H:i';
    return $default;
}
function date_i18n( $format, $timestamp ) {
    unset( $format, $timestamp );
    return '1 December 2026';
}
function get_current_user_id() {
    return 7;
}
function current_user_can( $capability ) {
    return $capability === 'manage_options';
}
function iarf_user_approval_status( $user_id ) {
    unset( $user_id );
    return 'approved';
}

// Activity.
function bp_activity_get( $args ) {
    unset( $args );
    return [ 'activities' => [
        (object) [ 'id' => 1, 'user_id' => 20, 'action' => '', 'content' => 'Board minutes for review', 'date_recorded' => '2026-11-27 10:00:00' ],
        (object) [ 'id' => 2, 'user_id' => 21, 'action' => '', 'content' => 'Board update', 'date_recorded' => '' ],
    ] ];
}
function iarf_user_can_view_activity( $activity, $user_id ) {
    unset( $activity, $user_id );
    return true;
}
function iarf_activity_root_object( $activity ) {
    return $activity;
}
function bp_activity_get_meta( $id, $key, $single = true ) {
    unset( $key, $single );
    return (int) $id === 1 ? 'Board topic' : '';
}
function buddypress() {
    return (object) [ 'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ] ];
}
function bp_activity_get_permalink( $id ) {
    return 'https://example.org/network/activity/' . (int) $id . '/';
}
function bp_core_get_user_displayname( $user_id ) {
    // A name whose last character ends in byte 0xB7 in UTF-8: a byte-wise
    // trim( ..., ' ·' ) used to cut it in half.
    return (int) $user_id === 21 ? 'タカシ' : 'Anna';
}
function bp_core_time_since( $date ) {
    unset( $date );
    return '2 days ago';
}

// Groups.
function groups_get_groups( $args ) {
    // BuddyPress searches names and descriptions for the query's strongest term.
    $groups = [
        (object) [ 'id' => 5, 'name' => 'Board governance', 'description' => '', 'status' => 'private', 'slug' => 'board-group', 'total_member_count' => 1, 'last_activity' => '' ],
    ];
    $term = mb_strtolower( (string) ( $args['search_terms'] ?? '' ) );
    return [ 'groups' => array_values( array_filter( $groups, static fn( $group ) => $term === '' || str_contains( mb_strtolower( $group->name . ' ' . $group->description ), $term ) ) ) ];
}
function bp_core_fetch_avatar( $args ) {
    unset( $args );
    return '';
}

// Group pages.
function get_posts( $args ) {
    unset( $args );
    return [
        (object) [ 'ID' => 31, 'post_title' => 'Board handbook', 'post_content' => 'Board', 'post_modified_gmt' => '2026-11-01 10:00:00' ],
        (object) [ 'ID' => 32, 'post_title' => 'Board archive', 'post_content' => 'Board', 'post_modified_gmt' => '2026-11-01 10:00:00' ],
    ];
}
function get_post_meta( $id, $key, $single = true ) {
    unset( $single );
    if ( $key === '_iarf_page_type' ) return (int) $id === 32 ? 'link' : 'standard';
    if ( $key === '_iarf_custom_link' ) return (int) $id === 32 ? 'https://example.org/archive' : '';
    return '';
}
function iarf_group_page_normalize_custom_link( $value ) {
    return (string) $value;
}
function iarf_group_page_navigation_slug( $page, $pages ) {
    unset( $pages );
    return 'page-' . (int) $page->ID;
}

// Members.
function iarf_user_is_approved( $user_id ) {
    unset( $user_id );
    return true;
}
function get_userdata( $user_id ) {
    return (object) [ 'display_name' => 'Board Member ' . (int) $user_id, 'user_nicename' => 'member-' . (int) $user_id, 'spam' => 0, 'deleted' => 0 ];
}
function iarf_member_shows_last_activity( $member_id, $viewer_id ) { return true; }
function bp_get_user_last_activity( $user_id ) {
    return (int) $user_id === 41 ? '2026-11-27 10:00:00' : '';
}
class BP_User_Query {
    public $results;
    public function __construct( $args ) {
        unset( $args );
        $this->results = [ (object) [ 'ID' => 40 ], (object) [ 'ID' => 41 ] ];
    }
}

// Messages.
function get_avatar_url( $user_id, $args = [] ) {
    unset( $user_id, $args );
    return '';
}
$GLOBALS['wpdb'] = new class() {
    public $prefix = 'wp_';
    public $users = 'wp_users';
    public function esc_like( $value ) {
        return (string) $value;
    }
    public function prepare( $query, $args ) {
        unset( $args );
        return $query;
    }
    /** The only titled discussion in this fixture is already among the activities above. */
    public function get_col( $query ) {
        unset( $query );
        return [];
    }
    public function get_results( $query ) {
        if ( str_contains( $query, 'SELECT p.thread_id, u.display_name' ) ) {
            return [ (object) [ 'thread_id' => 3, 'display_name' => 'Anna' ] ];
        }
        return [
            (object) [ 'id' => 51, 'thread_id' => 1, 'content' => 'Board notes', 'created_at' => '2026-11-27 10:00:00', 'sender_id' => 7, 'subject' => '', 'sender_name' => 'Luke' ],
            (object) [ 'id' => 52, 'thread_id' => 2, 'content' => 'Board agenda', 'created_at' => '2026-11-27 10:00:00', 'sender_id' => 9, 'subject' => '', 'sender_name' => '' ],
            (object) [ 'id' => 53, 'thread_id' => 3, 'content' => 'Board budget', 'created_at' => '2026-11-27 10:00:00', 'sender_id' => 9, 'subject' => '', 'sender_name' => 'Anna' ],
        ];
    }
};

// Courses.
class IARF_LMS_Access_Policy {}
class IARF_Course_Service {
    public function get_courses( $view, $user_id, $options ) {
        unset( $view, $user_id, $options );
        return [
            (object) [ 'id' => 61, 'title' => 'Board programme', 'description' => '', 'type' => 'live', 'status' => 'draft', 'capabilities' => [ 'can_view_overview' => true ], 'contributors' => [], 'permalink' => 'https://example.org/courses/board/' ],
            (object) [ 'id' => 62, 'title' => 'Board series', 'description' => '', 'type' => 'series', 'status' => 'published', 'capabilities' => [ 'can_view_overview' => true ], 'contributors' => [ [ 'display_name' => 'Anna' ] ], 'permalink' => 'https://example.org/courses/series/' ],
            (object) [ 'id' => 63, 'title' => 'Board workshop', 'description' => '', 'type' => 'workshop', 'status' => 'review', 'capabilities' => [ 'can_view_overview' => true ], 'contributors' => [], 'permalink' => 'https://example.org/courses/workshop/' ],
        ];
    }
}

// Meetings.
class IARF_Meetings_Service {
    public function can_view_group_meetings( $group_id ) {
        unset( $group_id );
        return true;
    }
    public function search_meetings( $group_id, $term, $limit ) {
        unset( $group_id, $term, $limit );
        return [
            [ 'id' => 71, 'title' => 'Board meeting', 'description' => '', 'start_at' => '2026-12-01 10:00:00', 'type_name' => '' ],
            [ 'id' => 72, 'title' => 'Board poll', 'description' => '', 'start_at' => '', 'updated_at' => '2026-11-27 10:00:00' ],
        ];
    }
}

// Drive.
class IARF_GDrive_Service {
    public function is_active() {
        return true;
    }
    public function get_group_folders( $group_id ) {
        unset( $group_id );
        return [ [ 'id' => 'drive-root' ] ];
    }
    public function search_within_roots( $term, $roots, $limit ) {
        unset( $term, $roots, $limit );
        return [
            [ 'id' => 'f1', 'name' => 'Board budget', 'url' => 'https://drive.google.com/f1', 'mime' => 'application/vnd.google-apps.spreadsheet', 'modified' => '2026-11-01T10:00:00Z' ],
            [ 'id' => 'f2', 'name' => 'Board papers', 'url' => 'https://drive.google.com/f2', 'mime' => 'application/vnd.google-apps.folder' ],
        ];
    }
    public function last_search_was_truncated() {
        return false;
    }
}

// Calendar.
class IARF_Cal_Database {
    public static function get_events_with_categories( $args ) {
        unset( $args );
        return [
            (object) [ 'id' => 81, 'title' => 'Board retreat', 'description' => '', 'status' => 'pending', 'start_date' => '', 'event_url' => 'https://example.org/events/retreat/' ],
            (object) [ 'id' => 82, 'title' => 'Board archive day', 'description' => '', 'status' => 'archived', 'start_date' => '2026-12-01 10:00:00', 'event_url' => 'https://example.org/events/archive/' ],
        ];
    }
    public static function current_user_can_view_event( $event ) {
        unset( $event );
        return true;
    }
    public static function get_event_tags_for_events( $event_ids ) {
        return array_fill_keys( $event_ids, array() );
    }
    public static function current_user_has_member_access() {
        return false;
    }
    public static function current_user_can_moderate_events() {
        return false;
    }
    public static function get_event_organisers( $event ) {
        unset( $event );
        return array();
    }
}
class IARF_Cal_Helpers {
    public static function prepare_event_for_display( $event ) {
        return $event;
    }
    public static function display_title( $event, $viewer_editor ) {
        unset( $viewer_editor );
        return (string) $event->title;
    }
    public static function display_description( $description ) {
        return (string) $description;
    }
    public static function prewarm_lms_enrollments( $events ) {
        unset( $events );
    }
    public static function prewarm_contributors( $events ) {
        unset( $events );
    }
}
class IARF_Cal_Worship_Query {
    public static function preload_links( $event_ids ) {
        unset( $event_ids );
    }
}
class WP_Error {}

function wp_timezone() {
    return new DateTimeZone( 'UTC' );
}
function wp_date( $format, $timestamp = null, $timezone = null ) {
    $date = new DateTimeImmutable( '@' . (int) ( $timestamp ?? time() ) );
    return $date->setTimezone( $timezone ?? new DateTimeZone( 'UTC' ) )->format( $format );
}
$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require $plugin . '/inc/services/class-search-query.php';
require $plugin . '/inc/services/class-search-access-context.php';
require $plugin . '/inc/services/class-search-result.php';
require $plugin . '/inc/services/class-search-provider.php';
require $plugin . '/inc/services/class-search-provider-base.php';
$provider_files = glob( $plugin . '/inc/services/class-search-provider-*.php' );
foreach ( $provider_files as $file ) {
    require_once $file;
}
require $plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-worship-catalogue.php';
$calendar_file = $plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-network-search-provider.php';
require $calendar_file;

function text_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['text_passes'] = ( $GLOBALS['text_passes'] ?? 0 ) + 1;
}

/**
 * Translated entries of a PO file, keyed as gettext keys them ("context\x04msgid").
 *
 * Plural entries map to their list of forms. Fuzzy entries are left out, as
 * msgfmt leaves them out of the compiled catalogue.
 *
 * @return array<string, string|list<string>>
 */
function text_read_catalogue( string $path ): array {
    $entries = [];
    $entry = [];
    $field = '';
    $flush = static function() use ( &$entries, &$entry ) {
        if ( ( $entry['msgid'] ?? '' ) !== '' && empty( $entry['fuzzy'] ) ) {
            $key = isset( $entry['msgctxt'] ) ? $entry['msgctxt'] . "\x04" . $entry['msgid'] : $entry['msgid'];
            if ( isset( $entry['msgid_plural'] ) ) {
                $forms = [];
                foreach ( $entry as $name => $value ) {
                    if ( preg_match( '/^msgstr\[(\d+)\]$/', (string) $name, $match ) ) $forms[ (int) $match[1] ] = $value;
                }
                ksort( $forms );
                $entries[ $key ] = array_values( $forms );
            } elseif ( isset( $entry['msgstr'] ) ) {
                $entries[ $key ] = $entry['msgstr'];
            }
        }
        $entry = [];
    };
    foreach ( file( $path, FILE_IGNORE_NEW_LINES ) as $line ) {
        if ( trim( $line ) === '' ) {
            $flush();
            $field = '';
            continue;
        }
        if ( $line[0] === '#' ) {
            if ( str_starts_with( $line, '#,' ) && str_contains( $line, 'fuzzy' ) ) $entry['fuzzy'] = true;
            continue;
        }
        if ( preg_match( '/^(msgctxt|msgid|msgid_plural|msgstr(?:\[\d+\])?) "(.*)"$/', $line, $match ) ) {
            $field = $match[1];
            $entry[ $field ] = stripcslashes( $match[2] );
        } elseif ( $field !== '' && preg_match( '/^"(.*)"$/', $line, $match ) ) {
            $entry[ $field ] .= stripcslashes( $match[1] );
        }
    }
    $flush();
    return $entries;
}

/**
 * Literal gettext calls in a PHP file: [ key, is_plural, display ].
 *
 * @return list<array{0: string, 1: bool, 2: string}>
 */
function text_literal_messages( string $path ): array {
    $tokens = array_values( array_filter(
        token_get_all( (string) file_get_contents( $path ) ),
        static fn( $token ) => ! is_array( $token ) || ! in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true )
    ) );
    $messages = [];
    $literal = static function( $token ): ?string {
        if ( ! is_array( $token ) || $token[0] !== T_CONSTANT_ENCAPSED_STRING ) return null;
        return stripcslashes( substr( $token[1], 1, -1 ) );
    };
    foreach ( $tokens as $i => $token ) {
        if ( ! is_array( $token ) || $token[0] !== T_STRING || ! in_array( $token[1], [ '__', '_x', '_n' ], true ) ) continue;
        if ( ( $tokens[ $i + 1 ] ?? null ) !== '(' ) continue;
        $first = $literal( $tokens[ $i + 2 ] ?? null );
        text_assert( $first !== null, basename( $path ) . " calls {$token[1]}() with a literal message" );
        if ( $token[1] === '_x' ) {
            $context = $literal( $tokens[ $i + 4 ] ?? null );
            text_assert( $context !== null, basename( $path ) . " gives \"{$first}\" a literal context" );
            $messages[] = [ $context . "\x04" . $first, false, "{$first} ({$context})" ];
        } else {
            $messages[] = [ $first, $token[1] === '_n', $first ];
        }
    }
    return $messages;
}

/** The message as the current catalogue gives it; outside English it must be translated. */
function t( string $text, ?string $context = null ): string {
    $key = $context === null ? $text : $context . "\x04" . $text;
    if ( $GLOBALS['text_locale'] === 'en_US' ) return $text;
    $translation = $GLOBALS['text_catalogue'][ $key ] ?? '';
    text_assert( is_string( $translation ) && $translation !== '', "{$GLOBALS['text_locale']} catalogue translates \"{$text}\"" );
    return $translation;
}
function tn( string $single, string $plural, int $number ): string {
    if ( $GLOBALS['text_locale'] === 'en_US' ) return $number === 1 ? $single : $plural;
    $forms = $GLOBALS['text_catalogue'][ $single ] ?? [];
    $form = is_array( $forms ) ? ( $forms[ $number === 1 ? 0 : 1 ] ?? '' ) : '';
    text_assert( $form !== '', "{$GLOBALS['text_locale']} catalogue translates \"{$single}\"" );
    return $form;
}

/**
 * A provider's results as the REST response carries them, keyed by resource id.
 *
 * @return array<string, array<string, mixed>>
 */
function text_rows( IARF_Search_Provider_Base $provider, string $term, string $scope = 'global', $group = null ): array {
    $query = IARF_Search_Query::from_values( [ 'term' => $term, 'scope' => $scope, 'group_id' => $group ? 10 : 0 ] );
    $results = $provider->search( $query, IARF_Search_Access_Context::current(), $group );
    text_assert( is_array( $results ), get_class( $provider ) . ' answers' );
    $rows = [];
    foreach ( $results as $result ) {
        $row = IARF_Search_Result::normalize( $result, [ 'key' => $result['provider'], 'label' => 'Source', 'order' => 1 ] );
        text_assert( is_array( $row ), get_class( $provider ) . ' result normalises' );
        $rows[ $row['resource_id'] ] = $row;
    }
    return $rows;
}

$locales = [ 'en_US', 'de_DE_formal', 'hi_IN', 'hu_HU', 'ja', 'nl_NL', 'pl_PL' ];
$group = (object) [ 'id' => 10, 'slug' => 'board' ];

foreach ( $locales as $locale ) {
    $GLOBALS['text_locale'] = $locale;
    $GLOBALS['text_catalogue'] = $locale === 'en_US'
        ? []
        : text_read_catalogue( "{$plugin}/languages/iarf-network-{$locale}.po" );

    // Every literal message in the providers has a translation in this catalogue.
    if ( $locale !== 'en_US' ) {
        foreach ( array_merge( $provider_files, [ $calendar_file ] ) as $file ) {
            foreach ( text_literal_messages( $file ) as [ $key, $plural, $display ] ) {
                $translation = $GLOBALS['text_catalogue'][ $key ] ?? '';
                $translated = $plural
                    ? is_array( $translation ) && ( $translation[0] ?? '' ) !== ''
                    : is_string( $translation ) && $translation !== '';
                text_assert( $translated, "{$locale} catalogue translates \"{$display}\" from " . basename( $file ) );
            }
        }
    }

    $activity = text_rows( new IARF_Search_Provider_Activity(), 'board' );
    text_assert( $activity['1']['badges'] === [ t( 'Discussion' ) ] && $activity['1']['type'] === 'topic', "{$locale} names a titled post a discussion" );
    text_assert( $activity['1']['meta'] === 'Anna · 2 days ago', "{$locale} activity meta keeps its author and time" );
    text_assert( $activity['2']['badges'] === [ t( 'Activity' ) ] && $activity['2']['type'] === 'activity', "{$locale} names an untitled post activity" );
    text_assert( $activity['2']['title'] === t( 'Network activity' ), "{$locale} gives an untitled post a translated title" );
    text_assert( $activity['2']['meta'] === 'タカシ', "{$locale} activity meta keeps a name ending in シ whole" );

    $meetings = text_rows( new IARF_Search_Provider_Meetings(), 'board', 'group', $group );
    text_assert( $meetings['71']['badges'] === [ t( 'Meeting' ) ], "{$locale} names a dated meeting" );
    text_assert( $meetings['72']['badges'] === [ t( 'Date poll' ) ], "{$locale} names a meeting still being scheduled" );
    text_assert( $meetings['72']['meta'] === t( 'Scheduling poll' ), "{$locale} describes the open scheduling poll" );

    $groups = text_rows( new IARF_Search_Provider_Groups(), 'board' );
    $expected_group_meta = t( 'Private', 'group visibility' ) . ' · ' . sprintf( tn( '%d member', '%d members', 1 ), 1 );
    text_assert( $groups['5']['meta'] === $expected_group_meta, "{$locale} group meta reads \"{$expected_group_meta}\", not \"{$groups['5']['meta']}\"" );
    // The strongest (longest) term fetches candidates by name; the visibility word narrows them.
    text_assert( isset( text_rows( new IARF_Search_Provider_Groups(), 'governance private' )['5'] ), "{$locale} still narrows to a private group by its stored visibility" );
    $visibility_word = t( 'Private', 'group visibility' );
    text_assert( isset( text_rows( new IARF_Search_Provider_Groups(), 'governance ' . mb_strtolower( $visibility_word ) )['5'] ), "{$locale} narrows to a private group by the reader's word \"{$visibility_word}\"" );
    text_assert( text_rows( new IARF_Search_Provider_Groups(), 'governance hidden' ) === [], "{$locale} leaves a private group out of a search for hidden ones" );

    $courses = text_rows( new IARF_Search_Provider_Courses(), 'board' );
    text_assert( $courses['61']['badges'] === [ t( 'Live Course' ), t( 'Draft', 'publication status' ) ], "{$locale} labels a draft live course" );
    text_assert( $courses['61']['meta'] === t( 'Live Course' ), "{$locale} course meta falls back to its translated type" );
    text_assert( $courses['62']['badges'] === [ t( 'Discussion Series' ) ] && $courses['62']['meta'] === 'Anna', "{$locale} labels a published series in the catalogue's words" );
    text_assert( $courses['63']['badges'] === [ 'Workshop', 'Review' ], "{$locale} keeps unknown course types and statuses in their stored words" );
    text_assert( ! isset( text_rows( new IARF_Search_Provider_Courses(), 'board course' )['61'] ), "{$locale} does not match a live course by its displayed type" );

    $messages = text_rows( new IARF_Search_Provider_Messages(), 'board' );
    text_assert( $messages['51']['title'] === sprintf( t( '%s in a conversation' ), t( 'You' ) ), "{$locale} titles the reader's own message" );
    text_assert( $messages['52']['title'] === sprintf( t( '%s in a conversation' ), t( 'A member' ) ), "{$locale} titles a message from an unnamed member" );
    text_assert( $messages['53']['title'] === 'Anna · Anna', "{$locale} titles a message by sender and participants" );

    $drive = text_rows( new IARF_Search_Provider_Drive(), 'board' );
    text_assert( $drive['f1']['type'] === 'spreadsheet' && $drive['f2']['type'] === 'folder', "{$locale} keeps English Drive type keys" );
    text_assert( $drive['f1']['excerpt'] === sprintf( t( 'Google Drive %s' ), t( 'Spreadsheet' ) ), "{$locale} describes a spreadsheet" );
    text_assert( $drive['f1']['meta'] === sprintf( t( 'Modified %s' ), '1 November 2026' ), "{$locale} dates a Drive file's last change" );
    text_assert( $drive['f2']['excerpt'] === sprintf( t( 'Google Drive %s' ), t( 'Folder' ) ) && $drive['f2']['meta'] === t( 'Google Drive' ), "{$locale} describes an undated folder" );
    $documents = text_rows( new IARF_Search_Provider_Group_Documents(), 'board', 'group', $group );
    text_assert( $documents['f1']['excerpt'] === $drive['f1']['excerpt'], "{$locale} group documents share the Drive wording" );

    $pages = text_rows( new IARF_Search_Provider_Group_Pages(), 'board', 'group', $group );
    text_assert( $pages['31']['meta'] === t( 'Group page' ) && $pages['32']['meta'] === t( 'Group link' ), "{$locale} names group pages and links" );

    $members = text_rows( new IARF_Search_Provider_Members(), 'board' );
    text_assert( $members['40']['meta'] === t( 'Network member' ), "{$locale} describes a member with no recorded activity" );
    text_assert( $members['41']['meta'] === sprintf( t( 'Active %s' ), '2 days ago' ), "{$locale} says when a member was last active" );

    $events = text_rows( new IARF_Cal_Network_Search_Provider(), 'board' );
    text_assert( $events['81']['badges'] === [ t( 'Event' ), t( 'Pending', 'publication status' ) ], "{$locale} labels a pending event for moderators" );
    text_assert( $events['81']['meta'] === t( 'Date to be announced' ), "{$locale} says an undated event's date is to come" );
    text_assert( $events['82']['badges'] === [ t( 'Event' ), t( 'Archived', 'publication status' ) ], "{$locale} labels an archived event for moderators" );
}

text_assert( $GLOBALS['text_wrong_domains'] === [], 'search result text uses the iarf-network text domain' );

echo 'Search result text translation tests passed (' . $GLOBALS['text_passes'] . " assertions).\n";
