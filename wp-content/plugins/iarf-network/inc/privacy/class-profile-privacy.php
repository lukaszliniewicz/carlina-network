<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-personal-data-support.php';
require_once dirname( __DIR__ ) . '/profiles/class-profile-books.php';
require_once dirname( __DIR__ ) . '/profiles/class-profile-cover.php';

/**
 * Handlers of the profile entries in config/personal-data-register.php. Each takes the
 * member's id, e-mail and page, as the register calls it, and returns the result of the
 * exporter or eraser.
 */
final class IARF_Profile_Privacy {
    /** Notification devices, listed without their keys. */
    /**
     * The settings item the profile export has always written: the settings the register marks
     * as settings, then the notification devices without their keys.
     */
    public static function export_settings( int $user_id, string $email, int $page ): array {
        unset( $email );
        if ( $user_id <= 0 || $page > 1 ) return IARF_Personal_Data_Support::export_result( [], true );
        $data = IARF_Personal_Data_Register::settings_datums( $user_id );
        if ( class_exists( 'IARF_Push_Device_Service' ) ) {
            foreach ( ( new IARF_Push_Device_Service() )->list_devices( $user_id ) as $device ) {
                $data[] = IARF_Personal_Data_Support::datum( 'Notification device', $device );
            }
        }
        return IARF_Personal_Data_Support::export_result( [
            IARF_Personal_Data_Support::item( 'iarf-network-settings', iarf_network_name() . ' settings', 'user-' . $user_id, $data ),
        ], true );
    }

    /**
     * The name the member is known by. The display name becomes "Former member", the login name
     * and the name parts go, and the BuddyPress name field goes with the other answers. Posts and
     * replies stay; they show the account's display name, which no longer carries the member's name.
     */
    public static function erase_account_name( int $user_id, string $email, int $page ): array {
        unset( $email );
        if ( $user_id <= 0 || $page > 1 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        $account = get_user_by( 'id', $user_id );
        if ( ! $account ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );

        $former  = __( 'Former member', 'iarf-network' );
        $nicename = 'former-member-' . $user_id;
        $changed = $account->display_name !== $former
            || $account->user_nicename !== $nicename
            || '' !== (string) get_user_meta( $user_id, 'first_name', true )
            || '' !== (string) get_user_meta( $user_id, 'last_name', true )
            || $former !== (string) get_user_meta( $user_id, 'nickname', true );
        $result = wp_update_user( [
            'ID'            => $user_id,
            'display_name'  => $former,
            'user_nicename' => $nicename,
            'first_name'    => '',
            'last_name'     => '',
            'nickname'      => $former,
        ] );
        if ( is_wp_error( $result ) ) {
            return IARF_Personal_Data_Support::erase_result( false, true, [ __( 'The name could not be erased.', 'iarf-network' ) ], true );
        }
        return IARF_Personal_Data_Support::erase_result( $changed, false, [ __( 'The login name and e-mail address stay until the account is deleted.', 'iarf-network' ) ], true );
    }

    /**
     * The WordPress biography, the BuddyPress profile answers except the name, and the
     * visibility levels of the answers. The visibility levels are removed only once the
     * biography is, so an answer that is still there keeps the level its owner gave it.
     */
    public static function erase_profile_fields( int $user_id, string $email, int $page ): array {
        unset( $email );
        if ( $user_id <= 0 || $page > 1 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        // Every account has some meta. None at all is how WordPress shows a failed read.
        if ( [] === get_user_meta( $user_id ) ) {
            return IARF_Personal_Data_Support::erase_result( false, true, [ __( 'The account settings could not be read.', 'iarf-network' ) ], true );
        }
        $removed  = false;
        $failed   = false;
        $messages = [];

        $biography_erased = self::delete_meta( $user_id, [ 'description' ], $removed );
        if ( ! $biography_erased ) {
            $failed     = true;
            $messages[] = __( 'The WordPress biography could not be erased.', 'iarf-network' );
        }
        if ( ! self::erase_profile_data_fields( $user_id, $removed ) ) {
            $failed     = true;
            $messages[] = __( 'Some BuddyPress profile fields could not be erased.', 'iarf-network' );
        } elseif ( $biography_erased && ! self::delete_meta( $user_id, [ 'bp_xprofile_visibility_levels' ], $removed ) ) {
            $failed     = true;
            $messages[] = __( 'Profile visibility settings could not be erased.', 'iarf-network' );
        }

        return IARF_Personal_Data_Support::erase_result( $removed, $failed, $messages, true );
    }

    /** The cover picture file. Its pointer is a separate meta key, which the register removes. */
    public static function erase_cover_picture( int $user_id, string $email, int $page ): array {
        unset( $email );
        if ( $user_id <= 0 || $page > 1 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        [ $picture_removed, $picture_failed ] = IARF_Profile_Cover::erase_picture( $user_id );
        return IARF_Personal_Data_Support::erase_result(
            (bool) $picture_removed,
            (bool) $picture_failed,
            $picture_failed ? [ __( 'The cover picture could not be erased.', 'iarf-network' ) ] : [],
            true
        );
    }

    /**
     * Approval and suspension are security controls. Their meta stays so that an erasure cannot
     * reactivate a restricted account, and the notice says so.
     */
    public static function approval_state_notice( int $user_id, string $email, int $page ): array {
        unset( $email );
        if ( $user_id <= 0 || $page > 1 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        $approval_status = (string) get_user_meta( $user_id, 'iarf_approval_status', true );
        $approval_time   = (string) get_user_meta( $user_id, 'iarf_approved_at', true );
        if ( '' === $approval_status && '' === $approval_time ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        return IARF_Personal_Data_Support::erase_result(
            false,
            true,
            [ 'The account approval or suspension state and its initial approval time were retained as security controls so erasure cannot reactivate a restricted account or advertise an existing account as newly approved.' ],
            true
        );
    }

    private static function delete_meta( $user_id, array $keys, &$removed ) {
        $ok = true;
        foreach ( $keys as $key ) {
            $value = get_user_meta( $user_id, $key, true );
            if ( $value === '' || $value === false || $value === null || $value === [] ) continue;
            if ( delete_user_meta( $user_id, $key ) ) $removed = true;
            else $ok = false;
        }
        return $ok;
    }

    private static function erase_profile_data_fields( $user_id, &$removed ) {
        if ( ! function_exists( 'buddypress' ) || ! function_exists( 'xprofile_delete_field_data' ) ) return true;
        global $wpdb;
        $bp = buddypress();
        $table = (string) ( $bp->profile->table_name_data ?? '' );
        if ( '' === $table ) return true;
        $field_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT field_id FROM {$table} WHERE user_id = %d",
            $user_id
        ) );
        // A failed query answers with an empty list, as if there were nothing to erase.
        if ( '' !== (string) $wpdb->last_error ) return false;
        $ok = true;
        foreach ( $field_ids as $field_id ) {
            if ( xprofile_delete_field_data( (int) $field_id, $user_id ) ) $removed = true;
            else $ok = false;
        }
        return $ok;
    }
}
