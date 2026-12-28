<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The first set-up of a new site: a screen of its own, one step after the other.
 *
 * It takes the name and the colour as they are given. What a step shows comes from IARF_Setup_Page, the page under
 * Settings that stays as the list to come back to, so the two cannot disagree.
 */
final class IARF_First_Setup {
	public const SLUG = 'iarf-network-first-setup';

	private const ACTION = 'iarf_network_first_setup';

	/** The senders of all mails. A new site gives them one address; the app can tell them apart later. */
	private const SENDERS = array( 'account', 'notifications', 'updates', 'newsletter' );

	public static function register_hooks(): void {
		add_action( 'admin_menu', array( self::class, 'add_screen' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'keep' ) );
	}

	/** A page in no menu. It is answered before WordPress prints its own frame. */
	public static function add_screen(): void {
		$hook = add_submenu_page( '', self::title(), '', 'manage_options', self::SLUG, '__return_null' );
		if ( is_string( $hook ) ) {
			add_action( 'load-' . $hook, array( self::class, 'show' ) );
		}
	}

	public static function address( string $step = '' ): string {
		return admin_url( 'admin.php?page=' . self::SLUG . ( '' === $step ? '' : '&step=' . $step ) );
	}

	/** @return array<string,string> Each step and its name in the list. */
	private static function steps(): array {
		return array(
			'needs'  => __( 'What it needs', 'iarf-network' ),
			'name'   => __( 'Name and colour', 'iarf-network' ),
			'people' => __( 'Members and e-mail', 'iarf-network' ),
			'extras' => __( 'What you can add', 'iarf-network' ),
			'done'   => __( 'Open the app', 'iarf-network' ),
		);
	}

	private static function step( mixed $given ): string {
		return is_string( $given ) && isset( self::steps()[ $given ] ) ? $given : 'needs';
	}

	/* What a step keeps. */

	public static function keep(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'iarf-network' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$step = self::step( isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '' );
		if ( 'needs' === $step ) {
			self::leave( self::address( 'needs' ) . ( self::put_in_place() ? '' : '&note=addresses' ) );
		}
		if ( 'name' === $step ) {
			IARF_Setup_Page::keep_identity();
			self::leave( self::address( 'people' ) );
		}
		if ( 'people' === $step ) {
			$refused = self::keep_sender( self::sent( 'from_name' ), self::sent( 'from_address' ) );
			if ( '' !== $refused ) {
				self::leave( self::address( 'people' ) . '&note=' . $refused );
			}
			self::leave( isset( $_POST['test'] ) ? self::address( 'people' ) . '&note=' . self::send_test() : self::address( 'extras' ) );
		}
		self::leave( self::address( $step ) );
	}

	private static function sent( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- keep() has checked the nonce and the capability.
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : '';
	}

	/** The parts of BuddyPress, and addresses at which the app can open. False when the server does not answer at such addresses. */
	private static function put_in_place(): bool {
		if ( function_exists( 'bp_is_active' ) && array() !== iarf_network_missing_buddypress_components() ) {
			iarf_network_switch_on_buddypress_components();
		}
		if ( iarf_network_permalinks_are_pretty() ) {
			return true;
		}
		self::choose_addresses( '/%postname%/' );
		if ( self::app_answers() ) {
			return true;
		}
		// Every page of the site would be missing now. WordPress tries and takes back in the same way when it is installed.
		self::choose_addresses( '' );
		return false;
	}

	private static function choose_addresses( string $structure ): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( $structure );
		flush_rewrite_rules();
		// The parts switched on above add their addresses from the next request on, which writes the list anew.
		delete_option( 'rewrite_rules' );
	}

	private static function app_answers(): bool {
		$answer = wp_remote_get( home_url( '/network/' ), array( 'timeout' => 10, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ) ) );
		return 200 === wp_remote_retrieve_response_code( $answer ) && str_contains( wp_remote_retrieve_body( $answer ), 'iarf-network-app-root' );
	}

	/**
	 * One name and address for all mails, through the same route as the app's page for them, which checks and records it.
	 *
	 * @return string '' when it is kept, or the name of the note that says why not.
	 */
	private static function keep_sender( string $name, string $address ): string {
		if ( self::sender_is_set_elsewhere() ) {
			return '';
		}
		if ( '' === $name || ! is_email( $address ) ) {
			return 'address';
		}
		$before     = self::sender();
		$identities = array();
		foreach ( self::SENDERS as $key ) {
			$identity           = IARF_Email_Identity_Resolver::resolve( '', array( 'identity_key' => $key ) );
			$reply              = $identity instanceof IARF_Email_Identity ? $identity->to_array()['fixed_reply_to'] : '';
			$identities[ $key ] = array( 'from_name' => $name, 'from_address' => $address );
			// Answers went to the old address of the sender: they follow it to the new one.
			if ( '' === $reply || $reply === $before['address'] ) {
				$identities[ $key ]['fixed_reply_to'] = $address;
			}
		}
		$request = new WP_REST_Request( 'PATCH', '/iarf/v1/admin/email/settings' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'identities' => $identities ) ) );
		return rest_do_request( $request )->is_error() ? 'refused' : '';
	}

	private static function send_test(): string {
		$answer = rest_do_request( new WP_REST_Request( 'POST', '/iarf/v1/admin/email/test' ) );
		return $answer->is_error() ? ( 429 === $answer->get_status() ? 'later' : 'failed' ) : 'sent';
	}

	/** @return array{name:string,address:string} */
	private static function sender(): array {
		$sender = IARF_Email_Identity_Resolver::resolve();
		return $sender instanceof IARF_Email_Identity
			? array( 'name' => $sender->from_name(), 'address' => $sender->from_address() )
			: array( 'name' => iarf_network_name(), 'address' => '' );
	}

	/**
	 * A site that has given its mails different senders, or sets them in code, keeps them: one form for all would
	 * overwrite the first and could not change the second.
	 */
	private static function sender_is_set_elsewhere(): bool {
		foreach ( array( 'iarf_email_settings', 'iarf_email_settings_override', 'iarf_email_identity_overrides' ) as $filter ) {
			if ( has_filter( $filter ) ) {
				return true;
			}
		}
		foreach ( array_keys( IARF_Email_Settings_Service::locks() ) as $path ) {
			if ( str_starts_with( (string) $path, 'identities.' ) ) {
				return true;
			}
		}
		$senders = array();
		foreach ( self::SENDERS as $key ) {
			$identity  = IARF_Email_Identity_Resolver::resolve( '', array( 'identity_key' => $key ) );
			$senders[] = $identity instanceof IARF_Email_Identity ? $identity->from_name() . ' <' . $identity->from_address() . '>' : '';
		}
		return count( array_unique( $senders ) ) > 1;
	}

	/* What a step shows. */

	public static function show(): never {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Choose what is shown, and change nothing.
		$step = self::step( isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '' );
		$note = isset( $_GET['note'] ) ? sanitize_key( wp_unslash( $_GET['note'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'done' === $step ) {
			delete_option( IARF_Setup_Page::OFFERED );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		header( 'X-Frame-Options: SAMEORIGIN' );
		self::render( $step, $note );
		exit;
	}

	public static function render( string $step, string $note = '' ): void {
		$colour = strtolower( iarf_network_theme_colour() );
		$assets = plugins_url( 'assets/setup/', dirname( __DIR__, 2 ) . '/iarf-network.php' );
		echo '<!doctype html><html ';
		language_attributes();
		echo '><head><meta charset="' . esc_attr( get_bloginfo( 'charset' ) ) . '"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">';
		echo '<title>' . esc_html( self::steps()[ $step ] . ' | ' . self::title() ) . '</title>';
		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- The screen prints its own document, without the styles of the administration.
		echo '<link rel="stylesheet" href="' . esc_url( $assets . 'first-setup.css?ver=' . IARF_NETWORK_VERSION ) . '"></head>';
		echo '<body style="--own:' . esc_attr( $colour ) . ';--on-own:' . esc_attr( self::ink( $colour ) ) . '">';
		self::render_side( $step );
		echo '<main id="step">';
		match ( $step ) {
			'needs'  => self::render_needs( $note ),
			'name'   => self::render_name(),
			'people' => self::render_people( $note ),
			'extras' => self::render_extras(),
			default  => self::render_done(),
		};
		echo '</main>';
		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- As with the style.
		echo '<script src="' . esc_url( $assets . 'first-setup.js?ver=' . IARF_NETWORK_VERSION ) . '"></script></body></html>';
	}

	private static function render_side( string $current ): void {
		echo '<header><p class="name" data-shows="name">' . esc_html( iarf_network_name() ) . '</p><nav aria-label="' . esc_attr__( 'Steps', 'iarf-network' ) . '"><ol>';
		foreach ( self::steps() as $step => $label ) {
			echo '<li><a href="' . esc_url( self::address( $step ) ) . '"' . ( $step === $current ? ' aria-current="step"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		echo '</ol></nav>';
		if ( 'done' !== $current ) {
			echo '<a class="leave" href="' . esc_url( admin_url() ) . '">' . esc_html__( 'Leave, and go on another time', 'iarf-network' ) . '</a>';
		}
		echo '</header>';
	}

	private static function render_needs( string $note ): void {
		$parts = IARF_Setup_Page::needed();
		if ( 'addresses' === $note ) {
			// The button has tried it: what is left is for the page the part names.
			$parts = array_map( static fn( array $part ): array => array( 'fix' => false ) + $part, $parts );
		}
		$missing = array_filter( $parts, static fn( array $part ): bool => 'missing' === $part['state'] );
		$fixable = array_filter( $missing, static fn( array $part ): bool => $part['fix'] );
		self::heading(
			array() === $missing ? __( 'Everything it needs is there', 'iarf-network' ) : __( 'What it still needs', 'iarf-network' ),
			__( 'The app stands on WordPress and BuddyPress. Members can use it once these four parts are in place.', 'iarf-network' )
		);
		if ( 'addresses' === $note && array() !== $missing ) {
			self::note( 'bad', __( 'The app did not answer at a readable address, so the addresses of this site stay as they were. Settings > Permalinks shows what the server needs.', 'iarf-network' ) );
		}
		self::render_parts( $parts );
		if ( array() !== $fixable ) {
			self::open_form( 'needs' );
			echo '<p class="hint">' . esc_html__( 'One press switches on groups and messages in BuddyPress and gives the pages of this site readable addresses, such as /about/.', 'iarf-network' ) . '</p>';
			echo '<div class="actions"><button type="submit" class="go">' . esc_html__( 'Put this in place', 'iarf-network' ) . '</button></div></form>';
			return;
		}
		echo '<div class="actions">';
		self::go( 'name', array() === $missing ? __( 'Go on', 'iarf-network' ) : __( 'Go on, and see to this later', 'iarf-network' ) );
		if ( array() !== $missing ) {
			echo '<a href="' . esc_url( self::address( 'needs' ) ) . '">' . esc_html__( 'Check again', 'iarf-network' ) . '</a>';
		}
		echo '</div>';
	}

	private static function render_name(): void {
		$names = iarf_network_identity();
		$icon  = iarf_network_app_identity()['any'][192];
		self::heading( __( 'What is it called?', 'iarf-network' ), __( 'Members see the name in the app and in every e-mail. You can change it whenever you like.', 'iarf-network' ) );
		if ( has_filter( 'iarf_network_identity' ) ) {
			/* translators: %s: name of the Network. */
			echo '<p>' . esc_html( sprintf( __( 'The name is “%s”. This site’s own code sets it, together with the colour and the pictures, so it cannot be changed here.', 'iarf-network' ), $names['name'] ) ) . '</p><div class="actions">';
			self::go( 'people', __( 'Go on', 'iarf-network' ) );
			echo '</div>';
			return;
		}
		$stored = get_option( 'iarf_network_identity', array() );
		$stored = is_array( $stored ) ? $stored : array();
		self::open_form( 'name' );
		echo '<div class="beside"><div>';
		self::field( 'name', __( 'Name', 'iarf-network' ), (string) ( $stored['name'] ?? '' ), __( 'Without one, the site’s title is used.', 'iarf-network' ), 'placeholder="' . esc_attr( get_bloginfo( 'name' ) ) . '" maxlength="80"' );
		self::field( 'short_name', __( 'Short name', 'iarf-network' ), (string) ( $stored['short_name'] ?? '' ), __( 'Under the icon on a phone, where there is room for about 12 letters.', 'iarf-network' ), 'placeholder="' . esc_attr( $names['name'] ) . '" maxlength="80"' );
		self::field( 'theme_color', __( 'Colour', 'iarf-network' ), strtolower( iarf_network_theme_colour() ), __( 'For the window of the installed app, and for the links and buttons in e-mails.', 'iarf-network' ), '', 'color' );
		echo '</div><div class="sample" aria-hidden="true"><div class="phone"><img src="' . esc_url( $icon ) . '" alt="" width="64" height="64"><span data-shows="short_name">' . esc_html( $names['short_name'] ) . '</span></div>';
		echo '<div class="mail"><strong data-shows="name">' . esc_html( $names['name'] ) . '</strong><span>' . esc_html__( 'Someone answered your post', 'iarf-network' ) . '</span><b>' . esc_html__( 'Read the answer', 'iarf-network' ) . '</b></div></div></div>';
		echo '<p class="hint">' . wp_kses_post( sprintf(
			/* translators: %s: link to the general settings, labelled "site icon". */
			__( 'The app uses the %s of WordPress.', 'iarf-network' ),
			'<a href="' . esc_url( admin_url( 'options-general.php' ) ) . '" target="_blank">' . esc_html__( 'site icon', 'iarf-network' ) . '</a>'
		) ) . '</p><div class="actions"><button type="submit" class="go">' . esc_html__( 'Save and go on', 'iarf-network' ) . '</button></div></form>';
	}

	private static function render_people( string $note ): void {
		$notes = array(
			'address' => array( 'bad', __( 'Give a name and a complete e-mail address.', 'iarf-network' ) ),
			'refused' => array( 'bad', __( 'The address was not saved. This site may allow only addresses at certain domains.', 'iarf-network' ) ),
			'sent'    => array( 'good', __( 'The sender is saved and the test is on its way to the address of your own account. If it does not come within a few minutes, look among the spam.', 'iarf-network' ) ),
			'failed'  => array( 'bad', __( 'The sender is saved, but this server did not take the test. Most sites need a plugin that sends through a mail service.', 'iarf-network' ) ),
			'later'   => array( 'bad', __( 'The sender is saved. You have sent several tests, so wait an hour before the next.', 'iarf-network' ) ),
		);
		self::heading( __( 'Who can join, and who the e-mails come from', 'iarf-network' ), '' );
		if ( isset( $notes[ $note ] ) ) {
			self::note( ...$notes[ $note ] );
		}
		$parts = IARF_Setup_Page::people();
		self::render_parts( array( $parts[0] ) );
		$sender = self::sender();
		if ( self::sender_is_set_elsewhere() ) {
			self::render_parts( array( $parts[1] ) );
			echo '<div class="actions">';
			self::go( 'extras', __( 'Go on', 'iarf-network' ) );
			echo '</div>';
			return;
		}
		self::open_form( 'people' );
		echo '<h2>' . esc_html__( 'Sender of the e-mails', 'iarf-network' ) . '</h2>';
		self::field( 'from_name', __( 'Name', 'iarf-network' ), $sender['name'], '', 'required maxlength="80"' );
		self::field( 'from_address', __( 'E-mail address', 'iarf-network' ), $sender['address'], __( 'Take an address at your own domain that your server may send from. Others are often taken for spam.', 'iarf-network' ), 'required maxlength="254" autocomplete="off"', 'email' );
		echo '<div class="actions"><button type="submit" class="go">' . esc_html__( 'Save and go on', 'iarf-network' ) . '</button><button type="submit" name="test" value="1">' . esc_html__( 'Save and send me a test', 'iarf-network' ) . '</button></div></form>';
	}

	private static function render_extras(): void {
		self::heading( __( 'What you can add', 'iarf-network' ), __( 'You can start without any of this and come back to it under Settings.', 'iarf-network' ) );
		self::render_parts( IARF_Setup_Page::extras() );
		$guide = IARF_Update_Notice::guide( 'SETTINGS.md' );
		if ( '' !== $guide ) {
			echo '<p class="hint">' . wp_kses_post( sprintf(
				/* translators: %s: link to the list of settings, labelled "list of settings". */
				__( 'Keys and addresses of other services are set in wp-config.php, so they are not in the database. The %s names each one.', 'iarf-network' ),
				'<a href="' . esc_url( $guide ) . '" target="_blank">' . esc_html__( 'list of settings', 'iarf-network' ) . '</a>'
			) ) . '</p>';
		}
		echo '<div class="actions">';
		self::go( 'done', __( 'Finish', 'iarf-network' ) );
		echo '</div>';
	}

	private static function render_done(): void {
		$missing = array_values( array_filter( IARF_Setup_Page::needed(), static fn( array $part ): bool => 'missing' === $part['state'] ) );
		$app     = home_url( '/network/' );
		if ( array() !== $missing ) {
			self::heading( __( 'Nearly there', 'iarf-network' ), __( 'Members can use the app once this is in place:', 'iarf-network' ) );
			self::render_parts( $missing );
			echo '<div class="actions">';
			self::go( 'needs', __( 'See to it now', 'iarf-network' ) );
			echo '<a href="' . esc_url( admin_url() ) . '">' . esc_html__( 'Back to WordPress', 'iarf-network' ) . '</a></div>';
			return;
		}
		/* translators: %s: name of the Network. */
		self::heading( sprintf( __( '%s is ready', 'iarf-network' ), iarf_network_name() ), '' );
		echo '<p class="lead">' . wp_kses_post( sprintf(
			/* translators: %s: link to the app, labelled with its address. */
			__( 'Members find it at %s.', 'iarf-network' ),
			'<a href="' . esc_url( $app ) . '">' . esc_html( $app ) . '</a>'
		) ) . '</p><p>' . esc_html( sprintf(
			/* translators: %s: name of the Network, which is also the name of its page under Settings. */
			__( 'A first group and a first post help new members to find their way. This list stays under Settings > %s.', 'iarf-network' ),
			iarf_network_name()
		) ) . '</p><div class="actions"><a class="go" href="' . esc_url( $app ) . '">' . esc_html__( 'Open the app', 'iarf-network' ) . '</a><a href="' . esc_url( admin_url() ) . '">' . esc_html__( 'Back to WordPress', 'iarf-network' ) . '</a></div>';
	}

	/* Pieces. */

	private static function heading( string $title, string $lead ): void {
		echo '<h1>' . esc_html( $title ) . '</h1>' . ( '' === $lead ? '' : '<p class="lead">' . esc_html( $lead ) . '</p>' );
	}

	/** @param string $kind good or bad. */
	private static function note( string $kind, string $text ): void {
		echo '<p class="note ' . esc_attr( $kind ) . '" role="status">' . esc_html( $text ) . '</p>';
	}

	/** @param list<array{state:string,title:string,text:string,action:string,fix:bool}> $parts */
	private static function render_parts( array $parts ): void {
		$words = IARF_Setup_Page::state_words();
		echo '<ul class="parts">';
		foreach ( $parts as $part ) {
			echo '<li class="' . esc_attr( $part['state'] ) . '"><div><strong>' . esc_html( $part['title'] ) . '</strong><span class="state">' . esc_html( $words[ $part['state'] ] ) . '</span></div><p>' . esc_html( $part['text'] ) . '</p>';
			if ( ! $part['fix'] && '' !== $part['action'] ) {
				echo str_replace( '<a ', '<a target="_blank" ', $part['action'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A link that IARF_Setup_Page built from escaped parts.
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	private static function open_form( string $step ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="step" value="' . esc_attr( $step ) . '">';
		wp_nonce_field( self::ACTION );
	}

	/** @param string $more Further attributes, escaped. */
	private static function field( string $key, string $label, string $value, string $help, string $more = '', string $type = 'text' ): void {
		echo '<div class="field"><label for="setup-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label>';
		echo '<input type="' . esc_attr( $type ) . '" id="setup-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '" ' . ( '' === $help ? '' : 'aria-describedby="setup-' . esc_attr( $key ) . '-help" ' );
		echo $more; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attributes written in this class, with their values escaped.
		echo '>' . ( '' === $help ? '' : '<p id="setup-' . esc_attr( $key ) . '-help">' . esc_html( $help ) . '</p>' ) . '</div>';
	}

	private static function go( string $step, string $label ): void {
		echo '<a class="go" href="' . esc_url( self::address( $step ) ) . '">' . esc_html( $label ) . '</a>';
	}

	/** Black or white, whichever is easier to read on the colour. */
	public static function ink( string $colour ): string {
		$light = 0.0;
		foreach ( array( 1 => 0.2126, 3 => 0.7152, 5 => 0.0722 ) as $at => $weight ) {
			$part   = hexdec( substr( $colour, $at, 2 ) ) / 255;
			$light += $weight * ( $part <= 0.04045 ? $part / 12.92 : ( ( $part + 0.055 ) / 1.055 ) ** 2.4 );
		}
		return $light > 0.179 ? '#000000' : '#ffffff';
	}

	private static function title(): string {
		/* translators: %s: name of the Network. */
		return sprintf( __( 'Set up %s', 'iarf-network' ), iarf_network_name() );
	}

	private static function leave( string $address ): never {
		wp_safe_redirect( $address );
		exit;
	}
}
