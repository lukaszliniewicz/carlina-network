<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/profiles/class-profile-label-localiser.php';
require_once __DIR__ . '/class-directory-answer-match.php';
require_once __DIR__ . '/class-directory-value-rules.php';
require_once __DIR__ . '/class-directory-member-query.php';
require_once __DIR__ . '/class-directory-member-values.php';

/** Directory reads use one effective configuration snapshot per operation. */
final class IARF_Directory_Service {
    private $settings;
    private $reader;
    private $member_query;
    private ?IARF_Profile_Label_Localiser $localiser;

    /** @param IARF_Profile_Label_Localiser|null $localiser Labels in the reader's language; the request's when null. */
    public function __construct( $settings, $catalogue, $read_adapter = null, ?IARF_Profile_Label_Localiser $localiser = null, $member_query = null ) {
        $this->settings = $settings;
        $this->reader = $read_adapter ?? new IARF_Directory_Member_Values( $catalogue );
        $this->member_query = $member_query ?? new IARF_Directory_Member_Query();
        $this->localiser = $localiser;
    }

    public function schema(): array|WP_Error {
        $context = $this->context( true );
        return is_wp_error( $context ) ? $context : $context['schema'];
    }

    public function members( array $params ): array|WP_Error {
        $include = $params['include'] ?? '';
        if ( ! is_string( $include ) || ! in_array( $include, [ '', 'schema' ], true ) ) return $this->invalid();
        $include_schema = 'schema' === $include;
        $context = $this->context( $include_schema );
        if ( is_wp_error( $context ) ) return $context;
        $schema = $context['schema'];
        $page = $this->positive_integer( $params['page'] ?? 1 );
        $per_page = $this->positive_integer( $params['per_page'] ?? 20 );
        $sort = $params['sort'] ?? $schema['defaults']['sort'];
        $search = $params['search'] ?? '';
        if ( null === $page || null === $per_page || $per_page > 100 || ! is_string( $sort ) || ! in_array( $sort, [ 'active', 'newest', 'alphabetical' ], true )
            || ! is_string( $search ) || $this->length( $search ) > 200 ) return $this->invalid();
        $types = array_column( $schema['member_types'], 'slug' );
        $type = $params['member_type'] ?? '';
        if ( ! is_string( $type ) || ( '' !== $type && ! in_array( $type, $types, true ) ) ) return $this->invalid();
        $filters = $params['filters'] ?? [];
        if ( ! is_array( $filters ) || ( [] !== $filters && array_is_list( $filters ) ) ) return $this->filter_unavailable();
        // Without BuddyPress's own answer to who may see what, nobody is found by an answer.
        if ( [] !== $filters && ! function_exists( 'bp_xprofile_get_hidden_fields_for_user' ) ) return $this->filter_unavailable();
        $available = array_column( $schema['filters'], null, 'field_key' );
        $rules = IARF_Directory_Schema::rules( $context['composition'] );
        $query = [ 'relation' => 'AND' ];
        $answers_by_key = [];
        foreach ( $filters as $raw_key => $value ) {
            if ( ! is_string( $raw_key ) ) return $this->filter_unavailable();
            $key = $raw_key;
            if ( ! array_key_exists( $key, $available ) && $include_schema ) {
                foreach ( $schema['filters'] as $filter ) {
                    if ( is_string( $filter['url_alias'] ?? null ) && $filter['url_alias'] === $raw_key ) {
                        $key = $filter['field_key'];
                        break;
                    }
                }
            }
            if ( ! array_key_exists( $key, $available ) ) return $this->filter_unavailable();
            $answers = $this->answers( $value );
            if ( null === $answers ) return $this->filter_unavailable();
            if ( [] === $answers ) continue;
            if ( isset( $answers_by_key[ $key ] ) ) {
                if ( $answers_by_key[ $key ] === $answers ) continue;
                return $this->filter_unavailable();
            }
            foreach ( $answers as $answer ) {
                if ( IARF_Directory_Schema::is_excluded( $answer, $rules[ $key ]['excluded_values'] ?? [] ) ) return $this->filter_unavailable();
            }
            $answers_by_key[ $key ] = $answers;
            $field = $context['catalogue']['fields'][ $key ] ?? null;
            if ( ! is_array( $field ) ) return $this->filter_unavailable();
            $field_id = $field['source']['field_id'] ?? null;
            if ( ! is_int( $field_id ) || $field_id < 1 ) return $this->filter_unavailable();
            if ( 'multi_choice' === ( $field['kind'] ?? null ) ) {
                $query[] = [ 'field' => $field_id, 'value' => $answers, 'compare' => 'LIKE' ];
                continue;
            }
            $values = IARF_Directory_Answer_Match::answer_forms( $answers );
            if ( 1 === count( $values ) ) $query[] = [ 'field' => $field_id, 'value' => $values[0], 'compare' => '=' ];
            else $query[] = [ 'field' => $field_id, 'value' => $values, 'compare' => 'IN' ];
        }
        if ( 1 === count( $query ) ) $query = [];
        $native = [ 'page' => $page, 'per_page' => $per_page, 'type' => $sort, 'search' => $search, 'context' => 'view', 'populate_extras' => false ];
        if ( '' !== $type ) $native['member_type'] = $type;
        $result = $this->member_query->members( $native, $query );
        if ( is_wp_error( $result ) ) return $result;
        if ( ! is_array( $result['items'] ?? null ) || ! is_int( $result['total'] ?? null ) || ! is_int( $result['total_pages'] ?? null ) ) return $this->unavailable();
        $members = [];
        foreach ( $result['items'] as $member ) {
            if ( is_array( $member ) && (int) ( $member['id'] ?? 0 ) >= 1 ) $members[] = $member;
        }
        $fields_for_values = $this->projection_fields( $context );
        $member_ids = array_values( array_unique( array_map( 'intval', array_column( $members, 'id' ) ) ) );
        $values_by_member = ( [] === $member_ids || [] === $fields_for_values ) ? [] : $this->reader->values_for( $member_ids, $fields_for_values );
        if ( ! is_array( $values_by_member ) ) $values_by_member = [];
        $items = [];
        foreach ( $members as $member ) {
            $member['_field_values'] = $values_by_member[ (int) $member['id'] ] ?? [];
            $items[] = $this->project( $member, $context );
        }
        $response = [ 'items' => $items, 'total' => $result['total'], 'page' => $page, 'per_page' => $per_page, 'total_pages' => $result['total_pages'] ];
        if ( $include_schema ) $response['schema'] = $schema;
        return $response;
    }

    /** @return list<string>|null Null when the answer list is invalid. */
    private function answers( $value ): ?array {
        if ( is_string( $value ) ) {
            if ( $this->length( $value ) > 200 ) return null;
            return '' === $value ? [] : [ $value ];
        }
        if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > 20 ) return null;
        $answers = [];
        foreach ( $value as $answer ) {
            if ( ! is_string( $answer ) || '' === $answer || $this->length( $answer ) > 200 ) return null;
            if ( ! in_array( $answer, $answers, true ) ) $answers[] = $answer;
        }
        return $answers;
    }

    private function projection_fields( array $context ): array {
        $composition = $context['composition'];
        $fields = $context['catalogue']['fields'];
        $rules = IARF_Directory_Schema::rules( $composition );
        $keys = array_column( $context['schema']['details'], 'field_key' );
        if ( is_string( $composition['summary_field'] ) ) $keys[] = $composition['summary_field'];
        foreach ( $rules as $key => $rule ) if ( [] !== $rule['badges'] ) $keys[] = $key;
        $out = [];
        foreach ( array_unique( $keys ) as $key ) {
            $field = $fields[ $key ] ?? null;
            if ( ! is_array( $field ) || ! IARF_Directory_Schema::eligible( $field, $context['logged_in'] ) ) continue;
            $out[ $key ] = $field;
        }
        return $out;
    }

    private function context( bool $include_options ): array|WP_Error {
        $context = $this->settings->current();
        if ( is_wp_error( $context ) ) return $context;
        if ( ! is_array( $context['catalogue']['fields'] ?? null ) || ! is_array( $context['composition'] ?? null ) || ! is_array( $context['member_types'] ?? null ) ) return new WP_Error( 'directory_configuration_invalid', 'Directory configuration is unavailable.', [ 'status' => 503 ] );
        $viewer_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $logged_in = $viewer_id > 0;
        $admin = $logged_in && (
            ( function_exists( 'iarf_user_is_site_administrator' ) && iarf_user_is_site_administrator( $viewer_id ) )
            || ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) )
        );
        $fields = $context['catalogue']['fields'];
        $eligible_fields = [];
        foreach ( $context['composition']['filters'] as $item ) {
            $key = is_array( $item ) ? ( $item['field_key'] ?? null ) : null;
            if ( ! is_string( $key ) ) continue;
            $field = $fields[ $key ] ?? null;
            if ( is_array( $field ) && IARF_Directory_Schema::eligible( $field, $logged_in, true ) ) $eligible_fields[ $key ] = $field;
        }
        $observed = [];
        $effective_composition = $context['composition'];
        if ( $include_options ) {
            $unavailable = [];
            if ( method_exists( $this->reader, 'observed_counts' ) ) {
                $observed_results = [] === $eligible_fields ? [] : $this->reader->observed_counts( $eligible_fields );
            } else {
                $observed_results = [] === $eligible_fields ? [] : $this->reader->observed_fields( $eligible_fields );
                foreach ( $observed_results as $key => $values ) {
                    if ( is_wp_error( $values ) || ! is_array( $values ) ) continue;
                    $counts = [];
                    foreach ( $values as $value ) if ( is_string( $value ) && '' !== $value ) $counts[ $value ] = 1;
                    $observed_results[ $key ] = $counts;
                }
            }
            if ( ! is_array( $observed_results ) ) $observed_results = [];
            foreach ( $eligible_fields as $key => $field ) {
                $values = $observed_results[ $key ] ?? null;
                if ( is_wp_error( $values ) || ! is_array( $values ) ) $unavailable[ $key ] = true;
                else $observed[ $key ] = $values;
            }
            $effective_composition['filters'] = array_values( array_filter( $effective_composition['filters'], static fn( $filter ) => ! isset( $unavailable[ $filter['field_key'] ] ) ) );
        } else {
            foreach ( $eligible_fields as $key => $field ) $observed[ $key ] = [];
        }
        $schema = IARF_Directory_Schema::compile( $effective_composition, $context['catalogue'], $context['member_types'], $logged_in, $observed, $admin );
        if ( is_wp_error( $schema ) ) return $schema;
        $context['localiser'] = $this->localiser ?? IARF_Profile_Label_Localiser::for_request();
        $context['schema'] = $this->localise_schema( $schema, $context );
        $context['logged_in'] = $logged_in;
        $context['admin'] = $admin;
        return $context;
    }

    /** Labels in the reader's language; values, aliases and the revision stay as compiled. */
    private function localise_schema( array $schema, array $context ): array {
        $localiser = $context['localiser'];
        $fields = $context['catalogue']['fields'];
        $rules = IARF_Directory_Schema::rules( $context['composition'] );
        $locale = $localiser->active()
            ? $localiser->language()
            : ( function_exists( 'determine_locale' ) ? (string) determine_locale() : 'en_US' );
        if ( $localiser->active() ) {
            foreach ( $schema['filters'] as $index => $filter ) {
                $key = $filter['field_key'];
                $schema['filters'][ $index ]['label'] = $localiser->text( $filter['label'] );
                foreach ( $filter['options'] as $option_index => $option ) {
                    $schema['filters'][ $index ]['options'][ $option_index ]['label'] = $this->value_label( $option['value'], $fields[ $key ], $rules[ $key ] ?? [], $localiser );
                }
            }
            foreach ( [ 'details', 'member_types' ] as $list ) {
                foreach ( $schema[ $list ] as $index => $item ) $schema[ $list ][ $index ]['label'] = $localiser->text( $item['label'] );
            }
        }
        foreach ( $schema['filters'] as $index => $filter ) {
            $schema['filters'][ $index ]['options'] = IARF_Directory_Schema::sort_options( $filter['options'], $locale );
        }
        if ( array_key_exists( 'mention_targets', $schema ) ) {
            $schema['mention_targets'] = IARF_Directory_Schema::mention_targets(
                $context['composition'],
                $fields,
                $schema['filters'],
                static fn( string $label ): string => $localiser->text( $label )
            );
        }
        return $schema;
    }

    /** A value's directory label, translated only when it is a declared rule label or choice. */
    private function value_label( string $value, array $field, array $rule, IARF_Profile_Label_Localiser $localiser ): string {
        $label = IARF_Directory_Schema::value_label( $value, $field, $rule );
        if ( ! $localiser->active() ) return $label;
        foreach ( $rule['labels'] ?? [] as $mapping ) if ( is_string( $mapping['value'] ?? null ) && IARF_Directory_Schema::same_value( $value, $mapping['value'] ) ) return $localiser->text( $label );
        $choice = $localiser->choice_label( $value, $field );
        return null === $choice ? $label : IARF_Directory_Schema::plain( $choice );
    }

    private function project( array $member, array $context ): array {
        $composition = $context['composition'];
        $fields = $context['catalogue']['fields'];
        $rules = IARF_Directory_Schema::rules( $composition );
        $values = $member['_field_values'] ?? [];
        $details = [];
        foreach ( $context['schema']['details'] as $detail ) {
            $key = $detail['field_key'];
            $labels = $this->labels( $values[ $key ] ?? [], $fields[ $key ], $rules[ $key ] ?? [], $context['localiser'] );
            if ( [] !== $labels ) $details[] = $detail + [ 'value' => implode( ', ', $labels ) ];
        }
        $summary_key = $composition['summary_field'];
        $summary = is_string( $summary_key ) && isset( $values[ $summary_key ] ) ? implode( ', ', $this->labels( $values[ $summary_key ], $fields[ $summary_key ], $rules[ $summary_key ] ?? [], $context['localiser'] ) ) : '';
        $badges = IARF_Directory_Value_Rules::badges( $rules, $values, $context['localiser'] );
        $display = $member['member_types_display'] ?? [];
        if ( ! is_array( $display ) ) $display = [];
        $item = [ 'id' => (int) $member['id'], 'name' => IARF_Directory_Schema::plain( (string) ( $member['name'] ?? '' ) ), 'slug' => (string) ( $member['slug'] ?? '' ),
            'mention_name' => (string) ( $member['mention_name'] ?? '' ),
            'member_types_display' => array_values( array_map( static fn( string $label ): string => $context['localiser']->text( IARF_Directory_Schema::plain( $label ) ), array_filter( $display, 'is_string' ) ) ),
            'directory_details' => $details, 'directory_summary' => $summary, 'directory_badges' => $badges ];
        $avatars = [];
        if ( is_array( $member['avatar_urls'] ?? null ) ) {
            foreach ( [ 'full', 'thumb' ] as $size ) if ( is_string( $member['avatar_urls'][ $size ] ?? null ) ) $avatars[ $size ] = $member['avatar_urls'][ $size ];
        }
        $item['avatar_urls'] = $avatars;
        if ( is_string( $member['avatar'] ?? null ) ) $item['avatar'] = $member['avatar'];
        return $item;
    }

    private function labels( array $values, array $field, array $rule, IARF_Profile_Label_Localiser $localiser ): array {
        $labels = [];
        foreach ( $values as $value ) {
            if ( ! is_string( $value ) || IARF_Directory_Schema::is_excluded( $value, $rule['excluded_values'] ?? [] ) ) continue;
            $label = $this->value_label( $value, $field, $rule, $localiser );
            if ( '' !== $label ) $labels[] = $label;
        }
        return array_values( array_unique( $labels ) );
    }

    private function positive_integer( mixed $value ): ?int {
        if ( is_int( $value ) && $value > 0 ) return $value;
        if ( is_string( $value ) && 1 === preg_match( '/\A[1-9][0-9]*\z/D', $value ) && strlen( $value ) < 10 ) return (int) $value;
        return null;
    }
    private function length( string $value ): int { return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : ( false === ( $length = preg_match_all( '/./us', $value, $matches ) ) ? PHP_INT_MAX : $length ); }
    private function invalid(): WP_Error { return new WP_Error( 'directory_invalid_parameter', 'Directory request is invalid.', [ 'status' => 400 ] ); }
    private function filter_unavailable(): WP_Error { return new WP_Error( 'directory_filter_unavailable', 'Directory filter is unavailable.', [ 'status' => 400 ] ); }
    private function unavailable(): WP_Error { return new WP_Error( 'directory_read_unavailable', 'Directory member data is unavailable.', [ 'status' => 503 ] ); }
}
