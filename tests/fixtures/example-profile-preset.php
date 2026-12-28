<?php
/**
 * A neutral preset for the Network's tests: the same structure as the preset a site supplies, with example values.
 *
 * The class mirrors what a site's own preset does with the Network's registration and directory classes. Tests load it
 * instead of a site's preset, so that the public source carries no organisation's values.
 */

$network_root = dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network';
require_once $network_root . '/inc/profiles/choices/class-profile-choice-sources.php';
require_once $network_root . '/inc/profiles/class-registration-integration-configuration.php';
require_once $network_root . '/inc/directory/class-directory-configuration.php';

final class Example_Profile_Preset {
	private const ENABLE_OPTION = 'iarf_profile_preset_v1';
	private const MEMBERSHIP_KEYS = [ 'individual', 'values', 'invited_organisation', 'invited_chapter', 'chapter_only', 'organisation_only', 'legacy_chapter_only' ];

	/** The chapters, organisations, support contact and membership answers, as the Network's preset file held them. */
	private static function json(): string {
		return <<<'JSON'
{
  "schema_version": 1,
  "support_contact": {
    "email": "support@example.org",
    "label": "Contact support"
  },
  "chapters": [
    "Example Chapter",
    "Second Example Chapter",
    "Third Example Chapter"
  ],
  "organisations": [
    "Example Organisation",
    "Second Example Organisation",
    "Third Example Organisation"
  ],
  "membership": {
    "individual": "I'm an individual member",
    "values": "I'm not a member, I share the values of the example network",
    "invited_organisation": "I'm not a member, I was invited to join the example community",
    "invited_chapter": "I'm not a member, I was invited to the example community",
    "chapter_only": "I'm a member of a chapter and not a member organisation",
    "organisation_only": "I'm a member of a member organisation and not a chapter",
    "legacy_chapter_only": "No, I'm a member of a member organisation"
  }
}
JSON;
	}

	public static function enabled(): bool {
		return get_option( self::ENABLE_OPTION, '' ) === '1';
	}

	/** The preset's own values, without the country list, so that the support contact needs no other Network class. */
	private static function raw(): array {
		$data = json_decode( self::json(), true );
		if ( ! is_array( $data ) || ( $data['schema_version'] ?? null ) !== 1 ) {
			throw new RuntimeException( 'The profile preset is unavailable.' );
		}
		foreach ( [ 'chapters', 'organisations' ] as $key ) {
			if ( ! is_array( $data[ $key ] ?? null ) || ! array_is_list( $data[ $key ] ) || [] === $data[ $key ] ) {
				throw new RuntimeException( 'The profile preset is unavailable.' );
			}
			foreach ( $data[ $key ] as $value ) {
				if ( ! is_string( $value ) || '' === $value ) {
					throw new RuntimeException( 'The profile preset is unavailable.' );
				}
			}
		}
		$membership = $data['membership'] ?? null;
		foreach ( self::MEMBERSHIP_KEYS as $key ) {
			if ( ! is_array( $membership ) || ! is_string( $membership[ $key ] ?? null ) || '' === $membership[ $key ] ) {
				throw new RuntimeException( 'The profile preset is unavailable.' );
			}
		}
		return $data;
	}

	public static function data(): array {
		$data = self::raw();
		$data['countries'] = IARF_Profile_Choice_Sources::countries();
		return $data;
	}

	/** Stored membership answers shared by the profile and directory presets. */
	public static function membership_literals(): array {
		return self::raw()['membership'];
	}

	/** Explicit portable migration template bound to unique semantic roles. */
	public static function configuration( array $catalogue ): array|WP_Error {
		$keys = [];
		foreach ( [ 'organisation', 'chapter' ] as $role ) {
			$matches = [];
			foreach ( $catalogue['fields'] ?? [] as $key => $field ) if ( $role === ( $field['semantic_role'] ?? null ) ) $matches[] = $key;
			if ( 1 !== count( $matches ) ) return self::invalid();
			$keys[ $role ] = $matches[0];
		}
		$literals = self::membership_literals();
		$data = IARF_Registration_Integration_Configuration::empty();
		$data['controls']['iarf.membership'] = [
			'kind' => 'multi_choice', 'label' => 'Your connection to the network',
			'help' => 'You can choose a member organisation and a chapter together. Each other answer stands on its own.',
			'choices' => [ [ 'value' => 'org', 'label' => 'Member organisation' ], [ 'value' => 'chapter', 'label' => 'Chapter' ], [ 'value' => 'individual', 'label' => 'Individual member' ], [ 'value' => 'values', 'label' => "I share the network's values" ], [ 'value' => 'invited', 'label' => "I've been invited" ] ],
			'profile_outputs' => [ $keys['organisation'], $keys['chapter'] ], 'output_revision' => '1',
		];
		foreach ( [ 'organisation', 'chapter' ] as $role ) {
			$excluded = 'organisation' === $role
				? [ $literals['individual'], $literals['values'], $literals['invited_organisation'], $literals['chapter_only'] ]
				: [ $literals['individual'], $literals['values'], $literals['invited_chapter'], $literals['organisation_only'] ];
			$data['controls'][ 'iarf.' . $role ] = [ 'kind' => 'single_choice', 'label' => 'Your ' . $role, 'help' => '', 'choices' => [], 'choice_source' => [ 'field_key' => $keys[ $role ], 'exclude_values' => $excluded ] ];
			$cases = [];
			foreach ( [
				'invited' => 'organisation' === $role ? $literals['invited_organisation'] : $literals['invited_chapter'],
				'values' => $literals['values'],
				'individual' => $literals['individual'],
			] as $choice => $literal ) {
				$cases[] = [ 'when' => [ 'control_key' => 'iarf.membership', 'op' => 'contains', 'value' => $choice ], 'value' => [ 'literal' => $literal ] ];
			}
			$cases[] = [ 'when' => [ 'control_key' => 'iarf.membership', 'op' => 'contains', 'value' => 'organisation' === $role ? 'org' : 'chapter' ], 'value' => [ 'control_key' => 'iarf.' . $role ] ];
			$data['transforms']['iarf.membership']['outputs'][ $keys[ $role ] ] = [ 'cases' => $cases, 'default' => [ 'literal' => 'organisation' === $role ? $literals['chapter_only'] : $literals['organisation_only'] ] ];
		}
		foreach ( [ [ 'individual', 'org' ], [ 'individual', 'chapter' ], [ 'individual', 'values' ], [ 'individual', 'invited' ], [ 'values', 'org' ], [ 'values', 'chapter' ], [ 'values', 'invited' ], [ 'invited', 'org' ], [ 'invited', 'chapter' ] ] as [ $left, $right ] ) {
			$data['transforms']['iarf.membership']['reject_when'][] = [ 'all' => [ [ 'control_key' => 'iarf.membership', 'op' => 'contains', 'value' => $left ], [ 'control_key' => 'iarf.membership', 'op' => 'contains', 'value' => $right ] ] ];
		}
		$data['consents']['newsletter'] = [ 'label' => 'Send me newsletters', 'help' => 'Optional. Account and approval messages are sent separately from newsletters.' ];
		$valid = IARF_Registration_Integration_Configuration::validate_catalogue( $data, $catalogue );
		return is_wp_error( $valid ) ? $valid : $data;
	}

	/** The support contact of the site, while the switch is on; any other contact is kept. */
	public static function support_contact( $contact ) {
		return self::enabled() ? ( self::raw()['support_contact'] ?? $contact ) : $contact;
	}

	/** Adds the membership controls to the registry, unless a stored configuration already manages them. */
	public static function registration_integrations( $registry ) {
		if ( ! self::enabled() || ! is_array( $registry ) || ! class_exists( 'IARF_Profile_Configuration_Store' ) || ! class_exists( 'IARF_Profile_Choice_Sources' ) ) {
			return $registry;
		}
		$stored = ( new IARF_Profile_Configuration_Store() )->read();
		if ( isset( $stored['configuration']['registration']['integrations'] ) ) return $registry;
		$data = self::data();
		$registry['choice_sources']['iarf.countries'] = $data['countries'];
		$registry['controls']['iarf.membership'] = [
			'kind' => 'multi_choice', 'label' => 'Membership or invitation status',
			'help' => 'Choose your organisation and/or chapter, or choose Individual member or Guest / Invited on its own.',
			'choices' => [
				[ 'value' => 'org', 'label' => 'Member organisation' ],
				[ 'value' => 'chapter', 'label' => 'Chapter' ],
				[ 'value' => 'individual', 'label' => 'Individual member' ],
				[ 'value' => 'invited', 'label' => 'Guest / Invited' ],
			],
			'profile_outputs' => [ 'iarf.organisation', 'iarf.chapter' ],
			'output_revision' => '1',
		];
		$registry['controls']['iarf.organisation'] = [ 'kind' => 'single_choice', 'label' => 'Your organisation', 'help' => '', 'choices' => $data['organisations'] ];
		$registry['controls']['iarf.chapter'] = [ 'kind' => 'single_choice', 'label' => 'Your chapter', 'help' => '', 'choices' => $data['chapters'] ];
		$registry['consents']['newsletter'] = [ 'label' => 'Send me newsletters', 'help' => 'Optional. Account and approval messages are sent separately from newsletters.' ];
		$registry['transformers']['iarf.membership'] = [ self::class, 'transform_membership' ];
		$registry['_legacy_preset_keys'] = [ 'controls' => [ 'iarf.membership', 'iarf.organisation', 'iarf.chapter' ], 'consents' => [ 'newsletter' ], 'transformers' => [ 'iarf.membership' ] ];
		return $registry;
	}

	/** Returns only derived profile values; account and consent maps stay separate. */
	public static function transform_membership( array $validated, array $catalogue ): array|WP_Error {
		$controls = $validated['controls'];
		$membership = $controls['iarf.membership'] ?? [];
		if ( ! is_array( $membership ) || [] === $membership
			|| array_diff( $membership, [ 'org', 'chapter', 'individual', 'invited' ] )
			|| ( count( $membership ) > 1 && array_intersect( $membership, [ 'individual', 'invited' ] ) )
		) {
			return self::invalid();
		}
		$literals = self::membership_literals();
		if ( in_array( 'invited', $membership, true ) ) {
			$organisation = $literals['invited_organisation'];
			$chapter = $literals['invited_chapter'];
		} elseif ( in_array( 'individual', $membership, true ) ) {
			$organisation = $literals['individual'];
			$chapter = $literals['individual'];
		} else {
			$data = self::data();
			$organisation = in_array( 'org', $membership, true ) ? ( $controls['iarf.organisation'] ?? '' ) : $literals['chapter_only'];
			$chapter = in_array( 'chapter', $membership, true ) ? ( $controls['iarf.chapter'] ?? '' ) : $literals['organisation_only'];
			if ( ( in_array( 'org', $membership, true ) && ! in_array( $organisation, $data['organisations'], true ) )
				|| ( in_array( 'chapter', $membership, true ) && ! in_array( $chapter, $data['chapters'], true ) )
			) {
				return self::invalid();
			}
		}
		return [ self::role_key( $catalogue, 'organisation' ) => $organisation, self::role_key( $catalogue, 'chapter' ) => $chapter ];
	}

	private static function role_key( array $catalogue, string $role ): string {
		$keys = [];
		foreach ( $catalogue['fields'] as $key => $field ) {
			if ( $field['semantic_role'] === $role ) $keys[] = $key;
		}
		if ( count( $keys ) !== 1 ) throw new RuntimeException( 'The profile preset binding is unavailable.' );
		return $keys[0];
	}

	private static function invalid(): WP_Error {
		return new WP_Error( 'registration_values_invalid', 'Check the highlighted registration fields.', [ 'status' => 400, 'errors' => [ 'answers' => 'Choose a valid membership and newsletter preference.' ] ] );
	}

	/**
	 * Answers the Network's preset request: the legacy registration template, or the directory composition.
	 *
	 * @param mixed $answer  The answer so far; another supplier's answer is kept.
	 * @param mixed $request The request array the Network sends.
	 */
	public static function answer( $answer, $request ) {
		if ( null !== $answer || ! self::enabled() || ! is_array( $request ) || ! class_exists( 'IARF_Registration_Integration_Configuration' ) || ! class_exists( 'IARF_Directory_Configuration' ) ) {
			return $answer;
		}
		if ( 'registration' === ( $request['for'] ?? null ) ) {
			return self::configuration( $request['catalogue'] );
		}
		if ( 'directory' === ( $request['for'] ?? null ) ) {
			return self::directory_composition( $request['catalogue'], $request['member_types'] );
		}
		return $answer;
	}

	/** Builds the directory composition from the current catalogue and member types, or nothing when none fits. */
	public static function directory_composition( array $catalogue, array $member_types ): array {
		$composition = IARF_Directory_Configuration::empty();
		$literals = self::membership_literals();
		$fields = $catalogue['fields'] ?? null;
		if ( ! is_array( $fields ) || ( [] !== $fields && array_is_list( $fields ) ) || ! self::registry_is_valid( $member_types ) ) {
			return $composition;
		}

		$roles = [];
		foreach ( $fields as $key => $field ) {
			if ( ! is_string( $key ) || ! is_array( $field ) || ( $field['field_key'] ?? null ) !== $key || ! is_string( $field['semantic_role'] ?? null ) ) {
				continue;
			}
			$roles[ $field['semantic_role'] ][] = $key;
		}

		$role_keys = [];
		foreach ( [ 'country', 'chapter', 'organisation', 'function', 'bio' ] as $role ) {
			if ( 1 !== count( $roles[ $role ] ?? [] ) ) {
				continue;
			}
			$key = $roles[ $role ][0];
			$field = $fields[ $key ] ?? null;
			if ( ! self::bound_field( $field, $key ) ) {
				continue;
			}
			$role_keys[ $role ] = $key;
		}

		foreach ( [ 'country', 'chapter', 'organisation' ] as $role ) {
			$key = $role_keys[ $role ] ?? null;
			if ( null !== $key && self::field_eligible( $key, $fields, $catalogue, $member_types, 'filter' ) ) {
				$composition['filters'][] = [ 'field_key' => $key, 'label' => [ 'country' => 'Country', 'chapter' => 'Chapter', 'organisation' => 'Organisation' ][ $role ] ];
			}
		}

		$detail_icons = [
			'country' => 'globe',
			'chapter' => 'users',
			'organisation' => 'building',
			'function' => 'id-badge',
		];
		foreach ( $detail_icons as $role => $icon ) {
			$key = $role_keys[ $role ] ?? null;
			if ( null !== $key && self::field_eligible( $key, $fields, $catalogue, $member_types, 'detail' ) ) {
				$composition['details'][] = [ 'field_key' => $key, 'label' => '', 'icon' => $icon ];
			}
		}

		$bio_key = $role_keys['bio'] ?? null;
		if ( null !== $bio_key && self::field_eligible( $bio_key, $fields, $catalogue, $member_types, 'detail' ) ) {
			$composition['summary_field'] = $bio_key;
		}

		$registered = [];
		foreach ( $member_types as $type ) {
			$registered[ $type['id'] ] = true;
		}
		foreach ( [
			'trustees' => 'Board members',
			'council-member' => 'Council Members',
			'staff' => 'Staff',
		] as $slug => $label ) {
			if ( isset( $registered[ $slug ] ) ) {
				$composition['member_types'][] = [ 'slug' => $slug, 'label' => $label ];
			}
		}

		$organisation_key = $role_keys['organisation'] ?? null;
		if ( null !== $organisation_key && self::selected_field( $organisation_key, $composition ) ) {
			$composition['value_rules'][] = [
				'field_key' => $organisation_key,
				'excluded_values' => [ $literals['individual'], $literals['values'], $literals['invited_organisation'], $literals['chapter_only'] ],
				'labels' => [],
				'badges' => [
					[ 'value' => $literals['individual'], 'id' => 'individual', 'label' => 'Individual', 'icon' => 'user' ],
					[ 'value' => $literals['invited_organisation'], 'id' => 'guest', 'label' => 'Invited', 'icon' => 'handshake' ],
					[ 'value' => $literals['values'], 'id' => 'values', 'label' => "Shares the network's values", 'icon' => 'heart' ],
				],
			];
		}
		$chapter_key = $role_keys['chapter'] ?? null;
		if ( null !== $chapter_key && self::selected_field( $chapter_key, $composition ) ) {
			$composition['value_rules'][] = [
				'field_key' => $chapter_key,
				'excluded_values' => [ $literals['individual'], $literals['values'], $literals['invited_chapter'], $literals['organisation_only'], $literals['legacy_chapter_only'] ],
				'labels' => [],
				'badges' => [
					[ 'value' => $literals['individual'], 'id' => 'individual', 'label' => 'Individual', 'icon' => 'user' ],
					[ 'value' => $literals['invited_chapter'], 'id' => 'guest', 'label' => 'Invited', 'icon' => 'handshake' ],
					[ 'value' => $literals['values'], 'id' => 'values', 'label' => "Shares the network's values", 'icon' => 'heart' ],
				],
			];
		}

		if ( [] !== IARF_Directory_Configuration::validate_catalogue( $composition, $catalogue, $member_types ) ) {
			return IARF_Directory_Configuration::empty();
		}
		return $composition;
	}

	private static function field_eligible( string $field_key, array $fields, array $catalogue, array $member_types, string $kind ): bool {
		$probe = IARF_Directory_Configuration::empty();
		if ( 'filter' === $kind ) {
			$probe['filters'][] = [ 'field_key' => $field_key, 'label' => '' ];
		} else {
			$probe['details'][] = [ 'field_key' => $field_key, 'label' => '', 'icon' => 'tag' ];
		}
		return [] === IARF_Directory_Configuration::validate_catalogue( $probe, $catalogue, $member_types );
	}

	private static function selected_field( string $field_key, array $composition ): bool {
		foreach ( [ 'filters', 'details' ] as $list_key ) {
			foreach ( $composition[ $list_key ] as $item ) {
				if ( $field_key === $item['field_key'] ) {
					return true;
				}
			}
		}
		return $field_key === $composition['summary_field'];
	}

	private static function bound_field( $field, string $field_key ): bool {
		return is_array( $field )
			&& 'buddypress' === ( $field['source']['provider'] ?? null )
			&& is_int( $field['source']['field_id'] ?? null )
			&& $field['source']['field_id'] > 0
			&& ! str_starts_with( $field_key, 'buddypress.' );
	}

	private static function registry_is_valid( array $member_types ): bool {
		if ( ! array_is_list( $member_types ) ) {
			return false;
		}
		$seen = [];
		foreach ( $member_types as $member_type ) {
			if ( ! is_array( $member_type ) || ! array_key_exists( 'id', $member_type ) || ! array_key_exists( 'label', $member_type )
				|| ! is_string( $member_type['id'] ) || '' === $member_type['id'] || ! is_string( $member_type['label'] ) || '' === $member_type['label']
				|| isset( $seen[ $member_type['id'] ] )
			) {
				return false;
			}
			$seen[ $member_type['id'] ] = true;
		}
		return true;
	}
}
