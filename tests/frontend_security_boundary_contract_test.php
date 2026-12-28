<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$read = static function ( string $path ) use ( $root ): string {
    $contents = file_get_contents( $root . '/' . $path );
    if ( false === $contents ) {
        fwrite( STDERR, "FAIL: could not read {$path}\n" );
        exit( 1 );
    }
    return $contents;
};

function frontend_security_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['frontend_security_test_passes'] = $passes;
}

$course_projection = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php' );
$unit_progression = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-unit-progression.php' );
$lms_api_controller = $read( 'wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php' );
$course_preview = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-preview-service.php' );
$roster_controller = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-roster-controller.php' );
$users = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-users-controller.php' );
$subscriptions = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-subscriptions-controller.php' );
$calendar_main = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/src/js/main.js' );
$display = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-display.php' );
$image_import = $read( 'wp-content/plugins/iarf-network/inc/services/class-image-import-service.php' );

// The projection sets the derived manual Zoom aliases on every item, then
// removes them per viewer. Content viewers still receive them by design
// (including anonymous readers of public-access courses); these checks pin
// every guard that strips them for everyone else. What a share link opens is
// exercised in lms_share_access_test.php and lms_share_link_reads_test.php.
frontend_security_assert(
    str_contains( $unit_progression, "'zoom_join_url', 'zoom_passcode', 'manual_zoom_url', 'manual_zoom_passcode'" )
        && str_contains( $unit_progression, 'foreach ( self::STRIP_FIELDS as $field ) unset( $item->{$field} );' )
        && 1 === preg_match( '/if \( ! \$can_view_content && ! \( \$share && \$share->opens_row\( \$item->id \) \) \) \{[^{}]*IARF_LMS_Unit_Progression::strip_item_content\( \$item \);\s*\} elseif/', $course_projection ),
    'items for a viewer without content rights lose all four Zoom join fields'
);
frontend_security_assert(
    str_contains( $unit_progression, 'if ( null !== $lock ) self::strip_item_content( $item );' )
        && str_contains( $unit_progression, 'if ( null !== $lock ) self::strip_item_content( $occurrence );' )
        && str_contains( $course_projection, "IARF_LMS_Unit_Progression::apply_locks_to_tree( (array) \$course->syllabus, \$progression_assess['locks'] );" ),
    'locked units and their occurrences are stripped through apply_locks_to_tree'
);
frontend_security_assert(
    str_contains( $lms_api_controller, "'zoom_passcode', 'manual_zoom_url', 'manual_zoom_passcode'," )
        && str_contains( $lms_api_controller, 'foreach ( $provider_fields as $field ) unset( $item->{$field} );' )
        && str_contains( $lms_api_controller, '$this->redact_translator_provider_fields( $course );' ),
    'translator responses remove both derived manual Zoom aliases'
);
frontend_security_assert(
    str_contains( $course_preview, "'manual_zoom_url', 'manual_zoom_passcode'," )
        && str_contains( $course_preview, 'foreach ( $denied as $field ) unset( $node->{$field} );' )
        && 1 === preg_match( '/if \( ! \$can_manage_preview \) \{\s*\$preview_helper->redact_grantee_preview\( \$course \);/', $course_projection ),
    'draft-preview grantee responses remove both derived manual Zoom aliases'
);
$upcoming_sessions_start = strpos( $course_projection, '$sessions[] = [' );
$upcoming_sessions_end = false === $upcoming_sessions_start ? false : strpos( $course_projection, '];', $upcoming_sessions_start );
$upcoming_sessions_list = false === $upcoming_sessions_start || false === $upcoming_sessions_end
    ? ''
    : substr( $course_projection, $upcoming_sessions_start, $upcoming_sessions_end - $upcoming_sessions_start );
frontend_security_assert(
    '' !== $upcoming_sessions_list
        && str_contains( $upcoming_sessions_list, "'session_id'" )
        && str_contains( $upcoming_sessions_list, "'occurrence_id'" )
        && str_contains( $upcoming_sessions_list, "'duration_minutes'" )
        && false === stripos( $upcoming_sessions_list, 'zoom' ),
    'catalogue upcoming sessions are an allow-list carrying no Zoom field'
);
frontend_security_assert(
    str_contains( $roster_controller, "unset( \$data['edit_token'] );" )
        && str_contains( $roster_controller, "\$participant['email']" )
        && str_contains( $roster_controller, "\$participant['telephone']" ),
    'roster item projections recursively remove authorization tokens and public contact fields'
);
frontend_security_assert(
    str_contains( $roster_controller, '$participant_projection = $this->project_roster_item_for_response(' )
        && str_contains( $roster_controller, "\$period['participants'] = \$participant_projection['participants'] ?? array();" ),
    'compact roster context applies the same manager-aware participant contact projection'
);
frontend_security_assert(
    str_contains( $roster_controller, "unset( \$data['share_token'], \$data['contact_email'] );" )
        && str_contains( $roster_controller, "\$data['share_url'] = null;" ),
    'non-manager roster projections remove share credentials and contact email'
);
frontend_security_assert(
    str_contains( $roster_controller, "'enum' => array('Planned', 'Needs Speaker', 'Confirmed', 'Cancelled')" ),
    'roster status is constrained at the REST write boundary'
);
frontend_security_assert(
    str_contains( $users, "\$can_view_email = current_user_can('manage_options');" )
        && str_contains( $users, ": array('display_name')" )
        && str_contains( $users, "array('display_name', 'user_email', 'user_login')" )
        && str_contains( $users, "if (\$can_view_email) \$result['user_email']" ),
    'only administrators can search by or receive calendar user email addresses'
);
frontend_security_assert(
    substr_count( $subscriptions, "'permission_callback' => array(\$this, 'authenticated_permission_check')" ) === 4
        && ! preg_match( "/CREATABLE[^\\n]+permission_callback' => '__return_true'/", $subscriptions )
        && ! str_contains( $subscriptions, "sanitize_email(\$params['email'])" )
        && ! str_contains( $subscriptions, "sanitize_email(\$request['email'])" ),
    'all notification writes require authentication and ignore caller-supplied email identity'
);
frontend_security_assert(
    substr_count( $calendar_main, 'if ( this.requireNotificationLogin() ) {' ) === 3
        && ! preg_match( '/\\n\\s*email:\\s*form\\.querySelector/', $calendar_main ),
    'the calendar UI blocks anonymous notification writes and does not submit an email authority key'
);
frontend_security_assert(
    substr_count( $display, 'esc_attr(wp_json_encode($atts))' ) === 2
        && ! str_contains( $display, 'data-atts=\'<?php echo json_encode($atts); ?>\'' ),
    'shortcode JSON is attribute-encoded in both renderers'
);
frontend_security_assert(
    str_contains( $image_import, 'get_public_resource( $url' )
        && str_contains( $image_import, "'content_types'     => [ 'image/*' ]" )
        && ! str_contains( $image_import, 'wp_safe_remote_get( $url' ),
    'remote image import uses the redirect-aware DNS-pinned transport'
);

echo 'Frontend security-boundary contract tests passed (' . (int) $GLOBALS['frontend_security_test_passes'] . " assertions).\n";
