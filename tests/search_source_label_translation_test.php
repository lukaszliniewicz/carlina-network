<?php
/**
 * Search source names reach the search dialog in the request's language.
 *
 * Every first-party provider names its source with a literal
 * _x( ..., 'search source', 'iarf-network' ). The test answers gettext from
 * the shipped catalogue of each launch language, as WordPress does once the
 * request's locale is set, and runs the real search service: the sources in
 * the response metadata and the source name on a result carry the
 * translation, while the provider keys that clients and saved preferences
 * use stay as they are.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['label_catalogue'] = [];
$GLOBALS['label_wrong_domains'] = [];

function _x( $text, $context, $domain = 'default' ) {
    if ( $domain !== 'iarf-network' ) {
        $GLOBALS['label_wrong_domains'][] = "{$text} ({$domain})";
        return $text;
    }
    $translation = $GLOBALS['label_catalogue'][ $context . "\x04" . $text ] ?? '';
    return $translation !== '' ? $translation : $text;
}
function __( $text, $domain = 'default' ) {
    if ( $domain !== 'iarf-network' ) {
        $GLOBALS['label_wrong_domains'][] = "{$text} ({$domain})";
    }
    return $text;
}
function iarf_network_identity(): array {
    return [ 'short_name' => 'Example Network' ];
}
function wp_unslash( $value ) {
    return is_string( $value ) ? stripslashes( $value ) : $value;
}
function wp_strip_all_tags( $value ) {
    return strip_tags( (string) $value );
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
function apply_filters( $hook, $value, ...$args ) {
    if ( isset( $GLOBALS['label_filters'][ $hook ] ) ) {
        return $GLOBALS['label_filters'][ $hook ]( $value, ...$args );
    }
    if ( $hook === 'iarf_network_search_providers' ) {
        // The calendar module registers its adapter through this filter.
        $value[] = new IARF_Cal_Network_Search_Provider();
    }
    if ( $hook === 'iarf_network_trustee_drive_group_id' ) return 10;
    return $value;
}
function do_action( $hook, ...$args ) {
    unset( $hook, $args );
}
function wp_generate_uuid4() {
    return 'label-test';
}
function wp_parse_url( $value ) {
    return parse_url( (string) $value );
}
function esc_url_raw( $value, $protocols = null ) {
    unset( $protocols );
    return filter_var( trim( (string) $value ), FILTER_VALIDATE_URL ) ? trim( (string) $value ) : '';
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

// Each provider's own availability check, answered yes so every source is listed.
function bp_activity_get() {}
function iarf_user_can_view_activity() {}
function groups_get_groups() {}
function get_posts( $args ) {
    unset( $args );
    return [ 1 ];
}
function groups_get_groupmeta( $group_id, $key, $single = true ) {
    unset( $group_id, $key, $single );
    return '1';
}
class BP_User_Query {}
class IARF_Course_Service {}
class IARF_LMS_Access_Policy {}
class IARF_Cal_Database {}
class IARF_Cal_Helpers {}
class IARF_Meetings_Service {
    public function can_view_group_meetings( $group_id ) {
        unset( $group_id );
        return true;
    }
}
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
        return [];
    }
    public function last_search_was_truncated() {
        return false;
    }
}

function is_wp_error( $value ) {
    unset( $value );
    return false;
}
function wp_timezone() {
    return new DateTimeZone( 'UTC' );
}
function wp_date( $format, $timestamp = null, $timezone = null ) {
    $date = new DateTimeImmutable( '@' . (int) ( $timestamp ?? time() ) );
    return $date->setTimezone( $timezone ?? new DateTimeZone( 'UTC' ) )->format( $format );
}
function get_option( $name, $default = false ) {
    if ( $name === 'date_format' ) return 'j F Y';
    if ( $name === 'time_format' ) return 'H:i';
    return $default;
}
$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require_once $plugin . '/inc/services/class-group-service.php';
require $plugin . '/inc/services/class-search-query.php';
require $plugin . '/inc/services/class-search-access-context.php';
require $plugin . '/inc/services/class-search-result.php';
require $plugin . '/inc/services/class-search-service.php';
require $plugin . '/inc/services/class-search-provider.php';
require $plugin . '/inc/services/class-search-provider-base.php';
$provider_files = glob( $plugin . '/inc/services/class-search-provider-*.php' );
foreach ( $provider_files as $file ) {
    require_once $file;
}
require $plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-network-search-provider.php';

function label_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['label_passes'] = ( $GLOBALS['label_passes'] ?? 0 ) + 1;
}

/**
 * Translated entries of a PO file, keyed as gettext keys them ("context\x04msgid").
 *
 * Fuzzy entries are left out, as msgfmt leaves them out of the compiled catalogue.
 *
 * @return array<string, string>
 */
function label_read_catalogue( string $path ): array {
    $entries = [];
    $entry = [];
    $field = '';
    $flush = static function() use ( &$entries, &$entry ) {
        if ( ( $entry['msgid'] ?? '' ) !== '' && isset( $entry['msgstr'] ) && empty( $entry['fuzzy'] ) ) {
            $key = isset( $entry['msgctxt'] ) ? $entry['msgctxt'] . "\x04" . $entry['msgid'] : $entry['msgid'];
            $entries[ $key ] = $entry['msgstr'];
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

// Every first-party provider names its source itself: none inherits the base's
// untranslated fallback or keeps an English $label default.
$provider_classes = [ 'IARF_Cal_Network_Search_Provider' ];
foreach ( $provider_files as $file ) {
    $slug = substr( basename( $file, '.php' ), strlen( 'class-search-provider-' ) );
    if ( $slug === 'base' ) continue;
    $provider_classes[] = 'IARF_Search_Provider_' . str_replace( ' ', '_', ucwords( str_replace( '-', ' ', $slug ) ) );
}
foreach ( $provider_classes as $class ) {
    label_assert( class_exists( $class ), "{$class} exists for its provider file" );
    $method = new ReflectionMethod( $class, 'display_label' );
    label_assert(
        $method->getDeclaringClass()->getName() === $class,
        "{$class} returns its own translatable source name"
    );
    $defaults = ( new ReflectionClass( $class ) )->getDefaultProperties();
    label_assert( ( $defaults['label'] ?? '' ) === '', "{$class} keeps no untranslated \$label" );
}

$english = [
    'global' => [
        'posts'    => 'Articles & pages',
        'events'   => 'Events',
        'courses'  => 'Courses',
        'groups'   => 'Groups',
        'activity' => 'Discussions',
        'members'  => 'Members',
        'messages' => 'My messages',
        'gdrive'   => 'Drive',
    ],
    'group' => [
        'activity'  => 'Discussions & activity',
        'pages'     => 'Group pages',
        'meetings'  => 'Meetings',
        'events'    => 'Group events',
        'documents' => 'Group documents',
    ],
];
// The published Network guide already names this source with these words.
$my_messages = [
    'de_DE_formal' => 'Meine Nachrichten',
    'hi_IN'        => 'मेरे संदेश',
    'hu_HU'        => 'Üzeneteim',
    'ja'           => 'マイメッセージ',
    'nl_NL'        => 'Mijn berichten',
    'pl_PL'        => 'Moje wiadomości',
];

$group = (object) [ 'id' => 10, 'name' => 'Test group' ];
// The neutral wording: a site that sets nothing gets the plugin's own source name and sentences.
$GLOBALS['label_filters'] = [];
$provider_rows = static function (): array {
    $query    = IARF_Search_Query::from_values( [ 'term' => '', 'scope' => 'global', 'group_id' => 0 ] );
    $response = ( new IARF_Search_Service() )->search( $query, IARF_Search_Access_Context::current(), null );
    return array_column( $response['meta']['providers'], null, 'key' );
};
$neutral = $provider_rows();
label_assert( $neutral['gdrive']['label'] === 'Drive', 'the Drive source has the neutral name by default' );
label_assert( $neutral['gdrive']['description'] === 'Files available through the drive.', 'the Drive source has a neutral description' );
label_assert( $neutral['posts']['description'] === 'News, reports, and public Example Network pages.', 'the articles source names the site in its neutral description' );
label_assert( $neutral['events']['description'] === 'Webinars, meetings, and calendar events.', 'an unchanged source keeps its wording' );

// The Network sets its own Drive name and two sentences, with the same texts and msgids as before.
$GLOBALS['label_filters']['iarf_drive_source_label'] = static fn() => _x( 'Trustee Drive', 'search source', 'iarf-network' );
$GLOBALS['label_filters']['iarf_search_source_description'] = static fn( $text, $key ) => match ( $key ) {
    'posts'  => sprintf( __( 'News, reports, advocacy, and public %s pages.', 'iarf-network' ), 'Example Network' ),
    'gdrive' => __( 'Files available through the Trustee Drive.', 'iarf-network' ),
    default  => $text,
};
$network = $provider_rows();
label_assert( $network['gdrive']['label'] === 'Trustee Drive', 'a site can name the Drive source' );
label_assert( $network['gdrive']['description'] === 'Files available through the Trustee Drive.', 'a site can set the Drive description' );
label_assert( $network['posts']['description'] === 'News, reports, advocacy, and public Example Network pages.', 'a site can set the articles description' );

// The Network's catalogues translate the Network's own names; a site translates the names it sets.
$GLOBALS['label_filters'] = [];
foreach ( array_merge( [ 'en_US' ], array_keys( $my_messages ) ) as $locale ) {
    $GLOBALS['label_catalogue'] = $locale === 'en_US'
        ? []
        : label_read_catalogue( "{$plugin}/languages/iarf-network-{$locale}.po" );
    $context = IARF_Search_Access_Context::current();
    $service = new IARF_Search_Service();

    foreach ( $english as $scope => $sources ) {
        $query = IARF_Search_Query::from_values( [
            'term'     => '',
            'scope'    => $scope,
            'group_id' => $scope === 'group' ? 10 : 0,
        ] );
        $response = $service->search( $query, $context, $scope === 'group' ? $group : null );
        label_assert( is_array( $response ), "{$locale} {$scope} search answers" );
        $labels = array_column( $response['meta']['providers'], 'label', 'key' );
        ksort( $labels );
        $keys = array_keys( $sources );
        sort( $keys );
        label_assert(
            array_keys( $labels ) === $keys,
            "{$locale} {$scope} search lists every source under its unchanged key"
        );

        foreach ( $sources as $key => $source ) {
            $expected = $source;
            if ( $locale !== 'en_US' ) {
                $expected = $GLOBALS['label_catalogue'][ "search source\x04{$source}" ] ?? '';
                label_assert( $expected !== '', "{$locale} catalogue translates the search source \"{$source}\"" );
            }
            label_assert(
                $labels[ $key ] === $expected,
                "{$locale} {$scope} names the {$key} source \"{$expected}\", not \"{$labels[ $key ]}\""
            );
        }
    }

    if ( $locale !== 'en_US' ) {
        $messages = ( new IARF_Search_Provider_Messages() )->descriptor( $context, 'global' );
        label_assert(
            $messages['label'] === $my_messages[ $locale ],
            "{$locale} names My messages as the published guide does"
        );
        $result = IARF_Search_Result::normalize(
            [ 'title' => 'A conversation', 'url' => 'https://example.org/network/messages/?thread_id=1' ],
            $messages
        );
        label_assert(
            $result['provider_label'] === $my_messages[ $locale ] && $result['provider'] === 'messages',
            "{$locale} result badge carries the translated source name and the unchanged key"
        );
    }
}

label_assert( $GLOBALS['label_wrong_domains'] === [], 'search source names use the iarf-network text domain' );

echo 'Search source label translation tests passed (' . $GLOBALS['label_passes'] . " assertions).\n";
