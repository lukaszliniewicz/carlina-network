<?php
declare( strict_types = 1 );

/**
 * Loads the publication fixtures, which run their own suite first, then checks the remembered public form.
 */
require_once __DIR__ . '/registration_form_publication_test.php';

/**
 * The remembered public form. Each change below is made to the thing it concerns, and the next view must answer
 * from it at once. Views are counted by the catalogue reads (native store) and the snapshot reads they make.
 */
function registration_public_form_memo_checks(): void {
	$GLOBALS['profile_foundation_actions'] = [];
	$GLOBALS['profile_foundation_cache_deletes'] = [];
	$GLOBALS['profile_foundation_action_handlers'] = [];
	$GLOBALS['profile_foundation_sanitizers'] = [];
	$GLOBALS['profile_foundation_user_ids'][9] = (object) [ 'ID' => 9, 'display_name' => 'Ada Administrator' ];
	$GLOBALS['publication_transients'] = [];
	$snapshot_database = new ProfileRegistrationSnapshotDatabase();
	$fixture = registration_publication_service( new ProfileFoundationDatabase(), $snapshot_database );
	$service = $fixture['service'];
	$native = $GLOBALS['profile_foundation_native_database'];
	$state = $service->read_admin_state();
	$draft = $service->save_draft( registration_publication_form(), $state['configuration_revision'], $state['native_signature'] );
	$published = $service->publish( $draft['state']['configuration_revision'], $draft['state']['native_signature'], 9 );
	registration_publication_assert( ! is_wp_error( $published ) && true === $published['success'], 'The memo fixture must publish a form.' );

	$read = static function ( IARF_Registration_Form_Service $form ) use ( $native, $snapshot_database ): array {
		$catalogue_reads = $native->root_field_query_count;
		$snapshot_reads = $snapshot_database->select_count;
		$schema = $form->read_public_schema();
		return [ $schema, $native->root_field_query_count - $catalogue_reads, $snapshot_database->select_count - $snapshot_reads ];
	};
	// A later request is a new service over the same stores; the overrides are the inputs that the check changes.
	$request = static function ( array $overrides = [] ) use ( $fixture, $native ): IARF_Registration_Form_Service {
		return new IARF_Registration_Form_Service(
			$fixture['configuration_store'],
			new IARF_Profile_Field_Catalogue( $fixture['configuration_store'], new IARF_BuddyPress_Field_Adapter( $native ) ),
			new IARF_Registration_Form_Compiler(),
			$fixture['snapshot_store'],
			$overrides['registry'] ?? [],
			$overrides['members'] ?? [],
			$overrides['release'] ?? null
		);
	};
	$item = static function ( array $schema, string $id ): array {
		foreach ( $schema['sections'] ?? [] as $section ) {
			foreach ( $section['items'] ?? [] as $candidate ) {
				if ( ( $candidate['id'] ?? null ) === $id ) {
					return $candidate;
				}
			}
		}
		return [];
	};

	// The stored entry is the remembered form. Marking its title shows that a view answers from it without compiling.
	$mark = static function (): void {
		$stored = $GLOBALS['publication_transients']['iarf_registration_compiled_form_v1'];
		$stored['schema']['title'] = 'Remembered';
		$GLOBALS['publication_transients']['iarf_registration_compiled_form_v1'] = $stored;
	};
	// Inputs that differ from the remembered ones must not be served it: the default inputs are remembered first.
	$differs = static function ( array $overrides ) use ( $read, $request, $service, $mark ): array {
		$read( $service );
		$mark();
		return $read( $request( $overrides ) );
	};

	[ $cold, $cold_catalogue, $cold_snapshot ] = $read( $service );
	registration_publication_assert( 2 === $cold_catalogue && 1 === $cold_snapshot && 'Register' === ( $cold['title'] ?? null ), 'A first view compiles the form, reading the catalogue twice and the snapshot once.' );
	$mark();
	[ $warm, $warm_catalogue, $warm_snapshot ] = $read( $service );
	registration_publication_assert( 'Remembered' === ( $warm['title'] ?? null ) && 1 === $warm_catalogue && 1 === $warm_snapshot, 'A view of an unchanged form answers from the remembered form, reading the catalogue once.' );
	[ $later, $later_catalogue, ] = $read( $request() );
	registration_publication_assert( 'Remembered' === ( $later['title'] ?? null ) && 1 === $later_catalogue, 'A later request with the same inputs answers from the remembered form.' );

	$changed = $service->read_admin_state();
	$draft = $service->save_draft( registration_publication_form( false, 'Join us' ), $changed['configuration_revision'], $changed['native_signature'] );
	$republished = $service->publish( $draft['state']['configuration_revision'], $draft['state']['native_signature'], 9 );
	registration_publication_assert( ! is_wp_error( $republished ) && true === $republished['success'], 'The changed form must publish.' );
	[ $after_publish, , ] = $read( $service );
	registration_publication_assert( 'Join us' === ( $after_publish['title'] ?? null ) && $after_publish['revision'] !== $cold['revision'], 'A published change to the form is seen by the next view.' );

	$GLOBALS['profile_foundation_fields'][5]->name = 'Count renamed';
	[ $after_native, , ] = $read( $service );
	registration_publication_assert( 'Count renamed' === ( $item( $after_native, 'profile-count' )['label'] ?? null ), 'A renamed native field is seen by the next view.' );

	$closed_state = $service->read_admin_state();
	$closed = $service->set_enabled( false, $closed_state['configuration_revision'], $closed_state['native_signature'] );
	registration_publication_assert( ! is_wp_error( $closed ) && false === $closed['state']['enabled'], 'Registration must close for the closed check.' );
	registration_publication_expect_error( $service->read_public_schema(), 'registration_closed', 403, 'A remembered form is not served while registration is closed' );
	$open_state = $service->read_admin_state();
	$opened = $service->set_enabled( true, $open_state['configuration_revision'], $open_state['native_signature'] );
	registration_publication_assert( ! is_wp_error( $opened ) && true === $opened['state']['enabled'], 'Registration must reopen after the closed check.' );

	[ $with_registry, , ] = $differs( [ 'registry' => [ 'choice_sources' => [], 'controls' => [ 'hint_text' => [ 'kind' => 'text', 'label' => 'Hint', 'help' => '', 'choices' => [] ] ], 'consents' => [] ] ] );
	registration_publication_assert( 'Join us' === ( $with_registry['title'] ?? null ), 'A request with another registry is not served the remembered form.' );
	[ $with_members, , ] = $differs( [ 'members' => [ 'organisation' ] ] );
	registration_publication_assert( 'Join us' === ( $with_members['title'] ?? null ), 'A request with other prospective member types is not served the remembered form.' );
	[ $with_release, , ] = $differs( [ 'release' => '1.1.884' ] );
	registration_publication_assert( 'Join us' === ( $with_release['title'] ?? null ), 'A request from another release is not served the remembered form.' );
	[ $unknown, , ] = $differs( [ 'release' => '' ] );
	registration_publication_assert( 'Join us' === ( $unknown['title'] ?? null ), 'Without a known release the form is compiled rather than remembered.' );

	$GLOBALS['publication_transients']['iarf_registration_compiled_form_v1'] = [ 'key' => str_repeat( 'a', 64 ), 'schema' => [ 'title' => 'Stale' ] ];
	[ $foreign, , ] = $read( $service );
	registration_publication_assert( 'Join us' === ( $foreign['title'] ?? null ), 'A remembered form under another key is never served.' );
}

registration_public_form_memo_checks();

echo "registration public form memo fixtures passed\n";
