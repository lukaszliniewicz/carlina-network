<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/identity/class-email-challenge.php';
require_once __DIR__ . '/class-address-confirmation-page.php';

/**
 * Proof of the e-mail address for sign-ups made while the check is on.
 *
 * A new account waits unapproved with an unconfirmed address. One mail carries one link. The link's token is random,
 * only its hash is stored with an expiry, and the account it opens is the one it was issued for. Confirming is done
 * by the link page's button; this class does the state changes and the mails that follow them.
 */
final class IARF_Address_Confirmation {
	public const STATE_META     = 'iarf_address_state';
	public const LINK_META      = 'iarf_address_link';
	public const CONFIRMED_META = 'iarf_address_confirmed_at';
	public const NOTIFY_META    = 'iarf_registration_notifications';
	public const LINK_SECONDS   = 172800;
	public const RESEND_LIMIT   = 3;
	public const RESEND_WINDOW  = 3600;
	public const NOTICE_WINDOW  = 3600;
	public const OVERDUE_DAYS   = 14;

	/** The meta of an account whose address is waiting: unapproved until its link is opened. */
	public static function pending_meta( string $notifications ): array {
		return [ 'iarf_approval_status' => 'pending', self::STATE_META => 'unconfirmed', self::NOTIFY_META => $notifications ];
	}

	/** The approval status an account gets at activation: pending under a manual review or while the address check holds it. */
	public static function expected_status( string $approval_mode, bool $address_check ): string {
		return ( 'manual' === $approval_mode || $address_check ) ? 'pending' : 'approved';
	}

	/** 'unconfirmed', 'confirmed', or '' for an account that never had the check. */
	public static function state( int $user_id ): string {
		$state = (string) get_user_meta( $user_id, self::STATE_META, true );
		return in_array( $state, [ 'unconfirmed', 'confirmed' ], true ) ? $state : '';
	}

	public static function awaiting( int $user_id ): bool {
		return 'unconfirmed' === self::state( $user_id );
	}

	/**
	 * Stores a fresh link, replacing any earlier one, and returns its token for the mail.
	 *
	 * @return string|WP_Error
	 */
	public static function issue_link( int $user_id ): string|WP_Error {
		if ( ! self::awaiting( $user_id ) ) {
			return new WP_Error( 'address_not_awaiting', 'This address does not need confirming.' );
		}
		$token  = IARF_Email_Challenge::token();
		$record = IARF_Email_Challenge::record( $token, time() + self::LINK_SECONDS );
		update_user_meta( $user_id, self::LINK_META, $record );
		if ( get_user_meta( $user_id, self::LINK_META, true ) !== $record ) {
			return new WP_Error( 'address_link_unavailable', 'The confirmation link could not be saved.' );
		}
		return $token;
	}

	/**
	 * Opens a link. The token must belong to this account and be unexpired, and only the first opening confirms.
	 *
	 * @return array{outcome: string, approval?: string}  outcome is confirmed, already, invalid or unavailable
	 */
	public static function confirm( int $user_id, string $token ): array {
		if ( 'confirmed' === self::state( $user_id ) ) {
			return [ 'outcome' => 'already' ];
		}
		if ( ! self::awaiting( $user_id ) || ! IARF_Email_Challenge::accepts( $token, get_user_meta( $user_id, self::LINK_META, true ), time() ) ) {
			return [ 'outcome' => 'invalid' ];
		}
		// Compare-and-set on the unconfirmed state: of two openings of one link, only the one that changes it goes on.
		if ( true !== update_user_meta( $user_id, self::STATE_META, 'confirmed', 'unconfirmed' ) ) {
			return [ 'outcome' => 'confirmed' === self::state( $user_id ) ? 'already' : 'unavailable' ];
		}
		delete_user_meta( $user_id, self::LINK_META );
		update_user_meta( $user_id, self::CONFIRMED_META, time() );
		$approval = (string) get_user_meta( $user_id, 'iarf_registration_approval_mode', true );
		self::apply_approval_rule( $user_id, $approval );
		return [ 'outcome' => 'confirmed', 'approval' => $approval ];
	}

	/** An administrator's approval also proves the address. The approval itself is made by the caller. */
	public static function confirm_by_administrator( int $user_id ): void {
		if ( true === update_user_meta( $user_id, self::STATE_META, 'confirmed', 'unconfirmed' ) ) {
			delete_user_meta( $user_id, self::LINK_META );
			update_user_meta( $user_id, self::CONFIRMED_META, time() );
		}
	}

	/**
	 * Sends a new link to a signed-in person who is still waiting. Returns sent, limited, failed or unavailable.
	 */
	public static function resend( int $user_id ): string {
		$user = self::awaiting( $user_id ) ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			return 'unavailable';
		}
		$account = iarf_rate_limit_identity( 'address_resend', 'user:' . $user_id, self::RESEND_LIMIT, self::RESEND_WINDOW );
		$address = iarf_rate_limit_identity( 'registration', iarf_rate_limit_address( iarf_client_address() ), IARF_Registration_Service::ADDRESS_BURST, IARF_Registration_Service::ADDRESS_WINDOW_SECONDS );
		if ( $account instanceof WP_Error || $address instanceof WP_Error ) {
			return 'limited';
		}
		$token = self::issue_link( $user_id );
		if ( is_wp_error( $token ) ) {
			return 'failed';
		}
		return self::send_link( $user, $token ) ? 'sent' : 'failed';
	}

	/** The one mail a sign-up sends while its address is unconfirmed. Called after the sign-up lock is released. */
	public static function send_link( object $user, string $token ): bool {
		$url = add_query_arg(
			[ 'action' => IARF_Address_Confirmation_Page::ACTION, 'user' => (int) $user->ID, 'key' => $token ],
			wp_login_url()
		);
		return (bool) IARF_Mail_Locale::in_locale( (int) $user->ID, static function () use ( $user, $url ) {
			$brand      = iarf_email_effective_brand();
			$legal_name = esc_html( $brand['legal_name'] );
			$content    = "
        <p style='font-size: 16px; margin-bottom: 20px;'>" . sprintf( __( 'Dear %s,', 'iarf-network' ), esc_html( $user->display_name ) ) . "</p>
        <p>" . sprintf( __( 'Thank you for registering with <strong>%s</strong>.', 'iarf-network' ), $legal_name ) . "</p>
        <p>" . esc_html( __( 'Please confirm that this e-mail address is yours. The link works once and for 48 hours.', 'iarf-network' ) ) . "</p>
        <p>" . esc_html( __( 'If you did not register, you can ignore this e-mail.', 'iarf-network' ) ) . "</p>";

			return iarf_send_notification_email( [
				'to'                 => $user->user_email,
				'subject'            => __( 'Confirm your e-mail address', 'iarf-network' ),
				'display_title'      => __( 'Confirm your e-mail address', 'iarf-network' ),
				'header_label'       => __( 'Account', 'iarf-network' ),
				'preheader'          => __( 'Confirm your e-mail address to finish registering.', 'iarf-network' ),
				'author_name'        => $brand['organisation_name'] . ' Secretariat',
				'content'            => $content,
				'link'               => $url,
				'button_text'        => __( 'Confirm my address', 'iarf-network' ),
				'context'            => __( 'Registration', 'iarf-network' ),
				'target_user'        => $user,
				'show_author_header' => false,
				'footer_link'        => '',
				'footer_text'        => $brand['organisation_name'],
				'footer_note'        => sprintf( __( 'This is a transactional account email from %s.', 'iarf-network' ), $brand['organisation_name'] ),
				'stream'             => 'account',
			] );
		} );
	}

	/**
	 * Tells the owner of an address that someone tried to register with it. One such mail per address per hour;
	 * the sign-up answer is the same either way.
	 */
	public static function notify_owner_of_address( object $owner ): bool {
		$limited = iarf_rate_limit_identity( 'address_in_use', strtolower( (string) $owner->user_email ), 1, self::NOTICE_WINDOW );
		if ( $limited instanceof WP_Error ) {
			return false;
		}
		return (bool) IARF_Mail_Locale::in_locale( (int) $owner->ID, static function () use ( $owner ) {
			$brand   = iarf_email_effective_brand();
			$content = "
        <p style='font-size: 16px; margin-bottom: 20px;'>" . sprintf( __( 'Dear %s,', 'iarf-network' ), esc_html( $owner->display_name ) ) . "</p>
        <p>" . esc_html( __( 'Someone asked to create an account with this e-mail address. You already have an account, so no new one was made.', 'iarf-network' ) ) . "</p>
        <p>" . esc_html( __( 'Sign in with your username or e-mail address. If you have forgotten your password, use the reset link on the sign-in page.', 'iarf-network' ) ) . "</p>
        <p>" . esc_html( __( 'If this was not you, you can ignore this e-mail.', 'iarf-network' ) ) . "</p>";

			return iarf_send_notification_email( [
				'to'                 => $owner->user_email,
				'subject'            => __( 'You already have an account', 'iarf-network' ),
				'display_title'      => __( 'You already have an account', 'iarf-network' ),
				'header_label'       => __( 'Account', 'iarf-network' ),
				'preheader'          => __( 'Someone asked to register with your e-mail address.', 'iarf-network' ),
				'author_name'        => $brand['organisation_name'] . ' Secretariat',
				'content'            => $content,
				'link'               => home_url( '/network/' ),
				'button_text'        => __( 'Sign in', 'iarf-network' ),
				'context'            => __( 'Account', 'iarf-network' ),
				'target_user'        => $owner,
				'show_author_header' => false,
				'footer_link'        => '',
				'footer_text'        => $brand['organisation_name'],
				'footer_note'        => sprintf( __( 'This is a transactional account email from %s.', 'iarf-network' ), $brand['organisation_name'] ),
				'stream'             => 'account',
			] );
		} );
	}

	/**
	 * What the Network shows a signed-in person whose address is waiting, or null when nothing is waiting.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function screen_for( int $user_id ): ?array {
		if ( ! self::awaiting( $user_id ) ) {
			return null;
		}
		$result = isset( $_GET['iarf_address'] ) ? sanitize_key( wp_unslash( (string) $_GET['iarf_address'] ) ) : '';
		return [
			'state'  => 'unconfirmed',
			'result' => in_array( $result, [ 'sent', 'limited', 'failed' ], true ) ? $result : '',
			'resend' => [
				'url'    => admin_url( 'admin-post.php' ),
				'action' => IARF_Address_Confirmation_Page::RESEND_ACTION,
				'nonce'  => wp_create_nonce( IARF_Address_Confirmation_Page::RESEND_ACTION ),
			],
		];
	}

	/**
	 * Account approval once the address is proven. Only an explicit automatic mode approves here; anything else waits
	 * for an administrator, as manual review does.
	 */
	private static function apply_approval_rule( int $user_id, string $approval ): void {
		$notifications = (string) get_user_meta( $user_id, self::NOTIFY_META, true );
		if ( 'automatic' !== $approval ) {
			// The same two mails a manual review sends at sign-up, now that the address is proven.
			if ( 'review' === $notifications ) {
				iarf_send_pending_email( $user_id );
				iarf_send_registration_admin_email( $user_id );
				if ( function_exists( 'iarf_send_sign_up_reviewer_emails' ) ) {
					iarf_send_sign_up_reviewer_emails( $user_id );
				}
			}
			return;
		}
		if ( true === update_user_meta( $user_id, 'iarf_approval_status', 'approved', 'pending' ) ) {
			if ( class_exists( 'IARF_Registration_Newsletter_Service' ) ) {
				IARF_Registration_Newsletter_Service::apply_approved_intent( $user_id );
			}
			if ( 'none' !== $notifications ) {
				iarf_send_approval_welcome_email( $user_id );
			}
		}
	}
}
