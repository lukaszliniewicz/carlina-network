<?php
/**
 * The cases a handler sees, one page at a time. A case is the open reports about one thing, or the reports about one thing that
 * were closed together. A site administrator's page is one statement: the cases of the page are chosen in a derived table, and
 * their reports and the facts of their things (the post, its group, the message) are joined to them. Group staff get one
 * statement for every case they may see, and the author rule (a site administrator's words are not theirs to handle) is applied
 * in PHP afterwards, because the database cannot state that rule. The people in a page come from one cache priming.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Report_Cases {
    public const PER_PAGE = 20;

    /**
     * One page of the list, or an error when it could not be read: an empty list would say that nothing waits.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int, open_count: int}|WP_Error
     */
    public static function page( int $viewer_id, bool $open, int $page ): array|WP_Error {
        try {
            return self::read_page( $viewer_id, $open, $page );
        } catch ( RuntimeException $error ) {
            return IARF_Report_Service::unavailable();
        }
    }

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int, open_count: int} */
    private static function read_page( int $viewer_id, bool $open, int $page ): array {
        $page   = max( 1, $page );
        $offset = ( $page - 1 ) * self::PER_PAGE;
        if ( IARF_Report_Handlers::is_site_administrator( $viewer_id ) ) {
            $total      = self::admin_total( $viewer_id, $open );
            $cases      = self::admin_page( $viewer_id, $open, $offset );
            $open_count = $open ? $total : self::admin_total( $viewer_id, true );
            $site_admin = true;
        } else {
            $all        = self::staff_cases( $viewer_id, $open );
            $total      = count( $all );
            $cases      = array_slice( $all, $offset, self::PER_PAGE );
            $open_count = $open ? $total : count( self::staff_cases( $viewer_id, true ) );
            $site_admin = false;
        }

        return [
            'items'       => self::build( $cases, $site_admin ? $viewer_id : 0 ),
            'total'       => $total,
            'page'        => $page,
            'per_page'    => self::PER_PAGE,
            'total_pages' => (int) ceil( $total / self::PER_PAGE ),
            'open_count'  => $open_count,
        ];
    }

    /** The number of open cases the viewer may handle, or an error when it could not be read. */
    public static function open_count( int $viewer_id ): int|WP_Error {
        try {
            return IARF_Report_Handlers::is_site_administrator( $viewer_id )
                ? self::admin_total( $viewer_id, true )
                : count( self::staff_cases( $viewer_id, true ) );
        } catch ( RuntimeException $error ) {
            return IARF_Report_Service::unavailable();
        }
    }

    /** wpdb answers a failed statement with an empty result, so each read is checked before it is believed. */
    private static function must_have_worked(): void {
        global $wpdb;
        if ( '' === (string) $wpdb->last_error ) return;
        error_log( 'iarf-network: the reports could not be read: ' . $wpdb->last_error );
        throw new RuntimeException( 'The reports could not be read.' );
    }

    /**
     * Every case in the administrator's list, open or closed, excluding those about the administrator's own words. The author is
     * read from the thing as well as from the report: an erasure empties the report's column.
     */
    private static function admin_total( int $viewer_id, bool $open ): int {
        global $wpdb;
        $flag = $open ? 1 : 0;
        $total = $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM (
                SELECT r.kind FROM %i r
                WHERE ( ( %d = 1 AND r.state = %s ) OR ( %d = 0 AND r.state <> %s ) )
                  AND r.author_id <> %d AND NOT ( r.kind = \'member\' AND r.object_id = %d )
                  AND NOT EXISTS ( SELECT 1 FROM %i own WHERE r.kind = \'activity\' AND own.id = r.object_id AND own.user_id = %d )
                  AND NOT EXISTS ( SELECT 1 FROM %i sent WHERE r.kind = \'message\' AND sent.id = r.object_id AND sent.sender_id = %d )
                GROUP BY r.kind, r.object_id, r.state, r.closed_at
            ) c',
            IARF_Report_Store::table(),
            $flag,
            IARF_Report_Store::OPEN,
            $flag,
            IARF_Report_Store::OPEN,
            $viewer_id,
            $viewer_id,
            IARF_Report_Things::activity_table(),
            $viewer_id,
            self::messages_table(),
            $viewer_id
        ) );
        self::must_have_worked();
        return (int) $total;
    }

    /**
     * One page of the administrator's list, with its reports. The open cases come by danger, then age; the closed ones by when
     * they were closed. The derived table takes the page in that order, and sort() orders the same cases the same way. The cases
     * are summed up one level further in, because MariaDB refuses the name of a sum inside an expression of its own ORDER BY.
     *
     * @return list<array<string, mixed>> Cases in the order sort() gives them.
     */
    private static function admin_page( int $viewer_id, bool $open, int $offset ): array {
        global $wpdb;
        $flag = $open ? 1 : 0;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT r.id, r.kind, r.object_id, r.state, r.closed_at, r.reason, r.note, r.created_at, r.reporter_id,
                    r.words, r.context, r.thing, r.author_id, r.closed_by, g.id AS group_id,
                    a.content, root.id AS root_id,
                    g.name AS group_name, g.slug AS group_slug, m.id AS message_id, m.meta AS message_meta,
                    a.user_id AS written_by
             FROM (
                SELECT s.kind, s.object_id, s.state, s.closed_at
                FROM (
                    SELECT r.kind, r.object_id, r.state, r.closed_at, MIN(r.id) AS first_id, MIN(r.created_at) AS first_at,
                           MAX(CASE WHEN r.reason = \'danger\' THEN 1 ELSE 0 END) AS danger
                    FROM %i r
                    WHERE ( ( %d = 1 AND r.state = %s ) OR ( %d = 0 AND r.state <> %s ) )
                      AND r.author_id <> %d AND NOT ( r.kind = \'member\' AND r.object_id = %d )
                      AND NOT EXISTS ( SELECT 1 FROM %i own WHERE r.kind = \'activity\' AND own.id = r.object_id AND own.user_id = %d )
                      AND NOT EXISTS ( SELECT 1 FROM %i sent WHERE r.kind = \'message\' AND sent.id = r.object_id AND sent.sender_id = %d )
                    GROUP BY r.kind, r.object_id, r.state, r.closed_at
                ) s
                ORDER BY CASE WHEN %d = 1 THEN s.danger END DESC, CASE WHEN %d = 1 THEN s.first_at END ASC,
                         CASE WHEN %d = 1 THEN s.first_id END ASC, CASE WHEN %d = 0 THEN s.closed_at END DESC,
                         CASE WHEN %d = 0 THEN s.first_id END DESC
                LIMIT %d OFFSET %d
             ) c
             JOIN %i r ON r.kind = c.kind AND r.object_id = c.object_id AND r.state = c.state
                      AND ( ( r.closed_at IS NULL AND c.closed_at IS NULL ) OR r.closed_at = c.closed_at )
                      AND r.author_id <> %d
             LEFT JOIN %i a ON r.kind = \'activity\' AND a.id = r.object_id
             LEFT JOIN %i root ON root.id = CASE WHEN a.type = \'activity_comment\' THEN a.item_id ELSE a.id END
                              AND root.type <> \'activity_comment\'
             LEFT JOIN %i g ON g.id = CASE WHEN root.id IS NULL THEN r.group_id WHEN root.component = \'groups\' THEN root.item_id ELSE 0 END
             LEFT JOIN %i m ON r.kind = \'message\' AND m.id = r.object_id AND m.type <> \'system\'',
            IARF_Report_Store::table(),
            $flag,
            IARF_Report_Store::OPEN,
            $flag,
            IARF_Report_Store::OPEN,
            $viewer_id,
            $viewer_id,
            IARF_Report_Things::activity_table(),
            $viewer_id,
            self::messages_table(),
            $viewer_id,
            $flag,
            $flag,
            $flag,
            $flag,
            $flag,
            self::PER_PAGE,
            $offset,
            IARF_Report_Store::table(),
            $viewer_id,
            IARF_Report_Things::activity_table(),
            IARF_Report_Things::activity_table(),
            IARF_Report_Handlers::groups_table(),
            self::messages_table()
        ), ARRAY_A );
        self::must_have_worked();

        return self::sort( self::group( is_array( $rows ) ? $rows : [] ), $open );
    }

    /**
     * Every case group staff may see, open or closed, in list order. The rows come in one statement, limited to the activity in
     * the groups the viewer staffs now. A closed case about something that is gone belongs to the group it was in. The author rule
     * is applied afterwards.
     *
     * @return list<array<string, mixed>>
     */
    private static function staff_cases( int $viewer_id, bool $open ): array {
        global $wpdb;
        $flag = $open ? 1 : 0;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT r.id, r.kind, r.object_id, r.state, r.closed_at, r.reason, r.note, r.created_at, r.reporter_id,
                    r.words, r.context, r.thing, r.author_id, r.closed_by, g.id AS group_id,
                    a.content, root.id AS root_id,
                    g.name AS group_name, g.slug AS group_slug, m.id AS message_id, m.meta AS message_meta,
                    a.user_id AS written_by
             FROM %i r
             LEFT JOIN %i a ON r.kind = \'activity\' AND a.id = r.object_id
             LEFT JOIN %i root ON root.id = CASE WHEN a.type = \'activity_comment\' THEN a.item_id ELSE a.id END
                              AND root.type <> \'activity_comment\'
             LEFT JOIN %i g ON g.id = CASE WHEN root.id IS NULL THEN r.group_id WHEN root.component = \'groups\' THEN root.item_id ELSE 0 END
             LEFT JOIN %i m ON r.kind = \'message\' AND m.id = r.object_id AND m.type <> \'system\'
             WHERE ( ( %d = 1 AND r.state = %s ) OR ( %d = 0 AND r.state <> %s ) )
               AND r.author_id <> %d
               AND ( a.user_id IS NULL OR a.user_id <> %d )
               AND r.kind = \'activity\'
               AND ( root.id IS NOT NULL OR r.state <> %s )
               AND g.id IN (
                    SELECT group_id FROM %i
                    WHERE user_id = %d AND is_banned = 0 AND is_confirmed = 1 AND ( is_admin = 1 OR is_mod = 1 )
               )',
            IARF_Report_Store::table(),
            IARF_Report_Things::activity_table(),
            IARF_Report_Things::activity_table(),
            IARF_Report_Handlers::groups_table(),
            self::messages_table(),
            $flag,
            IARF_Report_Store::OPEN,
            $flag,
            IARF_Report_Store::OPEN,
            $viewer_id,
            $viewer_id,
            IARF_Report_Store::OPEN,
            IARF_Report_Handlers::members_table(),
            $viewer_id
        ), ARRAY_A );
        self::must_have_worked();

        $cases   = self::sort( self::group( is_array( $rows ) ? $rows : [] ), $open );
        $authors = static fn( array $case ): array => IARF_Report_Handlers::authors_of( $case['rows'], [ 'author_id' => (int) $case['rows'][0]['written_by'] ] );
        cache_users( array_values( array_unique( array_merge( [], ...array_map( $authors, $cases ) ) ) ) );
        return array_values( array_filter( $cases, static fn( array $case ): bool =>
            [] === array_filter( $authors( $case ), [ IARF_Report_Handlers::class, 'is_site_administrator' ] )
        ) );
    }

    /**
     * The report rows grouped into cases. A case is the reports about one thing that share a state and a closing time.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{first_id: int, danger: bool, first_at: string, closed_at: string, rows: list<array<string, mixed>>}>
     */
    private static function group( array $rows ): array {
        $by_key = [];
        foreach ( $rows as $row ) {
            $key = $row['kind'] . ':' . $row['object_id'] . ':' . $row['state'] . ':' . (string) $row['closed_at'];
            $by_key[ $key ][] = $row;
        }

        $cases = [];
        foreach ( $by_key as $list ) {
            usort( $list, static fn( array $a, array $b ): int => (int) $a['id'] <=> (int) $b['id'] );
            $cases[] = [
                'first_id'  => (int) $list[0]['id'],
                'danger'    => in_array( 'danger', array_column( $list, 'reason' ), true ),
                'first_at'  => (string) min( array_column( $list, 'created_at' ) ),
                'closed_at' => (string) $list[0]['closed_at'],
                'rows'      => $list,
            ];
        }
        return $cases;
    }

    /** @param list<array<string, mixed>> $cases @return list<array<string, mixed>> */
    private static function sort( array $cases, bool $open ): array {
        usort( $cases, static function ( array $a, array $b ) use ( $open ): int {
            if ( $open ) {
                if ( $a['danger'] !== $b['danger'] ) return $a['danger'] ? -1 : 1;
                return [ $a['first_at'], $a['first_id'] ] <=> [ $b['first_at'], $b['first_id'] ];
            }
            return [ $b['closed_at'], $b['first_id'] ] <=> [ $a['closed_at'], $a['first_id'] ];
        } );
        return $cases;
    }

    /**
     * The cases as the list shows them. Each item's id is its first report's, so a decision is made on a report that is in the case.
     *
     * @param list<array<string, mixed>> $cases
     * @param int $administrator_id The site administrator who reads the list, or 0 for group staff.
     * @return list<array<string, mixed>>
     */
    private static function build( array $cases, int $administrator_id ): array {
        $site_admin = $administrator_id > 0;
        $people = [];
        foreach ( $cases as $case ) {
            $first    = $case['rows'][0];
            $people[] = (int) $first['author_id'];
            $people[] = (int) $first['closed_by'];
            if ( 'member' === $first['kind'] ) $people[] = (int) $first['object_id'];
            if ( $site_admin ) {
                foreach ( $case['rows'] as $row ) {
                    $people[] = (int) $row['reporter_id'];
                }
            }
        }
        cache_users( array_values( array_unique( array_filter( $people ) ) ) );

        $items = [];
        foreach ( $cases as $case ) {
            $first = $case['rows'][0];
            $kind  = (string) $first['kind'];
            $fact  = self::fact( $first );
            $open  = IARF_Report_Store::OPEN === (string) $first['state'];
            $closer = self::person( (int) $first['closed_by'] );
            $items[] = [
                'id'         => $case['first_id'],
                'kind'       => $kind,
                'object_id'  => (int) $first['object_id'],
                'type'       => 'activity' === $kind ? ( (string) $first['thing'] ?: 'post' ) : $kind,
                'state'      => (string) $first['state'],
                'words'      => (string) $first['words'],
                'context'    => (string) $first['context'],
                'changed'    => null !== $fact && 'activity' === $kind && $fact['words'] !== (string) $first['words'],
                'link'       => null === $fact ? '' : $fact['link'],
                'file'       => $open && 'message' === $kind ? self::file_url( $first, $administrator_id ) : '',
                'group'      => self::group_of( $first ),
                'author'     => self::author( (int) $first['author_id'] ),
                'can_remove' => $open && null !== $fact && 'member' !== $kind,
                'reports'    => self::report_items( $case['rows'], $site_admin ),
                'first_at'   => self::iso( $case['first_at'] ),
                'closed_by'  => null === $closer ? null : [ 'id' => $closer['id'], 'name' => $closer['name'] ],
                'closed_at'  => null === $first['closed_at'] ? null : self::iso( (string) $first['closed_at'] ),
            ];
        }
        return $items;
    }

    /**
     * The thing's facts as the list shows them, or null when the thing is gone. A reply is gone when its post is.
     *
     * @param array<string, mixed> $row
     * @return array{words: string, link: string}|null
     */
    private static function fact( array $row ): ?array {
        if ( 'activity' === $row['kind'] ) {
            if ( null === $row['content'] || null === $row['root_id'] ) return null;
            return [
                'words' => IARF_Report_Text::copy_of_html( (string) $row['content'] ),
                'link'  => '/network/activity/' . (int) $row['root_id'] . '/',
            ];
        }
        if ( 'message' === $row['kind'] ) {
            return null === $row['message_id'] ? null : [ 'words' => '', 'link' => '' ];
        }
        $user = get_userdata( (int) $row['object_id'] );
        return $user instanceof WP_User
            ? [ 'words' => '', 'link' => '/network/members/' . rawurlencode( (string) $user->user_nicename ) ]
            : null;
    }

    /** Where an administrator can open the file of a reported message, or an empty string when it has none. @param array<string, mixed> $row */
    private static function file_url( array $row, int $administrator_id ): string {
        $file   = IARF_Report_Things::file_of_message( $row['message_meta'] );
        $object = null === $file ? null : IARF_Media_Registry::get_object( $file['object_id'] );
        return is_array( $object ) ? (string) IARF_Media_Delivery_Service::url_for( $object, 'original', $administrator_id ) : '';
    }

    /** The group the thing is in, or was in when it went. @param array<string, mixed> $row @return array{id: int, name: string, slug: string}|null */
    private static function group_of( array $row ): ?array {
        if ( null === $row['group_id'] ) return null;
        return [
            'id'   => (int) $row['group_id'],
            'name' => wp_specialchars_decode( stripslashes( (string) $row['group_name'] ), ENT_QUOTES ),
            'slug' => (string) $row['group_slug'],
        ];
    }

    /** @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
    private static function report_items( array $rows, bool $site_admin ): array {
        $items = [];
        foreach ( $rows as $row ) {
            $items[] = [
                'id'       => (int) $row['id'],
                'reason'   => (string) $row['reason'],
                'note'     => (string) $row['note'],
                'at'       => self::iso( (string) $row['created_at'] ),
                // Group staff never learn who reported. A reporter whose account is gone is shown as nobody.
                'reporter' => $site_admin ? self::person( (int) $row['reporter_id'] ) : null,
            ];
        }
        return $items;
    }

    /** @return array{id: int, name: string, slug: string, avatar: string}|null */
    private static function author( int $user_id ): ?array {
        $person = self::person( $user_id );
        if ( null === $person ) return null;
        $person['avatar'] = function_exists( 'bp_core_fetch_avatar' )
            ? (string) bp_core_fetch_avatar( [ 'item_id' => $user_id, 'object' => 'user', 'type' => 'thumb', 'html' => false ] )
            : '';
        return $person;
    }

    /** @return array{id: int, name: string, slug: string}|null */
    private static function person( int $user_id ): ?array {
        $user = $user_id > 0 ? get_userdata( $user_id ) : false;
        if ( ! $user instanceof WP_User ) return null;
        return [ 'id' => $user_id, 'name' => (string) $user->display_name, 'slug' => (string) $user->user_nicename ];
    }

    private static function iso( string $stored ): string {
        $time = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $stored, new DateTimeZone( 'UTC' ) );
        return false === $time ? '' : $time->format( 'c' );
    }

    private static function messages_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'iarf_chat_messages';
    }
}
