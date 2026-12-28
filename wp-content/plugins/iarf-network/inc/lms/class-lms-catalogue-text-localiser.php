<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Catalogue header title and introduction in the reader's language.
 *
 * Both are site data an administrator edits, so they are declared as one
 * pull-only site text group (`iarf_site_text_groups`) and read back through
 * `iarf_site_text`. On an English request, without the content-language
 * plugin, or for a string with no published translation, every value comes
 * back exactly as stored. Stored values are never written here; the
 * administrator editor keeps reading and saving the source fields.
 */
final class IARF_LMS_Catalogue_Text_Localiser {
	public const GROUP = 'network.lms';
	private const LABEL = 'E-Learning catalogue header';

	private string $language;
	/** @var callable(string,string,string):mixed */
	private $lookup;
	private static bool $announced = false;

	/**
	 * @param string        $locale WordPress locale or language tag of the reader.
	 * @param callable|null $lookup Translation lookup for tests: (value, format, language) => mixed.
	 */
	public function __construct( string $locale, ?callable $lookup = null ) {
		$this->language = self::language_code( $locale );
		$this->lookup   = $lookup ?? static function( string $value, string $format, string $language ) {
			/**
			 * Lets a translation plugin supply the published translation of a piece of editable site text.
			 * Return the value unchanged when there is no translation.
			 */
			return apply_filters( 'iarf_site_text', $value, self::GROUP, $format, $language );
		};
	}

	/** The catalogue language for this request. */
	public static function for_request(): self {
		return new self( self::request_language() );
	}

	/**
	 * The catalogue in a language the page named (`lang`), when it is launched.
	 *
	 * A REST read carries no prefix, and Site Platform leaves REST locales alone,
	 * so a guest on `/pl/network/courses/` would otherwise get the English header
	 * under a Polish interface. English or an unlaunched language is inactive.
	 */
	public static function for_language( string $language ): self {
		$code = self::language_code( $language );
		return new self( in_array( $code, self::launched_languages(), true ) ? $code : '' );
	}

	/** @return list<string> Lower-case primary codes of the launched catalogue languages. */
	private static function launched_languages(): array {
		$launched = array();
		if ( function_exists( 'iarf_network_public_content_languages' ) ) {
			foreach ( iarf_network_public_content_languages() as $code ) {
				$launched[] = strtolower( (string) $code );
			}
		}
		return $launched;
	}

	/**
	 * The language the catalogue's course list read resolves for this request.
	 *
	 * A language-prefixed page names it directly. A REST read carries no prefix,
	 * so the request locale decides, through the same account-language path
	 * `_locale=user` already uses. Only a launched catalogue language is served.
	 */
	public static function request_language(): string {
		$launched = self::launched_languages();
		if ( array() === $launched ) {
			return '';
		}
		$language = '';
		if ( function_exists( 'iarf_network_content_language' ) ) {
			$prefix   = iarf_network_content_language();
			$language = is_string( $prefix ) ? strtolower( $prefix ) : '';
		}
		if ( '' === $language ) {
			$language = self::language_code( function_exists( 'determine_locale' ) ? (string) determine_locale() : ( function_exists( 'get_locale' ) ? (string) get_locale() : '' ) );
		}
		return in_array( $language, $launched, true ) ? $language : '';
	}

	/** The site's source language, which is served as stored and never translated. */
	private static function source_language(): string {
		return function_exists( 'iarf_network_source_language' ) ? iarf_network_source_language() : 'en';
	}

	/** The primary language subtag, or '' for the site's source language and anything unusable. */
	public static function language_code( string $locale ): string {
		$parts   = preg_split( '/[_-]/', trim( $locale ) );
		$primary = strtolower( (string) ( is_array( $parts ) ? $parts[0] : '' ) );
		return 1 === preg_match( '/\A[a-z]{2,3}\z/D', $primary ) && $primary !== self::source_language() ? $primary : '';
	}

	public function active(): bool {
		return '' !== $this->language;
	}

	public function language(): string {
		return $this->language;
	}

	/** One catalogue string in the reader's language, or the value exactly as given. */
	public function text( string $value, string $format = 'plain' ): string {
		if ( ! $this->active() || '' === trim( $value ) ) {
			return $value;
		}
		try {
			$translated = ( $this->lookup )( $value, $format, $this->language );
		} catch ( Throwable $error ) {
			return $value;
		}
		return is_string( $translated ) && '' !== trim( $translated ) && $translated !== $value ? $translated : $value;
	}

	/**
	 * Declare the pull-only group the content-language plugin stores.
	 *
	 * @param mixed $groups Groups declared by other producers.
	 * @return mixed
	 */
	public static function declare_group( $groups ) {
		if ( ! is_array( $groups ) ) {
			$groups = array();
		}
		$groups[ self::GROUP ] = array(
			'label'   => self::LABEL,
			'strings' => array( self::class, 'declared_strings' ),
			'display' => array(),
		);
		return $groups;
	}

	/**
	 * The catalogue title and introduction exactly as the public read serves them.
	 *
	 * Throws when the stored text is unavailable, so the group reads as
	 * unavailable instead of as empty.
	 *
	 * @return list<array{value:string,format:string}>
	 */
	public static function declared_strings(): array {
		$texts   = IARF_LMS_Catalogue_Header_Service::texts();
		$strings = array();
		if ( '' !== $texts['catalogue_title'] ) {
			$strings[] = array( 'value' => $texts['catalogue_title'], 'format' => 'plain' );
		}
		if ( '' !== $texts['intro_html'] ) {
			$strings[] = array( 'value' => $texts['intro_html'], 'format' => 'html' );
		}
		return $strings;
	}

	public static function register_hooks(): void {
		add_filter( 'iarf_site_text_groups', array( self::class, 'declare_group' ), 10, 1 );
	}

	/** Mark the declared strings as changed, at most once per request. */
	public static function announce_change(): void {
		if ( self::$announced ) {
			return;
		}
		self::$announced = true;
		/** Fires when the strings of a site text group have changed, at most once per group in each request. */
		do_action( 'iarf_site_text_changed', self::GROUP );
	}
}
