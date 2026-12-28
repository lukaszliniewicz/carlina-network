<?php
/**
 * The sign-up review service and the reviewer rules: approval and rejection, the accounts a reviewer may act on, the
 * reviewer list, the profile answers a reviewer may read and who gave an approval.
 *
 * Run with: php tests/sign_up_review_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/sign-up-review-wordpress.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-sign-up-reviewers.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-sign-up-review-service.php';

$GLOBALS['sur']['visibility_rows'] = [
    (object) ['id' => 101, 'type' => 'wp-textbox', 'meta_key' => '', 'meta_value' => ''],
    (object) ['id' => 102, 'type' => 'textbox', 'meta_key' => 'default_visibility', 'meta_value' => 'public'],
    (object) ['id' => 102, 'type' => 'textbox', 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'allowed'],
    (object) ['id' => 103, 'type' => 'textbox', 'meta_key' => 'default_visibility', 'meta_value' => 'public'],
    (object) ['id' => 103, 'type' => 'textbox', 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'allowed'],
    (object) ['id' => 104, 'type' => 'textbox', 'meta_key' => 'default_visibility', 'meta_value' => 'public'],
    (object) ['id' => 104, 'type' => 'textbox', 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'allowed'],
    (object) ['id' => 105, 'type' => 'textbox', 'meta_key' => 'default_visibility', 'meta_value' => 'public'],
    (object) ['id' => 105, 'type' => 'textbox', 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'allowed'],
    (object) ['id' => 107, 'type' => 'wp-biography', 'meta_key' => 'default_visibility', 'meta_value' => 'adminsonly'],
    (object) ['id' => 107, 'type' => 'wp-biography', 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'disabled'],
    (object) ['id' => 108, 'type' => 'textbox', 'meta_key' => 'default_visibility', 'meta_value' => 'public'],
    (object) ['id' => 108, 'type' => 'textbox', 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'allowed'],
];

$GLOBALS['sur_checks'] = 0;
$GLOBALS['sur_failures'] = 0;

/** Record one check and print the label of a failure. */
function sur_check(bool $condition, string $label): void
{
    $GLOBALS['sur_checks']++;
    if (!$condition) {
        $GLOBALS['sur_failures']++;
        fwrite(STDERR, "FAILED: {$label}\n");
    }
}

/** Whether a value is the sign-up-not-found error with its exact code, status and message. */
function sur_is_not_found($value): bool
{
    return $value instanceof WP_Error
        && 'sign_up_not_found' === $value->get_error_code()
        && 404 === ($value->get_error_data()['status'] ?? null)
        && 'This person is not waiting for a decision.' === $value->get_error_message();
}

/** Empty the security log before a scenario. */
function sur_clear_log(): void
{
    file_put_contents($GLOBALS['sur_log'], '');
}

/** The decoded security log entries written so far. */
function sur_audit_entries(): array
{
    $entries = [];
    foreach (file($GLOBALS['sur_log'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $marker = '[IARF security] ';
        $position = strpos($line, $marker);
        if (false === $position) {
            continue;
        }
        $decoded = json_decode(substr($line, $position + strlen($marker)), true);
        if (is_array($decoded)) {
            $entries[] = $decoded;
        }
    }
    return $entries;
}

/** The first security log entry with this event name, or null. */
function sur_audit_entry(string $event): ?array
{
    foreach (sur_audit_entries() as $entry) {
        if (($entry['event'] ?? null) === $event) {
            return $entry;
        }
    }
    return null;
}

/** The capability holders stored in the stand-in user table, sorted by ID. */
function sur_holders(string $capability): array
{
    $ids = [];
    foreach ($GLOBALS['sur']['caps'] as $id => $caps) {
        if (!empty($caps[$capability])) {
            $ids[] = (int) $id;
        }
    }
    sort($ids, SORT_NUMERIC);
    return $ids;
}

/** The field IDs present in the profile groups the reviewer is given. */
function sur_shown_field_ids(array $profile): array
{
    $ids = [];
    foreach ($profile['xprofile_groups'] as $group) {
        foreach ($group['fields'] as $field) {
            $ids[] = (int) $field['id'];
        }
    }
    return $ids;
}

/** Approve, repeat, reject, race and audit checks. */
function sur_test_decisions(): void
{
    sur_reset();
    sur_clear_log();
    sur_add_user(1, ['manage_options'], ['iarf_approval_status' => 'approved']);
    sur_add_pending(20, '2026-12-20 09:00:00', 'applicant20@example.test', 'Ada Applicant');
    $result = IARF_Sign_Up_Review_Service::approve(20, 1);
    sur_check(is_array($result) && true === ($result['success'] ?? null)
        && 'approved' === get_user_meta(20, 'iarf_approval_status', true)
        && 1 === (int) get_user_meta(20, 'iarf_approved_by', true),
        'an administrator approves a pending account and is recorded as the approver');
    sur_check([['to' => 'welcome:20', 'subject' => 'Welcome']] === $GLOBALS['sur']['mails'],
        'approval records the welcome mail');
    $approved_entry = sur_audit_entry('sign_up_approved');
    sur_check(is_array($approved_entry)
        && '1' === (string) ($approved_entry['context']['actor_id'] ?? '')
        && '20' === (string) ($approved_entry['context']['target_user_id'] ?? '')
        && 'administrator' === ($approved_entry['context']['source'] ?? ''),
        'the approval audit names the actor, target and administrator source');
    $log = (string) file_get_contents($GLOBALS['sur_log']);
    sur_check(!str_contains($log, 'Ada Applicant') && !str_contains($log, 'applicant20@example.test') && !str_contains($log, 'user20'),
        'the approval audit contains no applicant name, e-mail address or login');

    sur_add_user(2, ['manage_options'], ['iarf_approval_status' => 'approved']);
    $again = IARF_Sign_Up_Review_Service::approve(20, 2);
    sur_check(is_array($again) && true === ($again['success'] ?? null) && 1 === (int) get_user_meta(20, 'iarf_approved_by', true),
        'a repeated approval succeeds and leaves the first approver unchanged');
    sur_check(1 === count(array_filter(sur_audit_entries(), static fn(array $entry): bool => 'sign_up_approved' === ($entry['event'] ?? ''))),
        'sending the welcome mail again is not logged as another approval');

    sur_reset();
    sur_clear_log();
    sur_add_user(3, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    sur_add_pending(21);
    IARF_Sign_Up_Review_Service::approve(21, 3);
    $reviewer_entry = sur_audit_entry('sign_up_approved');
    sur_check(is_array($reviewer_entry) && 'reviewer' === ($reviewer_entry['context']['source'] ?? ''),
        'approval by a non-administrator is audited with the reviewer source');

    sur_reset();
    sur_clear_log();
    sur_add_user(1, ['manage_options'], ['iarf_approval_status' => 'approved']);
    sur_add_pending(30, '2026-12-20 09:00:00', 'reject30@example.test', 'Bob Rejected');
    $rejected = IARF_Sign_Up_Review_Service::reject(30, 1);
    sur_check(is_array($rejected) && true === ($rejected['success'] ?? null) && in_array(30, $GLOBALS['sur']['deleted'], true) && false === get_userdata(30),
        'rejecting a pending account deletes the account');
    $reject_entry = sur_audit_entry('sign_up_rejected');
    $reject_log = (string) file_get_contents($GLOBALS['sur_log']);
    sur_check(is_array($reject_entry)
        && '1' === (string) ($reject_entry['context']['actor_id'] ?? '')
        && '30' === (string) ($reject_entry['context']['target_user_id'] ?? '')
        && !str_contains($reject_log, 'Bob Rejected') && !str_contains($reject_log, 'reject30@example.test') && !str_contains($reject_log, 'user30'),
        'the rejection audit holds numbers and source only, with no applicant details');

    sur_reset();
    sur_add_user(31, [], ['iarf_approval_status' => 'approved']);
    $not_pending = IARF_Sign_Up_Review_Service::reject(31, 1);
    sur_check($not_pending instanceof WP_Error
        && 'approval_state_conflict' === $not_pending->get_error_code()
        && 409 === ($not_pending->get_error_data()['status'] ?? null)
        && 'Only pending accounts can be rejected.' === $not_pending->get_error_message(),
        'rejecting an account that is not pending answers a conflict');

    sur_reset();
    sur_add_user(1, ['manage_options'], ['iarf_approval_status' => 'approved']);
    sur_add_pending(40);
    $GLOBALS['sur']['race'][40] = static function (): void {
        $GLOBALS['sur']['meta'][40]['iarf_approval_status'] = 'approved';
    };
    $raced_approve = IARF_Sign_Up_Review_Service::approve(40, 1);
    sur_check($raced_approve instanceof WP_Error
        && 'approval_state_conflict' === $raced_approve->get_error_code()
        && 409 === ($raced_approve->get_error_data()['status'] ?? null)
        && 'approved' === $GLOBALS['sur']['meta'][40]['iarf_approval_status'],
        'approval losing a race answers a conflict and keeps the other decision');

    sur_reset();
    sur_add_user(1, ['manage_options'], ['iarf_approval_status' => 'approved']);
    sur_add_pending(41);
    $GLOBALS['sur']['race'][41] = static function (): void {
        $GLOBALS['sur']['meta'][41]['iarf_approval_status'] = 'rejected';
    };
    $raced_reject = IARF_Sign_Up_Review_Service::reject(41, 1);
    sur_check($raced_reject instanceof WP_Error
        && 'approval_state_conflict' === $raced_reject->get_error_code()
        && 409 === ($raced_reject->get_error_data()['status'] ?? null)
        && 'rejected' === $GLOBALS['sur']['meta'][41]['iarf_approval_status']
        && !in_array(41, $GLOBALS['sur']['deleted'], true),
        'rejection losing a race answers a conflict, keeps the other decision and deletes nothing');
}

/** awaiting(), is_waiting() and waiting_ids() checks. */
function sur_test_awaiting(): void
{
    sur_reset();
    sur_add_pending(23);
    $valid = IARF_Sign_Up_Review_Service::awaiting(23);
    sur_check($valid instanceof WP_User && 23 === $valid->ID && IARF_Sign_Up_Review_Service::is_waiting(23),
        'awaiting returns the valid pending account');

    sur_add_user(10, [], ['iarf_approval_status' => 'approved']);
    sur_add_user(11, [], ['iarf_approval_status' => 'suspended']);
    sur_add_user(12, [], ['iarf_approval_status' => 'rejected']);
    sur_add_user(13, ['manage_options'], ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    sur_add_user(14, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    sur_add_user(15, ['edit_posts'], ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    sur_add_user(16, ['list_users'], ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    sur_add_pending(17, '2026-12-20 09:00:00', null, null, ['iarf_registration_incomplete' => '1']);
    sur_add_pending(18);
    $GLOBALS['sur']['posts'][18]['post'] = 1;
    sur_add_pending(19);
    $GLOBALS['sur']['posts'][19]['page'] = 1;
    sur_add_user(20, [], ['iarf_approval_status' => 'Pending', 'iarf_registration_incomplete' => '0']);
    sur_add_user(21, [], ['iarf_registration_incomplete' => '0']);
    sur_add_pending(22);

    $cases = [
        'unknown id zero' => 0,
        'unknown id 999' => 999,
        'approved member' => 10,
        'suspended account' => 11,
        'rejected account' => 12,
        'administrator' => 13,
        'reviewer' => 14,
        'author' => 15,
        'account with list_users' => 16,
        'interrupted sign-up' => 17,
        'account with a published post' => 18,
        'account with a published page' => 19,
        'status with a capital P' => 20,
        'no stored status' => 21,
    ];
    foreach ($cases as $label => $id) {
        sur_check(sur_is_not_found(IARF_Sign_Up_Review_Service::awaiting($id)), "awaiting refuses {$label} as not found");
    }
    $GLOBALS['sur']['current'] = 22;
    sur_check(sur_is_not_found(IARF_Sign_Up_Review_Service::awaiting(22)), 'awaiting refuses the current user\'s own pending account');
    $GLOBALS['sur']['current'] = 0;

    sur_reset();
    sur_add_pending(50, '2026-12-10 09:00:00');
    sur_add_pending(51, '2026-12-08 09:00:00');
    sur_add_pending(52, '2026-12-15 09:00:00');
    sur_add_user(60, ['manage_options'], ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    sur_add_user(61, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    sur_add_user(62, ['edit_posts'], ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    sur_add_user(63, ['list_users'], ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    sur_add_pending(64, '2026-12-01 09:00:00', null, null, ['iarf_registration_incomplete' => '1']);
    sur_add_pending(65, '2026-12-01 09:00:00');
    $GLOBALS['sur']['posts'][65]['post'] = 1;
    sur_add_pending(66, '2026-12-01 09:00:00');
    $GLOBALS['sur']['posts'][66]['page'] = 1;
    sur_add_pending(67, '2026-12-01 09:00:00');
    $GLOBALS['sur']['current'] = 67;
    sur_add_user(68, [], ['iarf_approval_status' => 'approved']);
    sur_add_user(69, [], ['iarf_approval_status' => 'suspended']);
    sur_add_user(70, [], ['iarf_approval_status' => 'rejected']);
    sur_add_user(71, [], ['iarf_approval_status' => 'Pending', 'iarf_registration_incomplete' => '0']);
    sur_add_user(72, [], ['iarf_registration_incomplete' => '0']);
    sur_check([51, 50, 52] === IARF_Sign_Up_Review_Service::waiting_ids(),
        'waiting_ids lists only valid waiting accounts, the longest wait first');
    $GLOBALS['sur']['current'] = 0;
}

/** Reviewer rights, saving the list, all(), listed() and approved_by() checks. */
function sur_test_reviewers(): void
{
    sur_reset();
    sur_add_user(1, ['manage_options'], ['iarf_approval_status' => 'approved']);
    sur_add_user(2, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    sur_add_user(3, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'pending']);
    sur_add_user(4, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'suspended']);
    sur_add_user(5, [], ['iarf_approval_status' => 'approved']);
    sur_check(IARF_Sign_Up_Reviewers::may_review(1), 'an approved administrator may review');
    sur_check(IARF_Sign_Up_Reviewers::may_review(2), 'an approved capability holder may review');
    sur_check(!IARF_Sign_Up_Reviewers::may_review(3), 'a pending capability holder may not review');
    sur_check(!IARF_Sign_Up_Reviewers::may_review(4), 'a suspended capability holder may not review');
    sur_check(!IARF_Sign_Up_Reviewers::may_review(5), 'an approved member without the capability may not review');
    sur_check(!IARF_Sign_Up_Reviewers::may_review(0), 'id zero may not review');
    (new WP_User(2))->remove_cap(IARF_Sign_Up_Reviewers::CAPABILITY);
    sur_check(!IARF_Sign_Up_Reviewers::may_review(2), 'a holder whose capability is removed may not review');

    sur_reset();
    sur_add_user(1, ['manage_options'], ['iarf_approval_status' => 'approved']);
    sur_add_user(2, [], ['iarf_approval_status' => 'approved']);
    sur_add_user(3, [], ['iarf_approval_status' => 'approved']);
    sur_add_user(5, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'suspended']);
    sur_add_user(6, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    sur_add_user(10, [], ['iarf_approval_status' => 'pending']);
    $saved = IARF_Sign_Up_Reviewers::save([2, 3, 2]);
    sur_check(is_array($saved) && [2, 3] === sur_holders(IARF_Sign_Up_Reviewers::CAPABILITY),
        'save adds and removes holders so exactly the listed accounts hold the capability, and a repeated number counts once');
    sur_check(empty($GLOBALS['sur']['caps'][5][IARF_Sign_Up_Reviewers::CAPABILITY])
        && empty($GLOBALS['sur']['caps'][6][IARF_Sign_Up_Reviewers::CAPABILITY]),
        'a removed holder and a suspended holder not in the list lose the capability');
    $refusals = [
        'an unknown id' => [2, 999],
        'an unapproved account' => [2, 10],
        'an administrator' => [2, 1],
        'more than 20 numbers' => range(100, 120),
        'zero' => [2, 0],
        'a negative number' => [2, -1],
        'a non-integer' => [2, '3'],
    ];
    foreach ($refusals as $label => $list) {
        $before = sur_holders(IARF_Sign_Up_Reviewers::CAPABILITY);
        $refused = IARF_Sign_Up_Reviewers::save($list);
        $after = sur_holders(IARF_Sign_Up_Reviewers::CAPABILITY);
        sur_check($refused instanceof WP_Error && 400 === ($refused->get_error_data()['status'] ?? null) && $before === $after,
            "save refuses {$label} with status 400 and changes no holder");
    }

    sur_reset();
    sur_add_user(1, ['manage_options'], ['iarf_approval_status' => 'approved']);
    sur_add_user(2, ['iarf_review_sign_ups', 'manage_options'], ['iarf_approval_status' => 'approved']);
    sur_add_user(3, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    $kept = IARF_Sign_Up_Reviewers::save([2]);
    sur_check(is_array($kept) && [2] === array_column($kept, 'id') && [2] === sur_holders(IARF_Sign_Up_Reviewers::CAPABILITY),
        'a reviewer who has become an administrator does not stand in the way of taking another one off');
    sur_check([] === IARF_Sign_Up_Reviewers::save([]) && IARF_Sign_Up_Reviewers::save([2]) instanceof WP_Error,
        'and once off the list, cannot be named again');

    sur_reset();
    sur_add_user(2, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    sur_add_user(3, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    sur_add_user(4, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'suspended']);
    sur_check([2, 3] === IARF_Sign_Up_Reviewers::all(), 'all lists approved reviewers and excludes a suspended holder');

    $GLOBALS['sur']['users'][2]['display_name'] = 'Reviewer Two';
    $GLOBALS['sur']['users'][3]['display_name'] = 'Reviewer Three';
    $rows = IARF_Sign_Up_Reviewers::listed();
    $keys_ok = 2 === count($rows);
    foreach ($rows as $row) {
        $keys_ok = $keys_ok && array_keys($row) === ['id', 'name', 'avatar'] && is_string($row['avatar']) && '' !== $row['avatar'];
    }
    sur_check($keys_ok, 'listed gives every row exactly id, name and avatar');

    sur_reset();
    sur_add_user(3, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    $GLOBALS['sur']['users'][3]['display_name'] = 'Reviewer Three';
    sur_add_pending(70);
    sur_check(null === IARF_Sign_Up_Review_Service::approved_by(70), 'approved_by is null before any approval');
    IARF_Sign_Up_Review_Service::approve(70, 3);
    $approver = IARF_Sign_Up_Review_Service::approved_by(70);
    sur_check(is_array($approver) && 3 === $approver['id'] && 'Reviewer Three' === $approver['name'],
        'approved_by names the reviewer who approved');
    wp_delete_user(3);
    sur_check(null === IARF_Sign_Up_Review_Service::approved_by(70), 'approved_by is null once the approver is deleted');
}

/** Profile projection and visibility checks. */
function sur_test_profile(): void
{
    $GLOBALS['sur']['xprofile_fields'] = [];
    sur_reset();
    sur_xprofile_group(1, 'About', [
        ['id' => 101, 'name' => 'Public Always', 'type' => 'textbox'],
        ['id' => 102, 'name' => 'Public Choice', 'type' => 'textbox'],
        ['id' => 103, 'name' => 'Loggedin Choice', 'type' => 'textbox'],
        ['id' => 104, 'name' => 'Friends Choice', 'type' => 'textbox'],
        ['id' => 105, 'name' => 'Admin Choice', 'type' => 'textbox'],
        ['id' => 106, 'name' => 'Unknown Choice', 'type' => 'textbox'],
        ['id' => 107, 'name' => 'Biography', 'type' => 'wp-biography'],
        ['id' => 108, 'name' => 'Empty Choice', 'type' => 'textbox'],
        ['id' => 109, 'name' => 'Of another member type', 'type' => 'textbox', 'member_type' => 'organisation'],
    ]);
    sur_add_user(3, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    $GLOBALS['sur']['current'] = 3;
    $levels = [102 => 'public', 103 => 'loggedin', 104 => 'friends', 105 => 'adminsonly'];
    sur_add_pending(80, '2026-12-20 09:00:00', null, null, ['bp_xprofile_visibility_levels' => $levels]);
    $GLOBALS['sur']['xprofile_values'][80] = [
        101 => 'Always public answer',
        102 => 'Public choice answer',
        103 => 'Loggedin choice answer',
        104 => 'SECRET_FRIENDS_VALUE',
        105 => 'SECRET_ADMIN_ONLY_VALUE',
        106 => 'SECRET_UNKNOWN_VALUE',
        107 => 'SECRET_BIOGRAPHY_VALUE',
        108 => '',
        109 => 'Left from an earlier member type',
    ];
    $profile = IARF_Sign_Up_Review_Service::profile(80);
    $encoded = json_encode($profile);
    $shown = sur_shown_field_ids($profile);
    sur_check(in_array(101, $shown, true) && in_array(102, $shown, true)
        && str_contains((string) $encoded, 'Always public answer') && str_contains((string) $encoded, 'Public choice answer'),
        'profile shows public fields with their values');
    sur_check(in_array(103, $shown, true) && str_contains((string) $encoded, 'Loggedin choice answer'),
        'profile shows a loggedin field with its value');
    sur_check(!in_array(104, $shown, true) && !in_array(105, $shown, true) && !in_array(107, $shown, true)
        && in_array('Friends Choice', $profile['kept_private'], true)
        && in_array('Admin Choice', $profile['kept_private'], true)
        && in_array('Biography', $profile['kept_private'], true),
        'profile keeps out friends and adminsonly fields and names every kept-out filled-in field in kept_private');
    sur_check(!in_array(106, $shown, true) && in_array('Unknown Choice', $profile['kept_private'], true),
        'profile keeps out and names a filled-in field whose level cannot be told');
    sur_check(!in_array(108, $shown, true) && !in_array('Empty Choice', $profile['kept_private'], true)
        && !str_contains((string) $encoded, 'Empty Choice'),
        'an empty answer is neither shown nor named');
    sur_check(!str_contains((string) $encoded, 'another member type') && !str_contains((string) $encoded, 'earlier member type'),
        'a field that does not apply to this person is neither shown nor named');
    $secret_absent = true;
    foreach (['SECRET_FRIENDS_VALUE', 'SECRET_ADMIN_ONLY_VALUE', 'SECRET_UNKNOWN_VALUE', 'SECRET_BIOGRAPHY_VALUE'] as $secret) {
        $secret_absent = $secret_absent && !str_contains((string) $encoded, $secret);
    }
    sur_check($secret_absent, 'the values of kept-out fields appear nowhere in the encoded profile');
    sur_check('public' === ($profile['xprofile_groups'][0]['fields'][0]['projected_for'] ?? null),
        'the shown fields are projected as for any member, which translates them and drops retired ones');
    $GLOBALS['sur']['hidden_by_plugin'] = [102];
    $narrower = IARF_Sign_Up_Review_Service::profile(80);
    sur_check(!in_array(102, sur_shown_field_ids($narrower), true) && in_array('Public Choice', $narrower['kept_private'], true),
        'a field another plugin hides from the reviewer is kept out and named');
    unset($GLOBALS['sur']['hidden_by_plugin']);
    $GLOBALS['sur']['labels'] = ['Friends Choice' => 'Wybór dla znajomych'];
    sur_check(in_array('Wybór dla znajomych', IARF_Sign_Up_Review_Service::profile(80)['kept_private'], true),
        'the names of kept-out fields are in the reviewer\'s language');
    $GLOBALS['sur']['projection_fails'] = true;
    $failed = IARF_Sign_Up_Review_Service::profile(80);
    sur_check($failed instanceof WP_Error && 503 === ($failed->get_error_data()['status'] ?? 0), 'answers that cannot be read are a failure, not an empty profile');

    sur_reset();
    sur_xprofile_group(1, 'About', [
        ['id' => 101, 'name' => 'Public Always', 'type' => 'textbox'],
        ['id' => 102, 'name' => 'Public Choice', 'type' => 'textbox'],
    ]);
    sur_add_pending(81, '2026-12-20 09:00:00', null, null, ['bp_xprofile_visibility_levels' => 'not-an-array']);
    $GLOBALS['sur']['xprofile_values'][81] = [101 => 'First secret', 102 => 'Second secret'];
    $opaque = IARF_Sign_Up_Review_Service::profile(81);
    sur_check([] === $opaque['xprofile_groups']
        && ['Public Always', 'Public Choice'] === $opaque['kept_private']
        && !str_contains((string) json_encode($opaque), 'secret'),
        'profile keeps every filled field private when the member\'s levels meta cannot be read');
}

sur_test_decisions();
sur_test_awaiting();
sur_test_reviewers();
sur_test_profile();

@unlink($GLOBALS['sur_log']);
if ($GLOBALS['sur_failures'] > 0) {
    fwrite(STDERR, "FAIL Sign-up review service: {$GLOBALS['sur_checks']} checks, {$GLOBALS['sur_failures']} failed\n");
    exit(1);
}
echo "Sign-up review service checks passed ({$GLOBALS['sur_checks']} checks).\n";
