<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Pure ordinary-audience projection shared by runtime reads and settings previews. */
final class IARF_Directory_Schema {
    private const RESERVED_ALIASES = [ 'search', 'sort', 'member_type', 'page', 'view', 'include', 'filter', 'filters' ];
    private const MENTION_ROLES = [ 'country' => 'country', 'chapter' => 'chapter', 'organisation' => 'org' ];
    private const MENTION_ICONS = [ 'country' => 'globe', 'chapter' => 'users', 'org' => 'building' ];

    public static function compile( array $composition, array $catalogue, array $member_types, bool $logged_in, array $observed = [], bool $admin = false ): array|WP_Error {
        if ( ! class_exists( 'IARF_Directory_Configuration' ) || [] !== IARF_Directory_Configuration::validate( $composition ) ) {
            return new WP_Error( 'directory_configuration_invalid', 'Directory configuration is unavailable.', [ 'status' => 503 ] );
        }
        $fields = $catalogue['fields'] ?? [];
        if ( ! is_array( $fields ) ) return new WP_Error( 'directory_configuration_invalid', 'Directory catalogue is unavailable.', [ 'status' => 503 ] );
        $rules = self::rules( $composition );
        $roles = [];
        foreach ( $fields as $field ) {
            if ( is_array( $field ) && is_string( $field['semantic_role'] ?? null ) ) {
                $roles[ $field['semantic_role'] ] = ( $roles[ $field['semantic_role'] ] ?? 0 ) + 1;
            }
        }
        $filters = [];
        foreach ( $composition['filters'] as $item ) {
            $key = $item['field_key'];
            $field = $fields[ $key ] ?? null;
            if ( ! is_array( $field ) || ( $field['field_key'] ?? null ) !== $key || ! self::eligible( $field, $logged_in, true ) ) continue;
            $options = [];
            $seen = [];
            if ( array_key_exists( $key, $observed ) ) {
                $counts = self::observed_counts( $observed[ $key ] );
                if ( null === $counts ) continue;
                foreach ( $counts as $value => $count ) {
                    $value = (string) $value;
                    if ( '' === $value || $count < 1 || isset( $seen[ $value ] ) || self::is_excluded( $value, $rules[ $key ]['excluded_values'] ?? [] ) ) continue;
                    $seen[ $value ] = true;
                    $options[] = [ 'value' => $value, 'label' => self::value_label( $value, $field, $rules[ $key ] ?? [] ), 'count' => $count ];
                }
            } else {
                foreach ( array_column( $field['choices'], 'value' ) as $value ) {
                    if ( ! is_string( $value ) || '' === $value || isset( $seen[ $value ] ) || self::is_excluded( $value, $rules[ $key ]['excluded_values'] ?? [] ) ) continue;
                    $seen[ $value ] = true;
                    $options[] = [ 'value' => $value, 'label' => self::value_label( $value, $field, $rules[ $key ] ?? [] ) ];
                }
            }
            $options = self::sort_options( $options );
            $role = $field['semantic_role'] ?? null;
            $alias = is_string( $role ) && '' !== $role && 1 === ( $roles[ $role ] ?? 0 )
                && ! str_starts_with( $role, 'link.' ) && ! in_array( $role, self::RESERVED_ALIASES, true )
                ? $role : null;
            $filters[] = [
                'field_key' => $key,
                'label' => self::plain( '' !== $item['label'] ? $item['label'] : ( $field['name'] ?? '' ) ),
                'url_alias' => $alias,
                'options' => $options,
            ];
        }
        $details = [];
        foreach ( $composition['details'] as $item ) {
            $field = $fields[ $item['field_key'] ] ?? null;
            if ( ! is_array( $field ) || ( $field['field_key'] ?? null ) !== $item['field_key'] || ! self::eligible( $field, $logged_in ) ) continue;
            $details[] = [ 'field_key' => $item['field_key'], 'label' => self::plain( '' !== $item['label'] ? $item['label'] : ( $field['name'] ?? '' ) ), 'icon' => $item['icon'] ];
        }
        $registry = [];
        foreach ( $member_types as $type ) {
            if ( is_array( $type ) && is_string( $type['id'] ?? null ) ) $registry[ $type['id'] ] = $type['label'] ?? $type['id'];
        }
        $types = [];
        foreach ( $composition['member_types'] as $type ) {
            if ( array_key_exists( $type['slug'], $registry ) ) $types[] = [ 'slug' => $type['slug'], 'label' => self::plain( '' !== $type['label'] ? $type['label'] : $registry[ $type['slug'] ] ) ];
        }
        $schema = [ 'schema_version' => 1, 'filters' => $filters, 'details' => $details, 'member_types' => $types, 'defaults' => $composition['defaults'] ];
        if ( $admin ) $schema['mention_targets'] = self::mention_targets( $composition, $fields, $filters );
        // Include configuration/rules and catalogue drift without disclosing their metadata.
        $encoded = json_encode( [ $composition, $catalogue, $member_types, $logged_in, $schema ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $encoded ) ) return new WP_Error( 'directory_configuration_invalid', 'Directory configuration is unavailable.', [ 'status' => 503 ] );
        $schema['revision'] = hash( 'sha256', $encoded );
        return $schema;
    }

    /** @return array<array-key,int>|null A numeric answer is an integer key. */
    private static function observed_counts( $values ): ?array {
        if ( ! is_array( $values ) ) return null;
        $counts = [];
        foreach ( $values as $key => $entry ) {
            // Either answers, or how many people gave each: answer => count.
            if ( ! is_string( $entry ) && ! is_int( $entry ) ) return null;
            [ $value, $count ] = is_string( $entry ) ? [ $entry, 1 ] : [ $key, $entry ];
            if ( '' !== $value && $count > 0 ) $counts[ $value ] = $count;
        }
        return $counts;
    }

    /** @param list<array{value:string,label:string}> $options */
    public static function sort_options( array $options, ?string $locale = null ): array {
        usort( $options, static function( array $left, array $right ) use ( $locale ): int {
            $compared = self::compare_labels( $left['label'], $right['label'], $locale );
            return 0 !== $compared ? $compared : self::compare_labels( $left['value'], $right['value'], $locale );
        } );
        return $options;
    }

    public static function compare_labels( string $left, string $right, ?string $locale = null ): int {
        static $collators = [];
        if ( class_exists( 'Collator' ) ) {
            $key = null !== $locale && '' !== $locale ? $locale : 'en_US';
            try {
                $collators[ $key ] ??= new Collator( $key );
                $compared = $collators[ $key ]->compare( $left, $right );
                if ( is_int( $compared ) ) return $compared;
            } catch ( Throwable $error ) {
            }
        }
        return strcasecmp( $left, $right );
    }

    /** @return list<array{id:string,label:string,kind:string,icon:string}> */
    public static function mention_targets( array $composition, array $fields, array $filters, ?callable $translate = null ): array {
        $targets = [];
        $seen = [];
        $detail_icons = [];
        foreach ( $composition['details'] ?? [] as $detail ) {
            if ( is_array( $detail ) && is_string( $detail['field_key'] ?? null ) && is_string( $detail['icon'] ?? null ) ) {
                $detail_icons[ $detail['field_key'] ] = $detail['icon'];
            }
        }
        foreach ( $filters as $filter ) {
            $field = $fields[ $filter['field_key'] ] ?? null;
            $role = is_array( $field ) ? ( $field['semantic_role'] ?? null ) : null;
            if ( ! is_string( $role ) || ! isset( self::MENTION_ROLES[ $role ] ) ) continue;
            $kind = self::MENTION_ROLES[ $role ];
            $icon = $detail_icons[ $filter['field_key'] ] ?? self::MENTION_ICONS[ $kind ];
            foreach ( $filter['options'] as $option ) {
                $id = $kind . ':' . $option['value'];
                if ( isset( $seen[ $id ] ) ) continue;
                $seen[ $id ] = true;
                $targets[] = [ 'id' => $id, 'label' => $option['label'], 'kind' => $kind, 'icon' => $icon ];
            }
        }
        foreach ( $composition['value_rules'] ?? [] as $rule ) {
            foreach ( $rule['badges'] ?? [] as $badge ) {
                $id = 'badge:' . $badge['id'];
                if ( isset( $seen[ $id ] ) ) continue;
                $seen[ $id ] = true;
                $label = self::plain( $badge['label'] );
                $targets[] = [ 'id' => $id, 'label' => null === $translate ? $label : $translate( $label ), 'kind' => 'badge', 'icon' => $badge['icon'] ];
            }
        }
        return $targets;
    }

    public static function eligible( array $field, bool $logged_in, bool $filter = false ): bool {
        $eligible = $filter ? IARF_Directory_Configuration::filter_eligible( $field ) : IARF_Directory_Configuration::detail_eligible( $field );
        return $eligible
            && in_array( $field['visibility']['default_visibility'] ?? null, $logged_in ? [ 'public', 'loggedin' ] : [ 'public' ], true )
            && in_array( $field['visibility']['allow_custom_visibility'] ?? null, [ 'allowed', 'disabled' ], true );
    }

    public static function rules( array $composition ): array {
        $rules = [];
        foreach ( $composition['value_rules'] ?? [] as $rule ) $rules[ $rule['field_key'] ] = $rule;
        return $rules;
    }

    public static function value_label( string $value, array $field, array $rule ): string {
        foreach ( $rule['labels'] ?? [] as $mapping ) if ( is_string( $mapping['value'] ?? null ) && self::same_value( $value, $mapping['value'] ) ) return self::plain( $mapping['label'] );
        foreach ( $field['choices'] ?? [] as $choice ) if ( is_string( $choice['value'] ?? null ) && self::same_value( $value, $choice['value'] ) ) return self::plain( $choice['label'] ?? $value );
        return self::plain( $value );
    }

    /** @param list<string> $values */
    public static function is_excluded( string $value, array $values ): bool {
        foreach ( $values as $candidate ) if ( self::same_value( $value, $candidate ) ) return true;
        return false;
    }

    public static function same_value( string $left, string $right ): bool {
        return $left === $right || self::plain( $left ) === self::plain( $right );
    }

    public static function plain( string $value ): string {
        return trim( strip_tags( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
    }
}
