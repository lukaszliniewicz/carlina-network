<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Member type labels shared by directory cards and member profiles. */
final class IARF_Member_Type_Labels {
    public static function for_member( int $user_id ): array {
        $types = bp_get_member_type( $user_id, false );
        if ( ! is_array( $types ) ) return [];
        $labels = [];
        foreach ( $types as $slug ) {
            $type = bp_get_member_type_object( $slug );
            if ( $type && ! empty( $type->show_label ) ) {
                $labels[] = $type->labels['singular_name'];
            }
        }
        return $labels;
    }
}
