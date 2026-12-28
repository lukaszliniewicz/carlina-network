<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Stored profile answers, including single values and serialized multiple-choice elements. */
final class IARF_Directory_Answer_Match {
    /** @return list<string> The answers in one stored value, each once. */
    public static function given( array $field, string $stored ): array {
        $answers = maybe_unserialize( $stored );
        if ( 'multi_choice' !== ( $field['kind'] ?? null ) ) return is_string( $answers ) && '' !== $stored ? [ $stored ] : [];
        if ( ! is_array( $answers ) || ! array_is_list( $answers ) ) return [];
        return array_values( array_unique( array_filter( $answers, static fn( $answer ): bool => is_string( $answer ) && '' !== $answer ) ) );
    }

    /** @return list<string> The stored and human forms of one answer. */
    public static function forms( string $value ): array {
        $decoded = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $forms = [
            $value,
            $decoded,
            str_replace( '&', '&amp;', $decoded ),
            htmlspecialchars( $decoded, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ),
            htmlspecialchars( $decoded, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' ),
            strtr( $decoded, [ '&' => '&#38;', "'" => '&#039;', '"' => '&quot;', '<' => '&lt;', '>' => '&gt;' ] ),
            strtr( $decoded, [ '&' => '&#038;', "'" => '&#039;', '"' => '&quot;', '<' => '&lt;', '>' => '&gt;' ] ),
        ];
        return array_values( array_unique( array_filter( $forms, static fn( string $form ): bool => '' !== $form ) ) );
    }

    /** @param list<string> $answers @return list<string> */
    public static function answer_forms( array $answers ): array {
        $forms = [];
        foreach ( $answers as $answer ) foreach ( self::forms( (string) $answer ) as $form ) $forms[ $form ] = true;
        // A numeric answer comes back from an array key as a number.
        return array_map( 'strval', array_keys( $forms ) );
    }

    /** The exact serialized string element of a multiple-choice answer. */
    public static function element( string $value ): string {
        return 's:' . strlen( $value ) . ':"' . $value . '";';
    }

    /** @return list<string> LIKE patterns for the serialized element of one answer. */
    public static function patterns( string $value, $database ): array {
        $patterns = [];
        foreach ( self::forms( $value ) as $form ) {
            $element = self::element( $form );
            $like = is_object( $database ) && method_exists( $database, 'esc_like' )
                ? $database->esc_like( $element )
                : addcslashes( $element, '\\_%' );
            $patterns[] = '%' . $like . '%';
        }
        return array_values( array_unique( $patterns ) );
    }
}
