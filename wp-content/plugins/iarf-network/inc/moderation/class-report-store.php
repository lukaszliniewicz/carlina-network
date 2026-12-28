<?php
/**
 * Storage of reports about content: one row for each report, with the copy of the words as they were when reported. Who may
 * report or decide, and what a decision does to the content, belong to IARF_Report_Service. The write methods return what
 * wpdb returned, so the service can refuse what did not happen. Every statement is written out in full, with the table name as
 * a placeholder, so each one can be read and checked where it stands.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Report_Store {
    public const DB_VERSION     = '1.0.0';
    public const OPTION         = 'iarf_reports_db_version';
    /** Closed reports, with the copy of their words, are deleted this many days after they were closed. */
    public const RETENTION_DAYS = 180;

    public const OPEN      = 'open';
    public const DISMISSED = 'dismissed';
    public const REMOVED   = 'removed';
    public const GONE      = 'gone';

    public const KINDS   = [ 'activity', 'message', 'member' ];
    public const REASONS = [ 'danger', 'abuse', 'privacy', 'spam', 'other' ];

    public static function register_hooks(): void {
        add_action( 'init', [ __CLASS__, 'install_schema' ], 6 );
    }

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'iarf_reports';
    }

    /** The table as the installer creates it. The tests read the column names from here, so the two cannot drift apart. */
    public static function ddl( string $table, string $charset_collate ): string {
        return "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            kind varchar(16) NOT NULL,
            thing varchar(16) NOT NULL DEFAULT '',
            object_id bigint(20) unsigned NOT NULL,
            group_id bigint(20) unsigned NOT NULL DEFAULT 0,
            author_id bigint(20) unsigned NOT NULL DEFAULT 0,
            reporter_id bigint(20) unsigned NOT NULL DEFAULT 0,
            reason varchar(16) NOT NULL,
            note varchar(1000) NOT NULL DEFAULT '',
            words longtext NOT NULL,
            context varchar(255) NOT NULL DEFAULT '',
            state varchar(16) NOT NULL DEFAULT 'open',
            closed_by bigint(20) unsigned NOT NULL DEFAULT 0,
            closed_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY state_kind_object (state, kind, object_id),
            KEY reporter_id (reporter_id),
            KEY author_id (author_id)
        ) {$charset_collate};";
    }

    public static function install_schema(): void {
        if ( get_option( self::OPTION ) === self::DB_VERSION ) return;

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( self::ddl( self::table(), $wpdb->get_charset_collate() ) );

        if ( self::available() ) {
            update_option( self::OPTION, self::DB_VERSION, false );
        } else {
            error_log( 'iarf-network: reports schema installation failed.' );
        }
    }

    public static function available(): bool {
        global $wpdb;
        return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table() ) ) === self::table();
    }

    /** @return int|false The new report's ID, or false when the row was not written. */
    public static function insert( array $row ): int|false {
        global $wpdb;
        $formats = [];
        foreach ( $row as $value ) {
            $formats[] = is_int( $value ) ? '%d' : '%s';
        }
        $written = $wpdb->insert( self::table(), $row, $formats );
        return false === $written ? false : (int) $wpdb->insert_id;
    }

    /** @return array<string, mixed>|null */
    public static function find( int $id ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
        return is_array( $row ) ? $row : null;
    }

    /** The open reports about one thing, the first one first. @return array<int, array<string, mixed>> */
    public static function open_of_thing( string $kind, int $object_id ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM %i WHERE kind = %s AND object_id = %d AND state = %s ORDER BY id ASC',
            self::table(),
            $kind,
            $object_id,
            self::OPEN
        ), ARRAY_A );
        return is_array( $rows ) ? $rows : [];
    }

    /**
     * Closes every open report about one thing in one statement. Returns the number closed, or false when the write failed. A decision
     * names the group the thing is in now, so that group's staff find it among the closed cases, even once it is gone.
     *
     * @return int|false
     */
    public static function close_open( string $kind, int $object_id, string $state, int $closed_by, string $closed_at, ?int $group_id = null ): int|false {
        global $wpdb;
        $set = [ 'state' => $state, 'closed_by' => $closed_by, 'closed_at' => $closed_at ];
        if ( null !== $group_id ) $set['group_id'] = $group_id;
        $changed = $wpdb->update(
            self::table(),
            $set,
            [ 'kind' => $kind, 'object_id' => $object_id, 'state' => self::OPEN ],
            null === $group_id ? [ '%s', '%d', '%s' ] : [ '%s', '%d', '%s', '%d' ],
            [ '%s', '%d', '%s' ]
        );
        return false === $changed ? false : (int) $changed;
    }

    /** The notes written about one thing are emptied, for an erasure. @return int|false Rows changed. */
    public static function clear_notes_about( string $kind, int $object_id ): int|false {
        global $wpdb;
        $changed = $wpdb->update( self::table(), [ 'note' => '' ], [ 'kind' => $kind, 'object_id' => $object_id ], [ '%s' ], [ '%s', '%d' ] );
        return false === $changed ? false : (int) $changed;
    }

    public static function count_about( string $kind, int $object_id ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE kind = %s AND object_id = %d',
            self::table(),
            $kind,
            $object_id
        ) );
    }

    public static function reporter_count_since( int $reporter_id, string $since ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE reporter_id = %d AND created_at >= %s',
            self::table(),
            $reporter_id,
            $since
        ) );
    }

    /** @return int|false Rows deleted. */
    public static function delete_closed_before( string $cutoff ): int|false {
        global $wpdb;
        $deleted = $wpdb->query( $wpdb->prepare(
            'DELETE FROM %i WHERE state <> %s AND closed_at IS NOT NULL AND closed_at < %s',
            self::table(),
            self::OPEN,
            $cutoff
        ) );
        return false === $deleted ? false : (int) $deleted;
    }

    /** Up to $limit things that have an open report, picked at random so that each has its turn, for the daily check that they still exist. @return array<int, array{kind: string, object_id: int}> */
    public static function open_things( int $limit ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT kind, object_id FROM %i WHERE state = %s GROUP BY kind, object_id ORDER BY RAND() LIMIT %d',
            self::table(),
            self::OPEN,
            $limit
        ), ARRAY_A );
        return is_array( $rows ) ? array_map( static fn( array $row ): array => [ 'kind' => (string) $row['kind'], 'object_id' => (int) $row['object_id'] ], $rows ) : [];
    }
}
