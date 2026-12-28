<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Runs the network's database modules, in the order of IARF_Schema_Installers::registry().
 *
 * A module is current when its stored version equals the code's and its tables exist.
 * A module that is not current gets its install step; it counts as installed only when
 * it is current afterwards, so a version that a step recorded before its tables were
 * verified still shows as waiting. The runner holds one database lock per site, so two
 * requests never run the steps together. A dry run reads only.
 *
 * Triggers: activate, site and update run every installer of that trigger, as they always
 * did. button and command run only the modules that are not current, so a second run does
 * nothing once the site is complete.
 */
final class IARF_Schema_Migrator {
    const FAILURES_OPTION  = 'iarf_network_schema_failures';
    const RESULT_TRANSIENT = 'iarf_network_upgrade_result_';
    const DISMISS_META     = 'iarf_network_upgrade_notice_dismissed';
    const BUTTON_ACTION    = 'iarf_network_run_upgrade';
    const DISMISS_ACTION   = 'iarf_network_dismiss_upgrade_notice';
    /** Triggers that run every module which is not current. */
    const ON_DEMAND        = [ 'button', 'command' ];

    public static function register_hooks(): void {
        add_action( 'admin_notices', [ __CLASS__, 'admin_notice' ] );
        add_action( 'admin_post_' . self::BUTTON_ACTION, [ __CLASS__, 'handle_button' ] );
        add_action( 'admin_init', [ __CLASS__, 'handle_dismiss' ] );
        if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
            WP_CLI::add_command( 'iarf-network upgrade', [ __CLASS__, 'cli_upgrade' ] );
        }
    }

    /**
     * @return array{trigger:string,dry_run:bool,busy:bool,modules:array<string,array{status:string,group:string,missing:string[],error:string,blocking:bool}>}
     */
    public static function run( string $trigger, bool $dry_run = false ): array {
        $report = [ 'trigger' => $trigger, 'dry_run' => $dry_run, 'busy' => false, 'modules' => [] ];
        if ( $dry_run ) {
            foreach ( self::modules() as $key => $module ) {
                $report['modules'][ $key ] = self::check( $module );
            }
            return $report;
        }
        if ( ! self::acquire( 'update' === $trigger ? 0 : 10 ) ) {
            $report['busy'] = true;
            return $report;
        }
        try {
            return self::execute( $trigger, $report );
        } finally {
            self::release();
        }
    }

    /** @return array<string,array{triggers:string[],manageable:bool,install:callable,tables:string[],option:?string,version:?string,current:?callable,blocking:bool,group:string}> */
    public static function modules(): array {
        $modules = [];
        foreach ( IARF_Schema_Installers::registry() as $key => $entry ) {
            $modules[ $key ] = [
                'group'      => (string) ( $entry['group'] ?? $key ),
                'triggers'   => (array) $entry['triggers'],
                'manageable' => (bool) $entry['manageable'],
                'install'    => $entry['install'],
                'tables'     => self::resolve_tables( $entry['tables'] ?? [] ),
                'option'     => $entry['option'] ?? null,
                'version'    => self::resolve_version( $entry['version'] ?? null ),
                'current'    => $entry['current'] ?? null,
                'blocking'   => (bool) ( $entry['blocking'] ?? false ),
            ];
        }
        return $modules;
    }

    /**
     * True when the module is current: its stamp matches and every one of its tables exists. A module that names
     * neither a stamp nor a table cannot be checked, so it is never current and its installer runs on each trigger.
     */
    public static function is_current( array $module ): bool {
        return self::verifiable( $module ) && self::stamp_current( $module ) && [] === self::missing_tables( $module );
    }

    /** A module with a stamp, a check or a table can be verified; one with none of them only reports whether its step ran. */
    private static function verifiable( array $module ): bool {
        return null !== $module['option'] || null !== $module['current'] || [] !== $module['tables'];
    }

    /** The modules whose stamp differs from the code. It reads options only, so an admin page can ask it. */
    public static function waiting(): array {
        $waiting = [];
        foreach ( self::modules() as $key => $module ) {
            if ( ! self::managed_skip( $module ) && ! self::stamp_current( $module ) ) {
                $waiting[ $key ] = $module;
            }
        }
        return $waiting;
    }

    private static function execute( string $trigger, array $report ): array {
        $on_demand = in_array( $trigger, self::ON_DEMAND, true );
        $failed    = [];
        $ran       = false;
        foreach ( self::modules() as $key => $module ) {
            if ( ! $on_demand && ! in_array( $trigger, $module['triggers'], true ) ) {
                continue;
            }
            if ( self::managed_skip( $module ) ) {
                $report['modules'][ $key ] = self::describe( $module, 'skipped' );
                continue;
            }
            // A current module is left alone on every trigger, so an update on a site that is already complete changes nothing.
            if ( self::is_current( $module ) ) {
                $report['modules'][ $key ] = self::describe( $module, 'current' );
                continue;
            }
            $ran   = true;
            $error = self::step( $module );
            if ( null !== $error ) {
                $failed[ $key ]            = $error;
                $report['modules'][ $key ] = self::describe( $module, 'failed', $error );
                error_log( sprintf( 'iarf-network: schema installer %s failed on %s: %s', $key, $trigger, $error ) );
                continue;
            }
            $status = ( ! self::verifiable( $module ) || self::is_current( $module ) ) ? 'installed' : 'waiting';
            $report['modules'][ $key ] = self::describe( $module, $status );
            $report['modules'][ $key ]['missing'] = self::missing_tables( $module );
        }
        // Recorded even after a failure: a retry on every request would log it again, and the failures notice says what stopped.
        // Autoloaded, because maybe_update() reads it on every request.
        if ( ! $on_demand || $ran ) {
            update_option( IARF_Schema_Installers::OPTION, IARF_Schema_Installers::VERSION, true );
            if ( $failed ) {
                update_option( self::FAILURES_OPTION, $failed, false );
            } elseif ( get_option( self::FAILURES_OPTION, [] ) ) {
                delete_option( self::FAILURES_OPTION );
            }
        }
        return $report;
    }

    private static function check( array $module ): array {
        if ( self::managed_skip( $module ) ) {
            return self::describe( $module, 'skipped' );
        }
        $result            = self::describe( $module, self::is_current( $module ) ? 'current' : 'waiting' );
        $result['missing'] = self::missing_tables( $module );
        return $result;
    }

    /** @return ?string The error message, or null when the step ran without a failure. */
    private static function step( array $module ): ?string {
        try {
            $outcome = call_user_func( $module['install'] );
        } catch ( Throwable $throwable ) {
            return $throwable->getMessage();
        }
        if ( is_wp_error( $outcome ) ) {
            return $outcome->get_error_message();
        }
        return false === $outcome ? 'the installer reported failure' : null;
    }

    private static function stamp_current( array $module ): bool {
        if ( null !== $module['current'] ) {
            return (bool) call_user_func( $module['current'] );
        }
        // An unknown version (its class is not loaded here) cannot be compared, so the tables decide alone.
        return null === $module['option'] || null === $module['version'] || IARF_Schema_Version::is_current( $module['option'], $module['version'] );
    }

    /** @return string[] */
    private static function missing_tables( array $module ): array {
        return array_values( array_filter( $module['tables'], static fn( string $table ): bool => ! self::tables_exist( $table ) ) );
    }

    /** True when every named table is in the database. An installer checks with it before it stores its version. */
    public static function tables_exist( string ...$tables ): bool {
        global $wpdb;
        foreach ( $tables as $table ) {
            if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
                return false;
            }
        }
        return true;
    }

    private static function managed_skip( array $module ): bool {
        return $module['manageable'] && IARF_Schema_Installers::managed();
    }

    private static function describe( array $module, string $status, string $error = '' ): array {
        return [
            'status'   => $status,
            'group'    => $module['group'],
            'missing'  => [],
            'error'    => $error,
            'blocking' => $module['blocking'],
        ];
    }

    /**
     * A module's tables are a list, or a function that returns one. An error in that function is logged and the
     * module's tables are not checked, so a mistake in one module does not end an admin page.
     *
     * @return string[]
     */
    private static function resolve_tables( $tables ): array {
        try {
            $list = is_array( $tables ) ? $tables : call_user_func( $tables );
            return array_values( array_map( 'strval', (array) $list ) );
        } catch ( Throwable $throwable ) {
            error_log( 'iarf-network: schema: a module could not name its tables: ' . $throwable->getMessage() );
            return [];
        }
    }

    private static function resolve_version( $version ): ?string {
        try {
            $value = $version instanceof Closure ? $version() : $version;
        } catch ( Throwable $throwable ) {
            return null;
        }
        return null === $value ? null : (string) $value;
    }

    private static function acquire( int $wait_seconds ): bool {
        global $wpdb;
        return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name(), $wait_seconds ) );
    }

    private static function release(): void {
        global $wpdb;
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
    }

    private static function lock_name(): string {
        global $wpdb;
        return 'iarf_network_schema_' . substr( hash( 'sha256', $wpdb->dbname . '|' . $wpdb->prefix ), 0, 40 );
    }

    /** Admin notice for people who can act on it. Never shown to members. */
    public static function admin_notice(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $result = get_transient( self::RESULT_TRANSIENT . get_current_user_id() );
        if ( is_array( $result ) ) {
            delete_transient( self::RESULT_TRANSIENT . get_current_user_id() );
            printf( '<div class="notice %1$s is-dismissible"><p>%2$s</p></div>', 'error' === $result['type'] ? 'notice-error' : 'notice-success', esc_html( (string) $result['message'] ) );
        }
        $failures = (array) get_option( self::FAILURES_OPTION, [] );
        if ( $failures ) {
            /* translators: %s: the reason the last upgrade gave. */
            printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( sprintf( /* translators: 1: name of the Network, 2: the detail that follows. */ __( 'The last %1$s database upgrade stopped: %2$s', 'iarf-network' ), iarf_network_name(), implode( ' ', array_map( 'strval', $failures ) ) ) ) );
        }
        $waiting = self::waiting();
        if ( ! $waiting ) {
            return;
        }
        $groups   = implode( ', ', array_values( array_unique( array_map( static fn( array $module ): string => $module['group'], $waiting ) ) ) );
        $signature = md5( implode( '|', array_keys( $waiting ) ) );
        $blocking  = (bool) array_filter( $waiting, static fn( array $module ): bool => $module['blocking'] );
        if ( ! $blocking && get_user_meta( get_current_user_id(), self::DISMISS_META, true ) === $signature ) {
            return;
        }
        /* translators: %s: the modules waiting for their upgrade, separated by commas. */
        echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( /* translators: 1: name of the Network, 2: the detail that follows. */ __( 'The %1$s database needs an upgrade: %2$s.', 'iarf-network' ), iarf_network_name(), $groups ) ) . '</p>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr( self::BUTTON_ACTION ) . '" />';
        wp_nonce_field( self::BUTTON_ACTION );
        submit_button( __( 'Run the upgrade', 'iarf-network' ), 'secondary', 'submit', false );
        echo '</form>';
        if ( ! $blocking ) {
            $hide = add_query_arg( [ self::DISMISS_ACTION => $signature, '_wpnonce' => wp_create_nonce( self::DISMISS_ACTION ) ] );
            echo '<p><a href="' . esc_url( $hide ) . '">' . esc_html__( 'Hide this notice', 'iarf-network' ) . '</a></p>';
        }
        echo '</div>';
    }

    public static function handle_button(): void {
        check_admin_referer( self::BUTTON_ACTION );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( sprintf( /* translators: %s: name of the Network. */ esc_html__( 'You do not have permission to upgrade the %s database.', 'iarf-network' ), esc_html( iarf_network_name() ) ), 403 );
        }
        $report = self::run( 'button' );
        if ( $report['busy'] ) {
            $result = [ 'type' => 'error', 'message' => __( 'Another database upgrade is running. Try again in a minute.', 'iarf-network' ) ];
        } else {
            $failures = [];
            foreach ( $report['modules'] as $module ) {
                if ( 'failed' === $module['status'] ) {
                    $failures[] = $module['error'];
                }
            }
            $result = $failures
                /* translators: %s: the reasons the failed steps gave, separated by spaces. */
                ? [ 'type' => 'error', 'message' => sprintf( /* translators: 1: name of the Network, 2: the detail that follows. */ __( 'The %1$s database upgrade did not finish: %2$s', 'iarf-network' ), iarf_network_name(), implode( ' ', $failures ) ) ]
                : [ 'type' => 'success', 'message' => /* translators: %s: name of the Network. */ sprintf( __( 'The %s database upgrade finished.', 'iarf-network' ), iarf_network_name() ) ];
        }
        set_transient( self::RESULT_TRANSIENT . get_current_user_id(), $result, MINUTE_IN_SECONDS );
        wp_safe_redirect( wp_get_referer() ?: admin_url() );
        exit;
    }

    public static function handle_dismiss(): void {
        if ( ! isset( $_GET[ self::DISMISS_ACTION ] ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( ! wp_verify_nonce( (string) wp_unslash( $_GET['_wpnonce'] ?? '' ), self::DISMISS_ACTION ) ) {
            return;
        }
        update_user_meta( get_current_user_id(), self::DISMISS_META, sanitize_text_field( wp_unslash( (string) $_GET[ self::DISMISS_ACTION ] ) ) );
    }

    /** wp iarf-network upgrade [--dry-run] */
    public static function cli_upgrade( array $args, array $assoc_args ): void {
        unset( $args );
        $dry_run = ! empty( $assoc_args['dry-run'] );
        $report  = self::run( 'command', $dry_run );
        if ( $report['busy'] ) {
            WP_CLI::error( 'Another database upgrade is running. Try again in a minute.' );
        }
        $open = array_filter( $report['modules'], static fn( array $module ): bool => in_array( $module['status'], [ 'waiting', 'failed' ], true ) );
        $lms = class_exists( 'IARF_LMS_Upgrade_List' ) ? IARF_LMS_Upgrade_List::waiting() : [];
        if ( ! $open && ! $lms ) {
            $ran = array_filter( $report['modules'], static fn( array $module ): bool => 'installed' === $module['status'] );
            WP_CLI::success( $dry_run || ! $ran ? 'Nothing to do.' : 'The database upgrade finished.' );
            return;
        }
        foreach ( $open as $key => $module ) {
            $detail = $module['error'] ?: ( $module['missing'] ? 'missing tables: ' . implode( ', ', $module['missing'] ) : 'its stored version differs' );
            WP_CLI::line( sprintf( '%s: %s (%s)', $key, $module['status'], $detail ) );
        }
        if ( $lms ) {
            WP_CLI::line( 'LMS commands still waiting, in the order to run them (each has its own command):' );
            foreach ( $lms as $command ) {
                WP_CLI::line( '  ' . $command );
            }
        }
        $failed = array_filter( $open, static fn( array $module ): bool => 'failed' === $module['status'] );
        if ( $failed && ! $dry_run ) {
            WP_CLI::error( 'The upgrade stopped. Correct the cause and run it again: it repeats safely.' );
        }
        WP_CLI::warning( $dry_run ? 'Upgrade waiting: see the modules above.' : 'Some modules still need their own upgrade step.' );
    }
}
