<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/directory/class-directory-schema.php';
require_once dirname( __DIR__ ) . '/directory/class-directory-answer-match.php';

/** How many people gave each answer to the directory's filter questions. For administrators: it counts everybody. */
final class IARF_Member_Demographics {
    /** @return list<array{field_key:string,label:string,values:list<array{value:string,label:string,count:int}>}>|null Null when it cannot be read. */
    public static function read(): ?array {
        $context = self::context();
        if ( null === $context ) return null;
        $fields = [];
        foreach ( $context['composition']['filters'] as $filter ) {
            $field = $context['catalogue']['fields'][ $filter['field_key'] ] ?? null;
            if ( is_array( $field ) ) $fields[ $filter['field_key'] ] = [ 'title' => '' !== (string) $filter['label'] ? $filter['label'] : ( $field['name'] ?? '' ) ] + $field;
        }
        $counts = self::counts( $fields );
        if ( null === $counts ) return null;
        $rules  = IARF_Directory_Schema::rules( $context['composition'] );
        $blocks = [];
        foreach ( $fields as $key => $field ) {
            $values = [];
            foreach ( $counts[ $key ] as $value => $count ) {
                $values[] = [ 'value' => (string) $value, 'label' => self::label( (string) $value, $field, $rules[ $key ] ?? [] ), 'count' => $count ];
            }
            usort( $values, static fn( array $left, array $right ): int => $right['count'] <=> $left['count'] ?: IARF_Directory_Schema::compare_labels( $left['label'], $right['label'] ) );
            $blocks[] = [ 'field_key' => $key, 'label' => IARF_Directory_Schema::plain( (string) $field['title'] ), 'values' => $values ];
        }
        return $blocks;
    }

    /** @return array<string,mixed>|null */
    private static function context(): ?array {
        if ( ! class_exists( 'IARF_Profile_Manager_Module' ) ) return null;
        try {
            $context = ( new IARF_Profile_Manager_Module() )->directory_settings()->current();
        } catch ( Throwable $error ) {
            return null;
        }
        return is_array( $context ) && is_array( $context['composition']['filters'] ?? null ) && is_array( $context['catalogue']['fields'] ?? null ) ? $context : null;
    }

    /** @return array<string,array<array-key,int>>|null How often each answer was given, by field key. */
    private static function counts( array $fields ): ?array {
        global $wpdb;
        $counts = array_fill_keys( array_keys( $fields ), [] );
        $keys   = [];
        foreach ( $fields as $key => $field ) {
            $id = (int) ( $field['source']['field_id'] ?? 0 );
            if ( $id > 0 ) $keys[ $id ] = $key;
        }
        if ( [] === $keys ) return $counts;
        $table = buddypress()->profile->table_name_data ?? null;
        if ( ! is_string( $table ) || 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $table ) ) return null;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT field_id, value FROM {$table} WHERE field_id IN (" . implode( ',', array_fill( 0, count( $keys ), '%d' ) ) . ") AND value != ''",
            ...array_keys( $keys )
        ) );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) return null;
        foreach ( $rows as $row ) {
            $key = $keys[ (int) $row->field_id ] ?? null;
            if ( null === $key ) continue;
            foreach ( IARF_Directory_Answer_Match::given( $fields[ $key ], (string) $row->value ) as $answer ) {
                $counts[ $key ][ $answer ] = ( $counts[ $key ][ $answer ] ?? 0 ) + 1;
            }
        }
        return $counts;
    }

    /** An answer the directory shows only as a badge goes by the badge's name. */
    private static function label( string $value, array $field, array $rule ): string {
        if ( IARF_Directory_Schema::is_excluded( $value, $rule['excluded_values'] ?? [] ) ) {
            foreach ( $rule['badges'] ?? [] as $badge ) {
                if ( IARF_Directory_Schema::same_value( $value, (string) ( $badge['value'] ?? '' ) ) ) return IARF_Directory_Schema::plain( (string) $badge['label'] );
            }
        }
        return IARF_Directory_Schema::value_label( $value, $field, $rule );
    }
}
