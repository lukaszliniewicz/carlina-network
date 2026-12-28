<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_LMS_Localization_Contract {
    public const ENTITY_TYPES = [ 'course', 'syllabus', 'attachment' ];
    public const WORKFLOW_STATES = [ 'draft', 'in_review', 'approved', 'published' ];

    public static function localized_text_is_present( $value ) {
        return '' !== trim( wp_strip_all_tags( html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
    }
}
