<?php
/**
 * The members who review sign-ups: the capability on their own accounts, the people who hold it, and the list an administrator
 * edits. A reviewer must be approved, so the right ends at once when the account is suspended, and an administrator needs no
 * capability of their own to review.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Sign_Up_Reviewers {
    public const CAPABILITY = 'iarf_review_sign_ups';
    public const MAX        = 20;

    /** An approved account that holds the capability, or an administrator. Every check of the right goes through here. */
    public static function may_review( int $user_id ): bool {
        if ( $user_id <= 0 || ! iarf_user_is_approved( $user_id ) ) return false;
        return user_can( $user_id, 'manage_options' ) || user_can( $user_id, self::CAPABILITY );
    }

    /** @return int[] Approved accounts that may review, lowest ID first. */
    public static function all(): array {
        $ids = [];
        foreach ( self::holders() as $id ) {
            if ( self::may_review( $id ) ) $ids[] = $id;
        }
        return $ids;
    }

    /** @return array<int, array{id:int, name:string, avatar:string}> */
    public static function listed(): array {
        $rows = [];
        foreach ( self::all() as $id ) {
            $user = get_userdata( $id );
            if ( ! $user ) continue;
            $rows[] = [
                'id'     => $id,
                'name'   => (string) $user->display_name,
                'avatar' => function_exists( 'bp_core_fetch_avatar' )
                    ? (string) bp_core_fetch_avatar( [ 'item_id' => $id, 'object' => 'user', 'type' => 'thumb', 'html' => false ] )
                    : '',
            ];
        }
        return $rows;
    }

    /**
     * Makes exactly these people the reviewers: the capability is added to some and taken from the others, suspended holders
     * included. Every number must be an approved account, and a newly named one not an administrator; otherwise nothing is changed.
     *
     * @param int[] $ids
     * @return array<int, array{id:int, name:string, avatar:string}>|WP_Error
     */
    public static function save( array $ids ): array|WP_Error {
        $wanted = [];
        foreach ( $ids as $id ) {
            if ( ! is_int( $id ) || $id < 1 ) return self::refused();
            if ( ! in_array( $id, $wanted, true ) ) $wanted[] = $id;
        }
        if ( count( $wanted ) > self::MAX ) return self::refused();
        $holders = self::holders();
        foreach ( $wanted as $id ) {
            if ( ! get_userdata( $id ) || ! iarf_user_is_approved( $id ) ) return self::refused();
            // A reviewer who has become an administrator stays on the list until taken off it.
            if ( iarf_user_is_site_administrator( $id ) && ! in_array( $id, $holders, true ) ) return self::refused();
        }

        foreach ( array_diff( $wanted, $holders ) as $id ) {
            ( new WP_User( (int) $id ) )->add_cap( self::CAPABILITY );
        }
        foreach ( array_diff( $holders, $wanted ) as $id ) {
            ( new WP_User( (int) $id ) )->remove_cap( self::CAPABILITY );
        }
        return self::listed();
    }

    /** @return int[] Every account that holds the capability, suspended or not. */
    private static function holders(): array {
        $found = get_users( [ 'capability' => self::CAPABILITY, 'fields' => 'ID', 'orderby' => 'ID', 'order' => 'ASC' ] );
        return array_values( array_unique( array_map( 'intval', (array) $found ) ) );
    }

    private static function refused(): WP_Error {
        return new WP_Error(
            'sign_up_reviewers_invalid',
            __( 'Only approved members can be named, at most 20 of them. Administrators review sign-ups without being named. Nothing was saved.', 'iarf-network' ),
            [ 'status' => 400 ]
        );
    }
}
