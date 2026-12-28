<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Run the official groups' reconcile by hand: the same run as events, cron
 * and the nightly pass. For a site without WP-cron, and for a look by hand.
 *
 * Usage:
 *   wp iarf contacts reconcile                      # erasures, then every due group
 *   wp iarf contacts reconcile --group=<id>         # one group, due or not
 *   wp iarf contacts reconcile --group=<id> --budget=<n>
 *   wp iarf contacts reconcile --erasures           # erasures only
 */
class IARF_Group_Contacts_Reconcile_Command {
    private const DEFAULT_BUDGET = 200;
    private const ERASURES = 1000;
    private const GROUPS = 1000;

    public function __invoke( $args, $assoc_args ) {
        if ( ! IARF_Group_Contacts_Schema::is_current() ) {
            WP_CLI::error( 'Group contacts are not at their current schema version. Load a page of the site to upgrade them, then try again.' );
        }
        $budget = self::DEFAULT_BUDGET;
        if ( isset( $assoc_args['budget'] ) ) {
            $budget = (int) $assoc_args['budget'];
            if ( $budget < 1 ) WP_CLI::error( 'Give --budget as a whole number of at least 1.' );
        }

        if ( isset( $assoc_args['group'] ) ) {
            $group_id = (int) $assoc_args['group'];
            if ( $group_id <= 0 ) WP_CLI::error( 'Give --group as a group id.' );
            $summary = IARF_Group_Contacts_Reconcile::run_group( $group_id, $budget );
            WP_CLI::line( (string) wp_json_encode( [ 'group_id' => $group_id ] + $summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
            if ( 'not_official' === $summary['status'] ) WP_CLI::error( 'Group ' . $group_id . ' is not official.' );
            if ( 'ok' === $summary['status'] ) {
                WP_CLI::success( 'Group ' . $group_id . ' is in step with its provider.' );
            } else {
                WP_CLI::warning( 'Group ' . $group_id . ' finished as ' . $summary['status'] . ( $summary['remaining'] ? '; a reconcile is still owed.' : '.' ) );
            }
            return;
        }

        $erasures = IARF_Group_Contacts_Reconcile::process_erasures( self::ERASURES );
        if ( ! empty( $assoc_args['erasures'] ) ) {
            WP_CLI::line( (string) wp_json_encode( [ 'erasures' => $erasures ], JSON_PRETTY_PRINT ) );
            WP_CLI::success( 'Processed ' . $erasures . ' erased provider records.' );
            return;
        }
        $groups = IARF_Group_Contacts_Reconcile::run_due( self::GROUPS, $budget );
        WP_CLI::line( (string) wp_json_encode( [ 'erasures' => $erasures, 'groups' => $groups, 'still_owed' => IARF_Group_Contacts_Reconcile::work_remains() ], JSON_PRETTY_PRINT ) );
        WP_CLI::success( 'Processed ' . $erasures . ' erased provider records and reconciled ' . $groups . ' due groups.' );
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'iarf contacts reconcile', 'IARF_Group_Contacts_Reconcile_Command' );
}
