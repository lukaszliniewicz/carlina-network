<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-directory-schema.php';
require_once dirname( __DIR__ ) . '/profiles/class-profile-label-localiser.php';

/** Badges and status answers from configured directory value rules. */
final class IARF_Directory_Value_Rules {
    /** @param array<string, array> $rules @param array<string, list<string>> $values */
    public static function badges( array $rules, array $values, IARF_Profile_Label_Localiser $localiser ): array {
        $badges = [];
        foreach ( $rules as $key => $rule ) {
            foreach ( $rule['badges'] as $badge ) {
                if ( in_array( $badge['value'], $values[ $key ] ?? [], true ) && ! isset( $badges[ $badge['id'] ] ) ) {
                    $badges[ $badge['id'] ] = [
                        'id'    => $badge['id'],
                        'label' => $localiser->text( IARF_Directory_Schema::plain( $badge['label'] ) ),
                        'icon'  => $badge['icon'],
                    ];
                }
            }
        }
        return array_values( $badges );
    }

    /** @param list<string> $values */
    public static function is_status( array $rule, array $values ): bool {
        if ( [] === $values ) return false;
        foreach ( $values as $value ) {
            if ( ! in_array( $value, $rule['excluded_values'] ?? [], true ) ) return false;
        }
        return true;
    }
}
