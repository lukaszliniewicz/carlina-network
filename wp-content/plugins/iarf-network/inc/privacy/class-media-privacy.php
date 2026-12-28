<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-personal-data-support.php';
require_once dirname( __DIR__ ) . '/class-database-transaction-control.php';
require_once dirname( __DIR__ ) . '/profiles/class-profile-cover.php';

final class IARF_Media_Privacy {
    public static function export_media( int $user_id, string $email, int $page ): array {
        global $wpdb;
        unset( $email );
        $user = $user_id > 0 ? (object) [ 'ID' => $user_id ] : null;
        if ( ! $user ) return IARF_Personal_Data_Support::export_result( [], true );
        $page = max( 1, (int) $page );
        $offset = ( $page - 1 ) * IARF_Personal_Data_Support::PAGE_SIZE;
        $items = [];
        $done = true;

        $objects = $wpdb->prefix . 'iarf_media_objects';
        if ( IARF_Personal_Data_Support::table_exists( $objects ) ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, uuid, legacy_attachment_id, kind, original_name, mime_type, bytes, state, created_at, updated_at
                 FROM {$objects} WHERE owner_user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d",
                $user->ID,
                IARF_Personal_Data_Support::PAGE_SIZE,
                $offset
            ), ARRAY_A );
            // The copy holds the record of each file, not the file: each row says how to ask for it.
            $rows = is_array( $rows ) ? array_map( static function ( array $row ): array {
                $row['file'] = sprintf(
                    /* translators: %1$d: the number of a media object of this site, which the administrator can look up. */
                    __( 'The file itself is not part of this copy. To receive it, ask the administrator of this site for media object %1$d.', 'iarf-network' ),
                    (int) $row['id']
                );
                return $row;
            }, $rows ) : $rows;
            IARF_Personal_Data_Support::append_export_rows(
                $items,
                $done,
                $rows,
                'iarf-network-media',
                iarf_network_name() . ' media',
                'media-object-'
            );
        }

        $references = $wpdb->prefix . 'iarf_media_references';
        if ( IARF_Personal_Data_Support::table_exists( $references ) ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, object_id, reference_type, reference_id, reference_sub_id, role, visibility, group_id, created_at, updated_at
                 FROM {$references} WHERE owner_user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d",
                $user->ID,
                IARF_Personal_Data_Support::PAGE_SIZE,
                $offset
            ), ARRAY_A );
            IARF_Personal_Data_Support::append_export_rows(
                $items,
                $done,
                $rows,
                'iarf-network-media',
                iarf_network_name() . ' media references',
                'media-reference-'
            );
        }

        if ( 1 === $page ) {
            $photo = self::profile_photo_export_item( $user->ID );
            if ( null !== $photo ) $items[] = $photo;
            $cover_picture = IARF_Profile_Cover::picture_export_item( $user->ID );
            if ( null !== $cover_picture ) $items[] = $cover_picture;
        }

        return IARF_Personal_Data_Support::export_result( $items, $done );
    }

    /**
     * Erases the member's media. The files that nothing shows go first: the private uploads and the files sent in private
     * chats. A file that a post, a draft, another member or WordPress content shows stays, and loses the member's name.
     *
     * The step has a time budget (filter iarf_media_erasure_time_budget, 15 seconds). When the budget runs out it answers
     * done = false, and the next call resumes after the last file it decided. The member's remaining files are taken off
     * them only once every file is decided, and not after a failure, so a retry still finds them.
     */
    public static function erase_media( int $user_id, string $email, int $page, bool $account = false ): array {
        unset( $email, $page );
        if ( $user_id <= 0 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );

        $files = self::remove_unshown_member_files( $user_id, $account, microtime( true ) );
        if ( ! $files['done'] || $files['failed'] ) {
            return self::with_failure(
                IARF_Personal_Data_Support::erase_result( $files['removed'], $files['failed'], $files['messages'], $files['done'] ),
                $files['failed']
            );
        }

        $result = self::anonymise_owned_media( $user_id );
        return self::with_failure(
            IARF_Personal_Data_Support::erase_result(
                $files['removed'] || $result['items_removed'],
                $result['items_retained'],
                array_values( array_unique( array_merge( $files['messages'], $result['messages'] ) ) ),
                $result['done']
            ),
            ! empty( $result['failed'] )
        );
    }

    /**
     * Removes the member's files that nothing shows. It reads 500 rows at a time by id and remembers the last id it has
     * decided in a transient, so a call that runs out of time resumes after that id: no file is skipped or decided twice.
     * The remembered id is the state; the page number WordPress passes is not used.
     *
     * @return array{removed:bool,failed:bool,done:bool,messages:array<int,string>}
     */
    private static function remove_unshown_member_files( int $user_id, bool $account, float $started ): array {
        global $wpdb;
        $objects = $wpdb->prefix . 'iarf_media_objects';
        /**
         * Filters how many seconds one pass of a member's media erasure may spend removing files. The default is 15;
         * when the time runs out, the next pass resumes where this one stopped.
         */
        $budget  = max( 0.0, (float) apply_filters( 'iarf_media_erasure_time_budget', 15.0 ) );
        $key     = self::resume_key( $user_id, $account );
        $after   = (int) get_transient( $key );
        $removed = false;
        $failed  = false;
        $unread  = false;
        $read    = false;
        $set     = null;

        do {
            $ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT id FROM {$objects} WHERE owner_user_id = %d AND id > %d AND kind NOT IN ('user_avatar','user_avatar_master','profile_cover') ORDER BY id ASC LIMIT 500",
                $user_id,
                $after
            ) );
            if ( ! is_array( $ids ) || self::database_failed() ) {
                $failed = true;
                break;
            }
            if ( [] !== $ids && ! $read ) {
                $set  = self::files_named_in_texts( $user_id, $account );
                $read = true;
                if ( null === $set ) {
                    $failed = true;
                    $unread = true;
                    break;
                }
            }
            foreach ( $ids as $index => $id ) {
                $object_id = (int) $id;
                $after     = max( $after, $object_id );
                $object    = IARF_Media_Registry::get_object( $object_id );
                if ( is_array( $object ) && self::nothing_else_shows( $object_id, $object, $user_id, $account, $set ) ) {
                    if ( IARF_Media_Object_Removal::remove( $object_id ) ) {
                        $removed = true;
                    } else {
                        $failed = true;
                    }
                }
                $more = $index < count( $ids ) - 1 || 500 === count( $ids );
                if ( $more && microtime( true ) - $started >= $budget ) {
                    set_transient( $key, $after, DAY_IN_SECONDS );
                    return self::pass_result( $removed, $failed, false, $unread );
                }
            }
        } while ( 500 === count( $ids ) );

        delete_transient( $key );
        return self::pass_result( $removed, $failed, true, $unread );
    }

    /** @return array{removed:bool,failed:bool,done:bool,messages:array<int,string>} */
    private static function pass_result( bool $removed, bool $failed, bool $done, bool $unread ): array {
        $messages = [];
        if ( $removed ) $messages[] = __( 'Files sent in private chats and private uploads were removed where nothing else shows them.', 'iarf-network' );
        if ( $unread ) {
            $messages[] = __( 'The texts could not be read, so the private files that the texts may name were kept. Run the erasure again.', 'iarf-network' );
        } elseif ( $failed ) {
            $messages[] = __( 'Some private files could not be removed.', 'iarf-network' );
        }
        return [ 'removed' => $removed, 'failed' => $failed, 'done' => $done, 'messages' => $messages ];
    }

    private static function resume_key( int $user_id, bool $account ): string {
        return 'iarf_media_erasure_resume_' . $user_id . ( $account ? '_account' : '' );
    }

    /** @param array<string,mixed> $outcome */
    private static function with_failure( array $outcome, bool $failed ): array {
        $outcome['failed'] = $failed;
        return $outcome;
    }

    /**
     * Whether nothing shows the file. The member's chat messages are detached before this runs. The member's own library copies
     * (user_library, owned by the member) do not count: they go with the member. WordPress content and the texts keep it. In an
     * account deletion the member's own posts do not count either, because they go with the account.
     */
    private static function nothing_else_shows( int $object_id, array $object, int $user_id, bool $account, ?array $set ): bool {
        $references = IARF_Media_Registry::get_references( $object_id );
        if ( self::database_failed() || ! is_array( $references ) ) return false;
        foreach ( $references as $reference ) {
            if ( ! is_array( $reference ) ) return false;
            $type  = (string) ( $reference['reference_type'] ?? '' );
            $owner = (int) ( $reference['owner_user_id'] ?? 0 );
            // The member's own library items go with the member. In an account deletion so do the pictures of the member's own
            // posts, because BuddyPress deletes those posts with the account. In an ordinary erasure the posts stay with their pictures.
            $own_library = 'user_library' === $type && $owner === $user_id;
            $own_post    = $account && 'activity' === $type && $owner === $user_id;
            if ( ! $own_library && ! $own_post ) return false;
        }
        $attachment_id = (int) ( $object['legacy_attachment_id'] ?? 0 );
        if ( $attachment_id > 0 && self::used_in_wordpress_content( $attachment_id, $account ? $user_id : 0, $set ) ) return false;
        return ! self::named_in_texts( $object, $set );
    }

    /** The markers a text must hold before the erasure reads it: a file that a text names contains one of them. */
    private const TEXT_MARKERS = [ '/assets/', 'iarf/v1/media/', 'wp-image-', 'uploads', 'iarf-media' ];

    /**
     * Whether the texts still show the file, by the set files_named_in_texts() read. A file is named by its uuid after /assets/,
     * by its attachment number after iarf/v1/media/ or wp-image-, or by its upload path. A null set means the texts could not be
     * read, so the file stays.
     */
    public static function named_in_texts( array $object, ?array $set ): bool {
        global $wpdb;
        if ( null === $set ) return true;
        $uuid = strtolower( trim( (string) ( $object['uuid'] ?? '' ) ) );
        if ( '' !== $uuid && isset( $set['uuid'][ $uuid ] ) ) return true;
        $legacy = (int) ( $object['legacy_attachment_id'] ?? 0 );
        if ( $legacy > 0 ) {
            if ( isset( $set['legacy'][ $legacy ] ) || isset( $set['attachment'][ $legacy ] ) ) return true;
            $file = $wpdb->get_var( $wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",
                $legacy,
                '_wp_attached_file'
            ) );
            if ( self::database_failed() ) return true;
            if ( is_string( $file ) && isset( $set['path'][ self::path_key( $file ) ] ) ) return true;
        }
        $stored = self::stored_upload_path( (string) ( $object['storage_key'] ?? '' ) );
        return '' !== $stored && isset( $set['path'][ self::path_key( $stored ) ] );
    }

    /**
     * What the texts name, read once for an erasure step. Every text is read by its primary key, 500 rows at a time, and only the
     * rows that hold a text marker are read. Upload paths are decoded from percent-encoding, and JSON slashes are unescaped. In an
     * account deletion the member's own posts and activity are left out, because they go with the account. Null when a text
     * cannot be read.
     *
     * @return array{uuid:array<string,true>,legacy:array<int,true>,attachment:array<int,true>,path:array<string,true>}|null
     */
    public static function files_named_in_texts( int $user_id = 0, bool $account = false ): ?array {
        global $wpdb;
        $set = [ 'uuid' => [], 'legacy' => [], 'attachment' => [], 'path' => [] ];
        foreach ( self::all_text_sources() as [ $table, $keys, $column, $author ] ) {
            try {
                if ( ! IARF_Personal_Data_Support::table_exists( $table ) ) continue;
            } catch ( Throwable $error ) {
                return null;
            }
            $names  = array_keys( $keys );
            $format = array_values( $keys );
            $list   = implode( ', ', $names );
            $cursor = [];
            do {
                $args  = [];
                $where = [];
                if ( [] !== $cursor ) {
                    $where[] = '(' . $list . ') > (' . implode( ', ', $format ) . ')';
                    $args    = array_merge( $args, $cursor );
                }
                $markers = [];
                foreach ( self::TEXT_MARKERS as $marker ) {
                    $markers[] = $column . ' LIKE BINARY %s';
                    $args[]    = '%' . $wpdb->esc_like( $marker ) . '%';
                }
                $where[] = '(' . implode( ' OR ', $markers ) . ')';
                if ( $account && $user_id > 0 && null !== $author ) {
                    $where[] = $author . ' <> %d';
                    $args[]  = $user_id;
                }
                $rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT {$list}, {$column} FROM {$table} WHERE " . implode( ' AND ', $where ) . " ORDER BY {$list} LIMIT 500",
                    ...$args
                ), ARRAY_A );
                if ( ! is_array( $rows ) || self::database_failed() ) return null;
                foreach ( $rows as $row ) {
                    self::collect_names( (string) ( $row[ $column ] ?? '' ), $set );
                }
                $cursor = [];
                if ( [] !== $rows ) {
                    $last = $rows[ count( $rows ) - 1 ];
                    foreach ( $names as $position => $name ) {
                        $cursor[] = '%d' === $format[ $position ] ? (int) $last[ $name ] : (string) $last[ $name ];
                    }
                }
            } while ( 500 === count( $rows ) );
        }
        return $set;
    }

    /** Adds what one text names to the set: uuids after /assets/, attachment numbers, and upload paths in their stored form. */
    private static function collect_names( string $text, array &$set ): void {
        if ( '' === $text ) return;
        $text = str_replace( '\/', '/', $text );
        if ( preg_match_all( '#/assets/([A-Za-z0-9-]+)#', $text, $found ) ) {
            foreach ( $found[1] as $uuid ) $set['uuid'][ strtolower( $uuid ) ] = true;
        }
        if ( preg_match_all( '#iarf/v1/media/(\d+)#', $text, $found ) ) {
            foreach ( $found[1] as $number ) $set['legacy'][ (int) $number ] = true;
        }
        if ( preg_match_all( '#wp-image-(\d+)#', $text, $found ) ) {
            foreach ( $found[1] as $number ) $set['attachment'][ (int) $number ] = true;
        }
        $paths = [];
        if ( preg_match_all( '#uploads/([^"\'\s<>)?\#\\\\]+)#', $text, $found ) ) $paths = $found[1];
        if ( preg_match_all( '#(?<![A-Za-z0-9_/])(iarf-media/[^"\'\s<>)?\#\\\\]+)#', $text, $found ) ) $paths = array_merge( $paths, $found[1] );
        foreach ( $paths as $path ) {
            $key = self::path_key( rawurldecode( $path ) );
            if ( '' !== $key ) $set['path'][ $key ] = true;
        }
    }

    /**
     * The form an upload path takes in the texts and in the file records: without its extension, without a trailing size
     * (-300x200) and without -scaled. A path from a text is decoded before it takes this form.
     */
    private static function path_key( string $path ): string {
        $path = str_replace( '\\', '/', ltrim( trim( $path ), '/' ) );
        $path = (string) preg_replace( '/\.[^.\/]+$/', '', $path );
        do {
            $before = $path;
            $path   = (string) preg_replace( '/-\d+x\d+$/', '', $path );
            $path   = (string) preg_replace( '/-scaled$/', '', $path );
        } while ( $path !== $before );
        return $path;
    }

    /** The stored path under the iarf-media folder, as a text writes it; empty when the file is not stored there. */
    private static function stored_upload_path( string $storage_key ): string {
        $key = str_replace( '\\', '/', ltrim( trim( $storage_key ), '/' ) );
        $at  = strpos( $key, 'iarf-media/' );
        return false === $at ? '' : substr( $key, $at );
    }

    /**
     * The texts where a file can be named: [ table, primary key (column => placeholder), text column, author column or null ].
     * The author column lets an account deletion leave out the member's own rows, which go with the account.
     */
    private static function text_sources(): array {
        global $wpdb;
        $p = $wpdb->prefix;
        return [
            [ $p . 'bp_activity', [ 'id' => '%d' ], 'content', 'user_id' ],
            [ $p . 'bp_activity', [ 'id' => '%d' ], 'action', 'user_id' ],
            [ $wpdb->posts, [ 'ID' => '%d' ], 'post_content', 'post_author' ],
            [ $wpdb->comments, [ 'comment_ID' => '%d' ], 'comment_content', null ],
            [ $p . 'bp_groups', [ 'id' => '%d' ], 'description', null ],
            [ $p . 'iarf_group_meetings', [ 'id' => '%d' ], 'description', null ],
            [ $p . 'iarf_personal_meetings', [ 'id' => '%d' ], 'description', null ],
            [ $p . 'iarf_lms_localizations', [ 'id' => '%d' ], 'title', null ],
            [ $p . 'iarf_lms_localizations', [ 'id' => '%d' ], 'description', null ],
            [ $p . 'iarf_lms_pages', [ 'id' => '%d' ], 'title', null ],
            [ $p . 'iarf_lms_pages', [ 'id' => '%d' ], 'body', null ],
            [ $p . 'iarf_lms_page_translations', [ 'page_id' => '%d', 'language_code' => '%s' ], 'title', null ],
            [ $p . 'iarf_lms_page_translations', [ 'page_id' => '%d', 'language_code' => '%s' ], 'body', null ],
            [ $p . 'iarf_lms_section_translations', [ 'section_id' => '%d', 'language_code' => '%s' ], 'title', null ],
            [ $p . 'iarf_lms_section_translations', [ 'section_id' => '%d', 'language_code' => '%s' ], 'description', null ],
            [ $p . 'iarf_lms_course_revisions', [ 'id' => '%d' ], 'payload', null ],
            [ $p . 'iarf_chat_messages', [ 'id' => '%d' ], 'content', null ],
            [ $p . 'bp_messages_messages', [ 'id' => '%d' ], 'message', null ],
        ];
    }

    /** The text sources, with the Calendar event texts when the Events module is loaded, as it is in the plugin. */
    private static function all_text_sources(): array {
        return class_exists( 'IARF_Events_Repository' )
            ? array_merge( self::text_sources(), IARF_Events_Repository::media_text_sources() )
            : self::text_sources();
    }

    /**
     * An attachment that stays (a post still shows it) keeps its file, not the member's file name: the title, the slug
     * and the guid take the attachment number instead.
     */
    public static function rename_kept_attachments( array $attachment_ids ): void {
        global $wpdb;
        foreach ( $attachment_ids as $attachment_id ) {
            $renamed = $wpdb->update(
                $wpdb->posts,
                [
                    'post_title' => sprintf( /* translators: %d: attachment number. */ __( 'Attachment %d', 'iarf-network' ), (int) $attachment_id ),
                    'post_name'  => 'attachment-' . (int) $attachment_id,
                    'guid'       => home_url( '/?attachment_id=' . (int) $attachment_id ),
                ],
                [ 'ID' => (int) $attachment_id, 'post_type' => 'attachment' ]
            );
            if ( false === $renamed ) throw new RuntimeException( 'Attachment names could not be replaced.' );
        }
    }

    /** Whether any of the member's media is left for the erasure to take off them. Unknown counts count as left. */
    private static function media_left( int $user_id ): bool {
        global $wpdb;
        $objects    = $wpdb->prefix . 'iarf_media_objects';
        $references = $wpdb->prefix . 'iarf_media_references';
        $checks     = [
            $wpdb->prepare( "SELECT COUNT(*) FROM {$objects} WHERE owner_user_id = %d AND kind NOT IN ('user_avatar','user_avatar_master','profile_cover')", $user_id ),
            $wpdb->prepare( "SELECT COUNT(*) FROM {$references} WHERE owner_user_id = %d", $user_id ),
            $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_author = %d", 'attachment', $user_id ),
        ];
        foreach ( $checks as $check ) {
            $count = $wpdb->get_var( $check );
            if ( self::database_failed() || null === $count ) return true;
            if ( (int) $count > 0 ) return true;
        }
        return false;
    }

    /** The owner of the member's remaining files is taken off them; the rest of the erasure keeps them. */
    private static function anonymise_owned_media( int $user_id ): array {
        global $wpdb;
        $user = (object) [ 'ID' => $user_id ];

        [ $photo_removed, $photo_failed ] = self::erase_profile_photo( $user->ID );
        [ $cover_removed, $cover_failed ] = IARF_Profile_Cover::erase_picture( $user->ID );

        // Nothing of the member's media is left: a later call changes nothing and opens no transaction.
        if ( ! self::media_left( $user->ID ) ) {
            $photo_messages = [];
            if ( $photo_failed ) $photo_messages[] = __( 'The profile photo could not be erased.', 'iarf-network' );
            if ( $cover_failed ) $photo_messages[] = __( 'The cover picture could not be erased.', 'iarf-network' );
            return self::with_failure( IARF_Personal_Data_Support::erase_result( $photo_removed || $cover_removed, $photo_failed || $cover_failed, $photo_messages, true ), $photo_failed || $cover_failed );
        }

        $removed = false;
        $failed = false;
        $transaction_active = false;
        $attachment_author_changed = false;
        $object_ids = [];
        $attachment_ids = [];
        $objects = $wpdb->prefix . 'iarf_media_objects';
        $references = $wpdb->prefix . 'iarf_media_references';
        $transaction_control = new IARF_Database_Transaction_Control( $wpdb );

        try {
            if ( false !== $transaction_control->transaction_state() ) {
                throw new RuntimeException( 'Media anonymization requires an idle database connection.' );
            }

            // Once the connection is proven idle, any transaction started here
            // belongs to this operation and can be safely rolled back on error.
            $transaction_active = true;
            [ $start_succeeded, $start_state ] = $transaction_control->run_control_and_observe( 'START TRANSACTION' );
            if ( ! $start_succeeded || true !== $start_state ) {
                if ( false === $start_state ) $transaction_active = false;
                throw new RuntimeException( 'Media anonymization transaction could not start.' );
            }

            $objects_exist = IARF_Personal_Data_Support::table_exists( $objects );
            if ( ! empty( $wpdb->last_error ) ) {
                throw new RuntimeException( 'Media object table lookup failed.' );
            }
            $references_exist = IARF_Personal_Data_Support::table_exists( $references );
            if ( ! empty( $wpdb->last_error ) ) {
                throw new RuntimeException( 'Media reference table lookup failed.' );
            }

            if ( $objects_exist ) {
                $object_sql = $references_exist
                    ? "SELECT DISTINCT media.id
                       FROM {$objects} AS media
                       LEFT JOIN {$references} AS media_reference ON media_reference.object_id = media.id
                       WHERE media.owner_user_id = %d OR media_reference.owner_user_id = %d"
                    : "SELECT id FROM {$objects} WHERE owner_user_id = %d";
                $object_args = $references_exist ? [ $user->ID, $user->ID ] : [ $user->ID ];
                $object_rows = $wpdb->get_results( $wpdb->prepare( $object_sql, ...$object_args ), ARRAY_A );
                if ( ! is_array( $object_rows ) || ! empty( $wpdb->last_error ) ) {
                    throw new RuntimeException( 'Affected media objects could not be read.' );
                }
                foreach ( $object_rows as $row ) {
                    if ( ! is_array( $row ) || ! array_key_exists( 'id', $row ) || (int) $row['id'] <= 0 ) {
                        throw new RuntimeException( 'Affected media object identifiers could not be read.' );
                    }
                    $object_ids[] = (int) $row['id'];
                }
                $object_ids = array_values( array_unique( $object_ids ) );
            }

            $attachment_rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_author = %d",
                'attachment',
                $user->ID
            ), ARRAY_A );
            if ( ! is_array( $attachment_rows ) || ! empty( $wpdb->last_error ) ) {
                throw new RuntimeException( 'Affected attachment identifiers could not be read.' );
            }
            foreach ( $attachment_rows as $row ) {
                if ( ! is_array( $row ) || ! array_key_exists( 'ID', $row ) || (int) $row['ID'] <= 0 ) {
                    throw new RuntimeException( 'Affected attachment identifiers could not be read.' );
                }
                $attachment_ids[] = (int) $row['ID'];
            }

            // Photos and covers are deleted, never kept without an owner: one left over from a failed
            // deletion must still be found next time.
            if ( $objects_exist ) {
                $count = $wpdb->query( $wpdb->prepare(
                    "UPDATE {$objects}
                     SET owner_user_id = 0, original_name = %s, metadata = NULL, updated_at = %s
                     WHERE owner_user_id = %d AND kind NOT IN ('user_avatar', 'user_avatar_master', 'profile_cover')",
                    'redacted',
                    gmdate( 'Y-m-d H:i:s' ),
                    $user->ID
                ) );
                if ( false === $count ) {
                    throw new RuntimeException( 'Media object anonymization failed.' );
                }
                $removed = (int) $count > 0;
            }
            if ( $references_exist ) {
                $count = $wpdb->update( $references, [ 'owner_user_id' => 0, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'owner_user_id' => $user->ID ] );
                if ( false === $count ) {
                    throw new RuntimeException( 'Media reference anonymization failed.' );
                }
                $removed = (int) $count > 0 || $removed;
            }

            $count = $wpdb->update(
                $wpdb->posts,
                [ 'post_author' => 0 ],
                [ 'post_type' => 'attachment', 'post_author' => $user->ID ]
            );
            if ( false === $count ) {
                throw new RuntimeException( 'Attachment author anonymization failed.' );
            }
            $attachment_author_changed = (int) $count > 0;
            $removed = $attachment_author_changed || $removed;

            self::rename_kept_attachments( $attachment_ids );

            foreach ( $object_ids as $object_id ) {
                if ( IARF_Media_Registry::bump_policy_generation( $object_id ) <= 0 ) {
                    throw new RuntimeException( 'Media policy generation update failed.' );
                }
                IARF_Media_Registry::release_request_cache_for_object( $object_id );
            }

            [ $commit_succeeded, $commit_state ] = $transaction_control->run_control_and_observe( 'COMMIT AND NO CHAIN NO RELEASE' );
            if ( ! $commit_succeeded || false !== $commit_state ) {
                if ( false === $commit_state ) $transaction_active = false;
                throw new RuntimeException( 'Media anonymization transaction could not commit.' );
            }
            $transaction_active = false;
        } catch ( Throwable $error ) {
            unset( $error );
            $failed = true;
            if ( $transaction_active ) {
                try {
                    [ $rollback_succeeded, $rollback_state ] = $transaction_control->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
                    if ( $rollback_succeeded && false === $rollback_state ) $transaction_active = false;
                } catch ( Throwable $rollback_error ) {
                    unset( $rollback_error );
                }
            }
        } finally {
            foreach ( $object_ids as $object_id ) {
                IARF_Media_Registry::release_request_cache_for_object( $object_id );
            }
        }

        if ( $failed ) {
            $messages = [ 'Media anonymization could not be completed. Please retry.' ];
            if ( $photo_failed ) $messages[] = __( 'The profile photo could not be erased.', 'iarf-network' );
            if ( $cover_failed ) $messages[] = __( 'The cover picture could not be erased.', 'iarf-network' );
            return self::with_failure( IARF_Personal_Data_Support::erase_result( $photo_removed || $cover_removed, true, $messages, true ), true );
        }

        if ( $attachment_author_changed && function_exists( 'clean_post_cache' ) ) {
            foreach ( $attachment_ids as $attachment_id ) {
                clean_post_cache( $attachment_id );
            }
        }

        $messages = [];
        if ( $removed ) $messages[] = 'Referenced media files were retained to avoid breaking shared conversations, meetings, and learning content; owner attribution and file metadata were anonymized.';
        if ( $photo_failed ) $messages[] = __( 'The profile photo could not be erased.', 'iarf-network' );
        if ( $cover_failed ) $messages[] = __( 'The cover picture could not be erased.', 'iarf-network' );

        return self::with_failure( IARF_Personal_Data_Support::erase_result(
            $removed || $photo_removed || $cover_removed,
            $removed || $photo_failed || $cover_failed,
            $messages,
            true
        ), $photo_failed || $cover_failed );
    }

    /**
     * Keep the files of a member being deleted when other content still shows
     * them, and take the member's name off those files. A file that nothing
     * else shows is left for WordPress to delete with its author. A file whose
     * uses cannot be checked is kept.
     *
     * A kept file loses its author last, so a run that stops part way leaves
     * that file still marked, and a retry completes it.
     *
     * @return bool False when the files could not be checked or changed.
     */
    public static function retain_referenced_media_for_deletion( $user_id ): bool {
        global $wpdb;
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) return false;

        $wpdb->last_error = '';
        $attachment_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_author = %d ORDER BY ID ASC",
            'attachment',
            $user_id
        ) );
        if ( ! is_array( $attachment_ids ) || self::database_failed() ) return false;
        if ( [] === $attachment_ids ) return true;

        $set = self::files_named_in_texts( $user_id, true );
        foreach ( $attachment_ids as $attachment_id ) {
            $attachment_id = (int) $attachment_id;
            $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
            if ( self::database_failed() ) return false;
            if ( ! self::is_used_by_others( $attachment_id, $object, $user_id, $set ) ) continue;

            $object_id = is_array( $object ) ? (int) ( $object['id'] ?? 0 ) : 0;
            if ( ! self::remove_member_from_file( $attachment_id, $object_id, $user_id ) ) return false;
        }
        return true;
    }

    /**
     * Whether anything besides the member's own profile, library and posts
     * shows the file. A file with no registry record counts as used,
     * because its uses cannot be listed. So does a file whose check fails.
     */
    private static function is_used_by_others( int $attachment_id, $object, int $user_id, ?array $set ): bool {
        $object_id = is_array( $object ) ? (int) ( $object['id'] ?? 0 ) : 0;
        if ( $object_id <= 0 ) return true;

        $references = IARF_Media_Registry::get_references( $object_id );
        if ( self::database_failed() || ! is_array( $references ) ) return true;
        foreach ( $references as $reference ) {
            if ( ! is_array( $reference ) || ! self::is_member_own_reference( $reference, $user_id ) ) return true;
        }

        return self::used_in_wordpress_content( $attachment_id, $user_id, $set );
    }

    /**
     * The member's own profile cover, private library, upload waiting to be posted, and own posts.
     * BuddyPress deletes the member's posts and replies with the account, so nothing shows their files
     * afterwards.
     */
    private static function is_member_own_reference( array $reference, int $user_id ): bool {
        $type = (string) ( $reference['reference_type'] ?? '' );
        $reference_id = (int) ( $reference['reference_id'] ?? 0 );
        if ( 'activity' === $type ) return self::activity_goes_with_member( $reference_id, $user_id );
        if ( 'activity_pending' === $type ) return (int) ( $reference['owner_user_id'] ?? 0 ) === $user_id;
        if ( $reference_id !== $user_id ) return false;
        if ( 'profile_cover' === $type ) return true;
        return 'user_library' === $type && 'user_private' === (string) ( $reference['visibility'] ?? '' );
    }

    /** Whether the post is the member's own, or is gone already. A post that cannot be read is somebody else's. */
    private static function activity_goes_with_member( int $activity_id, int $user_id ): bool {
        global $wpdb;
        $table = function_exists( 'buddypress' ) ? (string) ( buddypress()->activity->table_name ?? '' ) : '';
        if ( '' === $table ) return false;
        $author = $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$table} WHERE id = %d", $activity_id ) );
        if ( self::database_failed() ) return false;
        return null === $author || (int) $author === $user_id;
    }

    /**
     * Uses the media registry does not record: the post an attachment belongs to, a featured image, and the texts that embed
     * the file, from the set files_named_in_texts() read (the attachment number and the upload path, resized copies included).
     * Posts by the member are left out, because WordPress deletes them with the member. Database errors and an unreadable text
     * count as use.
     */
    private static function used_in_wordpress_content( int $attachment_id, int $user_id, ?array $set ): bool {
        global $wpdb;

        $parent = $wpdb->get_var( $wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} a INNER JOIN {$wpdb->posts} p ON p.ID = a.post_parent
             WHERE a.ID = %d AND p.post_author <> %d LIMIT 1",
            $attachment_id,
            $user_id
        ) );
        if ( self::database_failed() || null !== $parent ) return true;

        $thumbnail = $wpdb->get_var( $wpdb->prepare(
            "SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_author <> %d LIMIT 1",
            '_thumbnail_id',
            (string) $attachment_id,
            $user_id
        ) );
        if ( self::database_failed() || null !== $thumbnail ) return true;

        $file = $wpdb->get_var( $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",
            $attachment_id,
            '_wp_attached_file'
        ) );
        if ( self::database_failed() ) return true;

        if ( null === $set ) return true;
        if ( isset( $set['attachment'][ $attachment_id ] ) ) return true;
        return is_string( $file ) && isset( $set['path'][ self::path_key( $file ) ] );
    }

    /**
     * Take the member off a file that stays. The steps match the erasure
     * (owner, name, metadata, reference owners and access generation). The
     * author is cleared last, so a retry still finds an unfinished file.
     */
    private static function remove_member_from_file( int $attachment_id, int $object_id, int $user_id ): bool {
        global $wpdb;
        if ( $object_id > 0 ) {
            $object = IARF_Media_Registry::update_object( $object_id, [
                'owner_user_id' => 0,
                'original_name' => 'redacted',
                'metadata'      => [],
            ] );
            if ( ! is_array( $object ) || self::database_failed() ) return false;

            $references = $wpdb->update(
                $wpdb->prefix . 'iarf_media_references',
                [ 'owner_user_id' => 0, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ],
                [ 'object_id' => $object_id, 'owner_user_id' => $user_id ]
            );
            if ( false === $references ) return false;
            if ( IARF_Media_Registry::bump_policy_generation( $object_id ) <= 0 ) return false;
            IARF_Media_Registry::release_request_cache_for_object( $object_id );
        }

        return false !== $wpdb->update(
            $wpdb->posts,
            [ 'post_author' => 0 ],
            [ 'ID' => $attachment_id, 'post_author' => $user_id ]
        );
    }

    private static function database_failed(): bool {
        global $wpdb;
        return '' !== trim( (string) ( $wpdb->last_error ?? '' ) );
    }

    /**
     * Runs on WordPress' delete_user action, which fires before WordPress
     * deletes the member's posts and attachments, so every deletion path keeps
     * shared files. Throwing is the only way to stop WordPress from deleting.
     */
    public static function retain_media_before_user_deletion( $user_id ): void {
        if ( ! self::retain_referenced_media_for_deletion( $user_id ) ) {
            throw new RuntimeException( 'Media used by other content could not be kept, so the member was not deleted.' );
        }
    }

    public static function register_hooks(): void {
        add_action( 'delete_user', [ self::class, 'retain_media_before_user_deletion' ], 1, 1 );
    }

    private static function profile_photo_export_item( $user_id ) {
        if ( ! self::has_profile_photo( $user_id ) || ! function_exists( 'bp_core_fetch_avatar' ) ) return null;
        $url = (string) bp_core_fetch_avatar( [
            'item_id' => (int) $user_id,
            'object'  => 'user',
            'type'    => 'full',
            'html'    => false,
        ] );
        if ( '' === $url ) return null;
        return IARF_Personal_Data_Support::item(
            'iarf-network-media',
            iarf_network_name() . ' media',
            'profile-photo-' . (int) $user_id,
            [ IARF_Personal_Data_Support::datum( __( 'Profile photo', 'iarf-network' ), $url ) ]
        );
    }

    /** @return array{0:bool,1:bool} Removed, failed. */
    private static function erase_profile_photo( $user_id ) {
        $earlier = self::earlier_photos( $user_id );
        $had_any = [] !== $earlier || self::has_profile_photo( $user_id );
        foreach ( $earlier as $file ) wp_delete_file( $file );
        if ( self::has_profile_photo( $user_id ) && function_exists( 'bp_core_delete_existing_avatar' ) ) {
            bp_core_delete_existing_avatar( [ 'item_id' => (int) $user_id, 'object' => 'user' ] );
        }
        [ $copies_removed, $copies_failed ] = IARF_User_Avatar_Media_Service::erase_copies( (int) $user_id );
        $left = self::has_profile_photo( $user_id ) || [] !== self::earlier_photos( $user_id );
        return [ $copies_removed || ( $had_any && ! $left ), $copies_failed || $left ];
    }

    /** BuddyPress keeps the photos a member replaced, so that they can go back to one. */
    private static function earlier_photos( $user_id ): array {
        if ( ! function_exists( 'bp_core_avatar_upload_path' ) ) return [];
        return array_filter( (array) glob( self::photo_directory( $user_id ) . '/history/*' ), 'is_file' );
    }

    private static function photo_directory( $user_id ): string {
        return rtrim( (string) bp_core_avatar_upload_path(), '/\\' ) . '/avatars/' . (int) $user_id;
    }

    private static function has_profile_photo( $user_id ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) return false;
        if ( function_exists( 'bp_get_user_has_avatar' ) && bp_get_user_has_avatar( $user_id ) ) return true;
        if ( ! function_exists( 'bp_core_avatar_upload_path' ) ) return false;
        foreach ( (array) glob( self::photo_directory( $user_id ) . '/*' ) as $file ) {
            if ( is_file( $file ) ) return true;
        }
        return false;
    }
}
