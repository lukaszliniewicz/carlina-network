<?php
/**
 * The group settings tabs against their shared fixture: the meeting intro, the meeting storage
 * folder, the forum themes and the general settings. Each body goes through the arguments the
 * group controller registers for the settings route, in WordPress's own WP_REST_Request. The
 * handler then reads its JSON and writes the group, so the bodies stop at the argument gate.
 * Needs WordPress core (see tests/fixtures/form-payloads/support.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/form-payloads/support.php';

form_payloads_run(
	'groups-settings',
	dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-group-controller.php',
	IARF_Group_Controller::class,
	static fn( array $params ): array => $params
);
