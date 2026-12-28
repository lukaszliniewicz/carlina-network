<?php
/** Focused registration presentation and administrator link copy coverage. */

declare(strict_types=1);

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/forms/class-registration-presentation.php';

function presentation_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function presentation_test_choices(): array {
	return [
		[ 'value' => 'red', 'label' => 'Red' ],
		[ 'value' => 'blue', 'label' => 'Blue' ],
		[ 'value' => 'green', 'label' => 'Green' ],
	];
}

$link_fixture = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/registration-copy-links.json' ), true );
presentation_test_assert( is_array( $link_fixture ) && is_array( $link_fixture['valid'] ?? null ) && is_array( $link_fixture['invalid'] ?? null ), 'The shared copy-link fixture is readable.' );
foreach ( $link_fixture['valid'] as $valid_copy ) {
	presentation_test_assert( IARF_Registration_Presentation::copy_links_are_valid( $valid_copy ), 'Valid copy was rejected: ' . $valid_copy );
}
foreach ( $link_fixture['invalid'] as $invalid_copy ) {
	presentation_test_assert( ! IARF_Registration_Presentation::copy_links_are_valid( $invalid_copy ), 'Invalid copy was accepted: ' . $invalid_copy );
}
presentation_test_assert( IARF_Registration_Presentation::copy_links_are_valid( '' ), 'Empty copy contains no malformed link.' );
presentation_test_assert( ! IARF_Registration_Presentation::copy_links_are_valid( 'Trailing text ]( stays broken.' ), 'Unmatched link closers are rejected.' );
presentation_test_assert( IARF_Registration_Presentation::copy_links_are_valid( "[a](/x)\n[b](https://example.org)" ), 'Links on separate lines stay valid.' );

$choices = presentation_test_choices();
$full_presentation = [
	'width' => 'full',
	'choice_groups' => [
		[ 'title' => 'Warm colours', 'description' => 'Read [the guide](/colour-guide/).', 'values' => [ 'red', 'blue' ] ],
		[ 'title' => 'Cool colours', 'description' => '', 'values' => [ 'green' ] ],
	],
	'choice_descriptions' => [
		[ 'value' => 'red', 'description' => 'Fiery' ],
		[ 'value' => 'blue', 'description' => 'See [blue](https://example.org/blue)' ],
	],
];
$normalized = IARF_Registration_Presentation::normalize( $full_presentation, 'multi_choice', $choices );
presentation_test_assert( $full_presentation === $normalized, 'A complete presentation normalizes unchanged on a multi-choice item.' );
presentation_test_assert( $full_presentation === IARF_Registration_Presentation::normalize( $full_presentation, 'single_choice', $choices ), 'Choice groups also normalize on single-choice items.' );
presentation_test_assert( [ 'width' => 'half' ] === IARF_Registration_Presentation::normalize( [ 'width' => 'half' ], 'text', $choices ), 'Width-only presentations are accepted on text items.' );
presentation_test_assert( 'presentation_choices_unsupported' === IARF_Registration_Presentation::normalize( [ 'width' => 'full', 'choice_groups' => [ [ 'title' => 'Group', 'description' => '', 'values' => [ 'red' ] ] ] ], 'text', $choices ), 'Choice groups are rejected on text items.' );
presentation_test_assert( 'presentation_choices_unsupported' === IARF_Registration_Presentation::normalize( [ 'width' => 'full', 'choice_descriptions' => [ [ 'value' => 'red', 'description' => 'Fiery' ] ] ], 'boolean', [] ), 'Choice descriptions are rejected on consent items.' );

$stale_presentation = [
	'width' => 'half',
	'choice_groups' => [
		[ 'title' => 'Current', 'description' => '', 'values' => [ 'red', 'retired' ] ],
		[ 'title' => 'Retired only', 'description' => '', 'values' => [ 'retired' ] ],
	],
	'choice_descriptions' => [
		[ 'value' => 'purple', 'description' => 'Retired description' ],
		[ 'value' => 'red', 'description' => 'Fiery' ],
	],
];
$stale_normalized = IARF_Registration_Presentation::normalize( $stale_presentation, 'multi_choice', $choices );
presentation_test_assert(
	$stale_normalized === [
		'width' => 'half',
		'choice_groups' => [ [ 'title' => 'Current', 'description' => '', 'values' => [ 'red' ] ] ],
		'choice_descriptions' => [ [ 'value' => 'red', 'description' => 'Fiery' ] ],
	],
	'Stale values are filtered, empty groups are dropped and absent descriptions are dropped.'
);
presentation_test_assert( [ 'width' => 'full' ] === IARF_Registration_Presentation::normalize( [ 'width' => 'full', 'choice_groups' => [ [ 'title' => 'Gone', 'description' => '', 'values' => [ 'retired' ] ] ] ], 'multi_choice', $choices ), 'A presentation whose every value is stale compiles to width only.' );

presentation_test_assert( 'presentation_shape' === IARF_Registration_Presentation::normalize( [ 'width' => 'wide' ], 'multi_choice', $choices ), 'An invalid width is rejected as a shape problem.' );
presentation_test_assert( 'presentation_shape' === IARF_Registration_Presentation::normalize( [ 'width' => 'full', 'widget' => 'select' ], 'multi_choice', $choices ), 'A legacy widget key is no longer part of the presentation shape.' );
presentation_test_assert( 'presentation_group_title' === IARF_Registration_Presentation::normalize( [ 'width' => 'full', 'choice_groups' => [ [ 'title' => 'Read [this](/x)', 'description' => '', 'values' => [ 'red' ] ] ] ], 'multi_choice', $choices ), 'Group titles cannot carry links.' );
presentation_test_assert( 'presentation_group_title' === IARF_Registration_Presentation::normalize( [ 'width' => 'full', 'choice_groups' => [ [ 'title' => '', 'description' => '', 'values' => [ 'red' ] ] ] ], 'multi_choice', $choices ), 'Group titles cannot be empty.' );
presentation_test_assert( 'presentation_group_description' === IARF_Registration_Presentation::normalize( [ 'width' => 'full', 'choice_groups' => [ [ 'title' => 'Group', 'description' => 'Read [this](http://example.org/x)', 'values' => [ 'red' ] ] ] ], 'multi_choice', $choices ), 'Group descriptions reject insecure links.' );
presentation_test_assert( 'presentation_choice_description' === IARF_Registration_Presentation::normalize( [ 'width' => 'full', 'choice_descriptions' => [ [ 'value' => 'red', 'description' => 'Read [this](relative/path)' ] ] ], 'multi_choice', $choices ), 'Choice descriptions reject relative links.' );
presentation_test_assert( 'presentation_choice_value' === IARF_Registration_Presentation::normalize( [ 'width' => 'full', 'choice_groups' => [ [ 'title' => 'Group', 'description' => '', 'values' => [ '' ] ] ] ], 'multi_choice', $choices ), 'Empty group values are rejected.' );
presentation_test_assert( 'presentation_empty_group' === IARF_Registration_Presentation::normalize( [ 'width' => 'full', 'choice_groups' => [ [ 'title' => 'Group', 'description' => '', 'values' => [ 'red' ] ], [ 'title' => 'Not yet', 'description' => '', 'values' => [] ] ] ], 'multi_choice', $choices ), 'A group without answers is named, not reported as a shape problem.' );
presentation_test_assert( 'presentation_choices_unsupported' === IARF_Registration_Presentation::normalize( [ 'width' => 'full', 'choice_groups' => [ [ 'title' => 'Not yet', 'description' => '', 'values' => [] ] ] ], 'text', $choices ), 'On a text item, groups are refused as such before any empty group is named.' );
presentation_test_assert( ! IARF_Registration_Presentation::structurally_valid( [ 'width' => 'full', 'choice_groups' => [ [ 'title' => 'Not yet', 'description' => '', 'values' => [] ] ] ] ), 'Stored presentations still refuse groups without answers.' );

$duplicate_groups = [
	'width' => 'full',
	'choice_groups' => [
		[ 'title' => 'First', 'description' => '', 'values' => [ 'red' ] ],
		[ 'title' => 'Second', 'description' => '', 'values' => [ 'red' ] ],
	],
];
presentation_test_assert( 'presentation_duplicate_value' === IARF_Registration_Presentation::normalize( $duplicate_groups, 'multi_choice', $choices ), 'A value may appear in only one group.' );
$duplicate_within_group = [
	'width' => 'full',
	'choice_groups' => [ [ 'title' => 'First', 'description' => '', 'values' => [ 'red', 'red' ] ] ],
];
presentation_test_assert( 'presentation_duplicate_value' === IARF_Registration_Presentation::normalize( $duplicate_within_group, 'multi_choice', $choices ), 'A value may appear only once inside a group.' );
$duplicate_descriptions = [
	'width' => 'full',
	'choice_descriptions' => [
		[ 'value' => 'red', 'description' => 'First' ],
		[ 'value' => 'red', 'description' => 'Second' ],
	],
];
presentation_test_assert( 'presentation_duplicate_value' === IARF_Registration_Presentation::normalize( $duplicate_descriptions, 'multi_choice', $choices ), 'Choice descriptions are unique by value.' );

$nine_groups = [ 'width' => 'full', 'choice_groups' => [] ];
for ( $index = 0; $index < 9; ++$index ) {
	$nine_groups['choice_groups'][] = [ 'title' => 'Group ' . $index, 'description' => '', 'values' => [ 'red' ] ];
}
presentation_test_assert( 'presentation_shape' === IARF_Registration_Presentation::normalize( $nine_groups, 'multi_choice', $choices ), 'More than eight groups is a shape problem.' );

presentation_test_assert( IARF_Registration_Presentation::compiled_is_valid( $normalized, 'multi_choice', $choices ), 'Compiled presentation output is semantically valid.' );
presentation_test_assert( IARF_Registration_Presentation::compiled_is_valid( $stale_normalized, 'single_choice', $choices ), 'Filtered compiled presentation output stays valid for a single-choice question.' );
presentation_test_assert( IARF_Registration_Presentation::compiled_is_valid( [ 'width' => 'full' ], 'text', $choices ), 'A width-only compiled presentation is valid on text items.' );

$unknown_compiled_value = $normalized;
$unknown_compiled_value['choice_groups'][0]['values'][0] = 'purple';
presentation_test_assert( ! IARF_Registration_Presentation::compiled_is_valid( $unknown_compiled_value, 'multi_choice', $choices ), 'A compiled group value must exist in the final choices.' );
$unknown_compiled_description = $normalized;
$unknown_compiled_description['choice_descriptions'][0]['value'] = 'purple';
presentation_test_assert( ! IARF_Registration_Presentation::compiled_is_valid( $unknown_compiled_description, 'multi_choice', $choices ), 'A compiled description value must exist in the final choices.' );
presentation_test_assert( ! IARF_Registration_Presentation::compiled_is_valid( [ 'width' => 'full', 'choice_groups' => [ [ 'title' => 'Empty', 'description' => '', 'values' => [] ] ] ], 'multi_choice', $choices ), 'A compiled group cannot be empty.' );
presentation_test_assert( ! IARF_Registration_Presentation::compiled_is_valid( [ 'width' => 'full', 'choice_groups' => [] ], 'multi_choice', $choices ), 'A compiled group list cannot be empty.' );
presentation_test_assert( ! IARF_Registration_Presentation::compiled_is_valid( [ 'width' => 'full', 'widget' => 'select' ], 'multi_choice', $choices ), 'A compiled presentation cannot carry extra keys.' );
presentation_test_assert( ! IARF_Registration_Presentation::compiled_is_valid( $normalized, 'text', $choices ), 'Compiled groups are only valid for choice questions.' );
presentation_test_assert( ! IARF_Registration_Presentation::compiled_is_valid( [ 'width' => 'full', 'choice_groups' => [ [ 'title' => 'Linked [title](/x)', 'description' => '', 'values' => [ 'red' ] ] ] ], 'multi_choice', $choices ), 'Compiled group titles cannot contain links.' );

echo "Registration presentation test passed.\n";
