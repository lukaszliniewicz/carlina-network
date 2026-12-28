<?php
/**
 * Pure media selection for a Library course import snapshot.
 *
 * @package IARF_Network
 */

/**
 * Select one primary and one compatible subtitle without provider or storage I/O.
 *
 * @phpstan-type ImportFacts array{id:int,version_role:string,readiness_status:string,source_type:string,source_value:string,original_filename:string,is_encrypted:bool,language_code:string,is_primary:bool,timeline_group:string,superseded:int}
 */
final class IARF_LMS_Library_Import_Media_Selection {
	/**
	 * Select only exact ready primary and compatible subtitle rows.
	 *
	 * @param mixed $versions Snapshot versions.
	 * @return array{file:array<string,mixed>|null,subtitle:array<string,mixed>|null}
	 */
	public static function select( $versions ): array {
		/**
		 * Primary candidates.
		 *
		 * @var list<array{row:array<string,mixed>,facts:ImportFacts}> $primary
		 */
		$primary = array();
		/**
		 * Subtitle candidates.
		 *
		 * @var list<array{row:array<string,mixed>,facts:ImportFacts}> $subtitles
		 */
		$subtitles = array();
		if ( is_array( $versions ) ) {
			foreach ( $versions as $row ) {
				if ( is_object( $row ) ) {
					$row = get_object_vars( $row );
				}
				if ( ! is_array( $row ) ) {
					continue;
				}
				$facts = self::facts( $row, false );
				if ( null === $facts || 'ready' !== $facts['readiness_status'] || 0 < $facts['superseded']
					|| ! in_array( $facts['source_type'], array( 'google_drive', 'url', 'youtube', 'local_file', 'media_library_id' ), true )
					|| in_array( strtolower( trim( $facts['source_value'] ) ), array( '', '0', 'null', 'undefined' ), true ) ) {
					continue;
				}
				$candidate = array(
					'row'   => $row,
					'facts' => $facts,
				);
				if ( in_array( $facts['version_role'], array( 'main', 'dub' ), true ) ) {
					$primary[] = $candidate;
				} elseif ( 'subtitle' === $facts['version_role'] ) {
					$subtitles[] = $candidate;
				}
			}
		}
		$rank = static function ( array $left, array $right ): int {
			$priority = (int) $right['facts']['is_primary'] <=> (int) $left['facts']['is_primary'];
			return 0 !== $priority ? $priority : $left['facts']['id'] <=> $right['facts']['id'];
		};
		usort( $primary, $rank );
		usort( $subtitles, $rank );
		$file     = $primary[0] ?? null;
		$timeline = null === $file ? 'original' : $file['facts']['timeline_group'];
		$subtitle = null;
		foreach ( $subtitles as $candidate ) {
			if ( $timeline === $candidate['facts']['timeline_group'] ) {
				$subtitle = $candidate;
				break;
			}
		}
		return array(
			'file'     => null === $file ? null : $file['row'],
			'subtitle' => null === $subtitle ? null : $subtitle['row'],
		);
	}

	/**
	 * Canonicalize only the facts consumed by selection or persisted by import.
	 *
	 * @param array<string,mixed> $row           Snapshot or locked storage row.
	 * @param bool                $from_storage Require the complete storage schema.
	 * @return ImportFacts|null Canonical raw facts, or null for malformed facts.
	 */
	public static function facts( array $row, bool $from_storage ): ?array {
		$id = self::positive_id( $row['id'] ?? null );
		if ( $id < 1 || ! array_key_exists( 'source_type', $row ) || ! array_key_exists( 'source_value', $row ) ) {
			return null;
		}
		if ( $from_storage
			? ( ( null !== $row['source_type'] && ! is_string( $row['source_type'] ) )
				|| ( null !== $row['source_value'] && ! is_string( $row['source_value'] ) ) )
			: ( ! is_string( $row['source_type'] ) || ! is_scalar( $row['source_value'] ) ) ) {
			return null;
		}
		$text_defaults = array(
			'version_role'      => 'main',
			'readiness_status'  => 'ready',
			'original_filename' => '',
			'language_code'     => '',
			'timeline_group'    => 'original',
		);
		$text          = array();
		foreach ( $text_defaults as $field => $default ) {
			if ( $from_storage && ! array_key_exists( $field, $row ) ) {
				return null;
			}
			$value = $row[ $field ] ?? ( $from_storage ? '' : $default );
			if ( ! is_string( $value ) ) {
				return null;
			}
			$text[ $field ] = $value;
		}
		$flags = array();
		foreach ( array( 'is_encrypted', 'is_primary' ) as $field ) {
			if ( $from_storage && ! array_key_exists( $field, $row ) ) {
				return null;
			}
			$value = $from_storage ? $row[ $field ] : ( $row[ $field ] ?? 0 );
			if ( ! in_array( $value, array( false, true, 0, 1, '0', '1' ), true ) ) {
				return null;
			}
			$flags[ $field ] = in_array( $value, array( true, 1, '1' ), true );
		}
		if ( $from_storage && ( ! array_key_exists( 'source_metadata', $row )
			|| ( null !== $row['source_metadata'] && ! is_string( $row['source_metadata'] ) ) ) ) {
			return null;
		}
		$metadata = $row['source_metadata'] ?? null;
		if ( is_string( $metadata ) ) {
			$metadata = json_decode( $metadata, true );
		}
		$superseded = is_array( $metadata ) && isset( $metadata['pdf_replacement'] ) && is_array( $metadata['pdf_replacement'] )
			? max( 0, (int) ( $metadata['pdf_replacement']['replaced_by'] ?? 0 ) ) : 0;
		return array(
			'id'                => $id,
			'version_role'      => $text['version_role'],
			'readiness_status'  => $text['readiness_status'],
			'source_type'       => (string) $row['source_type'],
			'source_value'      => (string) $row['source_value'],
			'original_filename' => $text['original_filename'],
			'is_encrypted'      => $flags['is_encrypted'],
			'language_code'     => $text['language_code'],
			'is_primary'        => $flags['is_primary'],
			'timeline_group'    => '' === $text['timeline_group'] ? 'original' : $text['timeline_group'],
			'superseded'        => $superseded,
		);
	}

	/**
	 * Accept only a positive integer or a digits-only string within integer range.
	 *
	 * @param mixed $value Candidate identity.
	 * @return int Positive identity, or zero.
	 */
	private static function positive_id( $value ): int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^\d+$/D', $value ) ) {
			return 0;
		}
		$digits  = ltrim( $value, '0' );
		$maximum = (string) PHP_INT_MAX;
		if ( '' === $digits || strlen( $digits ) > strlen( $maximum )
			|| ( strlen( $digits ) === strlen( $maximum ) && strcmp( $digits, $maximum ) > 0 ) ) {
			return 0;
		}
		return (int) $digits;
	}
}
