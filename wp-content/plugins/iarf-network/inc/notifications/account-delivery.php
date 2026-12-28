<?php
/**
 * Idempotent delivery for account lifecycle emails.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

function iarf_account_email_admin_recipient_id(): int {
	if ( ! function_exists( 'get_option' ) || ! function_exists( 'get_user_by' ) ) return 0;
	$email = get_option( 'admin_email' );
	if ( ! is_string( $email ) || '' === $email ) return 0;
	if ( function_exists( 'is_email' ) && ! is_email( $email ) ) return 0;
	$administrator = get_user_by( 'email', $email );
	return $administrator ? (int) $administrator->ID : 0;
}

function iarf_account_email_identity( $kind, $user_id, $recipient_id ) {
	if ( ! is_string( $kind ) || ! in_array( $kind, [ 'account_registration', 'account_registration_admin', 'account_registration_reviewer', 'account_approved' ], true ) ) {
		return false;
	}
	if (
		( ! is_int( $user_id ) && ( ! is_string( $user_id ) || ! preg_match( '/\A\d+\z/', $user_id ) ) )
		|| ( ! is_int( $recipient_id ) && ( ! is_string( $recipient_id ) || ! preg_match( '/\A\d+\z/', $recipient_id ) ) )
	) return false;

	$user_id = (int) $user_id;
	$recipient_id = (int) $recipient_id;
	if ( $user_id <= 0 || $recipient_id < 0 ) return false;

	if ( 'account_registration_admin' === $kind ) {
		$admin_recipient_id = iarf_account_email_admin_recipient_id();
		if ( 0 !== $recipient_id && $recipient_id !== $admin_recipient_id ) return false;
	} elseif ( 'account_registration_reviewer' === $kind ) {
		// A reviewer is never the applicant: the mail goes to that one person, named by the number.
		if ( $recipient_id <= 0 || $recipient_id === $user_id ) return false;
	} elseif ( $recipient_id <= 0 || $recipient_id !== $user_id ) {
		return false;
	}

	return [
		'kind'         => $kind,
		'user_id'      => $user_id,
		'recipient_id' => $recipient_id,
	];
}

function iarf_account_email_log_event( $event, $kind, $user_id ) {
	$allowed_events = [ 'delivery_failed', 'ledger_read_failed', 'producer_unavailable' ];
	if ( ! in_array( $event, $allowed_events, true ) ) return;
	if ( ! in_array( $kind, [ 'account_registration', 'account_registration_admin', 'account_registration_reviewer', 'account_approved' ], true ) ) return;

	error_log( sprintf(
		'iarf-network: account email event=%s kind=%s user=%d',
		$event,
		$kind,
		(int) $user_id
	) );
}

function iarf_account_email_lifecycle_allows( $kind, $user_id, $recipient_id = 0 ) {
	$user_id = (int) $user_id;
	if (
		$user_id <= 0
		|| ! function_exists( 'get_userdata' )
		|| ! function_exists( 'get_user_meta' )
		|| ! get_userdata( $user_id )
	) return false;
	if ( '1' === get_user_meta( $user_id, 'iarf_registration_incomplete', true ) ) return false;

	$status = function_exists( 'iarf_user_approval_status' )
		? iarf_user_approval_status( $user_id )
		: (string) get_user_meta( $user_id, 'iarf_approval_status', true );

	if ( 'account_registration_reviewer' === $kind ) {
		// The applicant is still waiting, and the reviewer is still a reviewer now, not only when the mail was first due.
		return 'pending' === $status
			&& (int) $recipient_id !== $user_id
			&& IARF_Sign_Up_Reviewers::may_review( (int) $recipient_id );
	}

	if ( in_array( $kind, [ 'account_registration', 'account_registration_admin' ], true ) ) {
		return 'pending' === $status;
	}

	return 'account_approved' === $kind && 'approved' === $status;
}

/**
 * Read a notification delivery row without exposing its transport error.
 *
 * @param array $identity Normalized account email identity.
 * @param bool  $db_error Set when the query could not be read.
 * @return array|null
 */
function iarf_account_email_read_ledger_row( $identity, &$db_error = false ) {
	global $wpdb;
	$db_error = false;

	if (
		! is_object( $wpdb )
		|| ! method_exists( $wpdb, 'get_row' )
		|| ! method_exists( $wpdb, 'prepare' )
		|| ! function_exists( 'iarf_notification_delivery_table' )
	) {
		$db_error = true;
		return null;
	}

	if ( property_exists( $wpdb, 'last_error' ) ) $wpdb->last_error = '';
	try {
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT status, attempts FROM %i
				 WHERE source_type = %s AND source_id = %d AND recipient_id = %d AND channel = %s
				 LIMIT 1",
				iarf_notification_delivery_table(),
				$identity['kind'],
				$identity['user_id'],
				$identity['recipient_id'],
				'email'
			)
		);
	} catch ( Throwable $error ) {
		$db_error = true;
		return null;
	}

	if ( property_exists( $wpdb, 'last_error' ) && '' !== (string) $wpdb->last_error ) {
		$db_error = true;
		return null;
	}
	if ( false === $row ) {
		$db_error = true;
		return null;
	}
	if ( ! is_object( $row ) ) return null;

	return [
		'status'   => (string) ( $row->status ?? '' ),
		'attempts' => (int) ( $row->attempts ?? 0 ),
	];
}

function iarf_account_email_status( $kind, $user_id, $recipient_id ): string {
	$identity = iarf_account_email_identity( $kind, $user_id, $recipient_id );
	if ( false === $identity ) return '';

	$db_error = false;
	$row = iarf_account_email_read_ledger_row( $identity, $db_error );
	if ( $db_error ) {
		iarf_account_email_log_event( 'ledger_read_failed', $identity['kind'], $identity['user_id'] );
		return '';
	}
	if ( ! is_array( $row ) || ! in_array( $row['status'], [ 'sent', 'failed', 'processing', 'skipped' ], true ) ) return '';

	return $row['status'];
}

function iarf_account_email_schedule_retry( $identity ) {
	if ( ! function_exists( 'iarf_notification_schedule_action' ) ) return;

	$db_error = false;
	$row = iarf_account_email_read_ledger_row( $identity, $db_error );
	if ( $db_error ) {
		iarf_account_email_log_event( 'ledger_read_failed', $identity['kind'], $identity['user_id'] );
		return;
	}
	if ( ! is_array( $row ) || 'failed' !== $row['status'] ) return;

	$attempts = (int) $row['attempts'];
	if ( $attempts < 1 || $attempts >= 5 ) return;
	$delay = min( 300 * ( 2 ** ( $attempts - 1 ) ), 3600 );
	iarf_notification_schedule_action(
		'iarf_retry_account_email',
		'account_registration_reviewer' === $identity['kind']
			? [ $identity['kind'], $identity['user_id'], $identity['recipient_id'] ]
			: [ $identity['kind'], $identity['user_id'] ],
		$delay
	);
}

function iarf_account_email_delivery( $kind, $user_id, $recipient_id, callable $send ): bool {
	$identity = iarf_account_email_identity( $kind, $user_id, $recipient_id );
	if ( false === $identity || ! iarf_account_email_lifecycle_allows( $identity['kind'], $identity['user_id'], $identity['recipient_id'] ) ) return false;

	$db_error = false;
	$previous_row = iarf_account_email_read_ledger_row( $identity, $db_error );
	if ( $db_error ) {
		iarf_account_email_log_event( 'ledger_read_failed', $identity['kind'], $identity['user_id'] );
		return false;
	}
	if ( is_array( $previous_row ) ) {
		if ( 'sent' === $previous_row['status'] ) return true;
		if ( 'skipped' === $previous_row['status'] ) return false;
	}
	if ( ! function_exists( 'iarf_notification_deliver_once' ) ) {
		iarf_account_email_log_event( 'delivery_failed', $identity['kind'], $identity['user_id'] );
		return false;
	}

	$delivery_result = iarf_notification_deliver_once(
		$identity['kind'],
		$identity['user_id'],
		$identity['recipient_id'],
		'email',
		static function() use ( $send ) {
			return true === call_user_func( $send );
		}
	);

	$status = iarf_account_email_status( $identity['kind'], $identity['user_id'], $identity['recipient_id'] );
	if ( 'failed' === $status ) {
		iarf_account_email_log_event( 'delivery_failed', $identity['kind'], $identity['user_id'] );
		iarf_account_email_schedule_retry( $identity );
	} elseif ( '' === $status && false === $delivery_result ) {
		iarf_account_email_log_event( 'delivery_failed', $identity['kind'], $identity['user_id'] );
	}

	return 'sent' === $status;
}

function iarf_retry_account_email( $kind, $user_id, $recipient_id = 0 ) {
	if ( ! is_string( $kind ) || ! in_array( $kind, [ 'account_registration', 'account_registration_admin', 'account_registration_reviewer', 'account_approved' ], true ) ) return false;
	// A reviewer's retry knows its recipient from the scheduled action; the others have one of their own.
	$recipient_id = 'account_registration_reviewer' === $kind
		? (int) $recipient_id
		: ( 'account_registration_admin' === $kind ? iarf_account_email_admin_recipient_id() : $user_id );
	$identity = iarf_account_email_identity( $kind, $user_id, $recipient_id );
	if ( false === $identity || ! iarf_account_email_lifecycle_allows( $identity['kind'], $identity['user_id'], $identity['recipient_id'] ) ) return false;

	$db_error = false;
	$row = iarf_account_email_read_ledger_row( $identity, $db_error );
	if ( $db_error ) {
		iarf_account_email_log_event( 'ledger_read_failed', $identity['kind'], $identity['user_id'] );
		return false;
	}
	if ( ! is_array( $row ) || 'failed' !== $row['status'] || (int) $row['attempts'] >= 5 ) return false;

	$producers = [
		'account_registration'       => 'iarf_send_pending_email',
		'account_registration_admin' => 'iarf_send_registration_admin_email',
		'account_approved'           => 'iarf_send_approval_welcome_email',
		'account_registration_reviewer' => 'iarf_send_sign_up_reviewer_email',
	];
	$producer = $producers[ $identity['kind'] ] ?? '';
	if ( '' === $producer || ! function_exists( $producer ) ) {
		iarf_account_email_log_event( 'producer_unavailable', $identity['kind'], $identity['user_id'] );
		return false;
	}

	// The reviewer's mail is one of many, so its producer also needs the one reviewer it goes to.
	if ( 'account_registration_reviewer' === $identity['kind'] ) {
		return call_user_func( $producer, $identity['user_id'], $identity['recipient_id'] );
	}

	return call_user_func( $producer, $identity['user_id'] );
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'iarf_retry_account_email', 'iarf_retry_account_email', 10, 3 );
	add_action( 'iarf_send_sign_up_reviewer_email', static function( $user_id, $reviewer_id ): void {
		iarf_send_sign_up_reviewer_email( (int) $user_id, (int) $reviewer_id );
	}, 10, 2 );
}
