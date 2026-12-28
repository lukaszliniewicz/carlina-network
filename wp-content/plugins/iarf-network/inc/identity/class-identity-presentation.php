<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Parent-owned browser presentation; authentication stays in the domain services. */
final class IARF_Identity_Presentation {
	public static function frontend_settings(): array {
		$status = ( new IARF_Google_Identity_Configuration() )->read();
		return [ 'enabled' => ! is_wp_error( $status ) && $status['enabled'], 'start_url' => is_wp_error( $status ) ? '' : $status['start_url'], 'logo_url' => plugins_url( 'assets/identity/google-g.svg', dirname( __DIR__, 2 ) . '/iarf-network.php' ) ];
	}

	/** Google's sign-in button, with its stylesheet the first time on a page; '' while Google sign-in is off. */
	public static function google_button( string $label ): string {
		static $styled = false;
		$settings = self::frontend_settings();
		if ( ! $settings['enabled'] ) { return ''; }
		$style = '';
		if ( ! $styled ) {
			$css = file_get_contents( dirname( __DIR__, 2 ) . '/assets/identity/google-button.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A plugin-owned local stylesheet.
			$style = is_string( $css ) ? '<style id="iarf-google-button">' . $css . '</style>' : '';
			$styled = true;
		}
		$href   = $settings['start_url'];
		$wanted = self::wanted_page();
		if ( '' !== $wanted ) { $href = add_query_arg( 'redirect_to', rawurlencode( $wanted ), $href ); }
		return $style . '<a class="iarf-google-button" href="' . esc_url( $href ) . '"><img src="' . esc_url( $settings['logo_url'] ) . '" width="20" height="20" alt="" /><span>' . esc_html( $label ) . '</span></a>';
	}

	/** The page a login was asked to return to, when it is on this site. The button passes it to the local start route only. */
	private static function wanted_page(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A return address only, checked by wp_validate_redirect() before use.
		$raw  = isset( $_GET['redirect_to'] ) && is_string( $_GET['redirect_to'] ) ? wp_unslash( $_GET['redirect_to'] ) : '';
		$safe = strlen( $raw ) > 2048 ? '' : wp_validate_redirect( $raw, '' );
		return $safe;
	}

	public static function is_onboarding(): bool {
		$expected = wp_parse_url( home_url( '/network/google-onboarding/' ), PHP_URL_PATH );
		// Under a launched language prefix (`/pl/network/google-onboarding/`) this is the same page, with the same protections. The prefix is read
		// from the path, not from the language the app accepted, so these headers do not depend on when that is decided; an unaccepted one is a 404.
		$path      = iarf_network_request_path();
		$languages = function_exists( 'iarf_network_public_content_languages' ) ? iarf_network_public_content_languages() : [];
		if ( 1 === preg_match( '#^/([a-z]{2,3})(/.*)$#D', $path, $parts ) && in_array( $parts[1], $languages, true ) ) {
			$path = $parts[2];
		}
		return rtrim( $path, '/' ) === rtrim( (string) $expected, '/' );
	}

	/** The site's login page, wherever the theme puts it, carrying a notice that login_message can show. */
	public static function login_url( string $outcome = '' ): string {
		$url = wp_login_url();
		return null !== self::message( $outcome ) ? add_query_arg( 'network_identity', $outcome, $url ) : $url;
	}

	/** @return array<string,string> */
	private static function notices(): array {
		return [
			'pending'            => __( 'Your account is awaiting administrator approval.', 'iarf-network' ),
			'rejected'           => __( 'Your account does not have access to member features. Please contact the site administrator.', 'iarf-network' ),
			'link_required'      => __( 'An account already exists. Sign in with your password, then connect Google in your account settings.', 'iarf-network' ),
			'linked_elsewhere'   => __( 'Your account is connected to a different Google account. Sign in with that Google account or with your password.', 'iarf-network' ),
			'incomplete'         => __( 'Your registration still needs review. Please contact the site administrator.', 'iarf-network' ),
			'link_invalid'       => __( 'That email link has expired, was already used, or was opened in a different browser. Open it in the browser where you started, or sign in with Google again.', 'iarf-network' ),
			'failed'             => __( 'Signing in with Google did not work. Please try again, or sign in with your password.', 'iarf-network' ),
		];
	}

	/**
	 * The notice for a login outcome, or null. The suspended notice is built only when it is asked for, because it
	 * names the support contact. It is plain text: login_message escapes it.
	 */
	private static function message( string $outcome ): ?string {
		if ( 'suspended' === $outcome ) return IARF_Account_Suspension::sign_in_message();
		return self::notices()[ $outcome ] ?? null;
	}

	public static function register_hooks(): void {
		// The theme's login page offers sign-in alternatives above its form; core's wp-login.php gets the button inside its form.
		add_action( 'iarf_theme_login_alternatives', static function() {
			echo self::google_button( __( 'Sign in with Google', 'iarf-network' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in google_button(); the stylesheet is plugin-owned.
		} );
		add_action( 'login_form', static function() {
			if ( did_action( 'iarf_theme_login_alternatives' ) ) { return; }
			$button = self::google_button( __( 'Sign in with Google', 'iarf-network' ) );
			if ( '' !== $button ) { echo '<div style="margin:16px 0">' . $button . '</div>'; } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in google_button(); the stylesheet is plugin-owned.
		} );
		add_filter( 'login_message', static function( $message ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A public, allowlisted notice only; this query neither authorizes nor mutates account state.
			$outcome = isset( $_GET['network_identity'] ) && is_string( $_GET['network_identity'] ) ? sanitize_key( wp_unslash( $_GET['network_identity'] ) ) : '';
			$notice = self::message( $outcome );
			return null !== $notice ? $message . '<p class="message">' . esc_html( $notice ) . '</p>' : $message;
		} );
		add_action( 'template_redirect', static function() {
			if ( self::is_onboarding() ) { nocache_headers(); header( 'Referrer-Policy: no-referrer' ); return; }
			if ( ! get_query_var( 'iarf_network_app' ) || ! is_user_logged_in() ) { return; }
			$path = iarf_network_request_path();
			$admin_path = wp_parse_url( home_url( '/network/admin/profiles/' ), PHP_URL_PATH );
			if ( current_user_can( 'manage_options' ) && rtrim( $path, '/' ) === rtrim( (string) $admin_path, '/' ) ) { return; }
			$required = ( new IARF_Profile_Completion_Gate() )->required( get_current_user_id() );
			if ( true === $required || is_wp_error( $required ) ) { wp_safe_redirect( home_url( '/network/google-onboarding/' ) ); exit; }
		}, 90 );
	}
}
