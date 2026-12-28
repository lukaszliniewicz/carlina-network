<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-draft-contract.php';
require_once __DIR__ . '/class-meeting-draft-store.php';
require_once __DIR__ . '/class-meeting-publication-plan.php';
require_once __DIR__ . '/class-meeting-creation-operation-store.php';

/**
 * The further meetings of a form that was published for several dates at once.
 *
 * Each is an ordinary meeting with its own draft and its own publication. They start in the transaction that
 * completes the first meeting, so they start once or not at all. Only the first meeting is announced.
 */
final class IARF_Meeting_Repeats {
    /** What a further meeting does not take over: the first one's announcement and its documents. */
    private const OF_THE_FIRST = [ 'announcement' => '', 'notification_subject' => '', 'publish_activity' => false, 'send_notifications' => false, 'send_email_notifications' => false, 'notify_all' => false, 'artifacts' => [] ];

    /** One entry for each further date: the draft's payload and its checked plan. Reads only. */
    public function plans( array $operation ): array {
        $payload = $operation['plan']['effective_payload'] ?? [];
        $dates   = 'date' === ( $payload['schedule_mode'] ?? '' ) ? $payload['repeat']['also_at'] ?? [] : [];
        $source  = array_merge( $operation['plan']['source_payload'] ?? $payload, self::OF_THE_FIRST, [ 'repeat' => null ] );
        $plans   = [];
        foreach ( $dates as $date ) {
            $draft = IARF_Meeting_Draft_Contract::normalize( array_merge( $source, [ 'start_at' => $date . ' UTC' ] ) );
            if ( is_wp_error( $draft ) ) continue;
            $report = ( new IARF_Meeting_Publication_Plan() )->preview( (int) $operation['group_id'], $draft );
            $plans[] = [ 'payload' => $draft, 'report' => array_merge( $report, [ 'source_payload' => $draft ] ) ];
        }
        return $plans;
    }

    /**
     * Writes the drafts and starts their publications, inside the caller's transaction. One that cannot be
     * published as it is stays a draft.
     *
     * @return array{started:int[],left:int}|WP_Error
     */
    public function start( array $operation, array $plans ): array|WP_Error {
        $group_id = (int) $operation['group_id'];
        $actor_id = (int) $operation['actor_id'];
        $drafts   = new IARF_Meeting_Draft_Store();
        $started  = [];
        foreach ( $plans as $plan ) {
            $draft = $drafts->create( $group_id, $actor_id, $plan['payload'] );
            if ( is_wp_error( $draft ) ) return $draft;
            if ( ! $plan['report']['ready'] ) continue;
            $further = ( new IARF_Meeting_Creation_Operation_Store() )->start( $plan['report'], [ 'group_id' => $group_id, 'draft_id' => (int) $draft['id'], 'revision' => (int) $draft['revision'], 'actor_id' => $actor_id ] );
            if ( is_wp_error( $further ) ) return $further;
            $claimed = $drafts->claim_publication( $group_id, (int) $draft['id'], (int) $draft['revision'], $actor_id, (int) $further['operation_id'] );
            if ( is_wp_error( $claimed ) ) return $claimed;
            $started[] = (int) $further['operation_id'];
        }
        return [ 'started' => $started, 'left' => count( $plans ) - count( $started ) ];
    }
}
