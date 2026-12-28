<?php
/**
 * Guard against silently dropping previously published translations.
 *
 * The current snapshot must still enforce its exact canonical source-hash
 * fences. This comparison does not carry forward or approve stale rows.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_LMS_Publication_Translation_Loss_Guard {
    /** Compare stable entity/language identities, not revision-local row IDs. */
    public static function detect( array $published, array $candidate ) {
        $selected = [];
        foreach ( (array) ( $candidate['localizations'] ?? [] ) as $row ) {
            if ( ! is_array( $row ) ) continue;
            $identity = self::identity( $row );
            if ( null !== $identity ) $selected[$identity] = true;
        }

        $at_risk = [];
        foreach ( (array) ( $published['localizations'] ?? [] ) as $row ) {
            if ( ! is_array( $row ) ) continue;
            $identity = self::identity( $row );
            if ( null === $identity || isset( $selected[$identity] ) || isset( $at_risk[$identity] ) ) continue;
            $at_risk[$identity] = [
                'id' => (int) ( $row['id'] ?? 0 ),
                'entity_type' => (string) $row['entity_type'],
                'entity_id' => (int) $row['entity_id'],
                'language' => str_replace( '_', '-', strtolower( (string) ( $row['language'] ?? $row['language_code'] ) ) ),
            ];
        }
        return array_values( $at_risk );
    }

    /**
     * Ready text translations a publication would drop.
     *
     * The page twin of `detect`: a ready translation present in the published
     * snapshot and absent from the candidate (deleted, set back to draft, or its
     * text deleted) is at risk. Rows are shaped like localizations so the
     * publication review needs no change: `entity_type` is `page`.
     */
    public static function detect_pages( array $published, array $candidate ) {
        $selected = [];
        foreach ( (array) ( $candidate['structure']['pages'] ?? [] ) as $entry ) {
            if ( ! is_array( $entry ) ) continue;
            foreach ( (array) ( $entry['translations'] ?? [] ) as $row ) {
                if ( ! is_array( $row ) ) continue;
                $identity = self::page_identity( (int) ( $entry['id'] ?? 0 ), $row );
                if ( null !== $identity ) $selected[$identity] = true;
            }
        }

        $at_risk = [];
        foreach ( (array) ( $published['structure']['pages'] ?? [] ) as $entry ) {
            if ( ! is_array( $entry ) ) continue;
            $page_id = (int) ( $entry['id'] ?? 0 );
            foreach ( (array) ( $entry['translations'] ?? [] ) as $row ) {
                if ( ! is_array( $row ) ) continue;
                $identity = self::page_identity( $page_id, $row );
                if ( null === $identity || isset( $selected[$identity] ) || isset( $at_risk[$identity] ) ) continue;
                $at_risk[$identity] = [
                    'id' => 0,
                    'entity_type' => 'page',
                    'entity_id' => $page_id,
                    'page_id' => $page_id,
                    'language' => str_replace( '_', '-', strtolower( (string) ( $row['language'] ?? '' ) ) ),
                    'title' => (string) ( $row['title'] ?? '' ),
                ];
            }
        }
        return array_values( $at_risk );
    }

    private static function page_identity( $page_id, array $row ) {
        $language = str_replace( '_', '-', strtolower( (string) ( $row['language'] ?? '' ) ) );
        if ( $page_id < 1 || '' === $language ) return null;
        return 'page:' . $page_id . ':' . $language;
    }

    /**
     * Ready heading translations a publication would drop.
     *
     * The section twin of `detect_pages`: a ready heading translation present in
     * the published snapshot and absent from the candidate (deleted, set back to
     * draft, or its section deleted) is at risk. Rows keep the localization
     * shape, so the publication review needs no change: `entity_type` is
     * `section` and identity is `section:<id>:<language>`.
     */
    public static function detect_sections( array $published, array $candidate ) {
        $selected = [];
        foreach ( (array) ( $candidate['structure']['sections'] ?? [] ) as $entry ) {
            if ( ! is_array( $entry ) ) continue;
            foreach ( (array) ( $entry['translations'] ?? [] ) as $row ) {
                if ( ! is_array( $row ) ) continue;
                $identity = self::section_identity( (int) ( $entry['id'] ?? 0 ), $row );
                if ( null !== $identity ) $selected[ $identity ] = true;
            }
        }

        $at_risk = [];
        foreach ( (array) ( $published['structure']['sections'] ?? [] ) as $entry ) {
            if ( ! is_array( $entry ) ) continue;
            $section_id = (int) ( $entry['id'] ?? 0 );
            foreach ( (array) ( $entry['translations'] ?? [] ) as $row ) {
                if ( ! is_array( $row ) ) continue;
                $identity = self::section_identity( $section_id, $row );
                if ( null === $identity || isset( $selected[ $identity ] ) || isset( $at_risk[ $identity ] ) ) continue;
                $at_risk[ $identity ] = [
                    'id' => 0,
                    'entity_type' => 'section',
                    'entity_id' => $section_id,
                    'section_id' => $section_id,
                    'language' => str_replace( '_', '-', strtolower( (string) ( $row['language'] ?? '' ) ) ),
                    'title' => (string) ( $row['title'] ?? '' ),
                ];
            }
        }
        return array_values( $at_risk );
    }

    private static function section_identity( $section_id, array $row ) {
        $language = str_replace( '_', '-', strtolower( (string) ( $row['language'] ?? '' ) ) );
        if ( $section_id < 1 || '' === $language ) return null;
        return 'section:' . $section_id . ':' . $language;
    }

    private static function identity( array $row ) {
        $entity_type = (string) ( $row['entity_type'] ?? '' );
        $entity_id = (int) ( $row['entity_id'] ?? 0 );
        $language = str_replace( '_', '-', strtolower( (string) ( $row['language'] ?? $row['language_code'] ?? '' ) ) );
        if ( ! in_array( $entity_type, [ 'course', 'syllabus', 'attachment' ], true ) || $entity_id < 1 || '' === $language ) return null;
        return $entity_type . ':' . $entity_id . ':' . $language;
    }

    /** Requires a reviewed preview token for an explicit loss acknowledgement. */
    public static function check( array $losses, $acknowledged, $review_token ) {
        if ( ! $losses ) return true;
        if ( true === $acknowledged && is_string( $review_token ) && preg_match( '/^[a-f0-9]{64}$/D', $review_token ) ) return true;
        return new WP_Error(
            'publication_translation_review_required',
            'This publication would remove previously published translations. Re-review the stale translations or explicitly acknowledge their removal in the publication review.',
            [
                'status' => 409,
                'published_localizations_at_risk' => $losses,
                'count' => count( $losses ),
            ]
        );
    }
}
