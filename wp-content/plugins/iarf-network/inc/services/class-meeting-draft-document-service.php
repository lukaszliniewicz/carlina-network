<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-draft-service.php';
if ( ! class_exists( 'IARF_GDrive_Service' ) ) require_once dirname( __DIR__ ) . '/gdrive-service.php';

/** Explicit document creation for a saved draft, with no meeting publication effects. */
final class IARF_Meeting_Draft_Document_Service {
    private $drafts;
    private $ledger;
    private $drive;

    public function __construct( $drafts = null, $ledger = null, $drive = null ) {
        $this->drafts = $drafts ?? new IARF_Meeting_Draft_Service();
        $this->ledger = $ledger ?? new IARF_Request_Idempotency_Store();
        $this->drive = $drive;
    }

    public function create( $group_id, $draft_id, array $params ) {
        // Authorization and exact group scope precede ledger or provider access, including replay.
        $draft = $this->drafts->get( $group_id, $draft_id );
        if ( is_wp_error( $draft ) ) return $draft;
        $revision = IARF_Meeting_Draft_Service::revision( $params['expected_revision'] ?? null );
        $title = $params['title'] ?? null;
        $kind = $params['kind'] ?? null;
        $raw_key = $params['idempotency_key'] ?? null;
        if ( null === $revision || ! is_string( $title ) || ! is_string( $raw_key ) || ! in_array( $kind, [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ], true ) ) return $this->invalid();
        $title = trim( sanitize_text_field( $title ) );
        $length = function_exists( 'mb_strlen' ) ? mb_strlen( $title, 'UTF-8' ) : preg_match_all( '/./us', $title );
        if ( '' === $title || false === $length || $length > 200 ) return $this->invalid();
        $key = IARF_Request_Idempotency_Store::validate_key( $raw_key );
        if ( is_wp_error( $key ) ) return $key;
        if ( '' === $key ) return $this->invalid();

        $operation = 'POST:/iarf/v1/groups/' . (int) $group_id . '/meeting-drafts/' . (int) $draft_id . '/documents';
        $input = [ 'expected_revision' => $revision, 'title' => $title, 'kind' => $kind ];
        $claim = $this->ledger->claim( get_current_user_id(), $operation, $key, $input );
        if ( is_wp_error( $claim ) && 'idempotency_recovery_required' === $claim->get_error_code() ) {
            // Only an explicitly ambiguous expired provider call can enter this path.
            // Ordinary crashes remain fail-closed in recover_ambiguous().
            $claim = $this->ledger->recover_ambiguous( get_current_user_id(), $operation, $key, $input );
        }
        if ( is_wp_error( $claim ) ) return $claim;

        if ( ! $claim->is_fresh() ) {
            $replay = $this->ledger->replay( $claim );
            $document = $replay['document'] ?? null;
            if ( ! $this->valid_document( $document ) ) return $this->attention( $draft_id );
            if ( ! $claim->is_checkpoint() ) return $this->response( $group_id, $draft_id, $document );
            return $this->attach_and_complete( $group_id, $draft_id, $document, $claim );
        }

        // Provider identity must survive the generic request ledger's expiry.
        // A lost acknowledgement must never turn into another files.create later.
        if ( true !== $this->ledger->retain_provider_effect( $claim ) ) {
            if ( $claim->is_recovery() ) $this->ledger->mark_ambiguous( $claim );
            else $this->ledger->release_without_effects( $claim );
            return $this->attention( $draft_id );
        }

        $drive = $this->drive ?? ( $this->drive = new IARF_GDrive_Service() );
        $parent = $this->parent( $drive, $group_id, $draft );
        if ( is_wp_error( $parent ) ) {
            if ( $claim->is_recovery() ) {
                $this->ledger->mark_ambiguous( $claim );
                return $this->attention( $draft_id );
            }
            $this->ledger->release_without_effects( $claim );
            return $parent;
        }

        if ( $claim->is_recovery() ) {
            // Never issue a second create, even if search returns no result.
            $file = $drive->find_draft_document( $parent, $claim->effect_key( 'document' ) );
            if ( is_wp_error( $file ) || null === $file ) {
                $this->ledger->mark_ambiguous( $claim );
                return $this->attention( $draft_id );
            }
        } else {
            // Re-read just before the first provider write, after folder authorization.
            $latest = $this->drafts->get( $group_id, $draft_id );
            if ( is_wp_error( $latest ) || 'draft' !== $latest['state'] || $revision !== (int) $latest['revision'] ) {
                $this->ledger->release_without_effects( $claim );
                return is_wp_error( $latest ) ? $latest : $this->conflict( 'draft' !== $latest['state'] );
            }
            $file = $drive->create_draft_document( $title, $parent, $claim->effect_key( 'document' ) );
            if ( is_wp_error( $file ) ) {
                if ( 'gdrive_config' === $file->get_error_code() ) {
                    $this->ledger->release_without_effects( $claim );
                    return $file;
                }
                $this->ledger->mark_ambiguous( $claim );
                return $this->attention( $draft_id );
            }
        }

        $document = $this->document( $file, $title, $kind );
        if ( ! $this->valid_document( $document ) ) {
            $this->ledger->mark_ambiguous( $claim );
            return $this->attention( $draft_id );
        }
        // A known provider file must be durable before touching draft artifacts.
        if ( true !== $this->ledger->checkpoint( $claim, [ 'document' => $document ] ) ) return $this->attention( $draft_id, $document );
        return $this->attach_and_complete( $group_id, $draft_id, $document, $claim );
    }

    private function parent( $drive, $group_id, array $draft ) {
        if ( ! $drive->is_active() ) return new WP_Error( 'gdrive_config', __( 'Google Drive is unavailable.', 'iarf-network' ), [ 'status' => 503 ] );
        $folders = $drive->get_group_folders( (int) $group_id );
        $roots = [];
        foreach ( (array) $folders as $folder ) {
            if ( is_array( $folder ) && is_string( $folder['id'] ?? null ) && '' !== $folder['id'] ) $roots[] = $folder['id'];
        }
        $parent = $draft['payload']['gdrive_parent_id'] ?? '';
        if ( empty( $parent ) ) $parent = groups_get_groupmeta( (int) $group_id, 'iarf_meetings_gdrive_parent_id', true );
        if ( empty( $parent ) ) $parent = $roots[0] ?? '';
        if ( ! is_string( $parent ) || '' === $parent || empty( $roots ) ) return new WP_Error( 'meeting_draft_document_parent', __( 'Choose a configured group folder for this document.', 'iarf-network' ), [ 'status' => 400 ] );
        $within = $drive->object_is_within_roots( $parent, $roots, true );
        if ( is_wp_error( $within ) ) return $within;
        if ( true !== $within ) return new WP_Error( 'meeting_draft_document_forbidden', __( 'The document folder is outside this group.', 'iarf-network' ), [ 'status' => 403 ] );
        $metadata = $drive->get_file_metadata( $parent );
        if ( is_wp_error( $metadata ) ) return $metadata;
        if ( 'application/vnd.google-apps.folder' !== ( $metadata->mimeType ?? '' ) ) return new WP_Error( 'meeting_draft_document_parent', __( 'Choose a configured group folder for this document.', 'iarf-network' ), [ 'status' => 400 ] );
        return $parent;
    }

    private function attach_and_complete( $group_id, $draft_id, array $document, $claim ) {
        $attached = false;
        for ( $attempt = 0; $attempt < 3; $attempt++ ) {
            $draft = $this->drafts->get( $group_id, $draft_id );
            if ( $this->authorization_error( $draft ) ) return $draft;
            if ( is_wp_error( $draft ) || 'draft' !== $draft['state'] ) return $this->attachment_error( $draft_id, $document, $draft );
            $artifacts = $draft['payload']['artifacts'] ?? [];
            foreach ( $artifacts as $artifact ) {
                if ( ( $artifact['gdrive_file_id'] ?? '' ) === $document['id'] ) { $attached = true; break; }
            }
            if ( $attached ) break;
            $artifacts[] = [
                'kind' => $document['kind'], 'title' => $document['name'], 'provider' => 'gdrive',
                'gdrive_file_id' => $document['id'], 'url' => $document['webViewLink'],
                'link_existing' => true,
                'shared_with_calendar' => iarf_meetings_type_shares_artifact( $group_id, $draft['payload']['type_id'] ?? 0, $document['kind'] ),
            ];
            // Patch only this artifact list; update merges all other current payload fields.
            $updated = $this->drafts->update( $group_id, $draft_id, [ 'expected_revision' => (int) $draft['revision'], 'artifacts' => $artifacts ] );
            if ( ! is_wp_error( $updated ) ) { $attached = true; break; }
            if ( $this->authorization_error( $updated ) ) return $updated;
            if ( 'meeting_draft_conflict' !== $updated->get_error_code() ) return $this->attachment_error( $draft_id, $document, $updated );
        }
        if ( ! $attached ) return $this->attachment_error( $draft_id, $document );
        $stable = [ 'document' => $document, 'attached' => true ];
        $completed = $claim->is_checkpoint()
            ? $this->ledger->complete_checkpoint( $claim, $stable )
            : $this->ledger->complete( $claim, $stable );
        if ( true !== $completed ) return $this->attention( $draft_id, $document );
        return $this->response( $group_id, $draft_id, $document );
    }

    private function response( $group_id, $draft_id, array $document ) {
        $draft = $this->drafts->get( $group_id, $draft_id );
        if ( $this->authorization_error( $draft ) ) return $draft;
        return is_wp_error( $draft ) ? $this->attachment_error( $draft_id, $document, $draft ) : [ 'document' => $document, 'draft' => $draft ];
    }

    private function authorization_error( $value ) {
        if ( ! is_wp_error( $value ) ) return false;
        $data = $value->get_error_data();
        return is_array( $data ) && in_array( $data['status'] ?? null, [ 401, 403 ], true );
    }

    private function document( $file, $title, $kind ) {
        $id = is_object( $file ) ? ( $file->id ?? '' ) : '';
        return [ 'id' => $id, 'name' => $file->name ?? $title, 'webViewLink' => $file->webViewLink ?? ( is_string( $id ) && '' !== $id ? 'https://docs.google.com/document/d/' . rawurlencode( $id ) . '/edit' : '' ), 'kind' => $kind ];
    }

    private function valid_document( $document ) {
        return is_array( $document ) && is_string( $document['id'] ?? null ) && '' !== $document['id'] && is_string( $document['name'] ?? null ) && '' !== $document['name'] && is_string( $document['webViewLink'] ?? null ) && '' !== esc_url_raw( $document['webViewLink'] ) && in_array( $document['kind'] ?? null, [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ], true );
    }

    private function invalid() { return new WP_Error( 'meeting_draft_document_invalid', __( 'A revision, document title, artifact kind, and idempotency key are required.', 'iarf-network' ), [ 'status' => 400 ] ); }
    private function conflict( $locked ) { return new WP_Error( $locked ? 'meeting_draft_locked' : 'meeting_draft_conflict', __( 'This draft changed. Reload it before creating a document.', 'iarf-network' ), [ 'status' => 409 ] ); }
    private function attention( $draft_id, $document = null ) {
        $data = [ 'status' => 503, 'draft_id' => (int) $draft_id, 'reconciliation_required' => true, 'retryable' => false ];
        if ( null !== $document ) $data['document'] = $document;
        return new WP_Error( 'meeting_draft_document_reconciliation', __( 'Document creation requires reconciliation before another attempt.', 'iarf-network' ), $data );
    }
    private function attachment_error( $draft_id, array $document, $cause = null ) {
        return new WP_Error( 'meeting_draft_document_attachment', __( 'The document exists, but its draft attachment could not be confirmed.', 'iarf-network' ), [ 'status' => 409, 'draft_id' => (int) $draft_id, 'document' => $document, 'cause' => is_wp_error( $cause ) ? $cause->get_error_code() : 'meeting_draft_locked_or_conflict', 'retryable' => true ] );
    }
}
