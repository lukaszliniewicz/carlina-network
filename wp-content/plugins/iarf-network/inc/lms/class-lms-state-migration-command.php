<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Controlled Stage 4 database invariants, independent of media providers.
 *
 *   wp iarf-lms state-migration preflight
 *   wp iarf-lms state-migration apply --yes
 *   wp iarf-lms state-migration verify
 */
final class IARF_LMS_State_Migration_Command {
    public function preflight( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $this->print_report( $this->audit() );
        WP_CLI::success( 'LMS state migration preflight completed without changing data.' );
    }

    public function apply( $args, $assoc_args ) {
        unset( $args );
        if ( empty( $assoc_args['yes'] ) ) {
            WP_CLI::error( 'Refusing to mutate LMS state without the explicit --yes flag.' );
        }
        update_option( 'iarf_lms_state_migration_pending', '1', false );
        $result = IARF_LMS_DB_Installer::complete_controlled_upgrade();
        if ( is_wp_error( $result ) ) WP_CLI::error( $result );
        update_option( 'iarf_lms_state_migration_pending', '0', false );
        $report = $this->audit();
        $this->print_report( $report );
        if ( ! $report['verified'] ) WP_CLI::error( 'LMS state invariant verification failed.' );
        WP_CLI::success( 'LMS enrolment invariants migrated and verified.' );
    }

    public function verify( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = $this->audit();
        $this->print_report( $report );
        if ( ! $report['verified'] ) WP_CLI::error( 'LMS state invariant verification failed.' );
        WP_CLI::success( 'LMS state invariant verification passed.' );
    }

    private function audit() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_enrollment';
        $table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
        $indexes = $table_exists ? $wpdb->get_results( "SHOW INDEX FROM {$table}" ) : [];
        $unique = false;
        foreach ( $indexes as $index ) {
            if ( $index->Key_name === 'user_course' && (int) $index->Non_unique === 0 ) {
                $unique = true;
            }
        }
        $duplicate_pairs = $table_exists ? (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM (
                SELECT user_id, course_id
                FROM {$table}
                GROUP BY user_id, course_id
                HAVING COUNT(*) > 1
             ) duplicate_enrollments"
        ) : 0;
        $pending = get_option( 'iarf_lms_state_migration_pending', '1' ) === '1';
        return [
            'version'         => (string) get_option( 'iarf_lms_db_version', '' ),
            'target_version'  => '1.12.0',
            'table_exists'    => $table_exists,
            'unique_key'      => $unique,
            'duplicate_pairs' => $duplicate_pairs,
            'pending'         => $pending,
            'verified'        => $table_exists && $unique && $duplicate_pairs === 0 && ! $pending,
        ];
    }

    private function print_report( $report ) {
        WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
    }
}

WP_CLI::add_command( 'iarf-lms state-migration', 'IARF_LMS_State_Migration_Command' );
