<?php
/**
 * Closed delegation ceilings for normalized native Network MCP operations.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** Native controllers retain object, relationship and capability authority. */
final class IARF_MCP_Connect_Manifest {
    /** Reviewed selector/method pairs; a new selector needs an explicit entry. */
    private const SELECTORS = [
        'activity_translations' => [
            'GET' => [ 'settings', 'source', 'list' ],
            'POST' => [ 'settings', 'save_draft', 'transition' ],
        ],
        'translation_runs' => [ 'GET' => [ 'status', 'overview', 'list' ], 'POST' => [ 'start', 'claim', 'get_batch', 'renew', 'release', 'submit', 'cancel' ] ],
        'translation_review' => [
            'GET' => [ 'summary', 'items', 'item', 'history', 'version', 'suggestions' ],
            'POST' => [ 'save', 'publish', 'check', 'withdraw', 'discard', 'confirm', 'accept', 'return', 'restore', 'take_back', 'decide_suggestion' ],
        ],
        'lms_settings' => [
            'GET' => [ 'read', 'projection' ],
            'COMMAND' => [ 'configure', 'enable', 'disable' ],
        ],
        'lms_courses' => [
            'GET' => [ 'list', 'library_candidates', 'search_authors', 'get', 'management_summary', 'publication_schema', 'publication_status', 'publication_preview', 'publication_request_status', 'sync_metrics', 'preview_access_list' ],
            'POST' => [ 'create', 'ensure_author', 'import_from_library', 'publication_request', 'publication_withdraw', 'publication_cancel', 'delivery_preflight', 'retry_sync_job', 'preview_access_grant' ],
            'PATCH' => [ 'update' ],
            'DELETE' => [ 'delete', 'preview_access_revoke' ],
        ],
        'lms_syllabus' => [
            'GET' => [ 'get', 'schema', 'structure', 'structure_translations' ],
            'POST' => [ 'preview_replace', 'replace', 'create_item', 'preview_create_item', 'preview_reorder', 'reorder' ],
            'PATCH' => [ 'update_item', 'preview_item_patch', 'batch_update', 'preview_batch_patch' ],
            'PUT' => [ 'preview_structure', 'save_structure', 'save_structure_translations' ],
        ],
        'lms_pages' => [
            'GET' => [ 'list', 'get', 'schema', 'translations' ],
            'POST' => [ 'preview_save', 'create', 'reorder', 'set_translation_ready', 'start_figure_upload', 'complete_figure_upload' ],
            'PUT' => [ 'preview_save', 'save', 'save_translation' ],
            'DELETE' => [ 'delete' ],
        ],
        'lms_resources' => [
            'GET' => [ 'list', 'get', 'search_library', 'navigation', 'inspect_upload' ],
            'POST' => [ 'prepare_navigation', 'resolve_start', 'prepare_upload', 'complete_upload', 'cancel_upload', 'create' ],
            'PATCH' => [ 'update' ],
            'DELETE' => [ 'detach' ],
        ],
        'lms_covers' => [
            'GET' => [ 'get', 'schema' ],
            'PATCH' => [ 'update' ],
            'POST' => [ 'import_image', 'start_upload', 'complete_upload' ],
        ],
        'lms_translations' => [
            'GET' => [ 'language_registry', 'course_languages', 'assignees', 'workspace', 'localizations', 'subtitle_workspace' ],
            'PUT' => [ 'update_course_languages', 'save_subtitle_draft' ],
            'PATCH' => [ 'save_drafts', 'update_source', 'update_unit' ],
            'POST' => [ 'transition_batch', 'transition_unit', 'import_subtitle_text', 'apply_subtitle_draft' ],
        ],
        'lms_learning' => [
            'GET' => [ 'profile', 'summary', 'participants', 'participant', 'completion_rules', 'management_activity' ],
            'PUT' => [ 'update_profile', 'save_completion_rules' ],
            'PATCH' => [ 'participant_evidence' ],
            'POST' => [ 'preview_completion_rules' ],
        ],
        'lms_assessments' => [
            'GET' => [ 'list', 'get', 'list_placements' ],
            'POST' => [ 'create', 'preview', 'validate', 'create_placement' ],
            'PATCH' => [ 'update', 'update_placement' ],
            'DELETE' => [ 'delete', 'delete_placement' ],
        ],
        'lms_grading' => [
            'GET' => [ 'queue', 'attempt' ],
            'PATCH' => [ 'save_draft' ],
            'POST' => [ 'finalize', 'return', 'reopen' ],
        ],
        'lms_certificates' => [
            'GET' => [ 'verify', 'list_templates', 'list_awards' ],
            'POST' => [ 'create_template', 'issue', 'publish_template', 'revoke' ],
            'PATCH' => [ 'revise_template' ],
        ],
        'lms_staff' => [
            'GET' => [ 'list', 'candidates' ], 'POST' => [ 'assign' ],
            'PATCH' => [ 'update' ], 'DELETE' => [ 'remove' ],
        ],
        'lms_global_authors' => [
            'GET' => [ 'list', 'candidates' ], 'POST' => [ 'grant' ], 'DELETE' => [ 'revoke' ],
        ],
        'lms_enrollments' => [ 'GET' => [ 'list' ], 'POST' => [ 'add', 'update' ] ],
        'lms_media' => [
            'GET' => [ 'list_tracks', 'subtitle_workspace', 'pandrator_status' ],
            'POST' => [ 'create_track', 'import_course_image', 'link_youtube', 'adopt_drive', 'start_drive_upload', 'complete_drive_upload', 'start_youtube_upload', 'claim_youtube_upload', 'import_subtitle_text', 'apply_subtitle_draft', 'bind_pandrator', 'unbind_pandrator', 'fetch_pandrator_outputs', 'pandrator_retry' ],
            'PATCH' => [ 'update_track' ], 'DELETE' => [ 'delete_track' ], 'PUT' => [ 'save_subtitle_draft' ],
        ],
        'meeting_drafts' => [
            'GET' => [ 'list', 'get', 'publication' ],
            'POST' => [ 'create', 'preview', 'publish', 'retry', 'create_document' ],
            'PATCH' => [ 'update' ],
        ],
        'zoom_meetings' => [ 'POST' => [ 'create' ] ],
        'zoom_read' => [ 'GET' => [ 'list_meetings', 'list_recordings', 'get_meeting', 'list_instances', 'get_recordings' ] ],
    ];

    /** Full supported vocabulary; initial discovery uses only read. */
    public function scopes(): array {
        return [ 'network.admin', 'network.delete', 'network.publish', 'network.read', 'network.share', 'network.write' ];
    }

    public function initial_scopes(): array {
        return [ 'network.read' ];
    }

    /**
     * @return array<string,array{base_scopes:array,conditional_scopes:array,profiles:array,admin:bool,methods:array}>
     */
    public function operations(): array {
        $operations = [];
        foreach ( self::SELECTORS as $tool => $methods ) {
            foreach ( $methods as $method => $actions ) {
                foreach ( $actions as $action ) {
                    $base = [];
                    $admin = str_starts_with( $tool, 'zoom_' ) || $tool === 'lms_global_authors'
                        || ( $tool === 'lms_settings' && $action !== 'projection' )
                        || ( $tool === 'activity_translations' && $action === 'settings' );
                    if ( $admin ) $base[] = 'network.admin';
                    if (
                        ( $tool === 'lms_courses' && in_array( $action, [ 'publication_request', 'publication_withdraw', 'publication_cancel', 'retry_sync_job' ], true ) )
                        || ( $tool === 'meeting_drafts' && in_array( $action, [ 'publish', 'retry' ], true ) )
                        || ( $tool === 'lms_certificates' && in_array( $action, [ 'issue', 'publish_template', 'revoke' ], true ) )
                    ) $base[] = 'network.publish';
                    if ( $tool === 'lms_courses' && in_array( $action, [ 'preview_access_grant', 'preview_access_revoke' ], true ) ) $base[] = 'network.share';
                    if ( ( $tool === 'lms_staff' && in_array( $action, [ 'assign', 'update', 'remove' ], true ) )
                        || ( $tool === 'lms_enrollments' && in_array( $action, [ 'add', 'update' ], true ) )
                        || ( $tool === 'lms_global_authors' && in_array( $action, [ 'grant', 'revoke' ], true ) )
                    ) $base[] = 'network.share';
                    if ( $tool === 'translation_runs' && $action === 'submit' ) $base[] = 'network.publish';
                    if ( $tool === 'translation_review' && in_array( $action, [ 'publish', 'withdraw', 'accept' ], true ) ) $base[] = 'network.publish';
                    $name = 'network.' . $tool . '.' . $action;
                    $accepted_methods = array_values( array_unique( array_merge( $operations[ $name ]['methods'] ?? [], [ $method ] ) ) );
                    $operations[ $name ] = self::definition( $base, $accepted_methods, $admin );
                    if ( ( $tool === 'translation_runs' && $action === 'start' ) || ( $tool === 'activity_translations' && $action === 'transition' ) ) {
                        $operations[ $name ]['conditional_scopes'][] = 'network.publish';
                        sort( $operations[ $name ]['conditional_scopes'], SORT_STRING );
                    }
                }
            }
        }
        $operations['network.zoom_transcript'] = self::definition( [ 'network.admin' ], [ 'GET' ], true );
        foreach ( [ 'discover' => [ 'GET' ], 'read' => [ 'GET' ], 'preview' => [ 'POST' ], 'write' => [ 'POST', 'PUT', 'PATCH' ], 'delete' => [ 'DELETE' ], 'profile_command' => [ 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ], 'batch' => [ 'GET', 'POST', 'PUT', 'PATCH' ] ] as $tool => $methods ) {
            $base = [ 'network.admin' ];
            if ( in_array( $tool, [ 'write', 'delete' ], true ) ) $base = array_merge( $base, [ 'network.publish', 'network.share' ] );
            $operations[ 'network.' . $tool ] = self::definition( $base, $methods, true );
        }
        $operations['network.batch']['conditional_scopes'] = [ 'network.publish', 'network.share', 'network.write' ];
        $operations['network.lms_settings.command'] = self::definition( [ 'network.admin', 'network.write' ], [], true );
        ksort( $operations, SORT_STRING );
        return $operations;
    }

    /** Normalize public and retained legacy aliases after native resolution. */
    public function operation_name( string $tool, array $arguments ): string {
        if ( str_starts_with( $tool, 'network_' ) ) $tool = substr( $tool, 8 );
        elseif ( str_starts_with( $tool, 'iarf_' ) ) $tool = substr( $tool, 5 );
        else throw new InvalidArgumentException( 'Unknown operation.' );
        $name = 'network.' . $tool;
        if ( isset( self::SELECTORS[ $tool ] ) ) {
            if ( ! isset( $arguments['action'] ) || ! is_string( $arguments['action'] ) ) throw new InvalidArgumentException( 'Unknown operation.' );
            $name .= '.' . $arguments['action'];
        }
        if ( ! isset( $this->operations()[ $name ] ) || $name === 'network.lms_settings.command' ) throw new InvalidArgumentException( 'Unknown operation.' );
        return $name;
    }

    /**
     * Resolve only already-normalized native operations, never raw caller verbs.
     *
     * @return string[]
     */
    public function required_scopes( string $name, array $normalized ): array {
        $definition = $this->operations()[ $name ] ?? null;
        if ( $definition === null ) throw new InvalidArgumentException( 'Unknown operation.' );
        $required = $definition['base_scopes'];
        if ( $name === 'network.lms_settings.command' ) return $required;
        if ( $name === 'network.batch' ) {
            $batch = $normalized['operations'] ?? null;
            if ( ! is_array( $batch ) || ! array_is_list( $batch ) || $batch === [] || count( $batch ) > 20 ) throw new InvalidArgumentException( 'Invalid batch.' );
            foreach ( $batch as $operation ) {
                if ( ! is_array( $operation ) || ! isset( $operation['method'] ) || ! is_string( $operation['method'] ) || ! in_array( $operation['method'], $definition['methods'], true ) ) throw new InvalidArgumentException( 'Invalid batch.' );
                $required[] = self::method_scope( $operation['method'] );
                if ( $operation['method'] !== 'GET' ) $required = array_merge( $required, [ 'network.publish', 'network.share' ] );
            }
        } else {
            $method = $normalized['method'] ?? null;
            if ( isset( $normalized['admin_command'] ) ) {
                if ( $normalized['admin_command'] !== 'lms.settings.update' || $method !== null || ! in_array( 'COMMAND', $definition['methods'], true ) ) throw new InvalidArgumentException( 'Invalid command.' );
                $method = 'COMMAND';
            }
            if ( ! is_string( $method ) || ! in_array( $method, $definition['methods'], true ) ) throw new InvalidArgumentException( 'Invalid normalized method.' );
            $required[] = self::method_scope( $method );
        }
        if ( $name === 'network.translation_runs.start' && ( ( $normalized['translation_intent'] ?? 'draft' ) === 'activate_private' || ( $normalized['translation_ending'] ?? null ) === 'publish' ) ) $required[] = 'network.publish';
        if ( $name === 'network.activity_translations.transition' && in_array( $normalized['translation_status'] ?? '', [ 'activate', 'unpublish' ], true ) ) $required[] = 'network.publish';
        $required = array_values( array_unique( $required, SORT_STRING ) );
        sort( $required, SORT_STRING );
        return $required;
    }

    private static function definition( array $base, array $methods, bool $admin ): array {
        $base = array_values( array_unique( array_merge( $base, [ 'network.read' ] ), SORT_STRING ) );
        $conditional = array_values( array_unique( array_map( [ __CLASS__, 'method_scope' ], $methods ), SORT_STRING ) );
        sort( $base, SORT_STRING );
        sort( $conditional, SORT_STRING );
        return [ 'base_scopes' => $base, 'conditional_scopes' => array_values( array_diff( $conditional, $base ) ), 'profiles' => [ 'default' ], 'admin' => $admin, 'methods' => $methods ];
    }

    private static function method_scope( string $method ): string {
        return match ( $method ) {
            'GET', 'HEAD' => 'network.read',
            'POST', 'PUT', 'PATCH', 'COMMAND' => 'network.write',
            'DELETE' => 'network.delete',
            default => throw new InvalidArgumentException( 'Unknown normalized method.' ),
        };
    }
}
