<?php
/** The portable registration composition that the IARF preset tests compile and export. */
function iarf_test_registration_composition(): array {
    $data = json_decode( (string) file_get_contents( __DIR__ . '/iarf-registration-composition.json' ), true );
    if ( ! is_array( $data ) || ( $data['schema_version'] ?? null ) !== 1 ) {
        throw new RuntimeException( 'The registration composition fixture is unavailable.' );
    }
    return $data;
}
