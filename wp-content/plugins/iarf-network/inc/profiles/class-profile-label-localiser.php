<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Profile and directory labels in the reader's language.
 *
 * Field, group, choice, directory and member-type labels are site data that
 * administrators edit. They are declared as one pull-only site text group
 * (`iarf_site_text_groups`), and read back through `iarf_site_text`, which the
 * content-language plugin answers with its published translations. On an
 * English request, without that plugin, or for a label with no published
 * translation, every value comes back exactly as given. Stored values are
 * never written; administration reads never call this class.
 */
final class IARF_Profile_Label_Localiser {
	public const GROUP = 'network.profile';
	private const LABEL = 'Network profile fields and directory labels';
	private const MAX_STRINGS = 500;
	private const CHANGE_HOOKS = [
		'xprofile_field_after_save',
		'xprofile_fields_saved_field',
		'xprofile_fields_deleted_field',
		'xprofile_group_after_save',
		'xprofile_groups_deleted_group',
		'add_option_iarf_profile_configuration_v1',
		'update_option_iarf_profile_configuration_v1',
		'add_option_iarf_member_types',
		'update_option_iarf_member_types',
		'created_bp_member_type',
		'edited_bp_member_type',
		'delete_bp_member_type',
	];

	private string $language;
	/** @var callable(string,string):mixed */
	private $lookup;
	private static bool $announced = false;

	/**
	 * @param string        $locale WordPress locale or language tag of the reader.
	 * @param callable|null $lookup Translation lookup for tests: (normal value, language) => mixed.
	 */
	public function __construct( string $locale, ?callable $lookup = null ) {
		$this->language = self::language_code( $locale );
		$this->lookup = $lookup ?? static function( string $value, string $language ) {
			return apply_filters( 'iarf_site_text', $value, self::GROUP, 'plain', $language );
		};
	}

	/** The locale WordPress answers this request in: a member's account language on app REST reads. */
	public static function for_request(): self {
		$locale = function_exists( 'determine_locale' ) ? (string) determine_locale() : ( function_exists( 'get_locale' ) ? (string) get_locale() : '' );
		return new self( $locale );
	}

	/**
	 * The labels in a language the page named (`lang`), when it is launched.
	 *
	 * A REST read carries no prefix, and Site Platform leaves REST locales alone,
	 * so a guest on `/pl/register/` would otherwise read the English form under a
	 * Polish page. English, an unlaunched language and anything malformed are
	 * inactive. The same rule as the catalogue's `for_language()`.
	 */
	public static function for_language( string $language ): self {
		$code = self::language_code( $language );
		return new self( in_array( $code, self::launched_languages(), true ) ? $code : '' );
	}

	/** @return list<string> Lower-case primary codes of the launched content languages. */
	private static function launched_languages(): array {
		$launched = [];
		if ( function_exists( 'iarf_network_public_content_languages' ) ) {
			foreach ( iarf_network_public_content_languages() as $code ) {
				$launched[] = strtolower( (string) $code );
			}
		}
		return $launched;
	}

	/** The primary language subtag, or '' for English and anything unusable. */
	public static function language_code( string $locale ): string {
		$parts = preg_split( '/[_-]/', trim( $locale ) );
		$primary = strtolower( (string) ( is_array( $parts ) ? $parts[0] : '' ) );
		return 1 === preg_match( '/\A[a-z]{2,3}\z/D', $primary ) && 'en' !== $primary ? $primary : '';
	}

	public function active(): bool {
		return '' !== $this->language;
	}

	/** The primary language code this reader gets, or '' for English. */
	public function language(): string {
		return $this->language;
	}

	/** The declared form of a label: slashes removed, entities decoded, tags stripped, trimmed. */
	public static function normal( string $value ): string {
		return trim( strip_tags( html_entity_decode( stripslashes( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/** One label in the reader's language, or the value exactly as given. */
	public function text( string $value ): string {
		if ( ! $this->active() ) {
			return $value;
		}
		$key = self::normal( $value );
		if ( '' === $key ) {
			return $value;
		}
		try {
			$translated = ( $this->lookup )( $key, $this->language );
		} catch ( Throwable $error ) {
			return $value;
		}
		return is_string( $translated ) && '' !== trim( $translated ) && $translated !== $key ? $translated : $value;
	}

	/**
	 * Whether a catalogue field's choices are its own options and so declared.
	 *
	 * A catalogue choice source (countries) has names of its own and is shown
	 * through ICU region names instead.
	 */
	public static function declares_choices( array $field ): bool {
		if ( ! in_array( $field['kind'] ?? null, [ 'single_choice', 'multi_choice' ], true ) ) {
			return false;
		}
		$policy = $field['policy'] ?? null;
		$source = is_array( $policy ) ? ( $policy['choice_source'] ?? null ) : null;
		return ! ( is_array( $source ) && 'catalogue' === ( $source['kind'] ?? null ) );
	}

	/**
	 * The translated label of a stored choice value, or null when it has none.
	 *
	 * The value is matched exactly first, then in its declared form, so an
	 * older value stored with escaped quotes finds its choice. A value that is
	 * no longer an offered choice is never translated.
	 */
	public function choice_label( string $value, array $field ): ?string {
		if ( ! $this->active() || ! self::declares_choices( $field ) || ! is_array( $field['choices'] ?? null ) ) {
			return null;
		}
		$match = null;
		$normal = self::normal( $value );
		foreach ( $field['choices'] as $choice ) {
			if ( ! is_array( $choice ) || ! is_string( $choice['value'] ?? null ) ) {
				continue;
			}
			if ( $choice['value'] === $value ) {
				$match = $choice;
				break;
			}
			if ( null === $match && '' !== $normal && self::normal( $choice['value'] ) === $normal ) {
				$match = $choice;
			}
		}
		if ( null === $match ) {
			return null;
		}
		$label = is_string( $match['label'] ?? null ) && '' !== $match['label'] ? $match['label'] : $match['value'];
		$translated = $this->text( $label );
		return $translated === $label ? null : $translated;
	}

	/**
	 * A choice field's value in the reader's language, the same shape as the value.
	 *
	 * Returns null when nothing would change, so English and untranslated
	 * readers receive no extra key. Every item is plain text: an untranslated
	 * item in a list is given in its declared form, not as rendered markup.
	 *
	 * @param mixed $value String or list of stored choice values.
	 * @return string|list<string>|null
	 */
	public function display_value( $value, array $field ): string|array|null {
		if ( is_string( $value ) ) {
			return $this->choice_label( $value, $field );
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return null;
		}
		$changed = false;
		$shown = [];
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) ) {
				return null;
			}
			$label = $this->choice_label( $item, $field );
			$changed = $changed || null !== $label;
			$shown[] = $label ?? self::normal( $item );
		}
		return $changed ? $shown : null;
	}

	/**
	 * A compiled registration form with its text in the reader's language.
	 *
	 * Form, section and item copy and declared choice labels are translated;
	 * ids, keys, choice values and revisions stay as published, so answers are
	 * submitted and checked exactly as before. A translation that would change
	 * a copy's link targets is not used. English returns the form untouched.
	 *
	 * @param array $schema    Compiled public registration schema.
	 * @param array $catalogue Profile catalogue the form was compiled against.
	 */
	public function registration_schema( array $schema, array $catalogue ): array {
		if ( ! $this->active() ) {
			return $schema;
		}
		return self::walk_registration(
			$schema,
			$catalogue,
			function( string $value ): string {
				$translated = $this->text( $value );
				return self::link_targets( $translated ) === self::link_targets( $value ) ? $translated : $value;
			},
			fn( string $value ): string => $this->text( $value )
		);
	}

	/**
	 * Apply one function to every translatable text of a compiled registration form.
	 *
	 * Declaration and translation share this walk, so exactly the declared text is
	 * translated. Choices are visited for control items and for profile fields whose
	 * choices are their own (not countries).
	 *
	 * @param callable(string):string $copy   Form, section and item copy.
	 * @param callable(string):string $choice Choice labels.
	 */
	private static function walk_registration( array $schema, array $catalogue, callable $copy, callable $choice ): array {
		foreach ( [ 'title', 'description' ] as $key ) {
			if ( is_string( $schema[ $key ] ?? null ) ) {
				$schema[ $key ] = $copy( $schema[ $key ] );
			}
		}
		if ( ! is_array( $schema['sections'] ?? null ) ) {
			return $schema;
		}
		foreach ( $schema['sections'] as $s => $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}
			foreach ( [ 'title', 'description' ] as $key ) {
				if ( is_string( $section[ $key ] ?? null ) ) {
					$section[ $key ] = $copy( $section[ $key ] );
				}
			}
			foreach ( is_array( $section['items'] ?? null ) ? $section['items'] : [] as $i => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				foreach ( [ 'label', 'help' ] as $key ) {
					if ( is_string( $item[ $key ] ?? null ) ) {
						$item[ $key ] = $copy( $item[ $key ] );
					}
				}
				if ( is_array( $item['choices'] ?? null ) && self::registration_declares_choices( $item, $catalogue ) ) {
					foreach ( $item['choices'] as $c => $option ) {
						if ( is_array( $option ) && is_string( $option['label'] ?? null ) ) {
							$item['choices'][ $c ]['label'] = $choice( $option['label'] );
						}
					}
				}
				if ( is_array( $item['presentation'] ?? null ) ) {
					$item['presentation'] = self::walk_presentation( $item['presentation'], $copy );
				}
				$section['items'][ $i ] = $item;
			}
			$schema['sections'][ $s ] = $section;
		}
		return $schema;
	}

	/**
	 * Choice group titles and descriptions, and choice descriptions, of an item's presentation.
	 *
	 * @param callable(string):string $copy Form copy (keeps the source when a translation changes its links).
	 */
	private static function walk_presentation( array $presentation, callable $copy ): array {
		foreach ( is_array( $presentation['choice_groups'] ?? null ) ? $presentation['choice_groups'] : [] as $g => $group ) {
			foreach ( [ 'title', 'description' ] as $key ) {
				if ( is_array( $group ) && is_string( $group[ $key ] ?? null ) ) {
					$presentation['choice_groups'][ $g ][ $key ] = $copy( $group[ $key ] );
				}
			}
		}
		foreach ( is_array( $presentation['choice_descriptions'] ?? null ) ? $presentation['choice_descriptions'] : [] as $d => $entry ) {
			if ( is_array( $entry ) && is_string( $entry['description'] ?? null ) ) {
				$presentation['choice_descriptions'][ $d ]['description'] = $copy( $entry['description'] );
			}
		}
		return $presentation;
	}

	/** Whether a form item's choice labels are declared: control choices, and profile fields with their own choices. */
	private static function registration_declares_choices( array $item, array $catalogue ): bool {
		if ( 'profile' !== ( $item['kind'] ?? null ) ) {
			return true;
		}
		$key = $item['key'] ?? null;
		$field = is_string( $key ) && is_array( $catalogue['fields'] ?? null ) ? ( $catalogue['fields'][ $key ] ?? null ) : null;
		return is_array( $field ) && self::declares_choices( $field );
	}

	/**
	 * The sorted link targets of a copy (`[text](target)`).
	 *
	 * @return list<string>
	 */
	private static function link_targets( string $value ): array {
		preg_match_all( '/\[[^\[\]\r\n]{1,120}\]\(([^()\s]{1,2000})\)/u', $value, $matches );
		$targets = $matches[1] ?? [];
		sort( $targets, SORT_STRING );
		return $targets;
	}

	public static function register_hooks(): void {
		add_filter( 'iarf_site_text_groups', [ self::class, 'declare_group' ], 10, 1 );
		foreach ( self::CHANGE_HOOKS as $hook ) {
			add_action( $hook, [ self::class, 'announce_change' ], 10, 0 );
		}
	}

	/**
	 * Declare the pull-only group the content-language plugin stores.
	 *
	 * @param mixed $groups Groups declared by other producers.
	 * @return mixed
	 */
	public static function declare_group( $groups ) {
		if ( ! is_array( $groups ) ) {
			$groups = [];
		}
		$groups[ self::GROUP ] = [
			'label' => self::LABEL,
			'strings' => [ self::class, 'declared_strings' ],
			'display' => [],
		];
		return $groups;
	}

	/** Mark the declared strings as changed, at most once per request. */
	public static function announce_change(): void {
		if ( self::$announced ) {
			return;
		}
		self::$announced = true;
		do_action( 'iarf_site_text_changed', self::GROUP );
	}

	/**
	 * Every label the profile and directory reads can show, from the live configuration.
	 *
	 * Throws when the configuration is unavailable, so the group reads as
	 * unavailable instead of as empty.
	 *
	 * @return list<array{value:string,format:string}>
	 */
	public static function declared_strings(): array {
		$module = new IARF_Profile_Manager_Module();
		$current = $module->directory_settings()->current();
		if ( is_wp_error( $current ) || ! is_array( $current['catalogue'] ?? null ) || ! is_array( $current['composition'] ?? null ) || ! is_array( $current['member_types'] ?? null ) ) {
			throw new RuntimeException( 'Profile labels are unavailable.' );
		}
		// The published registration form, open or closed. A form that no longer compiles
		// is shown to nobody, so it declares nothing. Any read error (storage, an invalid
		// integration registry, a concurrent configuration change) makes the whole group
		// unavailable on purpose: declaring it without the form's strings would let a
		// translation run publish the group without them. The next read tries again.
		$registration = $module->forms()->read_active_schema();
		if ( is_wp_error( $registration ) ) {
			throw new RuntimeException( 'Registration labels are unavailable.' );
		}
		return self::strings_for( $current['catalogue'], $current['composition'], $current['member_types'], $registration ?? [] );
	}

	/**
	 * The declared strings for one catalogue, directory composition, member-type registry and registration form.
	 *
	 * @param array $registration Compiled published registration form, or [] without one.
	 * @return list<array{value:string,format:string}>
	 */
	public static function strings_for( array $catalogue, array $composition, array $member_types, array $registration = [] ): array {
		$values = [];
		$add = static function( $value ) use ( &$values ): void {
			if ( is_string( $value ) ) {
				$normal = self::normal( $value );
				if ( '' !== $normal ) {
					$values[ $normal ] = true;
				}
			}
		};
		foreach ( (array) ( $catalogue['fields'] ?? [] ) as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$add( is_array( $field['group'] ?? null ) ? ( $field['group']['name'] ?? null ) : null );
			$add( $field['name'] ?? null );
			$add( $field['description'] ?? null );
			if ( self::declares_choices( $field ) ) {
				foreach ( (array) ( $field['choices'] ?? [] ) as $choice ) {
					if ( is_array( $choice ) ) {
						$add( is_string( $choice['label'] ?? null ) && '' !== $choice['label'] ? $choice['label'] : ( $choice['value'] ?? null ) );
					}
				}
			}
		}
		foreach ( [ 'filters', 'details', 'member_types' ] as $list ) {
			foreach ( (array) ( $composition[ $list ] ?? [] ) as $item ) {
				$add( is_array( $item ) ? ( $item['label'] ?? null ) : null );
			}
		}
		foreach ( (array) ( $composition['value_rules'] ?? [] ) as $rule ) {
			foreach ( [ 'labels', 'badges' ] as $list ) {
				foreach ( is_array( $rule ) ? (array) ( $rule[ $list ] ?? [] ) : [] as $item ) {
					$add( is_array( $item ) ? ( $item['label'] ?? null ) : null );
				}
			}
		}
		foreach ( $member_types as $type ) {
			$add( is_array( $type ) ? ( $type['label'] ?? null ) : null );
		}
		if ( [] !== $registration ) {
			$collect = static function( string $value ) use ( $add ): string {
				$add( $value );
				return $value;
			};
			self::walk_registration( $registration, $catalogue, $collect, $collect );
		}
		$strings = [];
		foreach ( array_slice( array_keys( $values ), 0, self::MAX_STRINGS ) as $value ) {
			$strings[] = [ 'value' => (string) $value, 'format' => 'plain' ];
		}
		return $strings;
	}
}
