<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Bounded meeting preparation operations, dispatched through the native REST contract. */
final class IARF_MCP_Meeting_Draft_Tools {
    public static function supports( $name ) {
        return 'iarf_meeting_drafts' === (string) $name;
    }

    public static function tool_definitions() {
        require_once __DIR__ . '/api/class-meeting-drafts-controller.php';
        return [ [
            'name' => 'iarf_meeting_drafts',
            'title' => 'Prepare and publish meeting drafts',
            'description' => 'Read network://meetings/drafts-guidance first. Save incomplete private drafts without creating meetings or sending notifications. Group admins and moderators share group drafts. Use create_document only when explicitly requested to create and attach a Google Doc to a saved draft. Preview a saved revision, then publish with its preview_hash and a stable idempotency_key. Publication status and retry reuse the same operation. OAuth checks current group management rights and delegated scopes; native Application Password access remains administrator-only.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'action' => [ 'type' => 'string', 'enum' => [ 'list', 'get', 'create', 'update', 'preview', 'publish', 'publication', 'retry', 'create_document' ] ],
                    'group_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                    'draft_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                    'expected_revision' => [ 'type' => 'integer', 'minimum' => 1 ],
                    'title' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ],
                    'kind' => [ 'type' => 'string', 'enum' => [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ] ],
                    'payload' => [ 'type' => 'object', 'properties' => IARF_Meeting_Drafts_Controller::write_properties(), 'additionalProperties' => false, 'description' => 'Draft fields using the meeting create shape, plus schedule_mode undecided/date/poll and notification_audience group/selected. Omitted fields stay unchanged on update; supplied collections replace existing values. Unknown or server-owned fields are rejected.' ],
                    'preview_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ],
                    'idempotency_key' => [ 'type' => 'string', 'pattern' => '^[A-Za-z0-9_.:-]{16,128}$', 'minLength' => 16, 'maxLength' => 128 ],
                    'page' => [ 'type' => 'integer', 'minimum' => 1 ],
                    'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ],
                    'fields' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'maxItems' => 50 ],
                ],
                'required' => [ 'action', 'group_id' ], 'additionalProperties' => false,
            ],
            'annotations' => [ 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true ],
        ] ];
    }

    public static function resolve( $name, array $arguments ) {
        $action = $arguments['action'] ?? '';
        $actions = [ 'list', 'get', 'create', 'update', 'preview', 'publish', 'publication', 'retry', 'create_document' ];
        $group_id = filter_var( $arguments['group_id'] ?? 0, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
        if ( ! self::supports( $name ) || ! in_array( $action, $actions, true ) || ! $group_id ) return self::invalid();
        $path = '/iarf/v1/groups/' . $group_id . '/meeting-drafts';
        $query = [];
        $body = [];
        $method = 'GET';
        if ( ! in_array( $action, [ 'list', 'create' ], true ) ) {
            $draft_id = filter_var( $arguments['draft_id'] ?? 0, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
            if ( ! $draft_id ) return self::invalid();
            $path .= '/' . $draft_id;
        }
        if ( 'list' === $action ) $query = array_intersect_key( $arguments, array_flip( [ 'page', 'per_page' ] ) );
        if ( in_array( $action, [ 'create', 'update' ], true ) ) {
            if ( isset( $arguments['payload'] ) && ! is_array( $arguments['payload'] ) ) return self::invalid();
            $body = $arguments['payload'] ?? [];
            $method = 'update' === $action ? 'PATCH' : 'POST';
        }
        if ( in_array( $action, [ 'preview', 'publish', 'retry' ], true ) ) {
            $method = 'POST';
            $path .= [ 'preview' => '/publication-preview', 'publish' => '/publish', 'retry' => '/publication/retry' ][ $action ];
        }
        if ( 'publication' === $action ) $path .= '/publication';
        if ( 'create_document' === $action ) {
            $expected_revision = filter_var( $arguments['expected_revision'] ?? 0, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
            $title = $arguments['title'] ?? null;
            $kind = $arguments['kind'] ?? null;
            $idempotency_key = $arguments['idempotency_key'] ?? null;
            if ( ! $expected_revision || ! is_string( $title ) || '' === trim( $title ) || ! in_array( $kind, [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ], true ) || ! is_string( $idempotency_key ) || 1 !== preg_match( '/^[A-Za-z0-9_.:-]{16,128}$/D', $idempotency_key ) ) return self::invalid();
            $method = 'POST';
            $path .= '/documents';
            $body = [ 'expected_revision' => $expected_revision, 'title' => $title, 'kind' => $kind, 'idempotency_key' => $idempotency_key ];
        } else {
            foreach ( [ 'expected_revision', 'preview_hash', 'idempotency_key' ] as $field ) {
                if ( array_key_exists( $field, $arguments ) ) $body[ $field ] = $arguments[ $field ];
            }
            if ( in_array( $action, [ 'update', 'preview', 'publish' ], true ) && empty( $body['expected_revision'] ) ) return self::invalid();
            if ( 'publish' === $action && ( empty( $body['preview_hash'] ) || empty( $body['idempotency_key'] ) ) ) return self::invalid();
        }
        return [ 'method' => $method, 'preview' => 'preview' === $action, 'arguments' => [ 'path' => $path, 'query' => $query, 'body' => $body, 'fields' => $arguments['fields'] ?? [], 'max_items' => null ] ];
    }

    private static function invalid() {
        return new WP_Error( 'meeting_draft_invalid', __( 'Invalid meeting draft.', 'iarf-network' ), [ 'status' => 400 ] );
    }

    public static function guidance() {
        return "# Meeting drafts and recipients\n\n"
            . "Drafts are preparation records shared only with group admins/moderators and site administrators. They are separate from published meetings. OAuth uses those current group rights with explicit operation scopes; native Application Password access remains administrator-only.\n\n"
            . "Use network_meeting_drafts action=create with group_id and an optional payload. Empty title, schedule_mode=undecided, and incomplete poll options can be saved. Saving never creates a meeting, poll, Drive folder/document, Zoom/calendar event, activity or notification. Existing document links keep their current permissions.\n\n"
            . "Use list/get, then update with draft_id and expected_revision. Send only intended fields; supplied arrays replace complete collections. Resolve conflicts by reading again and merging intended changes. Never resend an old complete payload over a newer revision. Draft responses are private and must not be cached or copied into member-facing material.\n\n"
            . "Set notification_audience=group for the whole group plus participant_user_ids. Set notification_audience=selected to notify only participant_user_ids, which may contain group members and other Network members. Selected publication requires at least one participant. IDs are deduplicated. This controls automatic meeting notifications, including replies and digests; meeting visibility is unchanged. notify_all cannot widen a selected list. Personal calendar reminders remain an explicit user choice.\n\n"
            . "For an already published meeting, read its meeting detail and current participants first. Use network_write with method=PUT on /iarf/v1/groups/{group_id}/meetings/{meeting_id}/participants and body={user_ids:[...],notification_audience:group|selected}. Send the complete intended user_ids list; the list and audience change atomically. Group members and other Network members can be selected together. Omitting notification_audience preserves the existing mode.\n\n"
            . "Automatic reminders are optional and separate from publication notifications. For a draft, set payload.reminders={enabled:true,days_before:[3,1],audience:group,channels:[email,in_app,push]}. For a published meeting, use network_write with method=PATCH on /iarf/v1/groups/{group_id}/meetings/{meeting_id} and body={reminders:{enabled:true,days_before:[3,1],audience:group,channels:[email,in_app,push]}}, then use network_read GET on the same route to read the saved settings back. Select up to six integer lead times from 1 to 365 elapsed days. Selected reminders require participants. Recipient preferences and the meeting's selected-only policy remain an upper bound. Poll reminders wait for the final date; passed reminder times are skipped.\n\n"
            . "When the user explicitly asks to create a document before publication, save the draft first, then call network_meeting_drafts action=create_document with group_id,draft_id,expected_revision,title,kind,idempotency_key. The generic network_write POST /iarf/v1/groups/{group_id}/meeting-drafts/{draft_id}/documents call with body={expected_revision,title,kind,idempotency_key} remains valid. This explicit action creates a native Google Doc in the configured group folder and attaches the original to the draft. It inherits folder permissions, so folder readers may see it before publication. It does not publish the meeting or grant public access. Reuse the exact key and request after a lost reply; never switch keys to bypass ambiguity. Read the returned draft revision and document link. Removing the draft link keeps the Drive original.\n\n"
            . "Call preview for the saved expected_revision. Review ready, errors, warnings, effects and effective_payload with the user. Publication requires ready=true and that exact revision/preview_hash plus a stable idempotency_key. Publish creates the complete operational meeting and owns all requested side effects. Do not separately create its poll, Drive resources, Zoom meeting, calendar projection or initial invitations.\n\n"
            . "Poll publication starts scheduling; Zoom/calendar work requiring a final date occurs when that date is called. Read publication until state=completed. queued/running may return HTTP 202. Retry resumes the same operation after rechecking current manager permission. needs_attention can require resource reconciliation; never start a new draft to bypass ambiguous provider work. A positive meeting_id alone does not prove follow-ups completed. Completion confirms requested notifications were queued, not delivered.\n\n"
            . "For the same meeting on several dates, set schedule_mode=date, start_at for the first and payload.repeat={rhythm:weekly|fortnightly|four_weeks|monthly,also_at:[further start times in ascending order, up to eleven]}. also_at decides the dates; rhythm only tells the form how they were counted. Work out each start in the meeting's own timezone, so the local hour stays the same across clock changes. Publishing creates a separate, independent meeting for each date with the same people, reminders and settings. Only the first is announced; its post names the further dates and it alone carries the documents. repeats in the completed publication is the number of further meetings started; read the group's meetings to see them. repeat:null removes it. Never create the further meetings yourself as well.\n\n"
            . "To discard an idle saved draft, use explicit network_delete on /iarf/v1/groups/{group_id}/meeting-drafts/{draft_id} with expected_revision. Linked originals are preserved. Published drafts retain a mapping to the published meeting; deleting an operational meeting uses its existing meeting route. Direct POST /meetings still publishes immediately; silent publication is not a draft.\n";
    }
}
