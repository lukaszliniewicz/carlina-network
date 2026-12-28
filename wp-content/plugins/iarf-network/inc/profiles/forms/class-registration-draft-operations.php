<?php
/**
 * Applies bounded, declarative edits to a registration-form draft.
 *
 * This helper is deliberately pure. It does not compile, persist, or publish a
 * draft; callers remain responsible for revision checks and compilation.
 */
require_once __DIR__ . '/class-registration-presentation.php';

final class IARF_Registration_Draft_Operations {
	private const MAX_OPERATIONS = 32;
	private const MAX_SECTIONS = 20;
	private const MAX_ITEMS = 128;
	private const MAX_DEPTH = 64;
	private const MAX_DOCUMENT_BYTES = 262144;
	private const SECTION_ID_PATTERN = '/\A[a-z][a-z0-9_-]{0,63}\z/D';
	private const REFERENCE_PATTERN = '/\A[a-z][a-z0-9_.-]{1,127}\z/D';
	private const ACCOUNT_KEYS = [ 'username', 'email', 'password', 'confirm_password' ];
	private const LEGACY_PREDICATES = [ 'eq', 'contains' ];
	private const PREDICATES = [ 'eq', 'neq', 'contains', 'not_contains', 'answered', 'not_answered' ];
	private const SECTION_KEYS = [ 'id', 'title', 'description', 'items' ];

	/**
	 * Apply one bounded operation sequence to a copy of a valid draft shape.
	 *
	 * @return array|WP_Error
	 */
	public static function apply( array $composition, array $operations ): array|WP_Error {
		if ( ! self::valid_json_tree( $composition ) ) {
			return self::stored_invalid( 'document_shape', '' );
		}
		if ( ! self::within_document_limit( $composition ) ) {
			return self::stored_invalid( 'document_limit', '' );
		}
		$composition_problem = self::composition_problem( $composition );
		if ( null !== $composition_problem ) {
			return self::stored_invalid( $composition_problem['rule'], $composition_problem['pointer'] );
		}
		if ( ! array_is_list( $operations ) || count( $operations ) < 1
			|| ! self::valid_json_tree( $operations ) || ! self::within_document_limit( $operations )
		) {
			return self::request_invalid( 'operations_shape' );
		}
		if ( count( $operations ) > self::MAX_OPERATIONS ) {
			return self::request_invalid( 'too_many_operations' );
		}

		$result = self::copy_json_value( $composition );
		foreach ( $operations as $index => $operation ) {
			if ( ! is_array( $operation ) ) {
				return self::invalid( 'operation_shape', self::operation_pointer( $index ), $index );
			}
			$result = self::apply_one( $result, $operation, $index );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			self::upgrade_schema_if_needed( $result );
			if ( ! self::valid_json_tree( $result ) || ! self::within_document_limit( $result ) ) {
				return self::invalid( 'limit', self::operation_pointer( $index ), $index );
			}
		}

		return $result;
	}

	private static function apply_one( array $composition, array $operation, int $index ): array|WP_Error {
		$op = $operation['op'] ?? null;
		if ( ! is_string( $op ) ) {
			return self::invalid( 'operation_shape', self::operation_pointer( $index ), $index );
		}
		$operation_pointer = self::operation_pointer( $index );

		switch ( $op ) {
			case 'add_section':
				if ( ! self::exact_keys( $operation, [ 'op', 'section', 'index' ] ) ) {
					return self::invalid( 'operation_shape', $operation_pointer, $index, null, self::operation_section_id( $operation ) );
				}
				if ( ! is_array( $operation['section'] ) ) {
					return self::invalid( 'section_shape', $operation_pointer . '/section', $index );
				}
				$section = $operation['section'];
				$section_problem = self::section_problem( $section, $operation_pointer . '/section' );
				if ( null !== $section_problem ) {
					return self::invalid( $section_problem['rule'], $section_problem['pointer'], $index, null, self::safe_id( $section['id'] ?? null ) );
				}
				if ( [] !== $section['items'] ) {
					return self::invalid( 'section_shape', $operation_pointer . '/section/items', $index, null, $section['id'] );
				}
				if ( ! self::valid_index( $operation['index'] ?? null, count( $composition['sections'] ) ) ) {
					return self::invalid( 'index', $operation_pointer . '/index', $index, null, $section['id'] );
				}
				if ( count( $composition['sections'] ) >= self::MAX_SECTIONS ) {
					return self::invalid( 'limit', $operation_pointer . '/section', $index, null, $section['id'] );
				}
				if ( self::section_index( $composition, $section['id'] ) !== null ) {
					return self::invalid( 'duplicate_section_id', $operation_pointer . '/section/id', $index, null, $section['id'] );
				}
				array_splice( $composition['sections'], $operation['index'], 0, [ self::copy_json_value( $section ) ] );
				return $composition;

			case 'update_section':
				if ( ! self::exact_keys( $operation, [ 'op', 'section_id', 'patch' ] ) ) {
					return self::invalid( 'operation_shape', $operation_pointer, $index, null, self::operation_section_id( $operation ) );
				}
				if ( ! self::valid_section_id( $operation['section_id'] ?? null ) ) {
					return self::invalid( 'section_id', $operation_pointer . '/section_id', $index );
				}
				if ( ! is_array( $operation['patch'] ) || ! self::valid_section_patch( $operation['patch'] ) ) {
					return self::invalid( 'patch_shape', $operation_pointer . '/patch', $index, null, $operation['section_id'] );
				}
				$section_index = self::section_index( $composition, $operation['section_id'] );
				if ( null === $section_index ) {
					return self::invalid( 'unknown_section', $operation_pointer . '/section_id', $index, null, $operation['section_id'] );
				}
				foreach ( $operation['patch'] as $key => $value ) {
					$composition['sections'][ $section_index ][ $key ] = $value;
				}
				return $composition;

			case 'move_section':
				if ( ! self::exact_keys( $operation, [ 'op', 'section_id', 'index' ] ) ) {
					return self::invalid( 'operation_shape', $operation_pointer, $index, null, self::operation_section_id( $operation ) );
				}
				if ( ! self::valid_section_id( $operation['section_id'] ?? null ) ) {
					return self::invalid( 'section_id', $operation_pointer . '/section_id', $index );
				}
				$section_index = self::section_index( $composition, $operation['section_id'] );
				if ( null === $section_index ) {
					return self::invalid( 'unknown_section', $operation_pointer . '/section_id', $index, null, $operation['section_id'] );
				}
				if ( ! self::valid_index( $operation['index'] ?? null, count( $composition['sections'] ) - 1 ) ) {
					return self::invalid( 'index', $operation_pointer . '/index', $index, null, $operation['section_id'] );
				}
				$section = $composition['sections'][ $section_index ];
				array_splice( $composition['sections'], $section_index, 1 );
				array_splice( $composition['sections'], $operation['index'], 0, [ $section ] );
				return $composition;

			case 'remove_section':
				if ( ! self::exact_keys( $operation, [ 'op', 'section_id' ] ) ) {
					return self::invalid( 'operation_shape', $operation_pointer, $index, null, self::operation_section_id( $operation ) );
				}
				if ( ! self::valid_section_id( $operation['section_id'] ?? null ) ) {
					return self::invalid( 'section_id', $operation_pointer . '/section_id', $index );
				}
				$section_index = self::section_index( $composition, $operation['section_id'] );
				if ( null === $section_index ) {
					return self::invalid( 'unknown_section', $operation_pointer . '/section_id', $index, null, $operation['section_id'] );
				}
				if ( [] !== $composition['sections'][ $section_index ]['items'] ) {
					return self::invalid( 'section_not_empty', $operation_pointer . '/section_id', $index, null, $operation['section_id'] );
				}
				array_splice( $composition['sections'], $section_index, 1 );
				return $composition;

			case 'add_item':
				if ( ! self::exact_keys( $operation, [ 'op', 'section_id', 'item', 'index' ] ) ) {
					return self::invalid( 'operation_shape', $operation_pointer, $index, self::operation_item_id( $operation ), self::operation_section_id( $operation ) );
				}
				if ( ! self::valid_section_id( $operation['section_id'] ?? null ) ) {
					return self::invalid( 'section_id', $operation_pointer . '/section_id', $index );
				}
				if ( ! is_array( $operation['item'] ) ) {
					return self::invalid( 'item_shape', $operation_pointer . '/item', $index, null, $operation['section_id'] );
				}
				$item = $operation['item'];
				$item_problem = self::item_problem( $item, 2, $operation_pointer . '/item' );
				if ( null !== $item_problem ) {
					return self::invalid( $item_problem['rule'], $item_problem['pointer'], $index, self::safe_id( $item['id'] ?? null ), $operation['section_id'] );
				}
				$section_index = self::section_index( $composition, $operation['section_id'] );
				if ( null === $section_index ) {
					return self::invalid( 'unknown_section', $operation_pointer . '/section_id', $index, $item['id'], $operation['section_id'] );
				}
				if ( ! self::valid_index( $operation['index'] ?? null, count( $composition['sections'][ $section_index ]['items'] ) ) ) {
					return self::invalid( 'index', $operation_pointer . '/index', $index, $item['id'], $operation['section_id'] );
				}
				if ( self::item_location( $composition, $item['id'] ) !== null ) {
					return self::invalid( 'duplicate_item_id', $operation_pointer . '/item/id', $index, $item['id'], $operation['section_id'] );
				}
				if ( self::item_count( $composition ) >= self::MAX_ITEMS ) {
					return self::invalid( 'limit', $operation_pointer . '/item', $index, $item['id'], $operation['section_id'] );
				}
				$item = self::copy_json_value( $item );
				foreach ( [ 'selection', 'presentation' ] as $clearable_extension ) {
					if ( array_key_exists( $clearable_extension, $item ) && null === $item[ $clearable_extension ] ) {
						unset( $item[ $clearable_extension ] );
					}
				}
				array_splice( $composition['sections'][ $section_index ]['items'], $operation['index'], 0, [ $item ] );
				return $composition;

			case 'update_item':
				if ( ! self::exact_keys( $operation, [ 'op', 'item_id', 'patch' ] ) ) {
					return self::invalid( 'operation_shape', $operation_pointer, $index, self::operation_item_id( $operation ) );
				}
				if ( ! self::valid_item_id( $operation['item_id'] ?? null ) ) {
					return self::invalid( 'item_id', $operation_pointer . '/item_id', $index );
				}
				if ( ! is_array( $operation['patch'] ) ) {
					return self::invalid( 'patch_shape', $operation_pointer . '/patch', $index, $operation['item_id'] );
				}
				$patch_problem = self::patch_problem( $operation['patch'] );
				if ( null !== $patch_problem ) {
					return self::invalid( $patch_problem['rule'], $operation_pointer . $patch_problem['pointer'], $index, $operation['item_id'] );
				}
				$location = self::item_location( $composition, $operation['item_id'] );
				if ( null === $location ) {
					return self::invalid( 'unknown_item', $operation_pointer . '/item_id', $index, $operation['item_id'] );
				}
				$item = $composition['sections'][ $location['section_index'] ]['items'][ $location['item_index'] ];
				$incompatible_key = self::incompatible_patch_key( $operation['patch'], $item['kind'] );
				if ( null !== $incompatible_key ) {
					return self::invalid( 'kind_mismatch', $operation_pointer . '/patch/' . $incompatible_key, $index, $operation['item_id'] );
				}
				foreach ( $operation['patch'] as $key => $value ) {
					if ( null === $value && in_array( $key, [ 'when', 'required_when', 'selection', 'presentation' ], true ) ) {
						unset( $item[ $key ] );
					} else {
						$item[ $key ] = self::copy_json_value( $value );
					}
				}
				$composition['sections'][ $location['section_index'] ]['items'][ $location['item_index'] ] = $item;
				return $composition;

			case 'move_item':
				if ( ! self::exact_keys( $operation, [ 'op', 'item_id', 'section_id', 'index' ] ) ) {
					return self::invalid( 'operation_shape', $operation_pointer, $index, self::operation_item_id( $operation ), self::operation_section_id( $operation ) );
				}
				if ( ! self::valid_item_id( $operation['item_id'] ?? null ) ) {
					return self::invalid( 'item_id', $operation_pointer . '/item_id', $index );
				}
				if ( ! self::valid_section_id( $operation['section_id'] ?? null ) ) {
					return self::invalid( 'section_id', $operation_pointer . '/section_id', $index, $operation['item_id'] );
				}
				$location = self::item_location( $composition, $operation['item_id'] );
				if ( null === $location ) {
					return self::invalid( 'unknown_item', $operation_pointer . '/item_id', $index, $operation['item_id'], $operation['section_id'] );
				}
				$target_section_index = self::section_index( $composition, $operation['section_id'] );
				if ( null === $target_section_index ) {
					return self::invalid( 'unknown_section', $operation_pointer . '/section_id', $index, $operation['item_id'], $operation['section_id'] );
				}
				$maximum_index = count( $composition['sections'][ $target_section_index ]['items'] );
				if ( $target_section_index === $location['section_index'] ) {
					--$maximum_index;
				}
				if ( ! self::valid_index( $operation['index'] ?? null, $maximum_index ) ) {
					return self::invalid( 'index', $operation_pointer . '/index', $index, $operation['item_id'], $operation['section_id'] );
				}
				$item = $composition['sections'][ $location['section_index'] ]['items'][ $location['item_index'] ];
				array_splice( $composition['sections'][ $location['section_index'] ]['items'], $location['item_index'], 1 );
				array_splice( $composition['sections'][ $target_section_index ]['items'], $operation['index'], 0, [ $item ] );
				return $composition;

			case 'remove_item':
				if ( ! self::exact_keys( $operation, [ 'op', 'item_id' ] ) ) {
					return self::invalid( 'operation_shape', $operation_pointer, $index, self::operation_item_id( $operation ) );
				}
				if ( ! self::valid_item_id( $operation['item_id'] ?? null ) ) {
					return self::invalid( 'item_id', $operation_pointer . '/item_id', $index );
				}
				$location = self::item_location( $composition, $operation['item_id'] );
				if ( null === $location ) {
					return self::invalid( 'unknown_item', $operation_pointer . '/item_id', $index, $operation['item_id'] );
				}
				$item = $composition['sections'][ $location['section_index'] ]['items'][ $location['item_index'] ];
				if ( 'account' === $item['kind'] ) {
					return self::invalid( 'account_item', $operation_pointer . '/item_id', $index, $operation['item_id'] );
				}
				array_splice( $composition['sections'][ $location['section_index'] ]['items'], $location['item_index'], 1 );
				return $composition;

			default:
				return self::invalid( 'unknown_op', $operation_pointer . '/op', $index, self::operation_item_id( $operation ), self::operation_section_id( $operation ) );
		}
	}

	/**
	 * Return the first composition problem, or null when the shape is valid.
	 *
	 * @return array{rule:string,pointer:string}|null
	 */
	private static function composition_problem( array $composition ): ?array {
		$expected_keys = [ 'schema_version', 'form_key', 'title', 'description', 'sections' ];
		foreach ( array_keys( $composition ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $expected_keys, true ) ) {
				return [ 'rule' => 'document_shape', 'pointer' => self::pointer( [ (string) $key ] ) ];
			}
		}
		foreach ( $expected_keys as $key ) {
			if ( ! array_key_exists( $key, $composition ) ) {
				return [ 'rule' => 'document_shape', 'pointer' => self::pointer( [ $key ] ) ];
			}
		}
		if ( ! in_array( $composition['schema_version'], [ 1, 2 ], true ) ) {
			return [ 'rule' => 'schema_version', 'pointer' => '/schema_version' ];
		}
		if ( 'main' !== $composition['form_key'] ) {
			return [ 'rule' => 'form_key', 'pointer' => '/form_key' ];
		}
		if ( ! is_string( $composition['title'] ) ) {
			return [ 'rule' => 'title', 'pointer' => '/title' ];
		}
		if ( ! is_string( $composition['description'] ) ) {
			return [ 'rule' => 'description', 'pointer' => '/description' ];
		}
		if ( ! is_array( $composition['sections'] ) || ! array_is_list( $composition['sections'] ) ) {
			return [ 'rule' => 'section_shape', 'pointer' => '/sections' ];
		}
		if ( count( $composition['sections'] ) > self::MAX_SECTIONS ) {
			return [ 'rule' => 'document_limit', 'pointer' => '/sections' ];
		}

		$section_ids = [];
		$item_ids = [];
		$total_items = 0;
		foreach ( $composition['sections'] as $section_index => $section ) {
			$section_pointer = self::pointer( [ 'sections', $section_index ] );
			$section_problem = self::section_problem( $section, $section_pointer );
			if ( null !== $section_problem ) {
				return $section_problem;
			}
			if ( isset( $section_ids[ $section['id'] ] ) ) {
				return [ 'rule' => 'duplicate_section_id', 'pointer' => $section_pointer . '/id' ];
			}
			$section_ids[ $section['id'] ] = true;
			foreach ( $section['items'] as $item_index => $item ) {
				++$total_items;
				$item_pointer = $section_pointer . self::pointer( [ 'items', $item_index ] );
				$item_problem = self::item_problem( $item, $composition['schema_version'], $item_pointer );
				if ( null !== $item_problem ) {
					return $item_problem;
				}
				if ( isset( $item_ids[ $item['id'] ] ) ) {
					return [ 'rule' => 'duplicate_item_id', 'pointer' => $item_pointer . '/id' ];
				}
				$item_ids[ $item['id'] ] = true;
			}
		}
		if ( $total_items > self::MAX_ITEMS ) {
			return [ 'rule' => 'document_limit', 'pointer' => '/sections' ];
		}
		if ( 2 !== $composition['schema_version'] && self::requires_v2( $composition ) ) {
			return [ 'rule' => 'requires_v2', 'pointer' => '/schema_version' ];
		}
		return null;
	}

	/**
	 * @return array{rule:string,pointer:string}|null
	 */
	private static function section_problem( $section, string $base ): ?array {
		if ( ! self::is_map( $section ) ) {
			return [ 'rule' => 'section_shape', 'pointer' => $base ];
		}
		foreach ( array_keys( $section ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::SECTION_KEYS, true ) ) {
				return [ 'rule' => 'section_shape', 'pointer' => $base . self::pointer( [ (string) $key ] ) ];
			}
		}
		foreach ( self::SECTION_KEYS as $key ) {
			if ( ! array_key_exists( $key, $section ) ) {
				return [ 'rule' => 'section_shape', 'pointer' => $base ];
			}
		}
		if ( ! self::valid_section_id( $section['id'] ) ) {
			return [ 'rule' => 'section_id', 'pointer' => $base . '/id' ];
		}
		foreach ( [ 'title', 'description' ] as $key ) {
			if ( ! is_string( $section[ $key ] ) ) {
				return [ 'rule' => 'section_shape', 'pointer' => $base . '/' . $key ];
			}
		}
		if ( ! is_array( $section['items'] ) || ! array_is_list( $section['items'] ) ) {
			return [ 'rule' => 'section_shape', 'pointer' => $base . '/items' ];
		}
		return null;
	}

	/**
	 * @return array{rule:string,pointer:string}|null
	 */
	private static function item_problem( $item, int $schema_version, string $base ): ?array {
		if ( ! self::is_map( $item ) ) {
			return [ 'rule' => 'item_shape', 'pointer' => $base ];
		}
		if ( ! array_key_exists( 'id', $item ) || ! self::valid_item_id( $item['id'] ) ) {
			return [ 'rule' => 'item_id', 'pointer' => $base . '/id' ];
		}
		if ( ! is_string( $item['kind'] ?? null ) || ! in_array( $item['kind'], [ 'account', 'consent', 'profile', 'control' ], true ) ) {
			return [ 'rule' => 'item_kind', 'pointer' => $base . '/kind' ];
		}
		[ $required, $optional ] = self::item_keys( $item['kind'] );
		$allowed = array_merge( $required, $optional );
		foreach ( array_keys( $item ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				return [ 'rule' => 'item_shape', 'pointer' => $base . self::pointer( [ (string) $key ] ) ];
			}
		}
		foreach ( $required as $key ) {
			if ( ! array_key_exists( $key, $item ) ) {
				return [ 'rule' => 'item_shape', 'pointer' => $base ];
			}
		}
		if ( 'account' === $item['kind'] && ! in_array( $item['account_key'], self::ACCOUNT_KEYS, true ) ) {
			return [ 'rule' => 'item_key', 'pointer' => $base . '/account_key' ];
		}
		foreach ( [ 'field_key', 'control_key', 'consent_key', 'choice_source' ] as $reference_key ) {
			if ( array_key_exists( $reference_key, $item ) && ! self::valid_reference( $item[ $reference_key ] ) ) {
				return [ 'rule' => 'item_key', 'pointer' => $base . '/' . $reference_key ];
			}
		}
		if ( array_key_exists( 'required', $item ) && ! is_bool( $item['required'] ) ) {
			return [ 'rule' => 'item_shape', 'pointer' => $base . '/required' ];
		}
		foreach ( [ 'label', 'help', 'widget' ] as $string_key ) {
			if ( array_key_exists( $string_key, $item ) && ! is_string( $item[ $string_key ] ) ) {
				return [ 'rule' => 'item_shape', 'pointer' => $base . '/' . $string_key ];
			}
		}
		foreach ( [ 'when', 'required_when' ] as $condition_key ) {
			if ( array_key_exists( $condition_key, $item ) && null !== $item[ $condition_key ] && ! self::valid_condition( $item[ $condition_key ] ) ) {
				return [ 'rule' => 'condition', 'pointer' => $base . '/' . $condition_key ];
			}
		}
		if ( array_key_exists( 'selection', $item ) && null !== $item['selection'] && ! self::valid_selection( $item['selection'] ) ) {
			return [ 'rule' => 'selection', 'pointer' => $base . '/selection' ];
		}
		if ( array_key_exists( 'presentation', $item ) && null !== $item['presentation'] && ! self::valid_presentation( $item['presentation'] ) ) {
			return [ 'rule' => 'presentation', 'pointer' => $base . '/presentation' ];
		}
		if ( 2 !== $schema_version ) {
			foreach ( [ 'selection', 'presentation' ] as $extension ) {
				if ( array_key_exists( $extension, $item ) ) {
					return [ 'rule' => 'requires_v2', 'pointer' => $base . '/' . $extension ];
				}
			}
			foreach ( [ 'when', 'required_when' ] as $condition_key ) {
				if ( array_key_exists( $condition_key, $item ) && self::condition_requires_v2( $item[ $condition_key ] ) ) {
					return [ 'rule' => 'requires_v2', 'pointer' => $base . '/' . $condition_key ];
				}
			}
		}
		return null;
	}

	/**
	 * @return array{0:string[],1:string[]}
	 */
	private static function item_keys( string $kind ): array {
		$schemas = [
			'account' => [ [ 'id', 'kind', 'account_key' ], [ 'label', 'help' ] ],
			'consent' => [ [ 'id', 'kind', 'consent_key' ], [ 'label', 'help', 'required' ] ],
			'profile' => [ [ 'id', 'kind', 'field_key', 'required' ], [ 'label', 'help', 'when', 'required_when', 'choice_source', 'widget', 'selection', 'presentation' ] ],
			'control' => [ [ 'id', 'kind', 'control_key', 'required' ], [ 'label', 'help', 'when', 'required_when', 'selection', 'presentation' ] ],
		];
		return $schemas[ $kind ];
	}

	private static function valid_section_patch( array $patch ): bool {
		if ( [] === $patch || ! self::only_keys( $patch, [ 'title', 'description' ] ) ) {
			return false;
		}
		foreach ( $patch as $value ) {
			if ( ! is_string( $value ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @return array{rule:string,pointer:string}|null
	 */
	private static function patch_problem( array $patch ): ?array {
		$allowed = [ 'label', 'help', 'required', 'when', 'required_when', 'selection', 'presentation', 'choice_source', 'widget' ];
		if ( [] === $patch ) {
			return [ 'rule' => 'patch_shape', 'pointer' => '/patch' ];
		}
		foreach ( array_keys( $patch ) as $key ) {
			if ( ! is_string( $key ) ) {
				return [ 'rule' => 'patch_shape', 'pointer' => '/patch' ];
			}
			if ( ! in_array( $key, $allowed, true ) ) {
				return [ 'rule' => 'patch_shape', 'pointer' => '/patch' . self::pointer( [ $key ] ) ];
			}
		}
		foreach ( $patch as $key => $value ) {
			switch ( $key ) {
				case 'label':
				case 'help':
				case 'widget':
					if ( ! is_string( $value ) || ( 'widget' === $key && '' === $value ) ) {
						return [ 'rule' => 'patch_shape', 'pointer' => '/patch/' . $key ];
					}
					break;
				case 'required':
					if ( ! is_bool( $value ) ) {
						return [ 'rule' => 'patch_shape', 'pointer' => '/patch/required' ];
					}
					break;
				case 'when':
				case 'required_when':
					if ( null !== $value && ! self::valid_condition( $value ) ) {
						return [ 'rule' => 'condition', 'pointer' => '/patch/' . $key ];
					}
					break;
				case 'selection':
					if ( null !== $value && ! self::valid_selection( $value ) ) {
						return [ 'rule' => 'selection', 'pointer' => '/patch/selection' ];
					}
					break;
				case 'presentation':
					if ( null !== $value && ! self::valid_presentation( $value ) ) {
						return [ 'rule' => 'presentation', 'pointer' => '/patch/presentation' ];
					}
					break;
				case 'choice_source':
					if ( ! self::valid_reference( $value ) ) {
						return [ 'rule' => 'patch_shape', 'pointer' => '/patch/choice_source' ];
					}
					break;
			}
		}
		return null;
	}

	private static function incompatible_patch_key( array $patch, string $kind ): ?string {
		$allowed_by_kind = [
			'account' => [ 'label', 'help' ],
			'consent' => [ 'label', 'help', 'required' ],
			'profile' => [ 'label', 'help', 'required', 'when', 'required_when', 'selection', 'presentation', 'choice_source', 'widget' ],
			'control' => [ 'label', 'help', 'required', 'when', 'required_when', 'selection', 'presentation' ],
		];
		if ( ! isset( $allowed_by_kind[ $kind ] ) ) {
			return array_key_first( $patch );
		}
		foreach ( array_keys( $patch ) as $key ) {
			if ( ! in_array( $key, $allowed_by_kind[ $kind ], true ) ) {
				return $key;
			}
		}
		return null;
	}

	private static function valid_condition( $condition, int $depth = 1 ): bool {
		if ( ! self::is_map( $condition ) || [] === $condition || $depth > 4 ) {
			return false;
		}
		if ( self::exact_keys( $condition, [ 'item_id', 'op' ] ) || self::exact_keys( $condition, [ 'item_id', 'op', 'value' ] ) ) {
			$op = $condition['op'] ?? null;
			if ( ! self::valid_item_id( $condition['item_id'] ?? null ) || ! is_string( $op ) || ! in_array( $op, self::PREDICATES, true ) ) {
				return false;
			}
			$presence = in_array( $op, [ 'answered', 'not_answered' ], true );
			if ( $presence !== self::exact_keys( $condition, [ 'item_id', 'op' ] ) ) {
				return false;
			}
			return $presence || is_scalar( $condition['value'] ?? null );
		}
		if ( ! self::exact_keys( $condition, [ 'all' ] ) && ! self::exact_keys( $condition, [ 'any' ] ) ) {
			return false;
		}
		$children = $condition[ array_key_exists( 'all', $condition ) ? 'all' : 'any' ];
		if ( ! is_array( $children ) || ! array_is_list( $children ) || count( $children ) < 1 || count( $children ) > 16 || $depth >= 4 ) {
			return false;
		}
		foreach ( $children as $child ) {
			if ( ! self::valid_condition( $child, $depth + 1 ) ) return false;
		}
		return true;
	}

	private static function valid_selection( $selection ): bool {
		if ( ! self::is_map( $selection ) || ! self::only_keys( $selection, [ 'min', 'max', 'exclusive_groups', 'exclude_when' ] ) ) {
			return false;
		}
		foreach ( [ 'min', 'max' ] as $bound ) {
			if ( array_key_exists( $bound, $selection ) && null !== $selection[ $bound ] && ! is_int( $selection[ $bound ] ) ) return false;
		}
		foreach ( [ 'exclusive_groups', 'exclude_when' ] as $list_key ) {
			if ( array_key_exists( $list_key, $selection ) && ( ! is_array( $selection[ $list_key ] ) || ! array_is_list( $selection[ $list_key ] ) ) ) return false;
		}
		foreach ( $selection['exclusive_groups'] ?? [] as $group ) {
			if ( ! is_array( $group ) || ! array_is_list( $group ) ) return false;
			foreach ( $group as $value ) {
				if ( ! is_string( $value ) ) return false;
			}
		}
		foreach ( $selection['exclude_when'] ?? [] as $entry ) {
			if ( ! is_array( $entry ) || ! self::exact_keys( $entry, [ 'values', 'when' ] ) || ! is_array( $entry['values'] ) || ! array_is_list( $entry['values'] ) || ! self::valid_condition( $entry['when'] ) ) return false;
			foreach ( $entry['values'] as $value ) {
				if ( ! is_string( $value ) ) return false;
			}
		}
		return true;
	}

	private static function valid_presentation( $presentation ): bool {
		return IARF_Registration_Presentation::structurally_valid( $presentation );
	}

	private static function valid_json_tree( $value, int $depth = 0 ): bool {
		if ( $depth > self::MAX_DEPTH ) return false;
		if ( null === $value || is_bool( $value ) || is_int( $value ) ) return true;
		if ( is_float( $value ) ) return is_finite( $value );
		if ( is_string( $value ) ) return 1 === preg_match( '//u', $value ) && ! str_contains( $value, "\0" );
		if ( ! is_array( $value ) ) return false;
		foreach ( $value as $key => $child ) {
			if ( is_string( $key ) && ( 1 !== preg_match( '//u', $key ) || str_contains( $key, "\0" ) ) ) return false;
			if ( ! self::valid_json_tree( $child, $depth + 1 ) ) return false;
		}
		return true;
	}

	private static function within_document_limit( array $value ): bool {
		$encoded = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $encoded ) && strlen( $encoded ) <= self::MAX_DOCUMENT_BYTES;
	}

	private static function copy_json_value( $value ) {
		if ( ! is_array( $value ) ) return $value;
		$copy = [];
		foreach ( $value as $key => $child ) {
			$copy[ $key ] = self::copy_json_value( $child );
		}
		return $copy;
	}

	private static function upgrade_schema_if_needed( array &$composition ): void {
		if ( 2 === $composition['schema_version'] || self::requires_v2( $composition ) ) {
			$composition['schema_version'] = 2;
		}
	}

	private static function requires_v2( array $composition ): bool {
		foreach ( $composition['sections'] as $section ) {
			foreach ( $section['items'] as $item ) {
				if ( self::item_requires_v2( $item ) ) return true;
			}
		}
		return false;
	}

	private static function item_requires_v2( array $item ): bool {
		foreach ( [ 'selection', 'presentation' ] as $extension ) {
			if ( array_key_exists( $extension, $item ) ) return true;
		}
		foreach ( [ 'when', 'required_when' ] as $condition_key ) {
			if ( array_key_exists( $condition_key, $item ) && self::condition_requires_v2( $item[ $condition_key ] ) ) return true;
		}
		return false;
	}

	private static function condition_requires_v2( $condition ): bool {
		if ( ! is_array( $condition ) ) return false;
		if ( is_string( $condition['op'] ?? null ) ) {
			return ! in_array( $condition['op'], self::LEGACY_PREDICATES, true );
		}
		$children = $condition['all'] ?? $condition['any'] ?? [];
		foreach ( $children as $child ) {
			if ( self::condition_requires_v2( $child ) ) return true;
		}
		return false;
	}

	private static function section_index( array $composition, string $section_id ): ?int {
		foreach ( $composition['sections'] as $index => $section ) {
			if ( $section['id'] === $section_id ) return $index;
		}
		return null;
	}

	private static function item_location( array $composition, string $item_id ): ?array {
		foreach ( $composition['sections'] as $section_index => $section ) {
			foreach ( $section['items'] as $item_index => $item ) {
				if ( $item['id'] === $item_id ) return [ 'section_index' => $section_index, 'item_index' => $item_index ];
			}
		}
		return null;
	}

	private static function item_count( array $composition ): int {
		$total = 0;
		foreach ( $composition['sections'] as $section ) $total += count( $section['items'] );
		return $total;
	}

	private static function valid_index( $index, int $maximum ): bool {
		return is_int( $index ) && $index >= 0 && $index <= $maximum;
	}

	private static function valid_section_id( $value ): bool {
		return is_string( $value ) && strlen( $value ) <= 64 && 1 === preg_match( self::SECTION_ID_PATTERN, $value );
	}

	private static function valid_item_id( $value ): bool {
		return self::valid_section_id( $value );
	}

	private static function valid_reference( $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::REFERENCE_PATTERN, $value );
	}

	private static function safe_id( $value ): ?string {
		return self::valid_item_id( $value ) ? $value : null;
	}

	private static function operation_item_id( array $operation ): ?string {
		return self::safe_id( is_array( $operation['item'] ?? null ) ? ( $operation['item']['id'] ?? null ) : ( $operation['item_id'] ?? null ) );
	}

	private static function operation_section_id( array $operation ): ?string {
		return self::safe_id( is_array( $operation['section'] ?? null ) ? ( $operation['section']['id'] ?? null ) : ( $operation['section_id'] ?? null ) );
	}

	private static function operation_pointer( int $index, string $path = '' ): string {
		return '/operations/' . $index . $path;
	}

	private static function pointer( array $tokens ): string {
		$path = '';
		foreach ( $tokens as $token ) {
			$path .= '/' . str_replace( [ '~', '/' ], [ '~0', '~1' ], (string) $token );
		}
		return $path;
	}

	private static function is_map( $value ): bool {
		if ( ! is_array( $value ) || ( [] !== $value && array_is_list( $value ) ) ) return false;
		foreach ( array_keys( $value ) as $key ) {
			if ( ! is_string( $key ) ) return false;
		}
		return true;
	}

	private static function only_keys( array $value, array $allowed ): bool {
		foreach ( array_keys( $value ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) return false;
		}
		return true;
	}

	private static function exact_keys( array $value, array $expected ): bool {
		if ( count( $value ) !== count( $expected ) || ! self::only_keys( $value, $expected ) ) return false;
		foreach ( $expected as $key ) {
			if ( ! array_key_exists( $key, $value ) ) return false;
		}
		return true;
	}

	private static function invalid( string $rule, string $pointer, ?int $operation_index = null, ?string $item_id = null, ?string $section_id = null ): WP_Error {
		$data = [
			'status' => 400,
			'stage' => 'operation',
			'rule' => $rule,
			'pointer' => $pointer,
		];
		if ( null !== $operation_index ) $data['operation_index'] = $operation_index;
		if ( null !== $item_id ) $data['item_id'] = $item_id;
		if ( null !== $section_id ) $data['section_id'] = $section_id;
		return new WP_Error( 'registration_draft_operation_invalid', self::operation_message( $rule, $operation_index ), $data );
	}

	private static function request_invalid( string $rule ): WP_Error {
		return new WP_Error(
			'registration_draft_operation_invalid',
			'The operation list is invalid.',
			[
				'status' => 400,
				'stage' => 'document',
				'rule' => $rule,
				'pointer' => '/operations',
			]
		);
	}

	private static function stored_invalid( string $rule, string $pointer ): WP_Error {
		return new WP_Error(
			'registration_draft_stored_invalid',
			'The saved draft cannot be edited with operations. Read the form and save a corrected draft.',
			[
				'status' => 409,
				'stage' => 'composition',
				'rule' => $rule,
				'pointer' => $pointer,
			]
		);
	}

	private static function operation_message( string $rule, ?int $operation_index ): string {
		// operation_index is zero-based; say so, so people and agents count the same way.
		$subject = null === $operation_index ? 'The operation' : sprintf( 'The operation at index %d', $operation_index );
		$messages = [
			'unknown_op' => '%s uses an unknown operation.',
			'operation_shape' => '%s is malformed.',
			'unknown_section' => '%s refers to a section that does not exist.',
			'unknown_item' => '%s refers to an item that does not exist.',
			'kind_mismatch' => '%s changes a property the item kind does not allow.',
			'index' => '%s uses an index that is out of range.',
			'limit' => '%s would exceed a section or item limit.',
			'patch_shape' => '%s has an invalid patch.',
			'section_shape' => '%s has an invalid section.',
			'section_id' => '%s uses an invalid section id.',
			'duplicate_section_id' => '%s uses a section id that already exists.',
			'section_not_empty' => '%s cannot remove a section that still contains items.',
			'item_shape' => '%s has an invalid item.',
			'item_id' => '%s uses an invalid item id.',
			'duplicate_item_id' => '%s uses an item id that already exists.',
			'account_item' => '%s cannot remove a required account item.',
			'condition' => '%s has an invalid condition.',
			'selection' => '%s has invalid selection rules.',
			'presentation' => '%s has an invalid presentation.',
			'requires_v2' => '%s requires schema version 2.',
		];
		$template = $messages[ $rule ] ?? '%s is invalid.';
		return sprintf( $template, $subject );
	}
}
