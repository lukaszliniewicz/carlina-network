<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-directory-schema.php';
require_once dirname( __DIR__ ) . '/profiles/class-profile-visibility.php';
require_once dirname( __DIR__ ) . '/services/class-member-query-privacy-service.php';
require_once __DIR__ . '/class-directory-answer-match.php';
require_once __DIR__ . '/class-directory-member-query.php';

/** Reads finite directory filter options and member counts from visible active members. */
final class IARF_Directory_Field_Options {
    private $catalogue;

    public function __construct( $catalogue = null ) {
        $this->catalogue = $catalogue;
    }

    /** @param array<string, array> $fields Field definition by field key. @return array<string, array|WP_Error> */
    public function observed_fields( array $fields ): array {
        $results = $this->observed_counts( $fields );
        foreach ( $results as $key => $counts ) {
            if ( is_wp_error( $counts ) || ! is_array( $counts ) ) continue;
            $values = array_map( 'strval', array_keys( $counts ) );
            sort( $values, SORT_STRING );
            $results[ $key ] = $values;
        }
        return $results;
    }

    /** @param array<string, array> $fields Field definition by field key. @return array<string, array<string,int>|WP_Error> */
    public function observed_counts( array $fields ): array {
        $results = [];
        $valid = [];
        foreach ( $fields as $key => $field ) {
            $check = $this->validate_field( $field );
            if ( is_wp_error( $check ) ) $results[ $key ] = $check;
            else $valid[ $key ] = $field;
        }
        if ( [] === $valid ) return $results;
        $global = $this->global_state();
        if ( is_wp_error( $global ) ) {
            foreach ( array_keys( $valid ) as $key ) $results[ $key ] = $global;
            return $results;
        }
        try {
            $field_ids = [];
            $key_by_id = [];
            foreach ( $valid as $key => $field ) {
                $field_id = (int) $field['source']['field_id'];
                $field_ids[ $field_id ] = $field_id;
                $key_by_id[ $field_id ] = $key;
            }
            $placeholders = implode( ',', array_fill( 0, count( $field_ids ), '%d' ) );
            $sql = "SELECT d.field_id, d.user_id, d.value FROM {$global['table']} d
                WHERE d.field_id IN ({$placeholders}) AND d.value != ''
                AND d.user_id IN (SELECT u.ID FROM {$global['users']} u WHERE {$global['status']})
                ORDER BY d.field_id ASC, d.value ASC";
            $prepared = $global['database']->prepare( $sql, ...array_values( $field_ids ) );
            if ( ! is_string( $prepared ) ) throw new RuntimeException( 'Options query unavailable.' );
            $rows = $global['database']->get_results( $prepared );
            if ( property_exists( $global['database'], 'last_error' ) && '' !== (string) $global['database']->last_error ) throw new RuntimeException( 'Options query failed.' );
            if ( ! is_array( $rows ) ) throw new RuntimeException( 'Options query failed.' );
            $owners = [];
            foreach ( $rows as $row ) {
                $owner = (int) ( $row->user_id ?? 0 );
                $field_id = (int) ( $row->field_id ?? 0 );
                if ( $owner > 0 && isset( $key_by_id[ $field_id ] ) ) $owners[ $owner ] = true;
            }
            $excluded = $this->approval_exclusions( $global['privacy'] );
            if ( is_wp_error( $excluded ) ) throw new RuntimeException( 'Options exclusions unavailable.' );
            $hidden = [];
            if ( ! $global['admin'] && [] !== $owners ) {
                try {
                    $hidden = IARF_Profile_Visibility::hidden_fields( array_keys( $owners ), $global['viewer_id'] );
                } catch ( Throwable $error ) {
                    throw new RuntimeException( 'Options visibility unavailable.' );
                }
            }
            $has_catalogue = is_object( $this->catalogue ) && method_exists( $this->catalogue, 'is_applicable' );
            if ( $has_catalogue ) {
                if ( function_exists( 'cache_users' ) ) cache_users( array_keys( $owners ) );
            }
            $out = array_fill_keys( array_keys( $valid ), [] );
            foreach ( $rows as $row ) {
                $field_id = (int) ( $row->field_id ?? 0 );
                $owner = (int) ( $row->user_id ?? 0 );
                $value = $row->value ?? null;
                $key = $key_by_id[ $field_id ] ?? null;
                if ( null === $key || ! is_string( $value ) ) continue;
                if ( isset( $excluded[ $owner ] ) && $excluded[ $owner ] ) continue;
                if ( ! $global['admin'] ) {
                    $owner_hidden = $hidden[ $owner ] ?? null;
                    if ( ! is_array( $owner_hidden ) || in_array( $field_id, array_map( 'intval', $owner_hidden ), true ) ) continue;
                }
                if ( $has_catalogue ) {
                    try {
                        if ( ! $this->catalogue->is_applicable( $valid[ $key ], $owner ) ) continue;
                    } catch ( Throwable $error ) {
                        continue;
                    }
                }
                foreach ( IARF_Directory_Answer_Match::given( $valid[ $key ], $value ) as $answer ) {
                    $out[ $key ][ $answer ] = ( $out[ $key ][ $answer ] ?? 0 ) + 1;
                }
            }
            foreach ( $out as $key => $counts ) $results[ $key ] = $counts;
            return $results;
        } catch ( Throwable $error ) {
            foreach ( array_keys( $valid ) as $key ) $results[ $key ] = $this->unavailable();
            return $results;
        }
    }

    /** @return array|WP_Error */
    public function observed( array $field ): array|WP_Error {
        $key = is_string( $field['field_key'] ?? null ) ? $field['field_key'] : 'field';
        $results = $this->observed_fields( [ $key => $field ] );
        return $results[ $key ];
    }

    /** @return array|WP_Error */
    private function global_state(): array|WP_Error {
        $viewer_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        if (
            ! class_exists( 'IARF_Directory_Schema' )
            || ! class_exists( 'IARF_Member_Query_Privacy_Service' )
            || ! class_exists( 'WP_REST_Request' )
            || ! class_exists( 'WP_User_Query' )
            || ! function_exists( 'buddypress' )
            || ! function_exists( 'bp_xprofile_get_meta' )
            || ! function_exists( 'bp_xprofile_get_hidden_fields_for_user' )
            || ! function_exists( 'has_filter' )
            || ! function_exists( 'bp_core_get_status_sql' )
            || ! class_exists( 'IARF_Profile_Visibility' )
        ) return $this->unavailable();
        $database = $GLOBALS['wpdb'] ?? null;
        if (
            ! is_object( $database )
            || ! method_exists( $database, 'prepare' )
            || ! method_exists( $database, 'get_results' )
            || ! isset( $database->users )
            || ! is_string( $database->users )
            || 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $database->users )
            || ! isset( $database->usermeta )
        ) return $this->unavailable();
        $bp = buddypress();
        $table = is_object( $bp ) ? ( $bp->profile->table_name_data ?? null ) : null;
        if ( ! is_string( $table ) || 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $table ) ) return $this->unavailable();
        if ( false !== has_filter( 'bp_xprofile_get_hidden_fields_for_user' ) && IARF_Profile_Visibility::has_other_filter() ) return $this->unavailable();
        try {
            $status = bp_core_get_status_sql( 'u.' );
        } catch ( Throwable $error ) {
            return $this->unavailable();
        }
        if ( ! is_string( $status ) || '' === trim( $status ) ) return $this->unavailable();
        if ( property_exists( $database, 'last_error' ) && '' !== (string) $database->last_error ) return $this->unavailable();
        $admin = $viewer_id > 0 && (
            ( function_exists( 'iarf_user_is_site_administrator' ) && iarf_user_is_site_administrator( $viewer_id ) )
            || ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) )
        );
        return [
            'viewer_id' => $viewer_id,
            'admin' => $admin,
            'database' => $database,
            'privacy' => IARF_Member_Query_Privacy_Service::instance(),
            'users' => $database->users,
            'table' => $table,
            'status' => $status,
        ];
    }

    /** @return array<int, bool>|WP_Error */
    private function approval_exclusions( $privacy ): array|WP_Error {
        try {
            $request = new WP_REST_Request( 'GET', '/' );
            $filtered = $privacy->filter_member_query_args( [], $request );
        } catch ( Throwable $error ) {
            return $this->unavailable();
        }
        if ( ! is_array( $filtered ) || array_key_exists( 'include', $filtered ) || array_diff( array_keys( $filtered ), [ 'exclude' ] ) ) return $this->unavailable();
        $raw = $filtered['exclude'] ?? [];
        if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) return $this->unavailable();
        $excluded = [];
        foreach ( $raw as $id ) {
            if ( ! ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) || (int) $id < 1 ) return $this->unavailable();
            $excluded[ (int) $id ] = true;
        }
        return $excluded;
    }

    /** @return true|WP_Error */
    private function validate_field( $field ): true|WP_Error {
        $viewer_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        if ( ! is_array( $field ) || ! class_exists( 'IARF_Directory_Schema' ) || ! IARF_Directory_Schema::eligible( $field, $viewer_id > 0, true ) ) return $this->unavailable();
        $field_id = $field['source']['field_id'] ?? null;
        if ( ! is_int( $field_id ) || $field_id < 1 ) return $this->unavailable();
        try {
            $visibility = is_array( $field['visibility'] ?? null ) ? $field['visibility'] : null;
            $api_default = bp_xprofile_get_meta( $field_id, 'field', 'default_visibility' );
            $api_custom = bp_xprofile_get_meta( $field_id, 'field', 'allow_custom_visibility' );
            if ( null === $visibility ) {
                $visibility = [ 'default_visibility' => $api_default, 'allow_custom_visibility' => $api_custom ];
            }
            $default = $visibility['default_visibility'] ?? null;
            $custom = $visibility['allow_custom_visibility'] ?? null;
            $native_member_types = $field['member_types'] ?? null;
        } catch ( Throwable $error ) {
            return $this->unavailable();
        }
        $allowed_defaults = $viewer_id > 0 ? [ 'public', 'loggedin' ] : [ 'public' ];
        if (
            ! is_string( $default ) || ! in_array( $default, $allowed_defaults, true )
            || ! is_string( $custom ) || ! in_array( $custom, [ 'allowed', 'disabled' ], true )
            || ! is_string( $api_default ) || $api_default !== $default
            || ! is_string( $api_custom ) || $api_custom !== $custom
        ) return $this->unavailable();
        if ( ! is_array( $native_member_types ) ) {
            if ( false === $native_member_types || null === $native_member_types || '' === $native_member_types ) $native_member_types = [];
            else return $this->unavailable();
        }
        if ( ! array_is_list( $native_member_types ) ) return $this->unavailable();
        foreach ( $native_member_types as $member_type ) {
            if ( ! is_string( $member_type ) || '' === $member_type ) return $this->unavailable();
        }
        if ( [] !== $native_member_types ) return $this->unavailable();
        return true;
    }

    private function unavailable(): WP_Error {
        return new WP_Error( 'directory_filter_unavailable', 'Directory filter is unavailable.', [ 'status' => 400 ] );
    }
}
