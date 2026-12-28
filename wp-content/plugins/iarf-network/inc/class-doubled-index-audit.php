<?php
/**
 * Doubled indexes: a non-unique index whose columns lead another index on the same table, so the longer index
 * already serves every lookup the shorter one serves. The audit covers the Network's own tables and never runs on
 * a page load; `wp iarf-network doubled-indexes` reports them and drops them only with --apply.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Doubled_Index_Audit {
    /**
     * The tables whose doubled indexes the audit covers. Other tables are not scanned.
     *
     * @return string[]
     */
    public static function tables(): array {
        global $wpdb;
        return [
            $wpdb->prefix . 'iarf_chat_participants',
            $wpdb->prefix . 'iarf_chat_messages',
            $wpdb->prefix . 'iarf_group_meeting_artifacts',
            $wpdb->prefix . 'iarf_group_meeting_types',
            $wpdb->prefix . 'iarf_analytics_daily',
            $wpdb->prefix . 'iarf_analytics_search',
        ];
    }

    /** The statement that drops one index. Only the command runs it. */
    public static function statement( string $table, string $index ): string {
        return 'ALTER TABLE `' . str_replace( '`', '``', $table ) . '` DROP INDEX `' . str_replace( '`', '``', $index ) . '`;';
    }

    /**
     * The doubled indexes among one table's SHOW INDEX rows. A unique index is never reported, because its
     * uniqueness is a rule of its own. The primary key and any non-BTREE index are left out.
     *
     * @param array<int, array<string, mixed>> $rows SHOW INDEX rows for one table.
     * @return array<int, array{name: string, columns: string[], covered_by: string}>
     */
    public static function redundant( array $rows ): array {
        $indexes = [];
        foreach ( $rows as $row ) {
            $name = (string) ( $row['Key_name'] ?? '' );
            if ( '' === $name || 'PRIMARY' === $name ) {
                continue;
            }
            if ( 'BTREE' !== strtoupper( (string) ( $row['Index_type'] ?? 'BTREE' ) ) ) {
                continue;
            }
            $part = (string) ( $row['Column_name'] ?? '' );
            if ( isset( $row['Sub_part'] ) && '' !== (string) $row['Sub_part'] ) {
                $part .= '(' . (int) $row['Sub_part'] . ')';
            }
            $indexes[ $name ]['unique'] = 0 === (int) ( $row['Non_unique'] ?? 1 );
            $indexes[ $name ]['columns'][ (int) ( $row['Seq_in_index'] ?? 0 ) ] = $part;
        }

        $found = [];
        foreach ( $indexes as $name => $index ) {
            if ( $index['unique'] ) {
                continue;
            }
            ksort( $index['columns'] );
            $columns = array_values( $index['columns'] );
            foreach ( $indexes as $other => $candidate ) {
                if ( $other === $name ) {
                    continue;
                }
                ksort( $candidate['columns'] );
                $longer = array_values( $candidate['columns'] );
                if ( count( $longer ) > count( $columns ) && array_slice( $longer, 0, count( $columns ) ) === $columns ) {
                    $found[] = [ 'name' => $name, 'columns' => $columns, 'covered_by' => $other ];
                    break;
                }
            }
        }
        return $found;
    }
}
