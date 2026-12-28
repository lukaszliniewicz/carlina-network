<?php

declare(strict_types=1);

/** Narrow projection collaborator for standalone member-service fixtures. */
final class MemberProjectionServiceStub {
	/** @var list<array{groups: array, owner_id: int, context: string}> */
	public array $calls = [];
	/** @var array<int, string> */
	public array $semantic_roles = [];
	public bool $semantics_managed = false;
	public bool $decorate_fields = false;
	public ?string $exception_message = null;
	public $error = null;
	/** @var array|WP_Error|null Directory context shared with the profile reader. */
	public $directory_context = null;

	public function project_visible_groups( array $groups, int $owner_id, string $context ) {
		$this->calls[] = [ 'groups' => $groups, 'owner_id' => $owner_id, 'context' => $context ];
		if ( null !== $this->exception_message ) {
			throw new RuntimeException( $this->exception_message );
		}
		if ( null !== $this->error ) {
			return $this->error;
		}

		if ( $this->decorate_fields ) {
			foreach ( $groups as &$group ) {
				foreach ( $group['fields'] as &$field ) {
					$field_id = (int) $field['id'];
					$field['field_key'] = 'fixture.field.' . $field_id;
					$field['semantic_role'] = $this->semantic_roles[ $field_id ] ?? null;
					$field['value_kind'] = null;
					if ( 'public' !== $context ) {
						$field['editable'] = true;
					}
				}
				unset( $field );
			}
			unset( $group );
		}

		return [
			'groups' => $groups,
			'catalogue_revision' => 'fixture-revision-1',
			'native_signature' => 'fixture-native-signature',
			'semantics_managed' => $this->semantics_managed,
		];
	}
}

/** Test-only module wrapper matching the member service collaborator seam. */
final class MemberDirectorySettingsStub {
	public function __construct( private MemberProjectionServiceStub $projection ) {}

	public function current() {
		return $this->projection->directory_context
			?? new WP_Error( 'directory_settings_unavailable', 'Directory settings are unavailable.', [ 'status' => 503 ] );
	}
}

final class IARF_Profile_Manager_Module {
	public function __construct( private MemberProjectionServiceStub $projection ) {}

	public function projections(): MemberProjectionServiceStub {
		return $this->projection;
	}

	public function directory_settings(): MemberDirectorySettingsStub {
		return new MemberDirectorySettingsStub( $this->projection );
	}
}
