<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$service = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-polls-service.php' );
$core = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/polls-core.php' );
$privacy = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/privacy/class-personal-data-lifecycle.php' );
$controller = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/api/class-polls-controller.php' );
$write_ops = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-write-operations.php' );
$poll_edit = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-poll-edit.php' );

foreach ( [ 'service' => $service, 'core' => $core, 'privacy' => $privacy, 'controller' => $controller, 'write operations' => $write_ops, 'poll edit' => $poll_edit ] as $label => $source ) {
    if ( false === $source ) {
        fwrite( STDERR, "Could not read activity poll {$label}.\n" );
        exit( 1 );
    }
}

$tracking_insert = strpos( $service, "iarf_activity_poll_tracking',\n                [ 'poll_id' => \$poll_id, 'user_id' => \$user_id ]" );
$anonymous_vote_insert = strpos( $service, "'user_id' => \$is_anonymous ? 0 : \$user_id" );

$checks = [
    'anonymous ballots are final in the service' => str_contains( $service, 'Anonymous ballots are final and cannot be changed.' ),
    'vote writes reuse the canonical object visibility check' => str_contains( $service, '$visibility_check = $this->get_poll_response( $poll_id, $user_id )' )
        && str_contains( $service, 'if ( is_wp_error( $visibility_check ) ) return $visibility_check;' ),
    'submitted option ids are validated against the owning poll' => str_contains( $service, 'WHERE poll_id = %d AND id IN (' )
        && str_contains( $service, "invalid_selection" ),
    'ballot writes are transactional' => str_contains( $service, "START TRANSACTION" )
        && str_contains( $service, "ROLLBACK" )
        && str_contains( $service, "COMMIT" ),
    'anonymous participation fence is claimed before ballot choices' => false !== $tracking_insert
        && false !== $anonymous_vote_insert
        && $tracking_insert < $anonymous_vote_insert,
    'anonymous vote rows do not retain user identity' => str_contains( $service, "'user_id' => \$is_anonymous ? 0 : \$user_id" ),
    'response distinguishes respondents from selections' => str_contains( $service, "'selection_count' => \$selection_count" )
        && str_contains( $service, "'respondent_count' => \$respondent_count" ),
    'anonymous selections are not reconstructed for the voter' => str_contains( $service, "'user_selection' => \$poll->is_anonymous ? [] : \$user_votes" ),
    'anonymous editable state is suppressed in persisted poll metadata' => substr_count( $write_ops, "empty( \$poll_data['is_anonymous'] ) && ! empty( \$poll_data['allow_vote_change'] )" ) >= 1
        && str_contains( $poll_edit, "'allow_vote_change' => ! \$is_anonymous && " ),
    'activity poll transaction tables require InnoDB' => str_contains( $core, "IARF_ACTIVITY_POLLS_DB_VERSION = '1.6.0'" )
        && substr_count( $core, 'ENGINE=InnoDB $charset_collate' ) >= 5
        && str_contains( $core, '$transaction_tables_ready' ),
    'vote route declares poll and option ids' => str_contains( $controller, "'poll_id' => [" )
        && str_contains( $controller, "'option_ids' => [" )
        && str_contains( $controller, 'Every option must belong to poll_id.' ),
    'privacy export reports participation without reconstructing choices' => str_contains( $privacy, 'Anonymous activity poll participation' )
        && str_contains( $privacy, 'Not linked to this participation record.' ),
    'privacy erasure removes participation tracking' => 1 === preg_match( "/'name' => 'collab-activity-poll-tracking'[^\\n]*'erase' => 'delete'/", (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/config/personal-data-register.php' ) ),
];

$failures = array_keys( array_filter( $checks, static fn( bool $passed ): bool => ! $passed ) );
if ( $failures ) {
    fwrite( STDERR, "Activity poll anonymity contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Activity poll anonymity contract passed (' . count( $checks ) . " checks).\n";
