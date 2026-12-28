<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-personal-data-support.php';

/**
 * Adapters from the areas the register reads through their own classes to the register's export and erase answers.
 * A failed erasure sets 'failed', which stops the group and, for a deleted account, the deletion.
 */
final class IARF_Privacy_Adapters {
    /** IARF_Registration_Privacy::export() answers [ 'signups' => rows, 'registration_attempts' => rows ]. */
    public static function registration_export( int $user_id, string $email, int $page ): array {
        if ( $page > 1 || ( $user_id <= 0 && '' === $email ) || ! class_exists( 'IARF_Registration_Privacy' ) ) {
            return IARF_Personal_Data_Support::export_result( [], true );
        }
        $answer = ( new IARF_Registration_Privacy() )->export( $user_id, $email );
        $items  = [];
        $done   = true;
        IARF_Personal_Data_Support::append_export_rows(
            $items,
            $done,
            (array) ( $answer['signups'] ?? [] ),
            'iarf-network-registration',
            iarf_network_name() . ' registration',
            'registration-signup-',
            ''
        );
        return IARF_Personal_Data_Support::export_result( $items, $done );
    }

    /** IARF_Registration_Privacy::erase() answers the number of rows removed. */
    public static function registration_erase( int $user_id, string $email, int $page ): array {
        unset( $page );
        if ( ( $user_id <= 0 && '' === $email ) || ! class_exists( 'IARF_Registration_Privacy' ) ) {
            return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        }
        try {
            $removed = (int) ( new IARF_Registration_Privacy() )->erase( $user_id, $email );
        } catch ( Throwable $error ) {
            return self::failure( __( 'Some registration records could not be erased.', 'iarf-network' ) );
        }
        return IARF_Personal_Data_Support::erase_result( $removed > 0, false, [], true );
    }

    /** IARF_Group_Documents_Sharing::export_for_user() answers a list of [ 'group_id' => int, 'since' => string|null ]. */
    public static function documents_export( int $user_id, string $email, int $page ): array {
        unset( $email );
        if ( $user_id <= 0 || $page > 1 || ! class_exists( 'IARF_Group_Documents_Sharing' ) ) {
            return IARF_Personal_Data_Support::export_result( [], true );
        }
        $items = [];
        foreach ( IARF_Group_Documents_Sharing::export_for_user( $user_id ) as $share ) {
            $group_id = (int) ( $share['group_id'] ?? 0 );
            $items[]  = IARF_Personal_Data_Support::item(
                'iarf-network-groups',
                iarf_network_name() . ' group documents',
                'group-documents-' . $group_id,
                [
                    IARF_Personal_Data_Support::datum( __( 'Group ID', 'iarf-network' ), (string) $group_id ),
                    IARF_Personal_Data_Support::datum( __( 'Shared with Drive since', 'iarf-network' ), (string) ( $share['since'] ?? '' ) ),
                ]
            );
        }
        return IARF_Personal_Data_Support::export_result( $items, true );
    }

    /**
     * IARF_Group_Documents_Sharing::erase_for_user() queues the removal at Google and answers nothing. The member is
     * told about it only when folders were shared with Drive.
     */
    public static function documents_erase( int $user_id, string $email, int $page ): array {
        unset( $email, $page );
        if ( $user_id <= 0 || ! class_exists( 'IARF_Group_Documents_Sharing' ) ) {
            return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        }
        try {
            if ( [] === IARF_Group_Documents_Sharing::export_for_user( $user_id ) ) {
                return IARF_Personal_Data_Support::erase_result( false, false, [], true );
            }
            IARF_Group_Documents_Sharing::erase_for_user( $user_id );
        } catch ( Throwable $error ) {
            return self::failure( __( 'Drive folder sharing could not be removed.', 'iarf-network' ) );
        }
        return IARF_Personal_Data_Support::erase_result(
            true,
            false,
            [ __( 'Drive folder sharing with this member was queued for removal at Google.', 'iarf-network' ) ],
            true
        );
    }

    /**
     * Follower lists, favourite lists and the mention record of activity hold the member's id. The rows are read in
     * id order to the end, so a row that matches without needing a change cannot end the erasure early.
     */
    public static function activity_lists_erase( int $user_id, string $email, int $page ): array {
        global $wpdb;
        unset( $email, $page );
        if ( $user_id <= 0 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        $table   = $wpdb->prefix . 'bp_activity_meta';
        $removed = false;
        $failed  = false;
        $last    = 0;
        do {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, activity_id, meta_key, meta_value FROM {$table}
                 WHERE id > %d AND meta_key IN ('iarf_activity_subscribers', 'iarf_favoriters', 'iarf_processed_mentions')
                 ORDER BY id ASC LIMIT 500",
                $last
            ), ARRAY_A );
            if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
                return self::failure( __( 'Activity follows could not be erased.', 'iarf-network' ) );
            }
            foreach ( $rows as $row ) {
                $last = max( $last, (int) $row['id'] );
                $key  = (string) $row['meta_key'];
                $list = maybe_unserialize( $row['meta_value'] );
                if ( ! is_array( $list ) ) continue;
                $holds = 'iarf_processed_mentions' === $key
                    ? static fn( $item ): bool => 'user:' . $user_id === (string) $item
                    : static fn( $item ): bool => (int) $item === $user_id;
                $kept = array_values( array_filter( $list, static fn( $item ): bool => ! $holds( $item ) ) );
                if ( count( $kept ) === count( $list ) ) continue;
                $activity_id = (int) $row['activity_id'];
                bp_activity_update_meta( $activity_id, $key, $kept );
                if ( [] !== array_filter( (array) bp_activity_get_meta( $activity_id, $key, true ), $holds ) ) {
                    $failed = true;
                    continue;
                }
                $removed = true;
            }
        } while ( 500 === count( $rows ) );
        if ( $failed ) {
            $outcome = IARF_Personal_Data_Support::erase_result( $removed, true, [ __( 'Some activity follows could not be erased.', 'iarf-network' ) ], true );
            $outcome['failed'] = true;
            return $outcome;
        }
        return IARF_Personal_Data_Support::erase_result( $removed, false, [], true );
    }

    /** Takes the member out of the group contacts. An erasure keeps the authorship in the change log (the account flag is false). */
    public static function group_contacts_erase( int $user_id, string $email, int $page, bool $account = false ): array {
        unset( $email, $page );
        if ( $user_id <= 0 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        try {
            $count = IARF_Group_Contacts_Lifecycle::clear_member_references( $user_id, $account );
        } catch ( Throwable $error ) {
            $count = false;
        }
        if ( false === $count ) return self::failure( __( 'Group contacts could not be cleared.', 'iarf-network' ) );
        return IARF_Personal_Data_Support::erase_result( $count > 0, false, [], true );
    }

    /** Ends the member's sign-in identities. The account erasure reaches them here; the WordPress eraser for identities ends them too. */
    public static function identity_erase( int $user_id, string $email, int $page ): array {
        unset( $email, $page );
        if ( $user_id <= 0 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        try {
            $answer = IARF_Identity_Privacy::forget_user( $user_id );
        } catch ( Throwable $error ) {
            $answer = false;
        }
        if ( true !== $answer ) return self::failure( __( 'Sign-in identities could not be erased.', 'iarf-network' ) );
        return IARF_Personal_Data_Support::erase_result( false, false, [], true );
    }

    /**
     * The member's activity translation work, through the translation eraser. That eraser takes the e-mail, not the user
     * id, so the register cannot call it directly.
     */
    public static function translation_erase( int $user_id, string $email, int $page, bool $account = false ): array {
        unset( $account );
        if ( $user_id <= 0 || '' === $email || ! class_exists( 'IARF_Activity_Translation_Privacy' ) ) {
            return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        }
        try {
            $answer = IARF_Activity_Translation_Privacy::erase_data( $email, $page );
        } catch ( Throwable $error ) {
            $answer = null;
        }
        if ( ! is_array( $answer ) ) return self::failure( __( 'Activity translation work could not be erased.', 'iarf-network' ) );
        return [
            'items_removed'  => ! empty( $answer['items_removed'] ),
            'items_retained' => ! empty( $answer['items_retained'] ),
            'messages'       => array_values( (array) ( $answer['messages'] ?? [] ) ),
            'done'           => ! empty( $answer['done'] ),
            'failed'         => false,
        ];
    }

    /**
     * The member's thread memberships end. A thread keeps the key of its participants, so the key of each thread the member is in is
     * cleared first, while the membership rows still name the thread. A key that outlived its participant would route a new message
     * into a thread the member is no longer part of. Only threads that hold a key change; the other participants keep their rows.
     */
    public static function chat_participation_erase( int $user_id, string $email, int $page, bool $account = false ): array {
        global $wpdb;
        unset( $email, $page, $account );
        if ( $user_id <= 0 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        $threads      = $wpdb->prefix . 'iarf_chat_threads';
        $participants = $wpdb->prefix . 'iarf_chat_participants';
        try {
            if ( ! IARF_Personal_Data_Support::table_exists( $participants ) ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
            $threads_exist = IARF_Personal_Data_Support::table_exists( $threads );
        } catch ( Throwable $error ) {
            return self::failure( __( 'Chat participation could not be read.', 'iarf-network' ) );
        }

        $keys_cleared = 0;
        if ( $threads_exist ) {
            $cleared = $wpdb->query( $wpdb->prepare(
                "UPDATE {$threads} SET participant_key = NULL
                 WHERE participant_key IS NOT NULL AND id IN (SELECT thread_id FROM {$participants} WHERE user_id = %d)",
                $user_id
            ) );
            if ( false === $cleared || '' !== (string) $wpdb->last_error ) {
                return self::failure( __( 'Chat thread keys could not be cleared.', 'iarf-network' ) );
            }
            $keys_cleared = (int) $cleared;
        }

        $removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$participants} WHERE user_id = %d", $user_id ) );
        if ( false === $removed || '' !== (string) $wpdb->last_error ) {
            return self::failure( __( 'Chat participation could not be ended.', 'iarf-network' ) );
        }
        return IARF_Personal_Data_Support::erase_result( $keys_cleared > 0 || (int) $removed > 0, false, [], true );
    }

    private static function failure( string $message ): array {
        $outcome = IARF_Personal_Data_Support::erase_result( false, true, [ $message ], true );
        $outcome['failed'] = true;
        return $outcome;
    }
}
