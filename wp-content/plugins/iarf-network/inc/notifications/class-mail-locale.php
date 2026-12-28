<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/site-languages.php';

/**
 * The one language rule for mail, and the one locale switch.
 *
 * A member gets mail in the account language they chose (their own
 * `locale` user meta), when that locale is installed and valid by the
 * same admission rule the appearance runtime uses. Everyone else gets
 * the site's English (site_english_locale(): en_GB since the site
 * language became en_GB, en_US on a site without an English locale):
 * members who never chose a language, members whose chosen language is
 * not installed, and mail with no recipient user at all.
 * `de_DE_formal` is an ordinary installed locale here, exactly as the
 * appearance runtime treats it; only its HTML language tag needs its
 * special case, which the mail frame handles.
 *
 * `in_locale()` is the only place mail code switches locale. It always
 * restores the previous locale, including when the callback throws, so
 * a queued worker that writes mail for several members in one request
 * never leaks one member's language into the next member's mail or
 * into the rest of the request.
 *
 * The switch cannot rely on WordPress alone. The Network text domain
 * translates into the signed-in user's language unless a switch is
 * active, and WordPress refuses to switch to `en_US` when the request
 * already determines `en_US` (an MCP request from a Polish member, for
 * example). An English recipient would then get the sender's language.
 * So this class also keeps its own stack of mail locales, and the
 * gettext filters at the bottom of this file honour the top of that
 * stack before anything else: they run after the appearance runtime's
 * domain resolver and return the translation for the mail locale, or
 * the English source when there is none. The mail frame's defaults
 * and `<html lang>` check the same stack, so mail written with no
 * switch active at all keeps its English defaults.
 */
final class IARF_Mail_Locale {
	/** @var list<string> Active mail locales, innermost last. */
	private static array $stack = [];

	/**
	 * The account locale a language of the interface maps to, or null when the site does not offer that language. The
	 * languages and their locales come from iarf_network_interface_languages() and iarf_network_account_locales(). English
	 * is stored as the site's own English (site_english_locale()), as Site Platform stores it. A language with no entry
	 * takes the site's own locale when that is its language, and otherwise an installed locale of the language.
	 */
	public static function account_locale_for_language( string $language ): ?string {
		if ( ! in_array( $language, iarf_network_interface_languages(), true ) ) return null;
		if ( 'en' === $language ) return self::site_english_locale();
		$locales = iarf_network_account_locales();
		if ( isset( $locales[ $language ] ) ) return $locales[ $language ];
		// The site's own variant comes first, so a German site gives its own German and not the Austrian one.
		foreach ( array_merge( [ iarf_network_site_locale() ], get_available_languages() ) as $locale ) {
			if ( is_string( $locale ) && $language === strtolower( explode( '_', $locale )[0] ) && self::is_valid( $locale ) ) {
				return $locale;
			}
		}
		return null;
	}

	/**
	 * The site's English locale: the site language setting when it is
	 * an English locale that passes the admission rule (en_GB since the
	 * site language became en_GB), and en_US otherwise. Site Platform's
	 * site_english_locale() keeps the same rule. It reads the setting,
	 * not get_locale(), because mail is written inside locale switches
	 * and get_locale() answers with the switched locale there.
	 */
	public static function site_english_locale(): string {
		$site = '';
		if ( function_exists( 'get_option' ) ) {
			$site = (string) get_option( 'WPLANG', '' );
			if ( '' === $site && defined( 'WPLANG' ) ) $site = (string) WPLANG;
		} elseif ( function_exists( 'get_locale' ) ) {
			// A test harness without an option reader.
			$site = (string) get_locale();
		}
		if ( str_starts_with( $site, 'en_' ) && self::is_valid( $site ) ) return $site;
		return 'en_US';
	}

	/** The locale for one recipient, by the rule above. */
	public static function locale_for_user( int $user_id ): string {
		if ( $user_id <= 0 ) return self::site_english_locale();

		$chosen = '';
		if ( function_exists( 'get_user_meta' ) ) {
			$meta = get_user_meta( $user_id, 'locale', true );
			$chosen = is_string( $meta ) ? $meta : '';
		} elseif ( function_exists( 'get_user_locale' ) ) {
			// Without a meta reader (a lightweight test harness) the
			// user-locale reader is the only source available. Real
			// WordPress always has get_user_meta(), and the branch
			// above is what keeps an empty choice at English instead
			// of falling through to the site locale get_user_locale()
			// would return for it.
			$localized = get_user_locale( $user_id );
			$chosen = is_string( $localized ) ? $localized : '';
		}
		if ( '' === $chosen ) return self::site_english_locale();

		return self::is_valid( $chosen ) ? $chosen : self::site_english_locale();
	}

	/**
	 * Whether a locale passes the appearance runtime's admission rule:
	 * a well-formed WordPress locale that is installed, or en_US.
	 *
	 * @param mixed $locale Raw locale candidate.
	 */
	public static function is_valid( $locale ): bool {
		if ( function_exists( 'iarf_locale_valid_v1' ) ) {
			return iarf_locale_valid_v1( $locale );
		}
		if ( ! is_string( $locale ) || 1 !== preg_match( '/^[a-z]{2,3}(?:_[A-Za-z0-9]{2,8}){0,2}$/D', $locale ) ) {
			return false;
		}
		if ( 'en_US' === $locale ) return true;
		if ( function_exists( 'get_available_languages' ) ) {
			return in_array( $locale, (array) get_available_languages(), true );
		}
		// No installed-language list in this environment (a test
		// harness): a well-formed locale is taken at face value.
		return true;
	}

	/** Whether any mail switch is active in this request. */
	public static function in_mail_switch(): bool {
		return [] !== self::$stack;
	}

	/** The innermost active mail locale, or null when no switch is active. */
	public static function active_locale(): ?string {
		return [] === self::$stack ? null : self::$stack[ array_key_last( self::$stack ) ];
	}

	/**
	 * Run a callback under one recipient's locale, restoring the
	 * previous locale afterwards whatever the callback does.
	 *
	 * The WordPress switch is always attempted, even when the
	 * recipient's locale is the request's current locale: WordPress
	 * may refuse an `en_US` switch it considers already active, and
	 * the Network domain would then still follow the signed-in user.
	 * The mail stack above is what makes the recipient's language
	 * win in that case, for text and for the frame alike.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public static function in_locale( int $user_id, callable $callback ) {
		return self::in_locale_for_locale( self::locale_for_user( $user_id ), $callback );
	}

	/**
	 * Run a callback under one explicit locale: the same switch as
	 * in_locale(), for mail whose reader has no account yet but whose
	 * language was stored with the sign-up (a Google sign-up's first
	 * confirmation, TR-52b1). A locale that is not installed falls
	 * back to English, by the same admission rule.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public static function in_locale_for_locale( string $locale, callable $callback ) {
		$locale = self::is_valid( $locale ) ? $locale : self::site_english_locale();
		$switched = false;
		try {
			// Inside the try, so a throwing switch_locale or
			// change_locale hook cannot leave either stack active.
			self::$stack[] = $locale;
			if ( function_exists( 'switch_to_locale' ) ) {
				$switched = true === switch_to_locale( $locale );
			}
			return $callback();
		} finally {
			array_pop( self::$stack );
			if ( $switched && function_exists( 'restore_previous_locale' ) ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Translate one Network-domain string for the active mail locale.
	 * With no catalogue for that locale the English source stands, as
	 * it does in the appearance resolver for an untranslated locale.
	 *
	 * @param string|null $context
	 */
	private static function translate_for_active_mail_locale( string $singular, ?string $plural, int $count, ?string $context ): ?string {
		$locale = self::active_locale();
		if ( null === $locale ) return null;
		$catalogue = null;
		if ( function_exists( 'iarf_locale_domain_catalogue_v1' ) ) {
			$directory = '';
			if ( function_exists( 'iarf_locale_domain_registry_v1' ) ) {
				$registry = iarf_locale_domain_registry_v1();
				$directory = is_string( $registry['iarf-network'] ?? null ) ? $registry['iarf-network'] : '';
			}
			if ( '' === $directory ) $directory = dirname( __DIR__, 2 ) . '/languages';
			$catalogue = iarf_locale_domain_catalogue_v1( 'iarf-network', $directory, $locale );
		}
		if ( null === $catalogue ) {
			return null === $plural || 1 === $count ? $singular : $plural;
		}
		return null === $plural
			? $catalogue->translate( $singular, $context )
			: $catalogue->translate_plural( $singular, $plural, $count, $context );
	}

	/** @param mixed $translation @param mixed $domain @return mixed */
	public static function gettext_filter( $translation, $text, $domain ) {
		if ( 'iarf-network' !== $domain ) return $translation;
		$translated = self::translate_for_active_mail_locale( (string) $text, null, 1, null );
		return null === $translated ? $translation : $translated;
	}

	/** @param mixed $translation @param mixed $context @param mixed $domain @return mixed */
	public static function gettext_context_filter( $translation, $text, $context, $domain ) {
		if ( 'iarf-network' !== $domain ) return $translation;
		$translated = self::translate_for_active_mail_locale( (string) $text, null, 1, (string) $context );
		return null === $translated ? $translation : $translated;
	}

	/** @param mixed $translation @param mixed $count @param mixed $domain @return mixed */
	public static function ngettext_filter( $translation, $singular, $plural, $count, $domain ) {
		if ( 'iarf-network' !== $domain ) return $translation;
		$translated = self::translate_for_active_mail_locale( (string) $singular, (string) $plural, (int) $count, null );
		return null === $translated ? $translation : $translated;
	}

	/** @param mixed $translation @param mixed $count @param mixed $context @param mixed $domain @return mixed */
	public static function ngettext_context_filter( $translation, $singular, $plural, $count, $context, $domain ) {
		if ( 'iarf-network' !== $domain ) return $translation;
		$translated = self::translate_for_active_mail_locale( (string) $singular, (string) $plural, (int) $count, (string) $context );
		return null === $translated ? $translation : $translated;
	}
}

// The domain resolver (appearance runtime, priority 10) translates into
// the signed-in user's language while no WordPress switch is active.
// These run after it and give the active mail locale the last word.
if ( function_exists( 'add_filter' ) && ! defined( 'IARF_MAIL_LOCALE_HOOKS' ) ) {
	define( 'IARF_MAIL_LOCALE_HOOKS', true );
	add_filter( 'gettext_iarf-network', [ 'IARF_Mail_Locale', 'gettext_filter' ], 20, 3 );
	add_filter( 'gettext_with_context_iarf-network', [ 'IARF_Mail_Locale', 'gettext_context_filter' ], 20, 4 );
	add_filter( 'ngettext_iarf-network', [ 'IARF_Mail_Locale', 'ngettext_filter' ], 20, 5 );
	add_filter( 'ngettext_with_context_iarf-network', [ 'IARF_Mail_Locale', 'ngettext_context_filter' ], 20, 6 );
}
