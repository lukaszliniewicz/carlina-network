<?php
/**
 * The personal meeting create and the group meeting draft create against their shared fixtures.
 * Each body goes through the arguments its controller registers, in WordPress's own
 * WP_REST_Request. The handlers then write meetings and drafts, so the bodies stop at the
 * argument gate. Needs WordPress core (see tests/fixtures/form-payloads/support.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/form-payloads/support.php';

$inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api';
$identity = static fn( array $params ): array => $params;

form_payloads_run( 'meetings-personal', $inc . '/class-personal-meetings-controller.php', IARF_Personal_Meetings_Controller::class, $identity );
form_payloads_run( 'meetings-draft', $inc . '/class-meeting-drafts-controller.php', IARF_Meeting_Drafts_Controller::class, $identity );
