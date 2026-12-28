<?php
/**
 * The shared mail language rule and switch (TR-52a, rules 1 and 2).
 *
 * One check per claim, named as the packet asks:
 *  - the rule: installed account locale, not installed, empty, no
 *    user, and de_DE_formal, each resolved by the appearance runtime's
 *    own admission function, loaded here for real;
 *  - the switch restores after each recipient, including when the
 *    callback throws, so the next recipient and the rest of the
 *    request are back in the previous locale;
 *  - grouping by locale, for producers that render once per language.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['mail_locale_meta'] = [];
$GLOBALS['mail_locale_available'] = [ 'pl_PL', 'de_DE', 'de_DE_formal', 'nl_NL', 'hu_HU', 'ja', 'hi_IN' ];
$GLOBALS['mail_locale_current'] = 'en_US';
$GLOBALS['mail_locale_stack'] = [];

function add_filter( ...$args ) {}
function add_action( ...$args ) {}
function apply_filters( $hook, $value, ...$args ) {
	$callback = $GLOBALS['mail_locale_filters'][ $hook ] ?? null;
	return null === $callback ? $value : $callback( $value, ...$args );
}
/** The site's own language follows the test's current locale, as get_locale() did before the option reader existed. */
function get_option( $name, $default = false ) {
	if ( 'WPLANG' === $name ) return $GLOBALS['mail_locale_current'];
	return $GLOBALS['mail_locale_options'][ $name ] ?? $default;
}
function get_user_meta( $user_id, $key, $single = false ) {
	if ( 'locale' === $key ) return $GLOBALS['mail_locale_meta'][ (int) $user_id ] ?? '';
	return '';
}
function get_available_languages() {
	return $GLOBALS['mail_locale_available'];
}
function get_locale() {
	return $GLOBALS['mail_locale_current'];
}
function switch_to_locale( $locale ) {
	if ( ! empty( $GLOBALS['mail_locale_throw_switch'] ) ) throw new RuntimeException( 'switch hook exploded' );
	if ( ! empty( $GLOBALS['mail_locale_refuse_en'] ) && 'en_US' === $locale ) return false;
	$GLOBALS['mail_locale_stack'][] = $GLOBALS['mail_locale_current'];
	$GLOBALS['mail_locale_current'] = (string) $locale;
	return true;
}
function restore_previous_locale() {
	$previous = array_pop( $GLOBALS['mail_locale_stack'] );
	if ( is_string( $previous ) ) $GLOBALS['mail_locale_current'] = $previous;
}

function mail_locale_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Mail locale test failed: {$message}\n" );
		exit( 1 );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/appearance-v1/locale.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';

/** Changes the installed languages, as the next request would find them: the answers are kept for one request. */
function mail_locale_install( array $locales ): void {
	$GLOBALS['mail_locale_available'] = $locales;
	iarf_locale_reset_v1();
}

mail_locale_assert( function_exists( 'iarf_locale_valid_v1' ), 'the appearance admission rule must load for this test' );

// The rule: an installed account locale wins.
$GLOBALS['mail_locale_meta'][7] = 'pl_PL';
mail_locale_assert( 'pl_PL' === IARF_Mail_Locale::locale_for_user( 7 ), 'an installed account locale is the mail locale' );

// The rule: a chosen locale that is not installed falls back to English.
$GLOBALS['mail_locale_meta'][8] = 'sv_SE';
mail_locale_assert( 'en_US' === IARF_Mail_Locale::locale_for_user( 8 ), 'a locale with no installed language falls back to English' );

// The rule: malformed values are not a locale either.
$GLOBALS['mail_locale_meta'][9] = '../../pl_PL';
mail_locale_assert( 'en_US' === IARF_Mail_Locale::locale_for_user( 9 ), 'a malformed locale value falls back to English' );

// The rule: no chosen language (empty meta) is English, even while
// another locale is active in this request.
$GLOBALS['mail_locale_meta'][10] = '';
mail_locale_assert( 'en_US' === IARF_Mail_Locale::locale_for_user( 10 ), 'an empty account locale is English' );

// The rule: no user id is English.
mail_locale_assert( 'en_US' === IARF_Mail_Locale::locale_for_user( 0 ), 'mail with no recipient user is English' );
mail_locale_assert( 'en_US' === IARF_Mail_Locale::locale_for_user( -3 ), 'a negative recipient user is English' );

// de_DE_formal: kept when installed, because the German catalogue is
// the formal one; English when it is not installed, like any other.
$GLOBALS['mail_locale_meta'][11] = 'de_DE_formal';
mail_locale_assert( 'de_DE_formal' === IARF_Mail_Locale::locale_for_user( 11 ), 'an installed de_DE_formal stays de_DE_formal' );
mail_locale_install( [ 'pl_PL', 'de_DE', 'nl_NL', 'hu_HU', 'ja', 'hi_IN' ] );
mail_locale_assert( 'en_US' === IARF_Mail_Locale::locale_for_user( 11 ), 'a de_DE_formal with no installed formal catalogue falls back to English' );
mail_locale_install( [ 'pl_PL', 'de_DE', 'de_DE_formal', 'nl_NL', 'hu_HU', 'ja', 'hi_IN' ] );

// The switch: the callback runs in the recipient locale and the
// previous locale (and its stack) is back afterwards.
$seen = IARF_Mail_Locale::in_locale( 7, static fn() => $GLOBALS['mail_locale_current'] );
mail_locale_assert( 'pl_PL' === $seen, 'the callback runs in the recipient locale' );
mail_locale_assert( 'en_US' === $GLOBALS['mail_locale_current'] && [] === $GLOBALS['mail_locale_stack'], 'the previous locale is restored after the callback' );

// The switch: a recipient already in the active locale is still
// switched (and restored), because WordPress may refuse the switch
// and the signed-in user's language would otherwise win.
$seen_same = IARF_Mail_Locale::in_locale( 10, static fn() => [ $GLOBALS['mail_locale_current'], IARF_Mail_Locale::active_locale() ] );
mail_locale_assert( [ 'en_US', 'en_US' ] === $seen_same, 'an English recipient in an English request still runs under the mail switch' );
mail_locale_assert( 'en_US' === $GLOBALS['mail_locale_current'] && [] === $GLOBALS['mail_locale_stack'] && null === IARF_Mail_Locale::active_locale(), 'the mail stack and the previous locale are restored after a same-locale switch' );

// The leak test that matters most: rendering for one member throws,
// and the next member and the rest of the request still see the
// previous locale.
$thrown = false;
try {
	IARF_Mail_Locale::in_locale( 7, static function() {
		throw new RuntimeException( 'rendering failed' );
	} );
} catch ( RuntimeException $error ) {
	$thrown = true;
}
mail_locale_assert( $thrown, 'a throwing callback still propagates' );
mail_locale_assert( 'en_US' === $GLOBALS['mail_locale_current'] && [] === $GLOBALS['mail_locale_stack'], 'the locale is restored after a throwing callback' );
$next_seen = IARF_Mail_Locale::in_locale( 11, static fn() => $GLOBALS['mail_locale_current'] );
mail_locale_assert( 'de_DE_formal' === $next_seen, 'the next recipient still gets their own locale after a failure' );
mail_locale_assert( 'en_US' === $GLOBALS['mail_locale_current'], 'the request locale is back after the next recipient too' );

// Nested switches restore in order (a producer switch inside another).
$GLOBALS['mail_locale_current'] = 'nl_NL';
$outer = IARF_Mail_Locale::in_locale( 7, static function() {
	$inner_seen = IARF_Mail_Locale::in_locale( 11, static fn() => $GLOBALS['mail_locale_current'] );
	return [ $inner_seen, $GLOBALS['mail_locale_current'] ];
} );
mail_locale_assert( [ 'de_DE_formal', 'pl_PL' ] === $outer, 'a nested switch restores to the outer recipient locale' );
mail_locale_assert( 'nl_NL' === $GLOBALS['mail_locale_current'] && [] === $GLOBALS['mail_locale_stack'], 'a nested switch restores the request locale at the end' );
$GLOBALS['mail_locale_current'] = 'en_US';

// A refused WordPress switch (WordPress will not switch to en_US
// when the request already determines en_US) still leaves the mail
// stack in charge for the duration of the callback.
$GLOBALS['mail_locale_refuse_en'] = true;
$refused_seen = IARF_Mail_Locale::in_locale( 10, static fn() => [ $GLOBALS['mail_locale_current'], IARF_Mail_Locale::active_locale(), IARF_Mail_Locale::in_mail_switch() ] );
mail_locale_assert( [ 'en_US', 'en_US', true ] === $refused_seen, 'a refused en_US switch still activates the mail stack' );
mail_locale_assert( null === IARF_Mail_Locale::active_locale(), 'the mail stack is empty after a refused switch' );
$GLOBALS['mail_locale_refuse_en'] = false;

// With no switch active there is no mail locale.
mail_locale_assert( null === IARF_Mail_Locale::active_locale() && ! IARF_Mail_Locale::in_mail_switch(), 'outside a switch, no mail locale is active' );

// A throwing switch hook cannot leave the mail stack (or a
// half-open switch) active, and the callback never runs.
$GLOBALS['mail_locale_throw_switch'] = true;
$callback_ran = false;
$switch_threw = false;
try {
	IARF_Mail_Locale::in_locale( 7, static function() use ( &$callback_ran ) { $callback_ran = true; } );
} catch ( RuntimeException $error ) {
	$switch_threw = true;
}
mail_locale_assert( $switch_threw && ! $callback_ran, 'a throwing switch hook propagates and the callback does not run' );
mail_locale_assert( null === IARF_Mail_Locale::active_locale() && [] === $GLOBALS['mail_locale_stack'] && 'en_US' === $GLOBALS['mail_locale_current'], 'a throwing switch leaves no mail locale or WordPress switch active' );
$GLOBALS['mail_locale_throw_switch'] = false;

// The sign-up language map (TR-52b1): a site with no filter offers its own language alone, with no account locale
// table. A filter names the offered languages and their locales, and Registration and Google sign-up both read them.
mail_locale_assert(
	[] === iarf_network_account_locales() && [ 'en' ] === iarf_network_interface_languages(),
	'a site with no filter offers its own language alone, with no account locale table'
);

// A French site offers its own language alone, and a language offered without a map entry takes its installed locale.
$saved_available = $GLOBALS['mail_locale_available'];
$saved_current   = $GLOBALS['mail_locale_current'];
$GLOBALS['mail_locale_current'] = 'fr_FR';
mail_locale_install( [ 'en_US', 'fr_FR' ] );
mail_locale_assert( [ 'fr' ] === iarf_network_interface_languages(), 'a French site offers its own language alone' );
mail_locale_assert( 'fr' === iarf_network_source_language(), 'a French site writes its content in its own language' );
mail_locale_assert( 'fr_FR' === IARF_Mail_Locale::account_locale_for_language( 'fr' ), 'the offered language takes its installed locale' );
mail_locale_install( [ 'en_US', 'fr_CA', 'fr_FR' ] );
mail_locale_assert( 'fr_FR' === IARF_Mail_Locale::account_locale_for_language( 'fr' ), 'the site\'s own variant comes before another one that is installed' );
mail_locale_install( [ 'en_US', 'fr_FR' ] );
mail_locale_assert( null === IARF_Mail_Locale::account_locale_for_language( 'pl' ), 'a language the French site does not offer has no account locale' );
mail_locale_assert( null === IARF_Mail_Locale::account_locale_for_language( 'en' ), 'English is not offered on a French site' );
$GLOBALS['mail_locale_current'] = $saved_current;
mail_locale_install( $saved_available );

// Filters name the offered languages and their account locales. Only lower-case codes with a locale name are used.
$GLOBALS['mail_locale_filters']['iarf_network_interface_languages'] = static fn( $value ) => [ 'en', 'de', 'pl' ];
$GLOBALS['mail_locale_filters']['iarf_network_account_locales'] = static fn( $value ) => [ 'pl' => 'pl_PL', 'de' => 'de_DE_formal' ];
mail_locale_assert( 'pl_PL' === IARF_Mail_Locale::account_locale_for_language( 'pl' ), 'a filtered account locale answers' );
mail_locale_assert( 'de_DE_formal' === IARF_Mail_Locale::account_locale_for_language( 'de' ), 'a filtered formal German account locale answers' );
mail_locale_assert( null === IARF_Mail_Locale::account_locale_for_language( 'xx' ), 'an unlisted language has no account locale' );
mail_locale_assert( null === IARF_Mail_Locale::account_locale_for_language( '' ), 'no language has no account locale' );
mail_locale_assert( null === IARF_Mail_Locale::account_locale_for_language( 'PL' ), 'language codes are the exact lower-case served codes' );
unset( $GLOBALS['mail_locale_filters'] );

// English is stored as the site's English, as Site Platform stores it (da7e8be):
// en_GB on a site set to en_GB with that language installed, en_US otherwise.
$site_before = $GLOBALS['mail_locale_current'];
$available_before = $GLOBALS['mail_locale_available'];
mail_locale_install( [ ...$available_before, 'en_GB' ] );
$GLOBALS['mail_locale_current'] = 'en_GB';
mail_locale_assert( 'en_GB' === IARF_Mail_Locale::account_locale_for_language( 'en' ), 'en is the site English when the site is en_GB' );
mail_locale_install( $available_before );
mail_locale_assert( 'en_US' === IARF_Mail_Locale::account_locale_for_language( 'en' ), 'an uninstalled site English falls back to en_US' );
$GLOBALS['mail_locale_current'] = 'pl_PL';
$GLOBALS['mail_locale_filters']['iarf_network_interface_languages'] = static fn( $value ) => [ 'en', 'pl' ];
mail_locale_assert( 'en_US' === IARF_Mail_Locale::account_locale_for_language( 'en' ), 'a site whose own language is not English stores en_US for English' );
unset( $GLOBALS['mail_locale_filters']['iarf_network_interface_languages'] );
$GLOBALS['mail_locale_current'] = 'en_US';
mail_locale_assert( 'en_US' === IARF_Mail_Locale::account_locale_for_language( 'en' ), 'a US English site stores en_US' );
$GLOBALS['mail_locale_current'] = $site_before;

// Everyone without a usable stored language gets the site's English too,
// on an en_GB site: no account, an empty choice, an uninstalled choice,
// and an uninstalled stored locale inside the switch.
mail_locale_install( [ ...$available_before, 'en_GB' ] );
$GLOBALS['mail_locale_current'] = 'en_GB';
mail_locale_assert( 'en_GB' === IARF_Mail_Locale::locale_for_user( 0 ), 'mail with no recipient account is in the site English' );
mail_locale_assert( 'en_GB' === IARF_Mail_Locale::locale_for_user( 10 ), 'an empty account locale is the site English' );
mail_locale_assert( 'en_GB' === IARF_Mail_Locale::locale_for_user( 8 ), 'an uninstalled account locale falls back to the site English' );
mail_locale_assert( 'pl_PL' === IARF_Mail_Locale::locale_for_user( 7 ), 'a chosen installed locale still wins' );
$seen_site = IARF_Mail_Locale::in_locale_for_locale( 'xx_YY', static fn() => IARF_Mail_Locale::active_locale() );
mail_locale_assert( 'en_GB' === $seen_site, 'an uninstalled stored locale falls back to the site English inside the switch' );
mail_locale_install( $available_before );
$GLOBALS['mail_locale_current'] = $site_before;

// Mail with no account yet (a Google sign-up's first confirmation) is
// written under a stored language code's locale, through the same
// switch, and the request locale is restored afterwards.
$seen_code = IARF_Mail_Locale::in_locale_for_locale( 'pl_PL', static fn() => [ $GLOBALS['mail_locale_current'], IARF_Mail_Locale::active_locale() ] );
mail_locale_assert( [ 'pl_PL', 'pl_PL' ] === $seen_code, 'a stored language locale drives the same switch' );
mail_locale_assert( 'en_US' === $GLOBALS['mail_locale_current'] && [] === $GLOBALS['mail_locale_stack'] && null === IARF_Mail_Locale::active_locale(), 'the stored-language switch restores afterwards' );
$seen_invalid = IARF_Mail_Locale::in_locale_for_locale( 'xx_YY', static fn() => IARF_Mail_Locale::active_locale() );
mail_locale_assert( 'en_US' === $seen_invalid, 'an uninstalled stored locale falls back to English inside the switch' );

echo "Mail locale test passed.\n";
