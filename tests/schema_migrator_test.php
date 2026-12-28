<?php
function iarf_network_name(): string { return 'IARF Network'; }
/**
 * The schema runner over the network's real registry. A site as IARF has it (every stamp at the
 * code's version, every table present) is left alone by the dry run and by the button; a stale or
 * incomplete module is found, and only that module runs; a step whose tables do not verify stays
 * waiting; a failing step is kept for the notice; a busy lock runs nothing; a managed site keeps
 * its own tables; the notice speaks only to administrators.
 */

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'ARRAY_A', 'ARRAY_A' );
// The runner logs a failed step once; this test checks the report, not the log.
ini_set( 'error_log', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null' );

class WP_Error {
    public function __construct( private string $code = '', private string $message = '' ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( string $text, string $domain = '' ): string { return $text; }
function esc_html__( string $text, string $domain = '' ): string { return $text; }
function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_attr( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_url( string $url ): string { return $url; }
function sanitize_text_field( string $text ): string { return trim( $text ); }
function wp_unslash( $value ) { return $value; }
function admin_url( string $path = '' ): string { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg( array $args, string $url = '' ): string { return $url . '?' . http_build_query( $args ); }
function wp_create_nonce( string $action ): string { return 'nonce-' . $action; }
function wp_verify_nonce( string $nonce, string $action ): bool { return $nonce === 'nonce-' . $action; }
function wp_nonce_field( string $action ): void { echo '<input type="hidden" name="_wpnonce" value="nonce-' . $action . '" />'; }
function submit_button( string $text, string $type = 'primary', string $name = 'submit', bool $wrap = true ): void { echo '<button type="submit">' . $text . '</button>'; }
function plugin_basename( string $file ): string { return 'iarf-network/iarf-network.php'; }
function dbDelta( string $sql ): array { $GLOBALS['dbdelta_calls'][] = $sql; return []; }
function add_action( ...$args ): bool { return true; }
function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool {
    $GLOBALS['filters'][ $hook ][] = $callback;
    return true;
}
function apply_filters( string $hook, $value, ...$args ) {
    foreach ( $GLOBALS['filters'][ $hook ] ?? [] as $callback ) {
        $value = $callback( $value, ...$args );
    }
    return $value;
}
function current_user_can( string $capability ): bool { return ! empty( $GLOBALS['can_manage'] ); }
function get_current_user_id(): int { return 7; }
function get_user_meta( int $user_id, string $key, bool $single = false ) { return $GLOBALS['user_meta'][ $key ] ?? ''; }
function update_user_meta( int $user_id, string $key, $value ): bool {
    $GLOBALS['writes'][] = [ 'user_meta', $key ];
    $GLOBALS['user_meta'][ $key ] = $value;
    return true;
}
function get_transient( string $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
function set_transient( string $key, $value, int $ttl = 0 ): bool {
    $GLOBALS['writes'][] = [ 'transient', $key ];
    $GLOBALS['transients'][ $key ] = $value;
    return true;
}
function delete_transient( string $key ): bool { unset( $GLOBALS['transients'][ $key ] ); return true; }
function get_option( string $name, $default = false ) { return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default; }
function update_option( string $name, $value, $autoload = null ): bool {
    $GLOBALS['writes'][] = [ 'update_option', $name ];
    $GLOBALS['options'][ $name ] = $value;
    return true;
}
function add_option( string $name, $value = '', $deprecated = '', $autoload = null ): bool {
    if ( ! array_key_exists( $name, $GLOBALS['options'] ) ) {
        $GLOBALS['writes'][] = [ 'add_option', $name ];
        $GLOBALS['options'][ $name ] = $value;
    }
    return true;
}
function delete_option( string $name ): bool {
    if ( array_key_exists( $name, $GLOBALS['options'] ) ) {
        $GLOBALS['writes'][] = [ 'delete_option', $name ];
        unset( $GLOBALS['options'][ $name ] );
    }
    return true;
}
function wp_set_option_autoload( string $name, bool $autoload ): bool { $GLOBALS['writes'][] = [ 'autoload', $name ]; return true; }
function wp_safe_redirect( string $location ): bool { return true; }
function wp_get_referer() { return false; }

final class Migrator_Test_DB {
    public string $prefix = 'wp_';
    public string $dbname = 'iarf_test';
    public string $last_error = '';
    /** @var array<string,true> */
    public array $tables = [];
    public bool $lock_free = true;
    /** @var string[] Every statement sent with query(), which is how an installer changes a table. */
    public array $queries = [];

    public function query( string $query ): int { $this->queries[] = $query; return 0; }
    public function get_charset_collate(): string { return 'DEFAULT CHARSET=utf8mb4'; }
    public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }
    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $value = is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
            $query = (string) preg_replace( '/%[sd]/', $value, $query, 1 );
        }
        return $query;
    }
    public function get_var( string $query ) {
        if ( str_contains( $query, 'GET_LOCK(' ) ) {
            return $this->lock_free ? '1' : '0';
        }
        if ( str_contains( $query, 'RELEASE_LOCK(' ) ) {
            return '1';
        }
        if ( preg_match( "/SHOW TABLES LIKE '((?:[^'\\\\]|\\\\.)*)'/", $query, $m ) ) {
            $name = stripcslashes( $m[1] );
            return isset( $this->tables[ $name ] ) ? $name : null;
        }
        return null;
    }
    public function get_results( string $query ): array { return []; }
    public function get_col( string $query ): array { return []; }
}

$GLOBALS['options']      = [];
$GLOBALS['writes']       = [];
$GLOBALS['filters']      = [];
$GLOBALS['transients']   = [];
$GLOBALS['user_meta']    = [];
$GLOBALS['dbdelta_calls'] = [];
$GLOBALS['wpdb']         = new Migrator_Test_DB();

foreach ( [
    'inc/class-schema-version.php',
    'inc/class-schema-migrator.php',
    'inc/notifications/email/class-email-schema.php',
    'inc/class-schema-installers.php',
    'inc/analytics-core.php',
    'inc/chat-core.php',
    'inc/audience/class-audience-schema.php',
    'inc/contacts/class-group-contacts-schema.php',
    'inc/group-hierarchy-core.php',
    'inc/integrations/class-email-reply-capability-store.php',
    'inc/integrations/class-webhook-event-store.php',
    'inc/media-core.php',
    'inc/meetings-core.php',
    'inc/notifications/delivery.php',
    'inc/polls-core.php',
    'inc/services/class-attendance-reply-store.php',
    'inc/services/class-meeting-creation-operation-store.php',
    'inc/services/class-meeting-draft-store.php',
    'inc/services/class-meeting-reminder-service.php',
    'inc/services/class-personal-calendar-event-service.php',
    'inc/services/class-personal-calendar-reminder-service.php',
    'inc/services/class-request-idempotency-store.php',
    'inc/topic-access-core.php',
    'inc/topic-index-core.php',
    'inc/group-page-redirects.php',
    'inc/identity/class-external-identity-repository.php',
    'inc/profiles/class-registration-attempt-store.php',
    'inc/localization/class-activity-translation-schema.php',
    'inc/localization/class-content-translation-schema.php',
    'inc/lms/services/class-share-link-schema.php',
    'inc/lms/services/class-course-structure-schema.php',
    'inc/personal-meetings-core.php',
    'inc/lms/helpers/lms-db-installer.php',
    'inc/moderation/class-report-store.php',
] as $file ) {
    require_once $plugin . $file;
}

$failures = 0;
$checks   = 0;
function check( string $label, bool $ok ): void {
    global $failures, $checks;
    $checks++;
    if ( ! $ok ) {
        $failures++;
        fwrite( STDERR, "FAIL: {$label}\n" );
    }
}

// 0. Every module names its tables with the real classes. The runner logs an error there and goes on, so without this
// check a wrong call would only mean that the tables are never verified.
$nameless = array_keys( array_filter( IARF_Schema_Migrator::modules(), static fn( array $module ): bool => [] === $module['tables'] ) );
check( 'registry: every module but the course base names its tables (without: ' . implode( ', ', $nameless ) . ')', [ 'lms_base' ] === $nameless );

/**
 * IARF as it runs: every stamp that the code expects is stored, every table the registry lists is
 * in the database, and no migration gate is pending. The LMS stamps are the markers that the LMS
 * installer checks (its schema and its scoped markers), and the gates are its localisation,
 * state, learning and authoring-schema flags.
 */
function iarf_site(): void {
    $GLOBALS['options'] = [
        IARF_Schema_Installers::OPTION => IARF_Schema_Installers::VERSION,
        'iarf_lms_subtitle_drafts_schema_version' => '1.13.8',
        'iarf_lms_catalogue_image_schema_version' => '1.14.0',
        'iarf_lms_preview_access_schema_version' => '1.14.0',
        'iarf_lms_session_cover_schema_version' => '1.14.3',
        'iarf_lms_resource_reading_starts_schema_version' => '1.14.4',
        'iarf_lms_learner_note_schema_version' => '1.14.10',
        'iarf_lms_localization_migration_pending' => '0',
        'iarf_lms_state_migration_pending' => '0',
        'iarf_lms_learning_migration_pending' => '0',
        'iarf_lms_authoring_schema_migration_pending' => '0',
    ];
    $GLOBALS['wpdb']->tables = [];
    foreach ( IARF_Schema_Migrator::modules() as $module ) {
        if ( null !== $module['option'] && null !== $module['version'] ) {
            $GLOBALS['options'][ $module['option'] ] = $module['version'];
        }
        foreach ( $module['tables'] as $table ) {
            $GLOBALS['wpdb']->tables[ $table ] = true;
        }
    }
    $GLOBALS['writes'] = [];
}

function written( string $kind, string $name ): bool {
    foreach ( $GLOBALS['writes'] as $write ) {
        if ( $write[0] === $kind && $write[1] === $name ) {
            return true;
        }
    }
    return false;
}

function reset_filters(): void {
    $GLOBALS['filters'] = [];
}

$modules = IARF_Schema_Migrator::modules();

// 1. The registry describes every module: a stamp, its tables, and a group for the notice, with no class loaded eagerly.
check( 'registry: every module names a group', 0 === count( array_filter( $modules, static fn( array $m ): bool => '' === $m['group'] ) ) );
$unknown = array_keys( array_filter( $modules, static fn( array $m ): bool => null !== $m['option'] && null === $m['version'] ) );
check( 'registry: every module with a stamp has a version the code can compare (' . implode( ', ', $unknown ) . ')', [] === $unknown );
check( 'registry: the chat module lists its three tables with the prefix', [ 'wp_iarf_chat_threads', 'wp_iarf_chat_participants', 'wp_iarf_chat_messages' ] === $modules['inc/chat-core.php']['tables'] );
check( 'registry: the e-mail suppression module names its tables with the prefix', [ 'wp_iarf_email_suppressions', 'wp_iarf_email_unsubscribe_tokens' ] === $modules['email_suppression']['tables'] );
check( 'registry: analytics lists the three tables it creates', [ 'wp_iarf_analytics_events', 'wp_iarf_analytics_daily', 'wp_iarf_analytics_search' ] === $modules['inc/analytics-core.php']['tables'] );
check( 'registry: media lists the three tables it creates', [ 'wp_iarf_media_objects', 'wp_iarf_media_variants', 'wp_iarf_media_references' ] === $modules['inc/media-core.php']['tables'] );
check( 'registry: topic access lists its table', [ 'wp_iarf_topic_access' ] === $modules['inc/topic-access-core.php']['tables'] );
check( 'registry: group hierarchy lists both of its tables', [ 'wp_iarf_group_membership_grants', 'wp_iarf_group_hierarchy_edges' ] === $modules['inc/group-hierarchy-core.php']['tables'] );

// 2. IARF's site: the dry run finds nothing to do, and the button runs nothing and writes nothing.
iarf_site();
$dry = IARF_Schema_Migrator::run( 'command', true );
$waiting = array_keys( array_filter( $dry['modules'], static fn( array $m ): bool => 'waiting' === $m['status'] ) );
check( 'IARF: the dry run finds no module waiting (' . implode( ', ', $waiting ) . ')', [] === $waiting );
check( 'IARF: the dry run writes nothing', [] === $GLOBALS['writes'] );

$calls = 0;
add_filter( 'iarf_network_schema_installers', static function ( array $entries ) use ( &$calls ): array {
    foreach ( $entries as $key => $entry ) {
        $entries[ $key ]['install'] = static function () use ( &$calls ) {
            $calls++;
            return null;
        };
    }
    return $entries;
} );
$button = IARF_Schema_Migrator::run( 'button' );
check( 'IARF: the button runs no installer', 0 === $calls );
check( 'IARF: the button writes nothing', [] === $GLOBALS['writes'] );
check( 'IARF: the button reports every module current or skipped', 0 === count( array_filter( $button['modules'], static fn( array $m ): bool => ! in_array( $m['status'], [ 'current', 'skipped' ], true ) ) ) );
reset_filters();

// 3. A stale stamp is found, and the button runs only that module.
iarf_site();
$GLOBALS['options']['iarf_chat_db_version'] = '1.1.0';
$dry = IARF_Schema_Migrator::run( 'command', true );
check( 'stale: the dry run finds chat waiting', 'waiting' === $dry['modules']['inc/chat-core.php']['status'] );
check( 'stale: the dry run finds the rest current', 1 === count( array_filter( $dry['modules'], static fn( array $m ): bool => 'waiting' === $m['status'] ) ) );
check( 'stale: the dry run writes nothing', [] === $GLOBALS['writes'] );

$ran = [];
add_filter( 'iarf_network_schema_installers', static function ( array $entries ) use ( &$ran ): array {
    $entries['inc/chat-core.php']['install'] = static function () use ( &$ran ) {
        $ran[] = 'chat';
        $GLOBALS['options']['iarf_chat_db_version'] = IARF_CHAT_DB_VERSION;
        foreach ( [ 'wp_iarf_chat_threads', 'wp_iarf_chat_participants', 'wp_iarf_chat_messages' ] as $table ) {
            $GLOBALS['wpdb']->tables[ $table ] = true;
        }
        return null;
    };
    foreach ( $entries as $key => $entry ) {
        if ( 'inc/chat-core.php' !== $key ) {
            $entries[ $key ]['install'] = static function () use ( &$ran, $key ) {
                $ran[] = $key;
                return null;
            };
        }
    }
    return $entries;
} );
$button = IARF_Schema_Migrator::run( 'button' );
check( 'stale: the button runs chat and nothing else', [ 'chat' ] === $ran );
check( 'stale: chat is installed after its tables verify', 'installed' === $button['modules']['inc/chat-core.php']['status'] );
check( 'stale: no failure is recorded', ! array_key_exists( IARF_Schema_Migrator::FAILURES_OPTION, $GLOBALS['options'] ) );
check( 'stale: the registry version is recorded once the run ran', IARF_Schema_Installers::VERSION === $GLOBALS['options'][ IARF_Schema_Installers::OPTION ] );
reset_filters();

// 4. A step that records its version before its tables exist stays waiting, and is not reported as failed.
iarf_site();
unset( $GLOBALS['wpdb']->tables['wp_iarf_chat_threads'] );
$GLOBALS['options']['iarf_chat_db_version'] = '1.1.0';
add_filter( 'iarf_network_schema_installers', static function ( array $entries ): array {
    $entries['inc/chat-core.php']['install'] = static function () {
        $GLOBALS['options']['iarf_chat_db_version'] = IARF_CHAT_DB_VERSION;
        return null;
    };
    return $entries;
} );
$button = IARF_Schema_Migrator::run( 'button' );
check( 'unverified: chat is waiting for its tables, not failed', 'waiting' === $button['modules']['inc/chat-core.php']['status'] );
check( 'unverified: the missing chat table is listed', [ 'wp_iarf_chat_threads' ] === $button['modules']['inc/chat-core.php']['missing'] );
check( 'unverified: no failure is recorded for a step that did not raise one', ! array_key_exists( IARF_Schema_Migrator::FAILURES_OPTION, $GLOBALS['options'] ) );
reset_filters();

// 5. A failing step is reported, its error is kept for the notice, and a later passing run clears it.
iarf_site();
$GLOBALS['options']['iarf_chat_db_version'] = '1.1.0';
add_filter( 'iarf_network_schema_installers', static function ( array $entries ): array {
    $entries['inc/chat-core.php']['install'] = static fn() => new WP_Error( 'chat_failed', 'The chat tables could not be created.' );
    return $entries;
} );
$button = IARF_Schema_Migrator::run( 'button' );
check( 'failure: chat is reported failed with its message', 'failed' === $button['modules']['inc/chat-core.php']['status'] && 'The chat tables could not be created.' === $button['modules']['inc/chat-core.php']['error'] );
check( 'failure: the message is kept for the notice', [ 'inc/chat-core.php' => 'The chat tables could not be created.' ] === $GLOBALS['options'][ IARF_Schema_Migrator::FAILURES_OPTION ] );
reset_filters();
add_filter( 'iarf_network_schema_installers', static function ( array $entries ): array {
    $entries['inc/chat-core.php']['install'] = static function () {
        $GLOBALS['options']['iarf_chat_db_version'] = IARF_CHAT_DB_VERSION;
        foreach ( [ 'wp_iarf_chat_threads', 'wp_iarf_chat_participants', 'wp_iarf_chat_messages' ] as $table ) {
            $GLOBALS['wpdb']->tables[ $table ] = true;
        }
        return null;
    };
    return $entries;
} );
$button = IARF_Schema_Migrator::run( 'button' );
check( 'failure: a passing run clears the kept message', ! array_key_exists( IARF_Schema_Migrator::FAILURES_OPTION, $GLOBALS['options'] ) );
reset_filters();

// 6. A busy lock runs nothing and writes nothing.
iarf_site();
$GLOBALS['options']['iarf_chat_db_version'] = '1.1.0';
$GLOBALS['wpdb']->lock_free = false;
$calls = 0;
add_filter( 'iarf_network_schema_installers', static function ( array $entries ) use ( &$calls ): array {
    $entries['inc/chat-core.php']['install'] = static function () use ( &$calls ) {
        $calls++;
        return null;
    };
    return $entries;
} );
$busy = IARF_Schema_Migrator::run( 'button' );
check( 'busy: a held lock is reported and nothing runs', true === $busy['busy'] && 0 === $calls && [] === $busy['modules'] );
check( 'busy: nothing is written', [] === $GLOBALS['writes'] );
$GLOBALS['wpdb']->lock_free = true;
reset_filters();

// 7. The notice is for administrators, names the waiting area, and is silent on IARF's site.
iarf_site();
$GLOBALS['can_manage'] = true;
ob_start();
IARF_Schema_Migrator::admin_notice();
check( 'notice: silent on a complete site', '' === ob_get_clean() );

$GLOBALS['options']['iarf_chat_db_version'] = '1.1.0';
ob_start();
IARF_Schema_Migrator::admin_notice();
$html = (string) ob_get_clean();
check( 'notice: names the waiting area', str_contains( $html, 'Chat' ) && str_contains( $html, 'Run the upgrade' ) );
check( 'notice: offers to hide an area that does not block the site', str_contains( $html, 'Hide this notice' ) );

$GLOBALS['options']['iarf_lms_learning_migration_pending'] = '1';
ob_start();
IARF_Schema_Migrator::admin_notice();
$blocking = (string) ob_get_clean();
check( 'notice: a pending LMS gate is shown and cannot be hidden', str_contains( $blocking, 'Learning' ) && ! str_contains( $blocking, 'Hide this notice' ) );

$GLOBALS['can_manage'] = false;
ob_start();
IARF_Schema_Migrator::admin_notice();
check( 'notice: never shown to members or to people who cannot manage the site', '' === ob_get_clean() );
$GLOBALS['can_manage'] = false;

// 8. The e-mail tables are looked up with the site's prefix, so Site Health does not report them missing.
iarf_site();
$GLOBALS['wpdb']->tables['wp_iarf_email_suppressions'] = true;
unset( $GLOBALS['wpdb']->tables['wp_iarf_email_unsubscribe_tokens'] );
$missing = IARF_Schema_Installers::missing_tables();
check( 'site health: the e-mail tables are not looked up without the site prefix', ! in_array( 'iarf_email_suppressions', $missing, true ) && ! in_array( 'iarf_email_unsubscribe_tokens', $missing, true ) );
check( 'site health: the missing e-mail token table is reported by its prefixed name', [ 'wp_iarf_email_unsubscribe_tokens' ] === array_values( array_intersect( $missing, [ 'wp_iarf_email_suppressions', 'wp_iarf_email_unsubscribe_tokens' ] ) ) );

// 10. The ordinary request. A complete site whose version marker is missing runs no installer and sends no statement on an
// update; only the marker is written. A stale module of the update set runs alone; course texts stay out of the update set and
// run from activation or the button.
$ran = [];
$count_installs = static function ( array $entries ) use ( &$ran ): array {
    foreach ( $entries as $key => $entry ) {
        $entries[ $key ]['install'] = static function () use ( &$ran, $key ) {
            $ran[] = $key;
            return null;
        };
    }
    return $entries;
};

iarf_site();
unset( $GLOBALS['options'][ IARF_Schema_Installers::OPTION ] );
add_filter( 'iarf_network_schema_installers', $count_installs );
$update = IARF_Schema_Migrator::run( 'update' );
check( 'request: a complete site runs no installer on an update', [] === $ran );
check( 'request: a complete site sends no statement and no dbDelta on an update', [] === $GLOBALS['wpdb']->queries && [] === $GLOBALS['dbdelta_calls'] );
check( 'request: the only write is the registry version marker', [ [ 'update_option', IARF_Schema_Installers::OPTION ] ] === $GLOBALS['writes'] );
reset_filters();

iarf_site();
$GLOBALS['options']['iarf_personal_meetings_db_version'] = '0';
unset( $GLOBALS['wpdb']->tables['wp_iarf_personal_meeting_participants'] );
$GLOBALS['options']['iarf_lms_course_structure_schema_version'] = '3';
add_filter( 'iarf_network_schema_installers', $count_installs );
$ran = [];
$update = IARF_Schema_Migrator::run( 'update' );
check( 'request: a stale module of the update set runs on an update, and nothing else', [ 'personal_meetings' ] === $ran );
check( 'request: course texts are not part of an update', ! array_key_exists( 'course_structure', $update['modules'] ) );
$ran = [];
IARF_Schema_Migrator::run( 'activate' );
check( 'request: activation runs the stale course texts', in_array( 'course_structure', $ran, true ) );
$ran = [];
IARF_Schema_Migrator::run( 'button' );
check( 'request: the upgrade button runs the stale course texts', in_array( 'course_structure', $ran, true ) );
reset_filters();

iarf_site();
unset( $GLOBALS['options']['iarf_lms_learner_note_schema_version'] );
add_filter( 'iarf_network_schema_installers', $count_installs );
$ran = [];
IARF_Schema_Migrator::run( 'update' );
check( 'request: an update adds the grader\'s note column where it is missing', in_array( 'lms_learner_note', $ran, true ) );
reset_filters();

iarf_site();
unset( $GLOBALS['options']['iarf_topics_index_db_version'] );
add_filter( 'iarf_network_schema_installers', $count_installs );
$ran = [];
IARF_Schema_Migrator::run( 'update' );
check( 'request: an update installs the topic index again when its version is behind, although the table is there', [ 'topic_index' ] === $ran );
reset_filters();

// 9. A managed site keeps the tables its owner manages by hand, on every trigger, and runs the rest.
if ( in_array( '--managed-child', $argv ?? [], true ) ) {
    define( 'IARF_NETWORK_SCHEMA_MANAGED', true );
    iarf_site();
    $GLOBALS['options']['iarf_chat_db_version'] = '1.1.0';
    unset( $GLOBALS['wpdb']->tables['wp_iarf_personal_meetings'] );
    $GLOBALS['options']['iarf_personal_meetings_db_version'] = '0';
    $dry = IARF_Schema_Migrator::run( 'command', true );
    check( 'managed: a manageable module is skipped, not waiting', 'skipped' === $dry['modules']['personal_meetings']['status'] );
    check( 'managed: a module the owner does not manage is still checked', 'waiting' === $dry['modules']['inc/chat-core.php']['status'] );
    fwrite( STDOUT, "managed child: {$checks} checks\n" );
    exit( $failures > 0 ? 1 : 0 );
}
$managed_output = [];
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --managed-child 2>&1', $managed_output, $managed_status );
check( 'managed: the managed-site checks pass (' . implode( ' | ', $managed_output ) . ')', 0 === $managed_status );

if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} checks failed\n" );
    exit( 1 );
}
echo "schema migrator: {$checks} checks passed\n";
