<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-personal-data-support.php';

/**
 * Exports and erases a member's records as config/personal-data-register.php lists them.
 *
 * A page reads or changes at most PAGE_SIZE rows of each table. Tables are handled in
 * the order of the register, so a child table listed before its parent (through) is
 * emptied first. An erasure page stops at the first table that still has rows, and the
 * WordPress eraser asks for the next page.
 */
final class IARF_Personal_Data_Register {
    public const PAGE_SIZE = IARF_Personal_Data_Support::PAGE_SIZE;

    /** Shown when an erasure keeps shared records. The wording is unchanged from before the register. */
    private const RETAINED_NOTES = [
        'reports'       => 'Reports were kept without the names or words of the people erased, so that open cases stay with the handlers.',
        'chat'          => 'Conversation structure and timestamps were retained so other participants keep a coherent thread; authorship and message content were erased.',
        'learning'      => 'Published courses and translations were retained as shared educational records; WordPress user attribution was anonymized.',
        'collaboration' => 'Shared meetings and aggregate poll results were retained; user attribution and participant identity were erased.',
    ];

    /** @var array<int,array<string,mixed>>|null */
    private static ?array $entries = null;

    /** @return array<int,array<string,mixed>> */
    public static function entries(): array {
        if ( null === self::$entries ) {
            self::$entries = require dirname( __DIR__, 2 ) . '/config/personal-data-register.php';
        }
        return self::$entries;
    }

    /** @return array<int,array<string,mixed>> */
    public static function group_entries( string $group ): array {
        return array_values( array_filter( self::entries(), static fn( array $entry ): bool => ( $entry['group'] ?? '' ) === $group ) );
    }

    /** The member's id, or 0 when the address has no account (the account has been deleted). */
    public static function user_id_for_email( string $email ): int {
        if ( '' === $email ) return 0;
        $user = get_user_by( 'email', $email );
        return $user ? (int) $user->ID : 0;
    }

    /** One page of a WordPress exporter group. */
    public static function export_group( string $group, string $email, int $page ): array {
        $user_id = self::user_id_for_email( $email );
        $page    = max( 1, $page );
        $offset  = ( $page - 1 ) * self::PAGE_SIZE;
        $items   = [];
        $done    = true;
        $handled = [];

        foreach ( self::group_entries( $group ) as $entry ) {
            $export = $entry['export'] ?? null;
            // A rule that names another exporter as the one that gives the data is not repeated here.
            if ( ! is_array( $export ) || isset( $export['by'] ) ) continue;

            if ( isset( $export['handler'] ) ) {
                $key = implode( '::', $export['handler'] );
                if ( isset( $handled[ $key ] ) ) continue;
                $handled[ $key ] = true;
                if ( ! is_callable( $export['handler'] ) ) {
                    if ( ! empty( $export['optional'] ) ) continue;
                    throw new RuntimeException( 'Personal data exporter is missing: ' . $key );
                }
                $result = call_user_func( $export['handler'], $user_id, $email, $page );
                if ( ! is_array( $result ) ) throw new RuntimeException( 'Personal data exporter gave no result: ' . $key );
                foreach ( $result['data'] ?? [] as $item ) $items[] = $item;
                $done = $done && ! empty( $result['done'] );
                continue;
            }

            if ( isset( $entry['meta'] ) ) {
                if ( isset( $export['item'] ) ) continue; // written with the other settings by IARF_Profile_Privacy::export_settings
                if ( 1 !== $page || $user_id <= 0 ) continue;
                $value = get_user_meta( $user_id, (string) $entry['meta'], true );
                if ( ! self::has_value( $value ) ) continue;
                $items[] = IARF_Personal_Data_Support::item(
                    'iarf-network-' . $group,
                    self::label( '{network} settings' ),
                    'user-meta-' . $entry['name'] . '-' . $user_id,
                    [ IARF_Personal_Data_Support::datum( (string) $export['label'], $value ) ]
                );
                continue;
            }

            if ( ! isset( $entry['table'] ) || ! self::table_exists( (string) $entry['table'] ) ) continue;
            $rows = self::select_rows( $entry, $user_id, $email, $offset );
            if ( null === $rows ) continue;

            $group_id = 'iarf-network-' . $group;
            $label    = self::label( (string) $export['label'] );
            $prefix   = (string) ( $export['prefix'] ?? '' );
            $id       = (string) ( $export['id'] ?? 'id' );
            if ( ! isset( $export['record'] ) ) {
                IARF_Personal_Data_Support::append_export_rows( $items, $done, $rows, $group_id, $label, $prefix, $id );
                continue;
            }
            $row_items = [];
            IARF_Personal_Data_Support::append_export_rows( $row_items, $done, $rows, $group_id, $label, $prefix, $id );
            foreach ( $row_items as $row_item ) {
                array_unshift( $row_item['data'], IARF_Personal_Data_Support::datum( 'Record type', (string) $export['record'] ) );
                $items[] = $row_item;
            }
        }

        return IARF_Personal_Data_Support::export_result( $items, $done );
    }

    /** One page of a WordPress eraser group. Handlers run on the first page only. */
    public static function erase_group( string $group, string $email, int $page ): array {
        return self::erase( $group, self::user_id_for_email( $email ), $email, max( 1, $page ), self::PAGE_SIZE );
    }

    /** The groups the register erases, in the order their entries are listed. The account erasure runs media last. */
    public static function group_names(): array {
        return array_values( array_unique( array_column( self::entries(), 'group' ) ) );
    }

    /**
     * Erases one group for one account in a single pass, without paging. The account flag (a deleted account) also
     * switches each entry with an 'account' rule to that rule, which ends the links that an erasure keeps.
     */
    public static function erase_member( int $user_id, string $email, string $group, bool $account = false ): array {
        return self::erase( $group, $user_id, $email, 1, 0, $account );
    }

    /** @param int $limit Rows per statement, or 0 for one set-based statement per table. */
    private static function erase( string $group, int $user_id, string $email, int $page, int $limit, bool $account = false ): array {
        $removed  = false;
        $kept     = false;
        $failed   = false;
        $done     = true;
        $messages = [];
        $entries  = self::group_entries( $group );

        // Handlers run on every page until they report done. They work on what is left,
        // not on a page number, so a handler that answers done = false is called again.
        $handled = [];
        foreach ( $entries as $entry ) {
            $handler = self::handler_of( $entry, 'erase' );
            if ( null === $handler ) continue;
            $key = implode( '::', $handler );
            if ( isset( $handled[ $key ] ) ) continue;
            $handled[ $key ] = true;
            if ( ! is_callable( $handler ) ) {
                if ( empty( $entry['erase']['optional'] ) ) $failed = true;
                continue;
            }
            $result = call_user_func( $handler, $user_id, $email, $page, $account );
            if ( ! is_array( $result ) ) {
                $failed = true;
                continue;
            }
            $removed  = $removed || ! empty( $result['items_removed'] );
            $kept     = $kept || ! empty( $result['items_retained'] );
            $failed   = $failed || ! empty( $result['failed'] );
            $messages = array_merge( $messages, $result['messages'] ?? [] );
            $done     = $done && ! empty( $result['done'] );
        }

        foreach ( $entries as $entry ) {
            // A failed handler stops the group's tables: a parent is not removed while a child could not be.
            if ( $failed ) break;
            if ( null !== self::handler_of( $entry, 'erase' ) || ! isset( $entry['erase'] ) ) continue;
            if ( isset( $entry['meta'] ) || isset( $entry['meta_like'] ) ) {
                $outcome = self::erase_meta( $entry, $user_id );
            } elseif ( isset( $entry['table'] ) && self::table_exists( (string) $entry['table'] ) ) {
                $outcome = self::erase_table( $entry, $user_id, $email, $limit, $account );
                if ( null === $outcome ) continue;
            } else {
                continue;
            }
            $removed = $removed || $outcome['removed'];
            $kept    = $kept || $outcome['retained'];
            $failed  = $failed || $outcome['failed'];
            if ( $outcome['failed'] ) break;
            if ( ! $outcome['done'] ) {
                $done = false;
                break;
            }
        }

        if ( $kept && isset( self::RETAINED_NOTES[ $group ] ) ) $messages[] = self::RETAINED_NOTES[ $group ];
        if ( $failed ) {
            $message = self::failure_message( $group );
            if ( '' !== $message ) $messages[] = $message;
        }

        $result = IARF_Personal_Data_Support::erase_result( $removed, $kept || $failed, array_values( array_unique( $messages ) ), $done );
        $result['failed'] = $failed;
        return $result;
    }

    private static function erase_meta( array $entry, int $user_id ): array {
        global $wpdb;
        $outcome = [ 'removed' => false, 'retained' => false, 'failed' => false, 'done' => true ];
        if ( $user_id <= 0 ) return $outcome;

        // The table is asked, not get_user_meta(): a plugin can answer a read for a key with no row (BuddyPress answers
        // last_activity from its own activity table), and delete_user_meta() would then find nothing and report a failure.
        if ( isset( $entry['meta_like'] ) ) {
            $keys = $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s",
                $user_id,
                (string) $entry['meta_like']
            ) );
            if ( ! is_array( $keys ) || '' !== (string) $wpdb->last_error ) {
                $outcome['failed'] = true;
                return $outcome;
            }
        } else {
            $count = $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
                $user_id,
                (string) $entry['meta']
            ) );
            if ( null === $count || '' !== (string) $wpdb->last_error ) {
                $outcome['failed'] = true;
                return $outcome;
            }
            // A row with an empty value is a row too, so it goes with the others.
            $keys = (int) $count > 0 ? [ (string) $entry['meta'] ] : [];
        }

        if ( [] === $keys ) return $outcome;
        if ( is_array( $entry['erase'] ) && isset( $entry['erase']['keep'] ) ) {
            $outcome['retained'] = true;
            return $outcome;
        }
        if ( 'delete' !== $entry['erase'] ) return $outcome;
        foreach ( $keys as $key ) {
            if ( delete_user_meta( $user_id, (string) $key ) ) $outcome['removed'] = true;
            else $outcome['failed'] = true;
        }
        return $outcome;
    }

    /** @return array{removed:bool,retained:bool,failed:bool,done:bool}|null Null when the entry has no rule for this member. */
    private static function erase_table( array $entry, int $user_id, string $email, int $limit, bool $account = false ): ?array {
        global $wpdb;
        $condition = self::condition( $entry, $user_id, $email, false );
        if ( null === $condition ) return null;
        [ $where, $args ] = $condition;
        $table     = $wpdb->prefix . $entry['table'];
        $rule      = $account && isset( $entry['account'] ) ? $entry['account'] : $entry['erase'];
        $once      = is_array( $rule ) && ! empty( $rule['once'] );
        $limit_sql = $limit > 0 && ! $once ? ' LIMIT ' . $limit : '';

        if ( 'delete' === $rule ) {
            $count = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE {$where}{$limit_sql}", ...$args ) );
            return self::outcome( $count, false, $limit );
        }
        if ( is_array( $rule ) && isset( $rule['clear'] ) ) {
            $stamp = isset( $rule['stamp'] ) ? [ (string) $rule['stamp'] => gmdate( 'Y-m-d H:i:s' ) ] : [];
            [ $set, $set_args ] = self::assignments( $rule['clear'] + $stamp );
            $count = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$set} WHERE {$where}{$limit_sql}", ...array_merge( $set_args, $args ) ) );
            return self::outcome( $count, true, $once ? 0 : $limit );
        }
        if ( is_array( $rule ) && isset( $rule['keep'] ) ) {
            $count  = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", ...$args ) );
            $failed = '' !== (string) $wpdb->last_error;
            return [ 'removed' => false, 'retained' => ! $failed && (int) $count > 0, 'failed' => $failed, 'done' => true ];
        }
        return null;
    }

    /** @return array{removed:bool,retained:bool,failed:bool,done:bool} */
    private static function outcome( $count, bool $clears, int $limit ): array {
        global $wpdb;
        if ( false === $count || '' !== (string) $wpdb->last_error ) {
            return [ 'removed' => false, 'retained' => false, 'failed' => true, 'done' => true ];
        }
        $changed = (int) $count;
        return [
            'removed'  => $changed > 0,
            'retained' => $clears && $changed > 0,
            'failed'   => false,
            'done'     => $limit <= 0 || $changed < $limit,
        ];
    }

    /**
     * The rows of an entry that belong to the member: through a parent, or by the
     * member's id, or by the e-mail address (rows of a deleted account). Export
     * uses the entry's match columns for the member's id when it has them.
     *
     * @return array{0:string,1:array<int,mixed>}|null
     */
    private static function condition( array $entry, int $user_id, string $email, bool $for_export ): ?array {
        global $wpdb;
        if ( isset( $entry['through'] ) ) {
            if ( $user_id <= 0 ) return null;
            $through = $entry['through'];
            return [
                "`{$through['column']}` IN (SELECT `{$through['key']}` FROM {$wpdb->prefix}{$through['table']} WHERE `{$through['member']}` = %d)",
                [ $user_id ],
            ];
        }

        $members = isset( $entry['member'] ) ? [ (string) $entry['member'] ] : [];
        if ( $for_export && isset( $entry['export']['match'] ) ) $members = (array) $entry['export']['match'];

        $parts = [];
        $args  = [];
        if ( $user_id > 0 ) {
            foreach ( $members as $column ) {
                $parts[] = "`{$column}` = %d";
                $args[]  = $user_id;
            }
        }
        if ( isset( $entry['email'] ) && '' !== $email ) {
            $parts[] = "`{$entry['email']}` = %s";
            $args[]  = $email;
        }
        if ( [] === $parts ) return null;
        return [ '(' . implode( ' OR ', $parts ) . ')', $args ];
    }

    /** @return array<int,array<string,mixed>>|null */
    private static function select_rows( array $entry, int $user_id, string $email, int $offset ): ?array {
        global $wpdb;
        $condition = self::condition( $entry, $user_id, $email, true );
        if ( null === $condition ) return null;
        [ $where, $args ] = $condition;
        $export  = $entry['export'];
        $columns = implode( ', ', array_map( static fn( string $column ): string => "`{$column}`", $export['columns'] ) );
        $order   = (string) ( $export['order'] ?? 'id' );
        $table   = $wpdb->prefix . $entry['table'];
        $rows    = $wpdb->get_results( $wpdb->prepare(
            "SELECT {$columns} FROM {$table} WHERE {$where} ORDER BY `{$order}` LIMIT %d OFFSET %d",
            ...array_merge( $args, [ self::PAGE_SIZE, $offset ] )
        ), ARRAY_A );
        // A failed read answers with nothing, which would read as "nothing to export".
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
            throw new RuntimeException( 'Personal data rows could not be read.' );
        }
        // A column the entry converts is exported as its reader sees it, for example a notice as its sentence.
        foreach ( $export['convert'] ?? [] as $column => $convert ) {
            foreach ( $rows as $index => $row ) {
                $rows[ $index ][ $column ] = call_user_func( $convert, $row, $user_id );
            }
        }
        return $rows;
    }

    /** @return array{0:string,1:array<int,mixed>} */
    private static function assignments( array $values ): array {
        $parts = [];
        $args  = [];
        foreach ( $values as $column => $value ) {
            if ( null === $value ) {
                $parts[] = "`{$column}` = NULL";
            } elseif ( is_int( $value ) ) {
                $parts[] = "`{$column}` = %d";
                $args[]  = $value;
            } else {
                $parts[] = "`{$column}` = %s";
                $args[]  = (string) $value;
            }
        }
        return [ implode( ', ', $parts ), $args ];
    }

    /** @return array{0:string,1:string}|null The [ class, method ] handler of an entry's rule, or null. */
    private static function handler_of( array $entry, string $mode ): ?array {
        $rule = $entry[ $mode ] ?? null;
        return is_array( $rule ) && isset( $rule['handler'] ) ? $rule['handler'] : null;
    }

    /**
     * The datums of the settings item: the meta keys marked with export item 'settings', in
     * config order, leaving out the empty ones.
     */
    /**
     * The member's settings rows: one per meta key (or per key matching a meta_like pattern). A 'key' names the part of an array
     * value that is shown, so that a stored secret beside it is never exported.
     */
    public static function settings_datums( int $user_id ): array {
        global $wpdb;
        $data = [];
        if ( $user_id <= 0 ) return $data;
        foreach ( self::entries() as $entry ) {
            $export = $entry['export'] ?? null;
            if ( ! is_array( $export ) || 'settings' !== ( $export['item'] ?? null ) ) continue;
            $label = (string) $export['label'];
            if ( isset( $entry['meta_like'] ) ) {
                $rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s ORDER BY meta_key",
                    $user_id,
                    (string) $entry['meta_like']
                ), ARRAY_A );
                if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) throw new RuntimeException( 'Personal data settings could not be read.' );
                foreach ( $rows as $row ) {
                    if ( self::has_value( $row['meta_value'] ) ) $data[] = IARF_Personal_Data_Support::datum( $label, $row['meta_value'] );
                }
                continue;
            }
            if ( ! isset( $entry['meta'] ) ) continue;
            $value = get_user_meta( $user_id, (string) $entry['meta'], true );
            if ( isset( $export['key'] ) ) $value = is_array( $value ) ? ( $value[ (string) $export['key'] ] ?? null ) : null;
            if ( self::has_value( $value ) ) $data[] = IARF_Personal_Data_Support::datum( $label, $value );
        }
        return $data;
    }

    private static function has_value( $value ): bool {
        return ! ( '' === $value || false === $value || null === $value || [] === $value );
    }

    private static function table_exists( string $table ): bool {
        global $wpdb;
        return IARF_Personal_Data_Support::table_exists( $wpdb->prefix . $table );
    }

    private static function label( string $text ): string {
        return str_replace( '{network}', iarf_network_name(), $text );
    }

    private static function failure_message( string $group ): string {
        $messages = [
            'chat'          => __( 'Some chat data could not be erased.', 'iarf-network' ),
            'learning'      => __( 'Some learning records could not be erased.', 'iarf-network' ),
            'collaboration' => __( 'Some collaboration records could not be erased.', 'iarf-network' ),
            'telemetry'     => __( 'Some delivery and analytics records could not be erased.', 'iarf-network' ),
            'profile'       => __( 'Some account settings could not be erased.', 'iarf-network' ),
            'reports'       => __( 'Some reports could not be erased.', 'iarf-network' ),
        ];
        return $messages[ $group ] ?? __( 'Some of the member\'s data could not be erased. Try again.', 'iarf-network' );
    }
}
