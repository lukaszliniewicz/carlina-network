<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-mail-locale.php';

/**
 * Notifications for pieces of translation review work.
 *
 * Site Platform fires its hooks while it may still hold a piece lock and
 * after every write has committed, so the listeners here only validate,
 * resolve recipients and schedule queued delivery. A worker then sends
 * each channel through the shared delivery ledger, which makes a repeat
 * of the same change a no-op and bounds retries. The in-app text is never
 * stored translated: a small snapshot travels with the BuddyPress
 * notification and the sentence is built when it is read.
 *
 * Editor resolution for a handed-in piece asks holds whose entries cover
 * every item with an empty `within`. A container-scoped editor therefore
 * is not found for an item inside its container: the hook carries no
 * `within`, so that limit is deliberate until Site Platform supplies it.
 */
final class IARF_Translation_Work_Notifications {
    /** Notice key to channels. The self-taken notice is the one in-app exception. */
    private const CHANNELS_BY_KIND = [
        'taken' => [ 'in_app' ],
        'given' => [ 'email', 'in_app' ],
        'due_three_days' => [ 'email', 'in_app' ],
        'due_today' => [ 'email', 'in_app' ],
        'given_back' => [ 'email', 'in_app' ],
        'closed' => [ 'email', 'in_app' ],
        'lapsed' => [ 'email', 'in_app' ],
        'handed_in' => [ 'email', 'in_app' ],
        'accepted' => [ 'email', 'in_app' ],
        'returned' => [ 'email', 'in_app' ],
    ];

    private const ASSIGNMENT_STATES = [ 'open', 'taken', 'handed_in', 'done', 'given_back', 'lapsed' ];

    /** Register the Site Platform hooks and the queued delivery worker. */
    public static function bootstrap(): void {
        if ( ! function_exists( 'add_action' ) ) return;
        add_action( 'iarf_translation_assignment_changed', [ self::class, 'on_changed' ], 10, 5 );
        add_action( 'iarf_translation_assignment_due', [ self::class, 'on_due' ], 10, 2 );
        add_action( 'iarf_translation_work_deliver', [ self::class, 'deliver' ], 10, 1 );
        add_action( 'iarf_notification_cleanup_deliveries', [ self::class, 'cleanup_orphan_meta' ], 10, 0 );
    }

    /**
     * BuddyPress deletes a notification row without touching its meta, so
     * orphaned snapshots would outlive the notification and the account.
     * The daily delivery cleanup therefore also deletes this feature's
     * meta whose notification no longer exists, bounded per run.
     */
    public static function cleanup_orphan_meta(): void {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col' ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'prepare' ) ) return;
        $tables = self::bp_notification_tables();
        if ( null === $tables ) return;
        [ $meta_table, $notifications_table ] = $tables;
        // Select-then-delete: a multi-table DELETE with LIMIT is rejected
        // by MySQL 8.4, so bound the ids first and delete by primary key.
        $ids = $wpdb->get_col( $wpdb->prepare(
            'SELECT meta.id FROM %i AS meta LEFT JOIN %i AS notification ON notification.id = meta.notification_id WHERE meta.meta_key = %s AND notification.id IS NULL LIMIT %d',
            $meta_table,
            $notifications_table,
            'iarf_translation_work',
            5000
        ) );
        $select_error = self::wpdb_last_error();
        if ( ! is_array( $ids ) || '' !== $select_error ) {
            self::log_error( 'cleanup_orphan_meta select', new RuntimeException( '' !== $select_error ? $select_error : 'query failed' ) );
            return;
        }
        $ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( $id ) => $id > 0 ) );
        if ( [] === $ids ) return;
        $placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
        $args = array_merge( [ $meta_table ], $ids );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One %d placeholder per selected meta id; every id is prepared.
        $deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ({$placeholders})", ...$args ) );
        $delete_error = self::wpdb_last_error();
        if ( false === $deleted || '' !== $delete_error ) {
            self::log_error( 'cleanup_orphan_meta delete', new RuntimeException( '' !== $delete_error ? $delete_error : 'query failed' ) );
        }
    }

    /**
     * Delete this feature's meta for one member's notifications, for the
     * Network privacy eraser. Returns the number of meta rows deleted.
     */
    public static function erase_member_meta( int $user_id ): int {
        global $wpdb;
        if ( $user_id <= 0 || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'prepare' ) ) return 0;
        $tables = self::bp_notification_tables();
        if ( null === $tables ) return 0;
        [ $meta_table, $notifications_table ] = $tables;
        $deleted = $wpdb->query( $wpdb->prepare(
            'DELETE meta FROM %i AS meta INNER JOIN %i AS notification ON notification.id = meta.notification_id WHERE meta.meta_key = %s AND notification.user_id = %d',
            $meta_table,
            $notifications_table,
            'iarf_translation_work',
            $user_id
        ) );
        return is_int( $deleted ) || is_numeric( $deleted ) ? (int) $deleted : 0;
    }

    /** The database error from the last query, or '' when there was none. */
    private static function wpdb_last_error(): string {
        global $wpdb;
        return is_object( $wpdb ) ? trim( (string) ( $wpdb->last_error ?? '' ) ) : '';
    }

    /** @return array{0:string,1:string}|null Meta and notifications table names. */
    private static function bp_notification_tables(): ?array {
        global $wpdb;
        if ( ! is_object( $wpdb ) ) return null;
        $meta_table = '';
        $notifications_table = '';
        if ( function_exists( 'buddypress' ) ) {
            $bp = buddypress();
            $meta_candidate = is_object( $bp ) && isset( $bp->notifications->table_name_meta ) ? $bp->notifications->table_name_meta : null;
            $table_candidate = is_object( $bp ) && isset( $bp->notifications->table_name ) ? $bp->notifications->table_name : null;
            if ( is_string( $meta_candidate ) && '' !== $meta_candidate ) $meta_table = $meta_candidate;
            if ( is_string( $table_candidate ) && '' !== $table_candidate ) $notifications_table = $table_candidate;
        }
        $prefix = is_string( $wpdb->prefix ?? null ) ? $wpdb->prefix : '';
        if ( '' === $meta_table ) $meta_table = $prefix . 'bp_notifications_meta';
        if ( '' === $notifications_table ) $notifications_table = $prefix . 'bp_notifications';
        return [ $meta_table, $notifications_table ];
    }

    /**
     * Handle one assignment change. Arguments are untyped on purpose: a
     * malformed payload is refused quietly instead of raising a TypeError
     * into Site Platform's request.
     *
     * @param mixed $after    The piece after the change.
     * @param mixed $before   The piece before it, or null on creation.
     * @param mixed $event    The change event name.
     * @param mixed $actor_id Who acted, 0 for the system.
     * @param mixed $context  Event context, including its note.
     */
    public static function on_changed( $after, $before, $event, $actor_id, $context ): void {
        try {
            if ( ! self::valid_assignment( $after ) || ! is_string( $event ) || ! is_int( $actor_id ) || $actor_id < 0 || ! is_array( $context ) ) return;
            $note = $context['note'] ?? '';
            if ( ! is_string( $note ) ) return;
            if ( isset( $context['via'] ) && ! in_array( $context['via'], [ 'person', 'agent' ], true ) ) return;
            if ( isset( $context['items'] ) ) {
                if ( ! is_array( $context['items'] ) || ! array_is_list( $context['items'] ) ) return;
                foreach ( $context['items'] as $context_item ) {
                    if ( ! is_array( $context_item ) || ! is_string( $context_item['owner'] ?? null ) || ! is_string( $context_item['ref'] ?? null ) ) return;
                }
            }
            $assignee_id = self::assignee_id( $after );

            switch ( $event ) {
                case 'taken':
                    if ( $assignee_id <= 0 || $actor_id !== $assignee_id ) return;
                    self::schedule_notice( 'taken', 'self', 'holder', $after, $actor_id, $note, [ $assignee_id ] );
                    return;
                case 'given':
                    if ( $assignee_id <= 0 ) return;
                    if ( $actor_id === $assignee_id ) {
                        self::schedule_notice( 'taken', 'self', 'holder', $after, $actor_id, $note, [ $assignee_id ] );
                    } else {
                        self::schedule_notice( 'given', 'given', 'holder', $after, $actor_id, $note, [ $assignee_id ] );
                    }
                    return;
                case 'handed_in':
                    $recipients = self::editors_for( $after, $actor_id );
                    if ( [] === $recipients ) $recipients = self::administrator_ids( $actor_id, $assignee_id );
                    self::schedule_notice( 'handed_in', 'handed_in', 'editor', $after, $actor_id, $note, $recipients );
                    return;
                case 'returned':
                    if ( $assignee_id <= 0 ) return;
                    self::schedule_notice( 'returned', 'returned', 'holder', $after, $actor_id, $note, [ $assignee_id ] );
                    return;
                case 'done':
                    $before_state = is_array( $before ) && is_string( $before['state'] ?? null ) ? $before['state'] : '';
                    if ( 'handed_in' !== $before_state || $assignee_id <= 0 || $actor_id === $assignee_id ) return;
                    self::schedule_notice( 'accepted', 'accepted', 'holder', $after, $actor_id, $note, [ $assignee_id ] );
                    return;
                case 'closed':
                    if ( $assignee_id <= 0 || $actor_id === $assignee_id ) return;
                    self::schedule_notice( 'closed', 'closed', 'holder', $after, $actor_id, $note, [ $assignee_id ] );
                    return;
                case 'given_back':
                    if ( 0 === $actor_id || $assignee_id <= 0 || $actor_id === $assignee_id ) return;
                    self::schedule_notice( 'given_back', 'given_back', 'holder', $after, $actor_id, $note, [ $assignee_id ] );
                    return;
                case 'lapsed':
                    if ( $assignee_id <= 0 ) return;
                    self::schedule_notice( 'lapsed', 'lapsed', 'holder', $after, $actor_id, $note, [ $assignee_id ] );
                    return;
                default:
                    return;
            }
        } catch ( Throwable $error ) {
            self::log_error( 'on_changed', $error );
        }
    }

    /**
     * Handle a due reminder. `$when` is `three_days` or `today`.
     *
     * @param mixed $assignment The piece the reminder is for.
     * @param mixed $when       Which reminder this is.
     */
    public static function on_due( $assignment, $when ): void {
        try {
            if ( ! self::valid_assignment( $assignment ) || ! is_string( $when ) ) return;
            $kind = 'three_days' === $when ? 'due_three_days' : ( 'today' === $when ? 'due_today' : '' );
            if ( '' === $kind ) return;
            $assignee_id = self::assignee_id( $assignment );
            if ( $assignee_id <= 0 ) return;
            self::schedule_notice( $kind, $kind, 'holder', $assignment, 0, '', [ $assignee_id ] );
        } catch ( Throwable $error ) {
            self::log_error( 'on_due', $error );
        }
    }

    /**
     * Deliver one queued notice to one recipient, channel by channel.
     *
     * @param mixed $job {kind, assignment_id, revision, recipient_id, attempt, snapshot}
     */
    public static function deliver( $job ): void {
        try {
            if ( ! is_array( $job ) ) return;
            $kind = $job['kind'] ?? null;
            $assignment_id = $job['assignment_id'] ?? null;
            $revision = $job['revision'] ?? null;
            $recipient_id = $job['recipient_id'] ?? null;
            $attempt = $job['attempt'] ?? 1;
            $snapshot = $job['snapshot'] ?? null;
            if ( ! is_string( $kind ) || ! isset( self::CHANNELS_BY_KIND[ $kind ] ) ) return;
            if ( ! is_int( $assignment_id ) || $assignment_id <= 0 ) return;
            if ( ! is_int( $revision ) || $revision <= 0 ) return;
            if ( ! is_int( $recipient_id ) || $recipient_id <= 0 ) return;
            if ( ! is_int( $attempt ) || $attempt < 1 ) $attempt = 1;
            if ( ! is_array( $snapshot ) || ! self::valid_snapshot( $snapshot ) ) return;
            $snapshot = self::normalise_snapshot( $snapshot );
            if ( ! self::recipient_is_usable( $recipient_id ) ) return;
            if ( in_array( $kind, [ 'taken', 'given', 'due_three_days', 'due_today', 'returned' ], true )
                && ! self::recipient_still_holds( $assignment_id, $recipient_id ) ) return;
            if ( ! function_exists( 'iarf_notification_deliver_once' ) || ! function_exists( 'iarf_notification_schedule_action' ) ) return;

            $identity = self::delivery_identity( $kind, $assignment_id, $revision );
            $source_type = $identity['source_type'];
            $source_id = $identity['source_id'];
            $failed_channels = [];

            foreach ( self::CHANNELS_BY_KIND[ $kind ] as $channel ) {
                if ( self::attempts_exhausted( $source_type, $source_id, $recipient_id, $channel ) ) continue;

                if ( 'email' === $channel ) {
                    $user = function_exists( 'get_userdata' ) ? get_userdata( $recipient_id ) : null;
                    $email = self::valid_email_for( $recipient_id );
                    if ( ! is_object( $user ) || '' === $email ) continue;
                    $result = iarf_notification_deliver_once(
                        $source_type,
                        $source_id,
                        $recipient_id,
                        'email',
                        static function() use ( $kind, $snapshot, $recipient_id, $user, $email ) {
                            return self::in_locale( $recipient_id, static function() use ( $kind, $snapshot, $user, $email ) {
                                if ( ! function_exists( 'iarf_send_notification_email' ) ) return false;
                                $subject = self::subject_for( $kind, $snapshot );
                                $header_label = __( 'Translation work', 'iarf-network' );
                                return iarf_send_notification_email( [
                                    'stream' => 'operational_roster',
                                    'to' => $email,
                                    'target_user' => $user,
                                    'subject' => $subject,
                                    'display_title' => $subject,
                                    'header_label' => $header_label,
                                    'preheader' => self::sentence_for( $kind, (string) $snapshot['variant'], $snapshot ),
                                    'content' => self::mail_content( $kind, $snapshot, $user ),
                                    'link' => (string) $snapshot['link'],
                                    'button_text' => 'handed_in' === $kind
                                        ? __( 'Review the corrections', 'iarf-network' )
                                        : __( 'Open My work', 'iarf-network' ),
                                    'footer_text' => __( 'Notification settings', 'iarf-network' ),
                                    'footer_note' => __( 'You are receiving this because it concerns a piece of translation work. These messages cannot be switched off.', 'iarf-network' ),
                                    'show_author_header' => false,
                                    'context' => $header_label,
                                ] );
                            } );
                        }
                    );
                    if ( ! self::channel_is_terminal( $source_type, $source_id, $recipient_id, 'email', $result ) ) $failed_channels[] = 'email';
                    continue;
                }

                if ( function_exists( 'iarf_notification_channel_is_enabled' )
                    && ! iarf_notification_channel_is_enabled( $recipient_id, 'in_app', 0, 'transactional' ) ) {
                    continue;
                }
                $snapshot_without_note = $snapshot;
                unset( $snapshot_without_note['note'] );
                $result = iarf_notification_deliver_once(
                    $source_type,
                    $source_id,
                    $recipient_id,
                    'in_app',
                    static function() use ( $kind, $snapshot_without_note, $assignment_id, $revision, $recipient_id ) {
                        if ( ! function_exists( 'bp_notifications_add_notification' ) ) return false;
                        $date_notified = function_exists( 'bp_core_current_time' )
                            ? bp_core_current_time()
                            : gmdate( 'Y-m-d H:i:s' );
                        $notification_id = bp_notifications_add_notification( [
                            'user_id' => $recipient_id,
                            'item_id' => $assignment_id,
                            'secondary_item_id' => $revision,
                            'component_name' => 'members',
                            'component_action' => 'translation_work_' . $kind,
                            'date_notified' => $date_notified,
                            'is_new' => 1,
                        ] );
                        if ( ! $notification_id ) return false;
                        if ( function_exists( 'bp_notifications_update_meta' ) ) {
                            bp_notifications_update_meta( (int) $notification_id, 'iarf_translation_work', $snapshot_without_note );
                        }
                        return true;
                    }
                );
                if ( ! self::channel_is_terminal( $source_type, $source_id, $recipient_id, 'in_app', $result ) ) $failed_channels[] = 'in_app';
            }

            if ( [] === $failed_channels || $attempt >= 5 ) return;
            $retry = false;
            foreach ( $failed_channels as $channel ) {
                if ( ! self::attempts_exhausted( $source_type, $source_id, $recipient_id, $channel ) ) {
                    $retry = true;
                    break;
                }
            }
            if ( ! $retry ) return;
            $retry_job = $job;
            $retry_job['attempt'] = $attempt + 1;
            $retry_job['snapshot'] = $snapshot;
            $delay = $attempt * 15 * ( defined( 'MINUTE_IN_SECONDS' ) ? (int) MINUTE_IN_SECONDS : 60 );
            iarf_notification_schedule_action( 'iarf_translation_work_deliver', [ $retry_job ], $delay );
        } catch ( Throwable $error ) {
            self::log_error( 'deliver', $error );
        }
    }

    /**
     * The delivery ledger identity for one change: source type by notice
     * key, and the piece id with its revision packing below one million.
     *
     * @return array{source_type:string,source_id:int}
     */
    public static function delivery_identity( string $kind, int $assignment_id, int $revision ): array {
        return [
            'source_type' => 'translation_work_' . $kind,
            'source_id' => $assignment_id * 1000000 + max( 0, min( $revision, 999999 ) ),
        ];
    }

    /** @return list<string> Channels for one notice key. */
    public static function channels_for( string $kind ): array {
        return self::CHANNELS_BY_KIND[ $kind ] ?? [];
    }

    /**
     * The one link builder for every notice, through the
     * `iarf_translation_work_link` filter. Holders start at the language
     * view; editors go to the submitted queue of the piece's single
     * owner, or to that start view when the piece spans owners.
     */
    public static function link_for( string $kind, array $assignment ): string {
        $language = is_string( $assignment['language'] ?? null ) ? $assignment['language'] : '';
        $path = '/translations/';
        if ( '' !== $language ) {
            $path .= rawurlencode( $language ) . '/';
            if ( 'editor' === $kind ) {
                $owners = [];
                foreach ( (array) ( $assignment['items'] ?? [] ) as $item ) {
                    if ( is_array( $item ) && is_string( $item['owner'] ?? null ) && '' !== $item['owner'] ) $owners[ $item['owner'] ] = true;
                }
                if ( 1 === count( $owners ) ) {
                    $path .= rawurlencode( (string) array_key_first( $owners ) ) . '/?filter=submitted';
                }
            }
        }
        $link = function_exists( 'home_url' ) ? home_url( $path ) : $path;
        if ( function_exists( 'apply_filters' ) ) {
            /**
             * Filters the address that a translation work notification links to. Return a non-empty string; anything
             * else keeps the Network's own link.
             */
            $filtered = apply_filters( 'iarf_translation_work_link', $link, $kind, $assignment );
            if ( is_string( $filtered ) && '' !== $filtered ) $link = $filtered;
        }
        return $link;
    }

    /**
     * Editors for a handed-in piece: holders of the piece's language
     * whose unassigned editor entries cover every item. The actor and
     * the holder are always excluded. Returns no ids when the review
     * helper is not ready, leaving the caller to its administrator
     * fallback, and logs why.
     *
     * @param array<string,mixed> $assignment A validated piece shape.
     * @return list<int>
     */
    public static function editors_for( array $assignment, int $actor_id ): array {
        $language = is_string( $assignment['language'] ?? null ) ? $assignment['language'] : '';
        $assignee_id = self::assignee_id( $assignment );
        $ready = function_exists( 'iarf_translation_review_ready_v1' )
            && class_exists( 'IARF_Translation_Review_V1', false )
            && iarf_translation_review_ready_v1( 1, [ 'holders', 'grants', 'covers' ] );
        if ( ! $ready ) {
            $assignment_id = is_int( $assignment['id'] ?? null ) ? $assignment['id'] : 0;
            error_log( sprintf( 'iarf-network: translation work: editors unavailable because the review helper is not ready (assignment %d).', $assignment_id ) );
            return [];
        }

        try {
            $holders = IARF_Translation_Review_V1::holders( $language, 'editor' );
        } catch ( Throwable $error ) {
            self::log_error( 'editors_for', $error );
            return [];
        }
        $ids = [];
        foreach ( $holders as $holder ) {
            $user_id = (int) $holder['user_id'];
            if ( $user_id <= 0 || $user_id === $actor_id || $user_id === $assignee_id ) continue;
            $entries = $holder['entries'];
            $covers_all = true;
            foreach ( (array) ( $assignment['items'] ?? [] ) as $item ) {
                if ( ! is_array( $item ) ) {
                    $covers_all = false;
                    break;
                }
                $descriptor = [
                    'language' => $language,
                    'owner' => is_string( $item['owner'] ?? null ) ? $item['owner'] : '',
                    'kind' => is_string( $item['kind'] ?? null ) ? $item['kind'] : '',
                    'ref' => is_string( $item['ref'] ?? null ) ? $item['ref'] : '',
                    'within' => [],
                ];
                $covered = false;
                foreach ( $entries as $entry ) {
                    if ( array_key_exists( 'assignment', $entry ) && null !== $entry['assignment'] ) continue;
                    if ( IARF_Translation_Review_V1::covers( $entry, $descriptor ) ) {
                        $covered = true;
                        break;
                    }
                }
                if ( ! $covered ) {
                    $covers_all = false;
                    break;
                }
            }
            if ( $covers_all && self::recipient_is_usable( $user_id ) ) $ids[] = $user_id;
        }
        return array_values( array_unique( $ids ) );
    }

    /**
     * Run a callback under one member's locale, restoring it afterwards.
     *
     * The shared mail helper owns the language rule and the switch; this
     * method stays as the name translation work notices have always used.
     */
    public static function in_locale( int $user_id, callable $callback ) {
        return IARF_Mail_Locale::in_locale( $user_id, $callback );
    }

    /**
     * The one sentence every channel shares, built from data at read
     * time. A missing due date uses the sentence without a date.
     *
     * @param array<string,mixed> $snapshot
     */
    public static function sentence_for( string $kind, string $variant, array $snapshot ): string {
        $title = is_string( $snapshot['title'] ?? null ) ? $snapshot['title'] : '';
        $actor = self::snapshot_actor( $snapshot );
        $date = self::format_due_on( $snapshot['due_on'] ?? null );

        switch ( $kind ) {
            case 'taken':
                if ( '' !== $date ) {
                    /* translators: 1: title of the piece of work, 2: its due date. */
                    return sprintf( __( 'You took “%1$s”. It is due on %2$s.', 'iarf-network' ), $title, $date );
                }
                return sprintf( __( 'You took “%1$s”.', 'iarf-network' ), $title );
            case 'given':
                if ( '' !== $date ) {
                    /* translators: 1: the name of the person who gave the work, 2: title of the piece of work, 3: its due date. */
                    return sprintf( __( '%1$s gave you “%2$s” to review. It is due on %3$s.', 'iarf-network' ), $actor, $title, $date );
                }
                /* translators: 1: the name of the person who gave the work, 2: title of the piece of work. */
                return sprintf( __( '%1$s gave you “%2$s” to review.', 'iarf-network' ), $actor, $title );
            case 'due_three_days':
                if ( '' !== $date ) {
                    /* translators: 1: title of the piece of work, 2: its due date. */
                    return sprintf( __( '“%1$s” is due in three days, on %2$s.', 'iarf-network' ), $title, $date );
                }
                return sprintf( __( '“%1$s” is due in three days.', 'iarf-network' ), $title );
            case 'due_today':
                return sprintf( __( '“%s” is due today.', 'iarf-network' ), $title );
            case 'given_back':
                /* translators: 1: the name of the person who ended the work, 2: title of the piece of work. */
                return sprintf( __( '“%2$s” is no longer yours: %1$s ended it. What you saved is kept.', 'iarf-network' ), $actor, $title );
            case 'lapsed':
                return sprintf( __( '“%s” was a week past its due date with no activity, so it was given back. What you saved is kept.', 'iarf-network' ), $title );
            case 'closed':
                /* translators: 1: the name of the person who closed the work, 2: title of the piece of work. */
                return sprintf( __( '%1$s closed “%2$s”. Thank you for your work.', 'iarf-network' ), $actor, $title );
            case 'handed_in':
                /* translators: 1: the name of the person who handed in the work, 2: title of the piece of work. */
                return sprintf( __( '%1$s handed in corrections to “%2$s”.', 'iarf-network' ), $actor, $title );
            case 'accepted':
                /* translators: 1: the name of the person who reviewed the work, 2: title of the piece of work. */
                return sprintf( __( '%1$s has finished reviewing your corrections to “%2$s”. Thank you.', 'iarf-network' ), $actor, $title );
            case 'returned':
                if ( '' !== $date ) {
                    /* translators: 1: the name of the person who sent the work back, 2: title of the piece of work, 3: its new due date. */
                    return sprintf( __( '%1$s sent “%2$s” back to you. It is now due on %3$s.', 'iarf-network' ), $actor, $title, $date );
                }
                /* translators: 1: the name of the person who sent the work back, 2: title of the piece of work. */
                return sprintf( __( '%1$s sent “%2$s” back to you.', 'iarf-network' ), $actor, $title );
            default:
                return __( 'A piece of translation work has changed.', 'iarf-network' );
        }
    }

    /** @param array<string,mixed> $snapshot */
    public static function subject_for( string $kind, array $snapshot ): string {
        $title = is_string( $snapshot['title'] ?? null ) ? $snapshot['title'] : '';
        switch ( $kind ) {
            case 'given':
                return sprintf( __( 'Translation work: “%s” is yours', 'iarf-network' ), $title );
            case 'due_three_days':
                return __( 'Translation work: due in three days', 'iarf-network' );
            case 'due_today':
                return __( 'Translation work: due today', 'iarf-network' );
            case 'given_back':
            case 'lapsed':
                return __( 'Translation work: given back', 'iarf-network' );
            case 'closed':
                return __( 'Translation work: closed', 'iarf-network' );
            case 'handed_in':
                return __( 'Translation work: corrections to look at', 'iarf-network' );
            case 'accepted':
                return __( 'Translation work: reviewed', 'iarf-network' );
            case 'returned':
                return __( 'Translation work: sent back', 'iarf-network' );
            default:
                return '';
        }
    }

    /**
     * Format a due date with the reader locale's translated date format,
     * not the site option in every language. The noon UTC anchor keeps
     * the calendar date from shifting with a timezone.
     *
     * @param mixed $due_on A `Y-m-d` date or null.
     */
    public static function format_due_on( $due_on ): string {
        if ( ! is_string( $due_on ) || '' === $due_on ) return '';
        $timestamp = strtotime( $due_on . ' 12:00:00 UTC' );
        if ( false === $timestamp ) return '';
        $format = '';
        if ( function_exists( '_x' ) ) {
            /* translators: date format (php.net/manual/datetime.format.php) for a due date in a translation work notice. */
            $format = (string) _x( 'j F Y', 'due date in a translation work notice', 'iarf-network' );
        }
        if ( '' === $format && function_exists( 'get_option' ) ) $format = (string) get_option( 'date_format' );
        if ( '' === $format ) $format = 'Y-m-d';
        $timezone = new DateTimeZone( 'UTC' );
        if ( function_exists( 'wp_date' ) ) return (string) wp_date( $format, $timestamp, $timezone );
        return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone )->format( $format );
    }

    /**
     * Build in-app text and link from a notification's stored snapshot.
     * Missing or malformed meta falls back to a plain sentence and the
     * translations start view, never an error. Titles are data: every
     * consumer of this text escapes it, so it is not stripped here.
     *
     * @return array{text:string,link:string}
     */
    public static function format_snapshot( int $notification_id, string $action ): array {
        $fallback_link = function_exists( 'home_url' ) ? home_url( '/translations/' ) : '/translations/';
        $fallback = [
            'text' => __( 'A piece of translation work has changed.', 'iarf-network' ),
            'link' => $fallback_link,
        ];
        $kind = str_starts_with( $action, 'translation_work_' ) ? substr( $action, strlen( 'translation_work_' ) ) : '';
        if ( ! isset( self::CHANNELS_BY_KIND[ $kind ] ) || $notification_id <= 0 || ! function_exists( 'bp_notifications_get_meta' ) ) return $fallback;
        $meta = bp_notifications_get_meta( $notification_id, 'iarf_translation_work', true );
        if ( ! is_array( $meta ) || ! self::valid_snapshot( $meta ) ) return $fallback;
        $snapshot = self::normalise_snapshot( $meta );
        if ( '' === $snapshot['title'] ) return $fallback;
        $variant = (string) $snapshot['variant'];
        if ( '' === $variant ) $variant = $kind;
        $text = self::sentence_for( $kind, $variant, $snapshot );
        $link = (string) $snapshot['link'];
        if ( '' !== $link && function_exists( 'esc_url_raw' ) ) $link = esc_url_raw( $link );
        if ( '' === $link || ( ! str_starts_with( $link, 'http' ) && ! str_starts_with( $link, '/' ) ) || str_contains( $link, '<' ) ) {
            $link = '' !== $snapshot['language'] && function_exists( 'home_url' )
                ? home_url( '/translations/' . rawurlencode( (string) $snapshot['language'] ) . '/' )
                : $fallback_link;
        }
        return [ 'text' => $text, 'link' => $link ];
    }

    /** @param array<string,mixed> $assignment */
    private static function schedule_notice( string $kind, string $variant, string $audience, array $assignment, int $actor_id, string $note, array $recipient_ids ): void {
        $snapshot = [
            'title' => self::cap_text( (string) ( $assignment['title'] ?? '' ), 120 ),
            'language' => self::cap_text( (string) ( $assignment['language'] ?? '' ), 35 ),
            'due_on' => is_string( $assignment['due_on'] ?? null ) ? $assignment['due_on'] : null,
            'actor_name' => self::cap_text( self::actor_name_for( $actor_id, $assignment ), 200 ),
            'note' => self::cap_text( $note, 2000 ),
            'note_shortened' => false,
            'link' => self::link_for( $audience, $assignment ),
            'variant' => $variant,
        ];
        $assignment_id = (int) $assignment['id'];
        $revision = (int) $assignment['revision'];
        foreach ( array_values( array_unique( array_map( 'intval', $recipient_ids ) ) ) as $recipient_id ) {
            if ( $recipient_id <= 0 || ! self::recipient_is_usable( $recipient_id ) ) continue;
            $job = [
                'kind' => $kind,
                'assignment_id' => $assignment_id,
                'revision' => $revision,
                'recipient_id' => $recipient_id,
                'attempt' => 1,
                'snapshot' => $snapshot,
            ];
            $job = self::fit_job_to_queue( $job );
            if ( null === $job ) continue;
            if ( function_exists( 'iarf_notification_schedule_action' ) ) {
                iarf_notification_schedule_action( 'iarf_translation_work_deliver', [ $job ] );
            }
        }
    }

    /**
     * Trim the snapshot note until the queued job fits Action Scheduler's
     * 8000-character argument limit (kept to 7500 encoded bytes). The
     * scheduler JSON-escapes non-ASCII, so a long note in some scripts
     * would otherwise lose the whole notice for every recipient. The
     * longest fitting prefix is kept, with an ellipsis when trimmed.
     *
     * @param array<string,mixed> $job
     * @return array<string,mixed>|null
     */
    private static function fit_job_to_queue( array $job ): ?array {
        $encode = static function( array $candidate ): ?string {
            $json = function_exists( 'wp_json_encode' ) ? wp_json_encode( [ $candidate ] ) : json_encode( [ $candidate ] );
            return is_string( $json ) ? $json : null;
        };
        $encoded = $encode( $job );
        if ( null === $encoded ) return null;
        if ( strlen( $encoded ) <= 7500 ) return $job;
        $note = is_string( $job['snapshot']['note'] ?? null ) ? $job['snapshot']['note'] : '';
        $full_length = self::text_length( $note );
        $fits = static function( int $prefix_length ) use ( $job, $note, $full_length, $encode ): bool {
            $candidate = $job;
            $trimmed = self::prefix_text( $note, $prefix_length );
            $candidate['snapshot']['note'] = $prefix_length < $full_length ? $trimmed . '…' : $trimmed;
            $json = $encode( $candidate );
            return null !== $json && strlen( $json ) <= 7500;
        };
        $low = 0;
        $high = $full_length;
        while ( $low < $high ) {
            $mid = intdiv( $low + $high + 1, 2 );
            if ( $fits( $mid ) ) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }
        $job['snapshot']['note'] = $low < $full_length ? self::prefix_text( $note, $low ) . '…' : $note;
        $job['snapshot']['note_shortened'] = $low < $full_length;
        $encoded = $encode( $job );
        if ( null === $encoded || strlen( $encoded ) > 7500 ) {
            $job['snapshot']['note'] = '';
            $job['snapshot']['note_shortened'] = '' !== $note;
            $encoded = $encode( $job );
            if ( null === $encoded || strlen( $encoded ) > 7500 ) return null;
        }
        return $job;
    }

    private static function prefix_text( string $value, int $length ): string {
        if ( function_exists( 'mb_substr' ) ) return mb_substr( $value, 0, $length, 'UTF-8' );
        return substr( $value, 0, $length );
    }

    /** @param mixed $assignment */
    private static function valid_assignment( $assignment ): bool {
        if ( ! is_array( $assignment ) ) return false;
        if ( ! is_int( $assignment['id'] ?? null ) || $assignment['id'] < 1 ) return false;
        if ( ! is_int( $assignment['revision'] ?? null ) || $assignment['revision'] < 1 ) return false;
        if ( ! is_string( $assignment['language'] ?? null ) || '' === trim( $assignment['language'] ) || self::text_length( $assignment['language'] ) > 35 ) return false;
        if ( ! is_string( $assignment['title'] ?? null ) || '' === trim( $assignment['title'] ) || self::text_length( $assignment['title'] ) > 120 ) return false;
        if ( ! is_string( $assignment['state'] ?? null ) || ! in_array( $assignment['state'], self::ASSIGNMENT_STATES, true ) ) return false;
        if ( ! array_key_exists( 'assignee', $assignment ) ) return false;
        if ( null !== $assignment['assignee'] && ! self::valid_person( $assignment['assignee'] ) ) return false;
        if ( ! self::valid_person( $assignment['created_by'] ?? null ) ) return false;
        if ( ! is_bool( $assignment['publishes'] ?? null ) ) return false;
        if ( ! array_key_exists( 'due_on', $assignment ) ) return false;
        if ( null !== $assignment['due_on'] && ! self::valid_date( $assignment['due_on'] ) ) return false;
        foreach ( [ 'taken_at', 'last_activity_at', 'closed_at', 'created_at' ] as $field ) {
            if ( array_key_exists( $field, $assignment ) && null !== $assignment[ $field ] && ! is_string( $assignment[ $field ] ) ) return false;
        }
        if ( array_key_exists( 'external_ref', $assignment ) && null !== $assignment['external_ref'] && ! is_string( $assignment['external_ref'] ) ) return false;
        if ( array_key_exists( 'note', $assignment ) && ! is_string( $assignment['note'] ) ) return false;
        $items = $assignment['items'] ?? null;
        if ( ! is_array( $items ) || ! array_is_list( $items ) || [] === $items || count( $items ) > 200 ) return false;
        foreach ( $items as $item ) {
            if ( ! is_array( $item ) ) return false;
            foreach ( [ 'owner', 'kind', 'ref', 'label' ] as $field ) {
                if ( ! is_string( $item[ $field ] ?? null ) ) return false;
            }
            if ( array_key_exists( 'url', $item ) && ! is_string( $item['url'] ) ) return false;
            if ( '' === $item['owner'] || '' === $item['kind'] || '' === $item['ref'] ) return false;
        }
        return true;
    }

    /** @param mixed $person */
    private static function valid_person( $person ): bool {
        return is_array( $person )
            && is_int( $person['id'] ?? null )
            && $person['id'] >= 1
            && is_string( $person['name'] ?? null );
    }

    /** @param mixed $assignment */
    private static function assignee_id( $assignment ): int {
        $assignee = is_array( $assignment ) ? ( $assignment['assignee'] ?? null ) : null;
        return is_array( $assignee ) && is_int( $assignee['id'] ?? null ) ? $assignee['id'] : 0;
    }

    /** @param mixed $value */
    private static function valid_date( $value ): bool {
        if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value ) ) return false;
        $date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new DateTimeZone( 'UTC' ) );
        return false !== $date && $date->format( 'Y-m-d' ) === $value;
    }

    /** @param array<string,mixed> $assignment */
    private static function actor_name_for( int $actor_id, array $assignment ): string {
        if ( $actor_id <= 0 ) return '';
        foreach ( [ 'assignee', 'created_by' ] as $field ) {
            $person = $assignment[ $field ] ?? null;
            if ( is_array( $person ) && ( $person['id'] ?? null ) === $actor_id && is_string( $person['name'] ?? null ) && '' !== trim( $person['name'] ) ) {
                return trim( $person['name'] );
            }
        }
        if ( function_exists( 'get_userdata' ) ) {
            $user = get_userdata( $actor_id );
            if ( is_object( $user ) && is_string( $user->display_name ?? null ) && '' !== trim( $user->display_name ) ) return trim( $user->display_name );
        }
        if ( function_exists( 'bp_core_get_user_displayname' ) ) {
            $name = bp_core_get_user_displayname( $actor_id );
            if ( is_string( $name ) && '' !== trim( $name ) ) return trim( $name );
        }
        return '';
    }

    /** @return list<int> */
    private static function administrator_ids( int $actor_id, int $assignee_id ): array {
        if ( ! function_exists( 'get_users' ) ) return [];
        $ids = get_users( [ 'capability' => 'manage_options', 'fields' => 'ID', 'number' => 10 ] );
        $out = [];
        foreach ( array_slice( array_map( 'intval', $ids ), 0, 10 ) as $id ) {
            if ( $id > 0 && $id !== $actor_id && $id !== $assignee_id ) $out[] = $id;
        }
        return $out;
    }

    /**
     * Whether Site Platform's ledger still shows this recipient holding
     * the piece. No ledger, a malformed one, or a throwing or non-boolean
     * answer never blocks delivery.
     */
    private static function recipient_still_holds( int $assignment_id, int $user_id ): bool {
        if ( ! class_exists( 'IARF_Translation_Review_V1', false ) ) return true;
        try {
            $ledger = IARF_Translation_Review_V1::ledger();
        } catch ( Throwable $error ) {
            unset( $error );
            return true;
        }
        if ( null === $ledger || $ledger['version'] < 1 ) return true;
        try {
            $live = call_user_func( $ledger['live'], $assignment_id, $user_id );
        } catch ( Throwable $error ) {
            unset( $error );
            return true;
        }
        return is_bool( $live ) ? $live : true;
    }

    private static function recipient_is_usable( int $user_id ): bool {
        if ( $user_id <= 0 ) return false;
        if ( function_exists( 'iarf_notification_user_is_active' ) ) {
            if ( ! iarf_notification_user_is_active( $user_id ) ) return false;
        } elseif ( function_exists( 'get_userdata' ) ) {
            $user = get_userdata( $user_id );
            if ( ! is_object( $user ) ) return false;
            if ( isset( $user->user_status ) && (int) $user->user_status !== 0 ) return false;
            if ( isset( $user->spam ) && (int) $user->spam === 1 ) return false;
            if ( isset( $user->deleted ) && (int) $user->deleted === 1 ) return false;
        } else {
            return false;
        }
        if ( function_exists( 'iarf_user_is_approved' ) && ! iarf_user_is_approved( $user_id ) ) return false;
        return true;
    }

    private static function valid_email_for( int $user_id ): string {
        if ( ! function_exists( 'get_userdata' ) || ! function_exists( 'is_email' ) ) return '';
        $user = get_userdata( $user_id );
        if ( ! is_object( $user ) || ! is_string( $user->user_email ?? null ) ) return '';
        $email = trim( $user->user_email );
        if ( '' === $email ) return '';
        $validated = is_email( $email );
        return is_string( $validated ) && '' !== $validated ? $validated : '';
    }

    private static function attempts_exhausted( string $source_type, int $source_id, int $recipient_id, string $channel ): bool {
        return function_exists( 'iarf_notification_delivery_attempts_exhausted' )
            && iarf_notification_delivery_attempts_exhausted( $source_type, $source_id, $recipient_id, $channel, 5 );
    }

    /** @param mixed $result */
    private static function channel_is_terminal( string $source_type, int $source_id, int $recipient_id, string $channel, $result ): bool {
        if ( function_exists( 'iarf_notification_delivery_is_terminal' ) ) {
            return (bool) iarf_notification_delivery_is_terminal( $source_type, $source_id, $recipient_id, $channel );
        }
        return (bool) $result;
    }

    /** @param array<string,mixed> $snapshot */
    private static function mail_content( string $kind, array $snapshot, object $user ): string {
        $name = is_string( $user->display_name ?? null ) ? trim( $user->display_name ) : '';
        if ( '' === $name && is_string( $user->user_login ?? null ) ) $name = trim( $user->user_login );
        $content = '';
        if ( '' !== $name ) {
            $content .= '<p style="font-size: 16px; margin-bottom: 20px;">' . esc_html( sprintf( __( 'Hello %s,', 'iarf-network' ), $name ) ) . '</p>';
        }
        $content .= '<p>' . esc_html( self::sentence_for( $kind, (string) $snapshot['variant'], $snapshot ) ) . '</p>';
        $content .= '<div style="background-color:#F9FAFB; border-left: 4px solid ' . IARF_Email_Brand::accent_colour() . '; padding:15px; margin: 25px 0; color: #374151;">';
        $content .= '<strong>' . esc_html( __( 'Piece of work', 'iarf-network' ) ) . ':</strong> ' . esc_html( (string) $snapshot['title'] ) . '<br>';
        $date = self::format_due_on( $snapshot['due_on'] ?? null );
        if ( '' !== $date ) {
            $content .= '<strong>' . esc_html( __( 'Due', 'iarf-network' ) ) . ':</strong> ' . esc_html( $date ) . '<br>';
        }
        $content .= '</div>';
        $note = is_string( $snapshot['note'] ?? null ) ? trim( $snapshot['note'] ) : '';
        if ( '' !== $note ) {
            /* translators: %s: the name of the person whose note this is. */
            $label = sprintf( __( 'Note from %s', 'iarf-network' ), self::snapshot_actor( $snapshot ) );
            $content .= '<p><strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $note ) . '</p>';
        }
        if ( ! empty( $snapshot['note_shortened'] ) ) {
            $content .= '<p>' . esc_html( __( 'The note was shortened; read it in full in the workbench.', 'iarf-network' ) ) . '</p>';
        }
        return $content;
    }

    /** @param array<string,mixed> $snapshot */
    private static function snapshot_actor( array $snapshot ): string {
        $actor = is_string( $snapshot['actor_name'] ?? null ) ? trim( $snapshot['actor_name'] ) : '';
        return '' !== $actor ? $actor : __( 'Someone', 'iarf-network' );
    }

    /** @param mixed $snapshot */
    private static function valid_snapshot( $snapshot ): bool {
        if ( ! is_array( $snapshot ) ) return false;
        foreach ( [ 'title', 'language', 'actor_name', 'note', 'link', 'variant' ] as $field ) {
            if ( array_key_exists( $field, $snapshot ) && ! is_string( $snapshot[ $field ] ) ) return false;
        }
        if ( array_key_exists( 'due_on', $snapshot ) && null !== $snapshot['due_on'] && ! is_string( $snapshot['due_on'] ) ) return false;
        if ( array_key_exists( 'note_shortened', $snapshot ) && ! is_bool( $snapshot['note_shortened'] ) ) return false;
        return true;
    }

    /**
     * @param array<string,mixed> $snapshot
     * @return array{title:string,language:string,due_on:?string,actor_name:string,note:string,note_shortened:bool,link:string,variant:string}
     */
    private static function normalise_snapshot( array $snapshot ): array {
        return [
            'title' => self::cap_text( is_string( $snapshot['title'] ?? null ) ? $snapshot['title'] : '', 120 ),
            'language' => self::cap_text( is_string( $snapshot['language'] ?? null ) ? $snapshot['language'] : '', 35 ),
            'due_on' => is_string( $snapshot['due_on'] ?? null ) ? $snapshot['due_on'] : null,
            'actor_name' => self::cap_text( is_string( $snapshot['actor_name'] ?? null ) ? $snapshot['actor_name'] : '', 200 ),
            'note' => self::cap_text( is_string( $snapshot['note'] ?? null ) ? $snapshot['note'] : '', 2000 ),
            'note_shortened' => (bool) ( $snapshot['note_shortened'] ?? false ),
            'link' => is_string( $snapshot['link'] ?? null ) ? $snapshot['link'] : '',
            'variant' => is_string( $snapshot['variant'] ?? null ) ? $snapshot['variant'] : '',
        ];
    }

    private static function cap_text( string $value, int $max ): string {
        if ( self::text_length( $value ) <= $max ) return $value;
        return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : substr( $value, 0, $max );
    }

    private static function text_length( string $value ): int {
        if ( function_exists( 'mb_strlen' ) ) return mb_strlen( $value, 'UTF-8' );
        $count = preg_match_all( '/./us', $value );
        return false === $count ? PHP_INT_MAX : $count;
    }

    private static function log_error( string $where, Throwable $error ): void {
        error_log( sprintf( 'iarf-network: translation work notifications (%s) failed: %s', $where, $error->getMessage() ) );
    }
}
