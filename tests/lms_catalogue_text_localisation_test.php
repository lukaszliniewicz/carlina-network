<?php
/**
 * Catalogue title and intro as site text (`network.lms`).
 *
 * Covers the declaration, the localised display fields the settings read adds,
 * English and untranslated pass-through, and the change announcement. No
 * WordPress installation or database.
 */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_text_field( $value ): string { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ); }
function maybe_unserialize( $value ) {
	if ( ! is_string( $value ) ) return $value;
	$unserialized = @unserialize( $value, [ 'allowed_classes' => false ] );
	return false !== $unserialized || 'b:0;' === $value ? $unserialized : $value;
}
function maybe_serialize( $value ) { return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value; }
function get_post_type( $post_id ) { return ''; }
function wp_get_attachment_image_src( $attachment_id, $size = 'thumbnail' ) { return false; }
function wp_get_attachment_url( $attachment_id ) { return false; }
function get_post( $post_id ) { return null; }
function get_post_mime_type( $post_id ) { return ''; }
function wp_cache_delete( $key, $group = '' ): bool { return true; }
function add_filter( $hook, $callback, $priority = 10, $accepted = 1 ): bool {
	$GLOBALS['catalogue_text_hooks'][] = [ $hook, $callback, $priority, $accepted ];
	return true;
}
function do_action( ...$args ): void { $GLOBALS['catalogue_text_actions'][] = $args; }
function determine_locale(): string { return (string) ( $GLOBALS['catalogue_text_locale'] ?? 'en_US' ); }
function get_locale(): string { return determine_locale(); }
function iarf_network_public_content_languages(): array { return $GLOBALS['catalogue_text_launched'] ?? []; }
function iarf_network_content_language(): ?string { return $GLOBALS['catalogue_text_prefix'] ?? null; }
function apply_filters( $hook, $value, ...$args ) {
	if ( 'iarf_site_text' !== $hook ) return $value;
	$GLOBALS['catalogue_text_lookups'][] = [ $value, ...$args ];
	$language = (string) ( $args[2] ?? '' );
	return $GLOBALS['catalogue_text_translations'][ $language ][ $value ] ?? $value;
}

final class Catalogue_Text_Test_DB {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	public array $rows = [];
	public bool $fail = false;
	public function prepare( $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		return json_encode( [ (string) $query, $args ], JSON_THROW_ON_ERROR );
	}
	public function get_results( $query, $output = null ): array {
		if ( $this->fail ) {
			$this->last_error = 'injected read failure';
			return [];
		}
		[ $sql, $args ] = json_decode( (string) $query, true, 64, JSON_THROW_ON_ERROR );
		$rows = [];
		foreach ( $args as $name ) {
			if ( array_key_exists( (string) $name, $this->rows ) ) {
				$rows[] = [ 'option_name' => (string) $name, 'option_value' => maybe_serialize( $this->rows[ (string) $name ] ) ];
			}
		}
		return $rows;
	}
}

$GLOBALS['wpdb'] = new Catalogue_Text_Test_DB();
$GLOBALS['catalogue_text_locale'] = 'en_US';
$GLOBALS['catalogue_text_launched'] = [ 'pl', 'de' ];
$GLOBALS['catalogue_text_prefix'] = null;
$GLOBALS['catalogue_text_hooks'] = [];
$GLOBALS['catalogue_text_actions'] = [];
$GLOBALS['catalogue_text_lookups'] = [];
$GLOBALS['catalogue_text_translations'] = [
	'pl' => [
		'Learning together' => 'Uczmy się razem',
		'<p>Welcome <em>all</em>.</p>' => '<p>Witamy <em>wszystkich</em>.</p>',
	],
	'de' => [ 'Learning together' => 'Gemeinsam lernen' ],
];

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-catalogue-header-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/class-lms-catalogue-text-localiser.php';

$GLOBALS['wpdb']->rows = [
	'iarf_lms_catalogue_header' => [ 'title' => 'Learning together', 'image_attachment_id' => 0, 'image_position' => [ 'x' => 50, 'y' => 50 ], 'overlay_color' => '#000000', 'overlay_intensity' => 80 ],
	'iarf_lms_intro_html' => '<p>Welcome <em>all</em>.</p>',
];

$checks = 0;
$assert = static function ( bool $ok, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $ok ) throw new RuntimeException( 'Catalogue text localisation failed: ' . $message );
};

/* Declaration: one pull-only group with both strings exactly as stored ------- */
$groups = IARF_LMS_Catalogue_Text_Localiser::declare_group( [ 'postlib.terms' => [ 'label' => 'Other' ] ] );
$assert( isset( $groups['postlib.terms'], $groups['network.lms'] ), 'the group must sit beside other producers' );
$assert( 'E-Learning catalogue header' === $groups['network.lms']['label'], 'the group label must name the catalogue header' );
$assert( [ 'label', 'strings', 'display' ] === array_keys( $groups['network.lms'] ) && [] === $groups['network.lms']['display'] && is_callable( $groups['network.lms']['strings'] ), 'the group must be pull-only with a callable string list' );
$assert( 1 === preg_match( '/^[a-z][a-z0-9_]{0,31}\.[a-z][a-z0-9_]{0,31}$/D', IARF_LMS_Catalogue_Text_Localiser::GROUP ), 'the group key must fit the site text contract' );
$strings = IARF_LMS_Catalogue_Text_Localiser::declared_strings();
$assert( [ [ 'value' => 'Learning together', 'format' => 'plain' ], [ 'value' => '<p>Welcome <em>all</em>.</p>', 'format' => 'html' ] ] === $strings, 'the declaration must carry the stored title and intro exactly' );

IARF_LMS_Catalogue_Text_Localiser::register_hooks();
$assert( [ 'iarf_site_text_groups', [ 'IARF_LMS_Catalogue_Text_Localiser', 'declare_group' ], 10, 1 ] === ( $GLOBALS['catalogue_text_hooks'][0] ?? null ), 'the group must be declared on the site text filter' );

/* English: unchanged, no lookup -------------------------------------------- */
$GLOBALS['catalogue_text_locale'] = 'en_GB';
$GLOBALS['catalogue_text_lookups'] = [];
$english = IARF_LMS_Catalogue_Header_Service::settings_projection();
$assert( 'Learning together' === $english['catalogue_title'] && '<p>Welcome <em>all</em>.</p>' === $english['intro_html'], 'stored fields must stay as stored' );
$assert( 'Learning together' === $english['catalogue_title_display'] && '<p>Welcome <em>all</em>.</p>' === $english['intro_html_display'], 'English display values must equal the source' );
$assert( 'en' === $english['catalogue_title_language'] && 'en' === $english['intro_language'] && [] === $GLOBALS['catalogue_text_lookups'], 'English must not look anything up' );

/* A published translation is served --------------------------------------- */
$GLOBALS['catalogue_text_locale'] = 'pl_PL';
$polish = IARF_LMS_Catalogue_Header_Service::settings_projection();
$assert( 'Uczmy się razem' === $polish['catalogue_title_display'] && '<p>Witamy <em>wszystkich</em>.</p>' === $polish['intro_html_display'], 'a published lookup must be served' );
$assert( 'pl' === $polish['catalogue_title_language'] && 'pl' === $polish['intro_language'], 'each display language must name the translation language' );
$assert( 'Learning together' === $polish['catalogue_title'] && '<p>Welcome <em>all</em>.</p>' === $polish['intro_html'], 'the stored source fields must not change' );
$assert( [ [ 'Learning together', 'network.lms', 'plain', 'pl' ], [ '<p>Welcome <em>all</em>.</p>', 'network.lms', 'html', 'pl' ] ] === $GLOBALS['catalogue_text_lookups'], 'each field must be looked up with its own format and group' );

/* A miss passes through --------------------------------------------------- */
$GLOBALS['catalogue_text_translations']['pl'] = [ 'Learning together' => 'Uczmy się razem', '<p>Welcome <em>all</em>.</p>' => '   ' ];
$miss = IARF_LMS_Catalogue_Header_Service::settings_projection();
$assert( 'Uczmy się razem' === $miss['catalogue_title_display'] && '<p>Welcome <em>all</em>.</p>' === $miss['intro_html_display'], 'a blank translation must keep the stored value' );
$assert( 'pl' === $miss['catalogue_title_language'] && 'en' === $miss['intro_language'], 'a translated title beside an untranslated intro must name each language' );
$GLOBALS['catalogue_text_translations']['pl'] = [];
$nothing = IARF_LMS_Catalogue_Header_Service::settings_projection();
$assert( 'Learning together' === $nothing['catalogue_title_display'] && '<p>Welcome <em>all</em>.</p>' === $nothing['intro_html_display'] && 'en' === $nothing['catalogue_title_language'] && 'en' === $nothing['intro_language'], 'a miss must pass through and report English' );

/* The request language follows the prefix, then the request locale -------- */
$GLOBALS['catalogue_text_prefix'] = 'de';
$GLOBALS['catalogue_text_locale'] = 'en_GB';
$assert( 'de' === IARF_LMS_Catalogue_Text_Localiser::request_language(), 'an accepted prefix must win' );
$assert( 'Gemeinsam lernen' === IARF_LMS_Catalogue_Header_Service::settings_projection()['catalogue_title_display'], 'the prefix language must be served' );
$GLOBALS['catalogue_text_prefix'] = null;
$GLOBALS['catalogue_text_locale'] = 'pl_PL';
$assert( 'pl' === IARF_LMS_Catalogue_Text_Localiser::request_language(), 'the request locale must decide on a bare read' );
$GLOBALS['catalogue_text_locale'] = 'fr_FR';
$assert( '' === IARF_LMS_Catalogue_Text_Localiser::request_language(), 'an unlaunched language must not be served' );
$GLOBALS['catalogue_text_locale'] = 'en_US';
$assert( '' === IARF_LMS_Catalogue_Text_Localiser::request_language(), 'English is the source language' );

/* A page-named language (`lang`) decides over the REST locale -------------- */
$GLOBALS['catalogue_text_translations']['pl'] = [ 'Learning together' => 'Uczmy się razem', '<p>Welcome <em>all</em>.</p>' => '<p>Witamy <em>wszystkich</em>.</p>' ];
$GLOBALS['catalogue_text_locale'] = 'en_US';
$named = IARF_LMS_Catalogue_Header_Service::settings_projection( 'pl' );
$assert( 'Uczmy się razem' === $named['catalogue_title_display'] && 'pl' === $named['intro_language'], 'a launched page language must be served on an English REST locale' );
$assert( 'pl' === IARF_LMS_Catalogue_Text_Localiser::for_language( 'pl-PL' )->language(), 'a regional tag must resolve to its primary language' );
$assert( ! IARF_LMS_Catalogue_Text_Localiser::for_language( 'fr' )->active() && ! IARF_LMS_Catalogue_Text_Localiser::for_language( 'en' )->active() && ! IARF_LMS_Catalogue_Text_Localiser::for_language( '<script>' )->active(), 'English, unlaunched and malformed page languages must be inactive' );
$GLOBALS['catalogue_text_locale'] = 'pl_PL';
$english_page = IARF_LMS_Catalogue_Header_Service::settings_projection( 'en' );
$assert( 'Learning together' === $english_page['catalogue_title_display'] && 'en' === $english_page['catalogue_title_language'], 'an English page must get the source even for a Polish account' );

/* A changed header or description is one announcement per request --------- */
IARF_LMS_Catalogue_Text_Localiser::announce_change();
IARF_LMS_Catalogue_Text_Localiser::announce_change();
$assert( [ [ 'iarf_site_text_changed', 'network.lms' ] ] === $GLOBALS['catalogue_text_actions'], 'a change must be announced once per request' );

/* An unreadable store is unavailable, not empty --------------------------- */
$GLOBALS['wpdb']->fail = true;
$refused = false;
try {
	IARF_LMS_Catalogue_Text_Localiser::declared_strings();
} catch ( RuntimeException $error ) {
	$refused = true;
}
$assert( $refused, 'an unreadable catalogue must not declare an empty group' );
$GLOBALS['wpdb']->fail = false;

echo json_encode( [ 'status' => 'passed', 'checks' => $checks, 'scope' => 'Site text declaration and catalogue display fields; no native site text plugin or database' ], JSON_THROW_ON_ERROR ) . "\n";
