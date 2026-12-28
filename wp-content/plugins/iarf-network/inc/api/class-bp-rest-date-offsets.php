<?php
/**
 * Gives BuddyPress REST dates an explicit offset.
 *
 * BuddyPress sends its local dates ("date", "date_created", "last_activity")
 * in the site's time and their "_gmt" twins in UTC, both without an offset,
 * for example "2026-11-23T00:02:48". A browser reads such a string as its own
 * local time, so a member outside the site's offset (a site at UTC+2) saw
 * activity, message and notification times shifted: a post made at 22:02 UTC
 * showed as 00:02 the next day in London.
 *
 * This adds the offset to each value. A local field keeps the site's time and
 * gains its offset ("2026-11-23T00:02:48+02:00"); a "_gmt" field, or a UTC
 * field without a twin, ends in "Z". The instant each field names is
 * unchanged, and a value that already has an offset is left alone.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_BP_REST_Date_Offsets {

    /**
     * BuddyPress REST filters whose items carry dates, each with the fields that
     * are UTC but have no "_gmt" twin.
     */
    private const FILTERS = [
        'bp_rest_activity_prepare_value'                  => [],
        'bp_rest_notifications_prepare_value'             => [],
        'bp_rest_messages_prepare_value'                  => [ 'date_sent' ],
        'bp_rest_groups_prepare_value'                    => [],
        'bp_rest_group_members_prepare_value'             => [],
        'bp_rest_group_membership_requests_prepare_value' => [ 'date_modified' ],
        'bp_rest_group_invites_prepare_value'             => [],
        'bp_rest_members_prepare_value'                   => [],
        'bp_rest_friends_prepare_value'                   => [],
        'bp_rest_xprofile_data_prepare_value'             => [],
        'bp_rest_sitewide_notices_prepare_value'          => [],
        'bp_rest_signup_prepare_value'                    => [],
        'bp_rest_blogs_prepare_value'                     => [],
    ];

    /** A date and time without an offset, as BuddyPress formats it. */
    private const NAIVE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/';

    private static bool $registered = false;

    public static function register_hooks(): void {
        if ( self::$registered ) return;
        self::$registered = true;
        foreach ( self::FILTERS as $filter => $utc_fields ) {
            add_filter(
                $filter,
                static function ( $response ) use ( $utc_fields ) {
                    return self::filter_response( $response, $utc_fields );
                },
                100,
                1
            );
        }
        // Each message in a thread is prepared on its own, as an array.
        add_filter(
            'bp_rest_message_prepare_value',
            static function ( $data ) {
                return is_array( $data ) ? self::normalise( $data, [ 'date_sent' ] ) : $data;
            },
            100,
            1
        );
    }

    /**
     * @param mixed        $response A WP_REST_Response or an array.
     * @param list<string> $utc_fields
     * @return mixed
     */
    public static function filter_response( $response, array $utc_fields = [] ) {
        if ( $response instanceof WP_REST_Response ) {
            $data = $response->get_data();
            if ( is_array( $data ) ) {
                $response->set_data( self::normalise( $data, $utc_fields ) );
            }
            return $response;
        }
        return is_array( $response ) ? self::normalise( $response, $utc_fields ) : $response;
    }

    /**
     * Adds offsets to every naive date in $data, nested arrays included.
     *
     * @param array<array-key,mixed> $data
     * @param list<string>           $utc_fields Fields that are UTC without a "_gmt" twin.
     * @return array<array-key,mixed>
     */
    public static function normalise( array $data, array $utc_fields = [] ): array {
        $original = $data;
        foreach ( $original as $key => $value ) {
            if ( is_array( $value ) ) {
                $data[ $key ] = self::normalise( $value, $utc_fields );
                continue;
            }
            if ( ! is_string( $key ) || ! is_string( $value ) || 1 !== preg_match( self::NAIVE, $value ) ) {
                continue;
            }
            if ( str_ends_with( $key, '_gmt' ) || in_array( $key, $utc_fields, true ) ) {
                $data[ $key ] = $value . 'Z';
                continue;
            }
            $gmt = $original[ $key . '_gmt' ] ?? null;
            if ( is_string( $gmt ) ) {
                $data[ $key ] = self::site_time( $gmt ) ?? $value;
            }
        }
        return $data;
    }

    /**
     * An ISO 8601 UTC timestamp ("2026-11-22T22:02:48+00:00") for a UTC date:
     * a database value ("2026-11-22 22:02:48"), or an ISO date with or without
     * an offset. Null when it cannot be read.
     */
    public static function utc_iso( $gmt ): ?string {
        if ( ! is_string( $gmt ) || '' === $gmt ) return null;
        if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $gmt ) ) {
            $gmt = str_replace( ' ', 'T', $gmt );
        }
        $timestamp = strtotime( 1 === preg_match( self::NAIVE, $gmt ) ? $gmt . 'Z' : $gmt );
        return false === $timestamp ? null : gmdate( 'c', $timestamp );
    }

    /** The site's local time, with its offset, for a naive UTC date. */
    private static function site_time( string $gmt ): ?string {
        if ( 1 !== preg_match( self::NAIVE, $gmt ) ) return null;
        $local = get_date_from_gmt( str_replace( 'T', ' ', $gmt ), 'Y-m-d\TH:i:sP' );
        return is_string( $local ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $local ) ? $local : null;
    }
}
