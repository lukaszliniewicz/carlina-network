<?php
/** Source-level adoption checks for the duplicate-prone Network write paths. */
declare( strict_types=1 );

function idempotency_adoption_assert( $condition, $message ) { if ( ! $condition ) { fwrite( STDERR, "Idempotency adoption test failed: {$message}\n" ); exit( 1 ); } }
$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
$activity_trait = file_get_contents( $root . 'services/activity/traits/trait-activity-write-operations.php' );
$activity_service = file_get_contents( $root . 'services/class-activity-service.php' );
$message_controller = file_get_contents( $root . 'api/class-messaging-controller.php' );
$message_service = file_get_contents( $root . 'services/class-messaging-service.php' );
$meeting_controller = file_get_contents( $root . 'api/class-meetings-controller.php' );
$meeting_service = file_get_contents( $root . 'services/class-meetings-service.php' );
$meeting_creation = file_get_contents( $root . 'services/class-meeting-creation-service.php' );
$meeting_store = file_get_contents( $root . 'services/class-meeting-creation-operation-store.php' );
$roster_controller = file_get_contents( $root . 'modules/events/calendar/includes/rest-api/class-iarf-cal-rest-roster-controller.php' );

idempotency_adoption_assert( str_contains( $activity_trait, 'key_from_request' ) && str_contains( $activity_trait, 'begin_activity_idempotency' ) && str_contains( $activity_trait, 'checkpoint_activity_idempotency' ) && str_contains( $activity_trait, 'complete_activity_idempotency' ), 'activity creation adopts durable claim/checkpoint/replay/complete path' );
idempotency_adoption_assert( str_contains( $activity_trait, '$idempotency_primary_created = false' ) && str_contains( $activity_trait, 'finally' ) && str_contains( $activity_trait, 'if ( ! $idempotency_primary_created )' ), 'activity releases every pre-primary failure through one lifecycle guard' );
idempotency_adoption_assert( str_contains( $activity_service, 'legacy activity-meta lookup') && str_contains( $activity_service, 'IARF_Request_Idempotency_Store' ), 'activity keeps backward replay bridge while new writes use ledger' );
idempotency_adoption_assert( strpos( $activity_trait, 'release_activity_idempotency( $idempotency_claim );' ) < strpos( $activity_trait, "return new WP_Error( 'rate_limited'" ), 'activity rate-limit rejection releases its fresh pre-effect claim' );
idempotency_adoption_assert( str_contains( $message_controller, 'Idempotency-Key' ) && str_contains( $message_service, "POST:/iarf/v1/messages" ), 'message route discovers header/body idempotency and claims canonical operation' );
$message_checkpoint = strpos( $message_service, '->checkpoint( $idempotency_claim, $response, 200 )' );
$message_socket = false === $message_checkpoint ? false : strpos( $message_service, "iarf_publish_socket_event('new_message'", $message_checkpoint );
idempotency_adoption_assert( false !== $message_checkpoint && false !== $message_socket && $message_checkpoint < $message_socket && str_contains( $message_service, '->complete( $idempotency_claim, $response, 200 )' ), 'message primary row is checkpointed before realtime/notification effects and later promoted' );
// Meeting creation keeps its retry identity in the creation operation store. Replays
// without duplicate provider effects, including Zoom reuse, are exercised in
// meeting_creation_operation_test.php.
idempotency_adoption_assert( str_contains( $meeting_controller, 'key_from_request' ) && str_contains( $meeting_service, 'IARF_Request_Idempotency_Store::validate_key' ) && str_contains( $meeting_service, "'key' => \$idempotency_key" ) && str_contains( $meeting_service, 'IARF_Meeting_Creation_Service' ), 'meeting creation validates the caller key and hands it to the creation operation' );
idempotency_adoption_assert( str_contains( $meeting_store, "hash( 'sha256', \$actor_id . '|' . \$group_id . '|' . \$identity )" ) && str_contains( $meeting_store, 'UNIQUE KEY request_hash (request_hash)' ) && str_contains( $meeting_store, "'idempotency_conflict'" ), 'meeting retry identity is unique per actor and group and rejects changed input' );
idempotency_adoption_assert( str_contains( $meeting_creation, '->checkpoint(' ), 'meeting creation records provider steps in its operation checkpoint' );
idempotency_adoption_assert( str_contains( $roster_controller, "'POST:/iarf-cal/v1/rosters/' . \$roster_id . '/generate'" ), 'roster generation claims a route-scoped durable retry identity' );
idempotency_adoption_assert( str_contains( $roster_controller, "'POST:/iarf-cal/v1/rosters/' . \$roster_id . '/assignments'" ), 'roster manager assignment claims a route-scoped durable retry identity' );
idempotency_adoption_assert( str_contains( $roster_controller, 'complete_roster_idempotency' ) && str_contains( $roster_controller, 'release_roster_idempotency' ), 'roster writes complete successful responses and release failed pre-effect claims' );

echo "Request idempotency adoption contract tests passed.\n";
