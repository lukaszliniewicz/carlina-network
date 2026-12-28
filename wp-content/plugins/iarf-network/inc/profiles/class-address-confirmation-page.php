<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The pages that go with the address link: the confirmation page on the sign-in screen and the resend action
 * that the Network's waiting screen posts to.
 */
final class IARF_Address_Confirmation_Page {
	public const ACTION        = 'iarf_confirm_address';
	public const RESEND_ACTION = 'iarf_resend_address_confirmation';

	public static function register(): void {
		add_action( 'login_form_' . self::ACTION, [ self::class, 'render' ] );
		add_action( 'admin_post_' . self::RESEND_ACTION, [ self::class, 'resend' ] );
	}

	/**
	 * Opening the link shows the page and its button only. The POST of that button is what confirms, so a mail
	 * scanner that follows the link changes nothing.
	 */
	public static function render(): void {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		$screen = self::screen(
			(string) ( $_SERVER['REQUEST_METHOD'] ?? '' ),
			(int) ( $_REQUEST['user'] ?? 0 ),
			sanitize_text_field( wp_unslash( (string) ( $_REQUEST['key'] ?? '' ) ) )
		);
		self::print_screen( $screen );
		exit;
	}

	/**
	 * What the page shows for a request. Only a POST changes anything.
	 *
	 * @return array{title: string, message: string, user: int, key: string, form: bool}
	 */
	public static function screen( string $method, int $user, string $key ): array {
		$title = __( 'Confirm your e-mail address', 'iarf-network' );
		if ( 'POST' !== strtoupper( $method ) ) {
			return [ 'title' => $title, 'message' => __( 'Confirm that this e-mail address is yours to finish registering.', 'iarf-network' ), 'user' => $user, 'key' => $key, 'form' => true ];
		}
		$result = IARF_Address_Confirmation::confirm( $user, $key );
		return [ 'title' => $title, 'message' => self::outcome_text( $result ), 'user' => 0, 'key' => '', 'form' => false ];
	}

	/** The waiting screen's button. A signed-in person asks for a new link; nothing else is changed. */
	public static function resend(): void {
		check_admin_referer( self::RESEND_ACTION );
		$result = is_user_logged_in() ? IARF_Address_Confirmation::resend( get_current_user_id() ) : 'unavailable';
		wp_safe_redirect( add_query_arg( 'iarf_address', $result, home_url( '/network/' ) ) );
		exit;
	}

	/** @param array{outcome: string, approval?: string} $result */
	private static function outcome_text( array $result ): string {
		switch ( $result['outcome'] ) {
			case 'confirmed':
				return 'automatic' === ( $result['approval'] ?? '' )
					? __( 'Your e-mail address is confirmed. You can now sign in to the Network.', 'iarf-network' )
					: __( 'Your e-mail address is confirmed. An administrator will review your account, and we will e-mail you when it is approved.', 'iarf-network' );
			case 'already':
				return __( 'This e-mail address is already confirmed.', 'iarf-network' );
			case 'unavailable':
				return __( 'The address could not be confirmed just now. Please open the link again in a few minutes.', 'iarf-network' );
			default:
				return __( 'This link is not valid any more. Sign in to the Network and ask for a new one.', 'iarf-network' );
		}
	}

	/** @param array{title: string, message: string, user: int, key: string, form: bool} $screen */
	private static function print_screen( array $screen ): void {
		login_header( $screen['title'], '<p class="message">' . esc_html( $screen['message'] ) . '</p>' );
		if ( $screen['form'] ) {
			echo '<form name="iarf-confirm-address" method="post" action="' . esc_url( add_query_arg( 'action', self::ACTION, wp_login_url() ) ) . '">';
			echo '<input type="hidden" name="user" value="' . (int) $screen['user'] . '" />';
			echo '<input type="hidden" name="key" value="' . esc_attr( $screen['key'] ) . '" />';
			echo '<p class="submit"><input type="submit" class="button button-primary button-large" value="' . esc_attr__( 'Confirm my address', 'iarf-network' ) . '" /></p>';
			echo '</form>';
		} else {
			echo '<p class="submit"><a class="button button-primary button-large" href="' . esc_url( home_url( '/network/' ) ) . '">' . esc_html__( 'Go to the Network', 'iarf-network' ) . '</a></p>';
		}
		login_footer();
	}
}
