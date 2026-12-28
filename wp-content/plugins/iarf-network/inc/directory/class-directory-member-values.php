<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-directory-field-options.php';
require_once __DIR__ . '/class-directory-member-query.php';
require_once dirname( __DIR__ ) . '/profiles/class-profile-visibility.php';

/** Reads the visible directory field values for a page of members in batches. */
final class IARF_Directory_Member_Values {
    private $catalogue;
    private IARF_Directory_Field_Options $options;

    public function __construct( $catalogue, ?IARF_Directory_Field_Options $options = null ) {
        $this->catalogue = $catalogue;
        $this->options = $options ?? new IARF_Directory_Field_Options( $catalogue );
    }

    /** @return array<string, array|WP_Error> */
    public function observed_fields( array $fields ): array {
        return $this->options->observed_fields( $fields );
    }

    /** @return array<string, array<string,int>|WP_Error> */
    public function observed_counts( array $fields ): array {
        return $this->options->observed_counts( $fields );
    }

    /** @return array|WP_Error */
    public function observed( array $field ): array|WP_Error {
        return $this->options->observed( $field );
    }

    /**
     * Read values for one page of members.
     *
     * @param int[]                 $member_ids Owner IDs.
     * @param array<string, array>  $fields     Eligible field definitions by field key.
     * @return array<int, array<string, string[]>>
     */
    public function values_for( array $member_ids, array $fields ): array {
        $owners = [];
        foreach ( $member_ids as $member_id ) {
            $member_id = (int) $member_id;
            if ( $member_id > 0 ) $owners[ $member_id ] = $member_id;
        }
        $owners = array_values( $owners );
        $result = [];
        foreach ( $owners as $owner ) {
            foreach ( array_keys( $fields ) as $key ) $result[ $owner ][ $key ] = [];
        }
        $definitions = [];
        foreach ( $fields as $key => $field ) {
            $field_id = $field['source']['field_id'] ?? null;
            if ( ! is_int( $field_id ) || $field_id < 1 ) continue;
            $definitions[ $key ] = [ 'field' => $field, 'field_id' => $field_id ];
        }
        if ( [] === $owners || [] === $definitions || ! is_object( $this->catalogue ) || ! method_exists( $this->catalogue, 'is_applicable' ) ) return $result;

        $viewer = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        if ( function_exists( 'cache_users' ) ) cache_users( $owners );
        $hidden = $this->hidden_fields_for_owners( $owners, $viewer );
        IARF_Directory_Member_Query::prefetch_member_types( $owners );
        $has_hidden_api = function_exists( 'bp_xprofile_get_hidden_fields_for_user' );

        $allowed_by_field = [];
        foreach ( $definitions as $key => $definition ) {
            $field_id = $definition['field_id'];
            foreach ( $owners as $owner ) {
                $owner_hidden = $hidden[ $owner ] ?? null;
                if ( null === $owner_hidden ) continue;
                if ( $has_hidden_api ) {
                    if ( in_array( $field_id, $owner_hidden, true ) ) continue;
                } elseif (
                    ! function_exists( 'xprofile_get_field_visibility_level' )
                    || 'public' !== xprofile_get_field_visibility_level( $field_id, $owner )
                ) continue;
                try {
                    if ( ! $this->catalogue->is_applicable( $definition['field'], $owner ) ) continue;
                } catch ( Throwable $error ) {
                    continue;
                }
                $allowed_by_field[ $field_id ][ $owner ] = $owner;
            }
        }
        $raw_values = $this->query_values( $allowed_by_field );
        foreach ( $definitions as $key => $definition ) {
            $field_id = $definition['field_id'];
            $field = $definition['field'];
            foreach ( $owners as $owner ) {
                if ( ! isset( $allowed_by_field[ $field_id ][ $owner ] ) ) continue;
                $raw = null;
                if ( isset( $raw_values[ $owner ] ) && array_key_exists( $field_id, $raw_values[ $owner ] ) ) {
                    $raw = $raw_values[ $owner ][ $field_id ];
                } else {
                    $wp_user_key = $field['wp_user_key'] ?? null;
                    if ( is_string( $wp_user_key ) && '' !== $wp_user_key ) $raw = $this->wordpress_value( $owner, $wp_user_key );
                    else $raw = '';
                }
                $result[ $owner ][ $key ] = $this->normalise_value( $field, $field_id, $owner, $raw );
            }
        }
        return $result;
    }

    /** @return array<int, int[]|null> */
    private function hidden_fields_for_owners( array $owners, int $viewer ): array {
        if ( function_exists( 'bp_xprofile_get_hidden_fields_for_user' ) ) {
            $batch = IARF_Profile_Visibility::hidden_fields( $owners, $viewer );
            $other_filter = IARF_Profile_Visibility::has_other_filter();
            $hidden = [];
            foreach ( $owners as $owner ) {
                $answer = $batch[ $owner ] ?? null;
                if ( ! is_array( $answer ) ) {
                    $hidden[ $owner ] = null;
                    continue;
                }
                if ( $other_filter ) {
                    try {
                        $answer = apply_filters( 'bp_xprofile_get_hidden_fields_for_user', $answer, $owner, $viewer );
                    } catch ( Throwable $error ) {
                        $answer = null;
                    }
                    if ( ! is_array( $answer ) ) {
                        $hidden[ $owner ] = null;
                        continue;
                    }
                }
                $hidden[ $owner ] = array_values( array_map( 'intval', $answer ) );
            }
            return $hidden;
        }
        if ( ! function_exists( 'xprofile_get_field_visibility_level' ) ) {
            return array_fill_keys( $owners, null );
        }
        return array_fill_keys( $owners, [] );
    }


    /** @param array<int, array<int, int>> $allowed_by_field */
    private function query_values( array $allowed_by_field ): array {
        $allowed_by_field = array_filter( $allowed_by_field );
        if ( [] === $allowed_by_field ) return [];
        if ( ! function_exists( 'buddypress' ) ) return [];
        $database = $GLOBALS['wpdb'] ?? null;
        if ( ! is_object( $database ) || ! method_exists( $database, 'prepare' ) || ! method_exists( $database, 'get_results' ) ) return [];
        $bp = buddypress();
        $table = is_object( $bp ) ? ( $bp->profile->table_name_data ?? null ) : null;
        if ( ! is_string( $table ) || 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $table ) ) return [];
        if ( property_exists( $database, 'last_error' ) && '' !== (string) $database->last_error ) return [];
        $clauses = [];
        $args = [];
        foreach ( $allowed_by_field as $field_id => $owners ) {
            $owners = array_values( array_unique( array_map( 'intval', $owners ) ) );
            $placeholders = implode( ',', array_fill( 0, count( $owners ), '%d' ) );
            $clauses[] = "( d.field_id = %d AND d.user_id IN ({$placeholders}) )";
            $args[] = (int) $field_id;
            $args = array_merge( $args, $owners );
        }
        try {
            $sql = "SELECT d.field_id, d.user_id, d.value FROM {$table} d WHERE " . implode( ' OR ', $clauses );
            $prepared = $database->prepare( $sql, ...$args );
            if ( ! is_string( $prepared ) ) return [];
            $rows = $database->get_results( $prepared );
        } catch ( Throwable $error ) {
            return [];
        }
        if ( ! is_array( $rows ) || ( property_exists( $database, 'last_error' ) && '' !== (string) $database->last_error ) ) return [];
        $values = [];
        foreach ( $rows as $row ) {
            $field_id = (int) ( $row->field_id ?? 0 );
            $owner = (int) ( $row->user_id ?? 0 );
            if ( $field_id < 1 || $owner < 1 || ! isset( $allowed_by_field[ $field_id ][ $owner ] ) ) continue;
            $value = $row->value ?? null;
            if ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) $values[ $owner ][ $field_id ] = $value;
        }
        return $values;
    }

    private function wordpress_value( int $owner, string $key ): mixed {
        if ( 'user_url' === $key ) {
            $user = function_exists( 'get_userdata' ) ? get_userdata( $owner ) : false;
            return is_object( $user ) ? ( $user->user_url ?? '' ) : '';
        }
        if ( function_exists( 'bp_get_user_meta' ) ) return bp_get_user_meta( $owner, $key, true );
        return function_exists( 'get_user_meta' ) ? get_user_meta( $owner, $key, true ) : '';
    }

    private function normalise_value( array $field, int $field_id, int $owner, mixed $raw ): array {
        if ( ! is_string( $raw ) && ! is_int( $raw ) && ! is_float( $raw ) && ! is_array( $raw ) ) return [];
        $values = function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $raw ) : $raw;
        if ( is_array( $values ) ) {
            $filtered = [];
            foreach ( $values as $value ) {
                $filtered[] = function_exists( 'apply_filters' )
                    ? apply_filters( 'xprofile_get_field_data', $value, $field_id, $owner )
                    : $value;
            }
            $raw = $filtered;
        } else {
            $raw = function_exists( 'apply_filters' )
                ? apply_filters( 'xprofile_get_field_data', $values, $field_id, $owner )
                : $values;
        }
        if ( is_string( $raw ) && function_exists( 'maybe_unserialize' ) ) $raw = maybe_unserialize( $raw );
        if ( 'multi_choice' === ( $field['kind'] ?? null ) ) {
            if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) return [];
        } elseif ( is_string( $raw ) || is_int( $raw ) || is_float( $raw ) ) {
            $raw = [ (string) $raw ];
        } else {
            return [];
        }
        return array_values( array_unique( array_filter( $raw, static fn( $value ) => is_string( $value ) && '' !== $value ) ) );
    }
}
