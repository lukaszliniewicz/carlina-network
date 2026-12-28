<?php
/**
 * wp iarf-network doubled-indexes [--apply]
 *
 * Reports the doubled indexes of the Network's tables with the exact DROP statements. Nothing changes unless
 * --apply is given, and then only those statements run. Upgrades never drop an index.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Doubled_Index_Command {
    public function __invoke( $args, $assoc_args ) {
        unset( $args );
        global $wpdb;
        $apply = ! empty( $assoc_args['apply'] );
        $found = 0;
        foreach ( IARF_Doubled_Index_Audit::tables() as $table ) {
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
                WP_CLI::line( $table . ': not installed' );
                continue;
            }
            $rows = (array) $wpdb->get_results( 'SHOW INDEX FROM `' . str_replace( '`', '``', $table ) . '`', ARRAY_A );
            foreach ( IARF_Doubled_Index_Audit::redundant( $rows ) as $index ) {
                ++$found;
                $statement = IARF_Doubled_Index_Audit::statement( $table, $index['name'] );
                WP_CLI::line( $statement . ' -- (' . implode( ', ', $index['columns'] ) . ') is led by ' . $index['covered_by'] );
                if ( ! $apply ) {
                    continue;
                }
                $result = $wpdb->query( $statement );
                WP_CLI::line( false === $result ? 'Failed: ' . $wpdb->last_error : 'Dropped.' );
            }
        }
        if ( 0 === $found ) {
            WP_CLI::success( 'No doubled indexes.' );
            return;
        }
        if ( ! $apply ) {
            WP_CLI::line( $found . ' doubled index(es) found. Nothing was changed; run again with --apply to drop them.' );
        }
    }
}
