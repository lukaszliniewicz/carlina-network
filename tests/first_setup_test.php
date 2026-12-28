<?php
/** The first set-up: who may use it, what each step keeps, and that names from the site are printed as text. */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
define( 'IARF_NETWORK_VERSION', '1.2.3' );

final class First_Setup_Stop extends RuntimeException {}
final class WP_REST_Request {
	public string $body = '';
	public function __construct( public string $method, public string $route ) {}
	public function set_header( string $name, string $value ): void {}
	public function set_body( string $body ): void { $this->body = $body; }
}
final class First_Setup_Answer {
	public function __construct( private int $status ) {}
	public function is_error(): bool { return $this->status >= 400; }
	public function get_status(): int { return $this->status; }
}
final class First_Setup_Rewrite {
	public string $structure = '';
	public function set_permalink_structure( string $structure ): void { $this->structure = $structure; $GLOBALS['pretty'] = '' !== $structure; }
}
final class IARF_Email_Identity {
	public function __construct( private string $name, private string $address, private string $reply ) {}
	public function from_name(): string { return $this->name; }
	public function from_address(): string { return $this->address; }
	public function to_array(): array { return array( 'from_name' => $this->name, 'from_address' => $this->address, 'fixed_reply_to' => $this->reply ); }
}
final class IARF_Email_Identity_Resolver {
	public static function resolve( string $stream = '', array $context = array() ): IARF_Email_Identity {
		$key = $context['identity_key'] ?? 'notifications';
		return new IARF_Email_Identity( 'Circle', $GLOBALS['senders'][ $key ] ?? 'wordpress@site.test', 'newsletter' === $key ? 'editor@site.test' : 'wordpress@site.test' );
	}
}
final class IARF_Email_Settings_Service { public static function locks(): array { return $GLOBALS['locks']; } }
final class IARF_Update_Notice { public static function guide( string $page ): string { return ''; } }
final class IARF_Setup_Page {
	public const OFFERED = 'offered';
	public static function keep_identity(): void { $GLOBALS['done'][] = 'identity'; }
	public static function needed(): array { return array( self::part( $GLOBALS['pretty'] ? 'ready' : 'missing', ! $GLOBALS['pretty'] ) ); }
	public static function people(): array { return array( self::part( 'off' ), self::part( 'on' ) ); }
	public static function extras(): array { return array( self::part( 'off' ) ); }
	public static function state_words(): array { return array( 'ready' => 'Ready', 'missing' => 'Missing', 'on' => 'On', 'off' => 'Off' ); }
	private static function part( string $state, bool $fix = false ): array { return array( 'state' => $state, 'title' => 'Part', 'text' => 'About it', 'action' => '<a href="/there">There</a>', 'fix' => $fix ); }
}

$actor   = true;
$locks   = array();
$senders = array();
$filters = array();
$server  = array( 404, 'Not found' );
$pretty  = false;
$parts   = array( 'groups' );
$status  = array();
$sent    = array();
$done    = array();
$options = array( 'offered' => '1' );
$checks  = 0;
$wp_rewrite = new First_Setup_Rewrite();

function __( string $text, string $domain = '' ): string { return $text; }
function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_attr( $text ): string { return esc_html( $text ); }
function esc_url( $text ): string { return esc_html( $text ); }
function esc_html__( string $text, string $domain = '' ): string { return esc_html( $text ); }
function esc_attr__( string $text, string $domain = '' ): string { return esc_html( $text ); }
function wp_kses_post( string $text ): string { return $text; }
function sanitize_key( string $text ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $text ) ); }
function sanitize_text_field( string $text ): string { return trim( strip_tags( $text ) ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function is_email( string $address ) { return filter_var( $address, FILTER_VALIDATE_EMAIL ); }
function admin_url( string $path = '' ): string { return 'https://site.test/wp-admin/' . $path; }
function home_url( string $path = '' ): string { return 'https://site.test' . $path; }
function plugins_url( string $path, string $file ): string { return 'https://site.test/plugins/' . $path; }
function get_bloginfo( string $what ): string { return 'name' === $what ? 'Circle' : 'UTF-8'; }
function language_attributes(): void { echo 'lang="en-GB"'; }
function has_filter( string $hook ): bool { return in_array( $hook, $GLOBALS['filters'], true ); }
function apply_filters( string $hook, $value ) { return $value; }
function wp_remote_get( string $address, array $arguments ): array { $GLOBALS['done'][] = 'asked ' . $address . ( $GLOBALS['pretty'] ? ' at readable addresses' : '' ); return $GLOBALS['server']; }
function wp_remote_retrieve_response_code( array $answer ): int { return $answer[0]; }
function wp_remote_retrieve_body( array $answer ): string { return $answer[1]; }
function get_option( string $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
function delete_option( string $name ): bool { unset( $GLOBALS['options'][ $name ] ); $GLOBALS['done'][] = 'without ' . $name; return true; }
function current_user_can( string $capability ): bool { return 'manage_options' === $capability && $GLOBALS['actor']; }
function check_admin_referer( string $action ): void { if ( ( $_POST['_wpnonce'] ?? '' ) !== $action ) throw new First_Setup_Stop( 'nonce' ); }
function wp_nonce_field( string $action ): void { echo '<input type="hidden" name="_wpnonce" value="' . $action . '">'; }
function wp_die( ...$arguments ): never { throw new First_Setup_Stop( 'refused' ); }
function wp_safe_redirect( string $address ): void { throw new First_Setup_Stop( substr( $address, strlen( 'https://site.test/wp-admin/admin.php?page=iarf-network-first-setup' ) ) ); }
function rest_do_request( WP_REST_Request $request ): First_Setup_Answer { $GLOBALS['sent'][] = $request; return new First_Setup_Answer( $GLOBALS['status'][ $request->method ] ?? 200 ); }
function bp_is_active(): bool { return true; }
function flush_rewrite_rules(): void { $GLOBALS['done'][] = 'flushed'; }
function iarf_network_missing_buddypress_components(): array { return $GLOBALS['parts']; }
function iarf_network_switch_on_buddypress_components(): void { $GLOBALS['parts'] = array(); }
function iarf_network_permalinks_are_pretty(): bool { return $GLOBALS['pretty']; }
function iarf_network_theme_colour(): string { return '#1F2937'; }
function iarf_network_identity(): array { return array( 'name' => iarf_network_name(), 'short_name' => iarf_network_name() ); }
function iarf_network_name(): string { return 'Circle <b onclick="x">'; }
function iarf_network_app_identity(): array { return array( 'any' => array( 192 => '/icon.png' ) ); }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-first-setup.php';

$expect = static function ( bool $passed, string $what ) use ( &$checks ): void {
	++$checks;
	if ( ! $passed ) {
		fwrite( STDERR, "First set-up test failed: {$what}\n" );
		exit( 1 );
	}
};
$send = static function ( array $fields, bool $signed = true ): string {
	$_POST = $fields + ( $signed ? array( '_wpnonce' => 'iarf_network_first_setup' ) : array() );
	try {
		IARF_First_Setup::keep();
	} catch ( First_Setup_Stop $stop ) {
		return $stop->getMessage();
	}
	return 'nothing';
};
$shown = static function ( string $step, string $note = '' ): string {
	ob_start();
	IARF_First_Setup::render( $step, $note );
	return (string) ob_get_clean();
};

// Who may.
$actor = false;
$expect( 'refused' === $send( array( 'step' => 'needs' ) ), 'only an administrator sets the site up' );
$actor = true;
$expect( 'nonce' === $send( array( 'step' => 'needs' ), false ) && ! $pretty && array() !== $parts, 'a form from elsewhere changes nothing' );

// What it needs.
$expect( str_contains( $shown( 'needs' ), 'Put this in place' ) && ! str_contains( $shown( 'needs' ), 'href="/there"' ), 'what the button does needs no way to another page' );
foreach ( array( array( 404, 'Not found' ), array( 200, 'Another page' ), array( 0, '' ) ) as $server ) {
	$expect( '&step=needs&note=addresses' === $send( array( 'step' => 'needs' ) ) && '' === $wp_rewrite->structure && 'without rewrite_rules' === end( $done ), 'a server where the app does not answer keeps its addresses' );
}
$expect( array() === $parts, 'one press switches the parts of BuddyPress on' );
$expect( ! str_contains( $shown( 'needs', 'addresses' ), '<form' ) && str_contains( $shown( 'needs', 'addresses' ), 'href="/there"' ), 'then the page where addresses are chosen is named' );
$server = array( 200, '<div id="iarf-network-app-root"></div>' );
$done   = array();
$expect( '&step=needs' === $send( array( 'step' => 'needs' ) ) && '/%postname%/' === $wp_rewrite->structure, 'and gives readable addresses where the server can' );
$expect( array( 'flushed', 'without rewrite_rules', 'asked https://site.test/network/ at readable addresses' ) === $done, 'after the app has answered at one' );
$expect( ! str_contains( $shown( 'needs' ), '<form' ) && str_contains( $shown( 'needs' ), 'step=name' ), 'with all in place it goes on' );
$wp_rewrite->structure = 'as it was';
$send( array( 'step' => 'needs' ) );
$expect( 'as it was' === $wp_rewrite->structure, 'a structure that the site has chosen stays' );

// Name and sender.
$done = array();
$expect( '&step=people' === $send( array( 'step' => 'name' ) ) && array( 'identity' ) === $done, 'the name is kept' );
$expect( '&step=people&note=address' === $send( array( 'step' => 'people', 'from_name' => 'Circle', 'from_address' => 'not an address' ) ) && array() === $sent, 'half an address is not sent on' );
$expect( '&step=extras' === $send( array( 'step' => 'people', 'from_name' => 'O\\\'Neill Circle', 'from_address' => 'hello@site.test' ) ), 'the sender is kept' );
$kept = json_decode( $sent[0]->body, true )['identities'];
$expect( 'PATCH' === $sent[0]->method && array( 'account', 'notifications', 'updates', 'newsletter' ) === array_keys( $kept ) && "O'Neill Circle" === $kept['updates']['from_name'], 'for every kind of mail' );
$expect( 'hello@site.test' === $kept['account']['fixed_reply_to'] && ! isset( $kept['newsletter']['fixed_reply_to'] ), 'answers follow the sender, unless they went elsewhere' );
$sender = array( 'step' => 'people', 'from_name' => 'Circle', 'from_address' => 'hello@site.test' );
$expect( '&step=people&note=sent' === $send( $sender + array( 'test' => '1' ) ) && '/iarf/v1/admin/email/test' === end( $sent )->route, 'a test can be sent' );
$status = array( 'POST' => 429 );
$expect( '&step=people&note=later' === $send( $sender + array( 'test' => '1' ) ), 'too many tests are told apart from' );
$status = array( 'POST' => 502 );
$expect( '&step=people&note=failed' === $send( $sender + array( 'test' => '1' ) ), 'a server that sends nothing' );
$status = array( 'PATCH' => 400 );
$sent   = array();
$expect( '&step=people&note=refused' === $send( $sender + array( 'test' => '1' ) ) && 1 === count( $sent ), 'no test goes out for a sender that was refused' );
$status = array();
foreach ( array(
	'set in wp-config.php'      => array( 'locks', array( 'identities.account.fixed_reply_to' => 'protected_identity' ) ),
	'set by a filter'           => array( 'filters', array( 'iarf_email_identity_overrides' ) ),
	'that differ between mails' => array( 'senders', array( 'newsletter' => 'news@site.test' ) ),
) as $which => list( $where, $value ) ) {
	$sent              = array();
	$GLOBALS[ $where ] = $value;
	$expect( '&step=extras' === $send( $sender ) && array() === $sent && ! str_contains( $shown( 'people' ), 'from_address' ), "senders {$which} have no form and stay" );
	$GLOBALS[ $where ] = array();
}
$expect( str_contains( $shown( 'people' ), 'from_address' ), 'one sender for all has the form' );

// What is printed.
foreach ( array( 'needs', 'name', 'people', 'extras', 'done' ) as $step ) {
	$html = $shown( $step, 'sent' );
	$expect( ! str_contains( $html, '<b onclick' ) && str_contains( $html, 'Circle &lt;b' ) && 1 === substr_count( $html, 'aria-current="step"' ), "the name is text on the step {$step}" );
}
$expect( ! str_contains( $shown( 'people', 'made-up' ), 'role="status"' ), 'an unknown note says nothing' );
$expect( array( '#ffffff', '#ffffff', '#000000', '#000000' ) === array_map( array( IARF_First_Setup::class, 'ink' ), array( '#1f2937', '#0a7c86', '#f4d35e', '#ffffff' ) ), 'the writing can be read on the colour' );

echo "First set-up test passed: {$checks} checks.\n";
