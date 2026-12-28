<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Shared formatting and database helpers for personal data exporters and erasers.
 */
final class IARF_Personal_Data_Support {
    public const PAGE_SIZE = 500;

    public static function table_exists( $table ) {
        global $wpdb;
        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        // A failed lookup must stop the request: it would read as "there is nothing to export or erase".
        if ( '' !== (string) $wpdb->last_error ) throw new RuntimeException( 'Personal data tables could not be read.' );
        return $found === $table;
    }

    public static function append_export_rows(
        array &$items,
        &$done,
        array $rows,
        $group_id,
        $group_label,
        $item_prefix,
        $id_column = 'id'
    ) {
        if ( count( $rows ) >= self::PAGE_SIZE ) $done = false;
        foreach ( $rows as $row ) {
            $identity = $id_column !== '' && isset( $row[ $id_column ] )
                ? (string) $row[ $id_column ]
                : substr( hash( 'sha256', wp_json_encode( $row ) ), 0, 20 );
            $items[] = self::item(
                (string) $group_id,
                (string) $group_label,
                (string) $item_prefix . $identity,
                self::row_data( $row )
            );
        }
    }

    public static function item( $group_id, $group_label, $item_id, array $data ) {
        return [
            'group_id'    => $group_id,
            'group_label' => $group_label,
            'item_id'     => $item_id,
            'data'        => $data,
        ];
    }

    public static function datum( $name, $value ) {
        if ( is_array( $value ) || is_object( $value ) ) $value = wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        return [ 'name' => (string) $name, 'value' => (string) $value ];
    }

    public static function row_data( array $row ) {
        $data = [];
        foreach ( $row as $name => $value ) $data[] = self::datum( ucwords( str_replace( '_', ' ', $name ) ), $value );
        return $data;
    }

    public static function export_result( array $data, $done ) {
        return [ 'data' => $data, 'done' => (bool) $done ];
    }

    public static function erase_result( $removed, $retained, array $messages, $done ) {
        return [
            'items_removed'  => (bool) $removed,
            'items_retained' => (bool) $retained,
            'messages'       => array_values( $messages ),
            'done'           => (bool) $done,
        ];
    }
}
