<?php
/**
 * The groups a new member joins at approval: the administrator's list, the claim that makes the join happen once in the life
 * of the account, the quiet join itself, the first steps and their 30 days, and the names the approval mail reads. The real
 * security-core.php approval chain runs over the stand-ins in tests/fixtures/first-steps-wordpress.php.
 *
 * Run with: php tests/new_member_groups_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/first-steps-wordpress.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-new-member-groups.php';

$GLOBALS['nmg_checks'] = 0;
$GLOBALS['nmg_failures'] = 0;
$GLOBALS['nmg_log'] = tempnam(sys_get_temp_dir(), 'nmg-log-');
ini_set('error_log', $GLOBALS['nmg_log']);
IARF_New_Member_Groups::register_hooks();

function nmg_check(bool $condition, string $label): void
{
    $GLOBALS['nmg_checks']++;
    if (!$condition) {
        $GLOBALS['nmg_failures']++;
        fwrite(STDERR, "FAILED: {$label}\n");
    }
}

function nmg_join_attempts(int $group_id, int $user_id): int
{
    return count(array_filter($GLOBALS['fs']['joins'], static fn(array $join): bool => $join === [$group_id, $user_id]));
}

function nmg_is_member(int $group_id, int $user_id): bool
{
    return groups_is_user_member($user_id, $group_id);
}

function nmg_log_lines(): string
{
    return (string) file_get_contents($GLOBALS['nmg_log']);
}

function nmg_clear_log(): void
{
    file_put_contents($GLOBALS['nmg_log'], '');
}

/** @param mixed $ids Anything, so a malformed option can be stored as it would be after a bad write. */
function nmg_set_list($ids): void
{
    update_option(IARF_New_Member_Groups::OPTION, $ids, false);
}

/** The sign-up as the registration writes it, in its order: registration_generic_policy_test.php holds it to that. */
function nmg_automatic_insert(int $user_id, string $status, string $incomplete_value): void
{
    add_user_meta($user_id, 'iarf_registration_incomplete', $incomplete_value);
    add_user_meta($user_id, 'iarf_registration_approval_mode', 'automatic');
    add_user_meta($user_id, 'iarf_approval_status', $status);
    add_user_meta($user_id, 'iarf_registration_attempt', 'attempt-hash');
    add_user_meta($user_id, 'iarf_registration_schema_revision', 'schema-rev');
}

function nmg_test_list_and_save(): void
{
    fs_reset();
    for ($id = 1; $id <= 25; $id++) {
        fs_group($id, 'Group ' . $id);
    }

    $saved = IARF_New_Member_Groups::save([19, 4, 19, 4]);
    nmg_check($saved === [19, 4], 'a list keeps the order given and counts a repeated number once');
    nmg_check(get_option(IARF_New_Member_Groups::OPTION) === [19, 4], 'the saved list is what the option holds');

    $unknown = IARF_New_Member_Groups::save([19, 999]);
    nmg_check(is_wp_error($unknown) && 400 === $unknown->get_error_data()['status'], 'an unknown group is refused with 400');
    nmg_check(get_option(IARF_New_Member_Groups::OPTION) === [19, 4], 'a refused list saves nothing');

    $too_many = IARF_New_Member_Groups::save(range(1, 21));
    nmg_check(is_wp_error($too_many) && 400 === $too_many->get_error_data()['status'], 'a list of more than 20 groups is refused');

    nmg_check(IARF_New_Member_Groups::save(range(1, 20)) === range(1, 20), 'a list of exactly 20 groups is saved');
    nmg_check(IARF_New_Member_Groups::save([]) === [], 'an empty list is saved as an empty list');

    nmg_set_list([19, 'x']);
    nmg_check(IARF_New_Member_Groups::chosen() === [], 'a malformed option gives an empty list');
    nmg_set_list('nineteen');
    nmg_check(IARF_New_Member_Groups::chosen() === [], 'an option that is not a list gives an empty list');
    nmg_set_list([19, 77]);
    nmg_check(IARF_New_Member_Groups::chosen() === [19], 'a group that does not exist is left out of the list');
    nmg_set_list([12, 3, 12]);
    nmg_check(IARF_New_Member_Groups::chosen() === [12, 3], 'the stored order is kept and a repeated number counts once');
}

function nmg_test_approval_by_hand(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fs_group(4, 'Private & <Hidden>', 'private');
    fs_user(12, ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    nmg_set_list([19, 4]);

    nmg_check(true === update_user_meta(12, 'iarf_approval_status', 'approved', 'pending'), 'the administrator approves the account');
    nmg_check(1 === nmg_join_attempts(19, 12) && 1 === nmg_join_attempts(4, 12), 'an approved account is joined to each chosen group once');
    nmg_check(nmg_is_member(19, 12) && nmg_is_member(4, 12), 'the member is in both groups');
    nmg_check(get_user_meta(12, IARF_New_Member_Groups::META, true) === ['groups' => [19, 4], 'done' => []], 'the claim records the joined groups and no steps');
    nmg_check(count(array_filter($GLOBALS['fs']['activity'], static fn(array $row): bool => 'joined_group' === $row['type'])) === 2, 'each join records one joined_group entry, as groups_join_group does');
    nmg_check(false === $GLOBALS['fs']['activity'][0]['hide_sitewide'] && true === $GLOBALS['fs']['activity'][1]['hide_sitewide'], 'a public group joins the site stream and a private one does not');
    nmg_check([] === $GLOBALS['fs']['mails'], 'joining sends no mail and no notification');
}

function nmg_test_automatic_approval_order(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fs_group(4, 'Second', 'public', 'second');
    fs_user(12, [], [], gmdate('Y-m-d H:i:s'));
    nmg_set_list([19, 4]);

    // A native automatic sign-up as the registration inserts it: approved while it is still being written.
    nmg_automatic_insert(12, 'approved', '1');
    nmg_check([] === array_values(array_filter($GLOBALS['fs']['joins'], static fn(array $join): bool => 12 === $join[1])),
        'an automatic approval joins nobody while the sign-up is incomplete');
    nmg_check(!IARF_New_Member_Groups::mark(12, 'email'), 'a step cannot be marked before the sign-up is complete, which would take the place of the claim');

    update_user_meta(12, 'iarf_registration_incomplete', '0');
    nmg_check(1 === nmg_join_attempts(19, 12) && 1 === nmg_join_attempts(4, 12), 'the sign-up completed: each chosen group is joined once');
}

function nmg_test_address_confirmed_later(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fs_user(12, ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '1']);
    nmg_set_list([19]);

    update_user_meta(12, 'iarf_approval_status', 'approved', 'pending');
    nmg_check(0 === nmg_join_attempts(19, 12), 'an account approved while its sign-up is incomplete waits for it');

    update_user_meta(12, 'iarf_registration_incomplete', '0', '1');
    nmg_check(1 === nmg_join_attempts(19, 12) && nmg_is_member(19, 12), 'the sign-up completed later: the group is joined once');
}

/** A completion flag that WordPress adds rather than updates, because the account never had one, also joins. */
function nmg_test_completion_as_new_flag(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fs_user(12, ['iarf_approval_status' => 'approved', 'iarf_approved_at' => gmdate('Y-m-d H:i:s')]);
    nmg_set_list([19]);

    update_user_meta(12, 'iarf_registration_incomplete', '0');
    nmg_check(1 === nmg_join_attempts(19, 12) && nmg_is_member(19, 12), 'a completion written as a new flag joins the groups too');
}

function nmg_test_account_made_in_admin(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fs_user(12, [], [], gmdate('Y-m-d H:i:s'));
    nmg_set_list([19]);

    // An account made in wp-admin has neither the approval record nor the sign-up flag.
    update_user_meta(12, 'iarf_approval_status', 'approved');
    nmg_check(1 === nmg_join_attempts(19, 12), 'an account made in wp-admin and approved by hand joins the chosen groups');
}

function nmg_test_never_again(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fs_group(4, 'Second', 'public', 'second');
    fs_user(12, ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    nmg_set_list([19, 4]);
    update_user_meta(12, 'iarf_approval_status', 'approved', 'pending');
    nmg_check(1 === nmg_join_attempts(19, 12), 'the first approval joins the groups');

    groups_leave_group_for_test(12, 19);
    update_user_meta(12, 'iarf_approval_status', 'suspended', 'approved');
    update_user_meta(12, 'iarf_approval_status', 'approved', 'suspended');
    nmg_check(1 === nmg_join_attempts(19, 12) && !nmg_is_member(19, 12), 'a member who left a group after approval is not put back after a suspension and a new approval');

    update_user_meta(12, 'iarf_registration_incomplete', '0');
    update_user_meta(12, 'iarf_registration_incomplete', '1');
    update_user_meta(12, 'iarf_registration_incomplete', '0');
    IARF_New_Member_Groups::welcome(12);
    nmg_check(1 === nmg_join_attempts(19, 12) && 1 === nmg_join_attempts(4, 12), 'a repeated completion or a retried welcome joins nobody again');
}

/** Removes a member from a group the way leaving does, without the hooks a leave would fire. */
function groups_leave_group_for_test(int $user_id, int $group_id): void
{
    unset($GLOBALS['fs']['members'][$group_id][$user_id]);
}

function nmg_test_empty_list_claims_nothing(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fs_user(12, ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    nmg_set_list([]);

    update_user_meta(12, 'iarf_approval_status', 'approved', 'pending');
    nmg_check([] === $GLOBALS['fs']['joins'], 'an empty list joins nobody');
    nmg_check('' === get_user_meta(12, IARF_New_Member_Groups::META, true), 'an empty list writes no claim');
}

function nmg_test_deleted_group(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fs_group(4, 'Second', 'public', 'second');
    nmg_set_list([19, 4]);

    groups_delete_group(4);
    nmg_check([19] === get_option(IARF_New_Member_Groups::OPTION), 'a deleted group leaves the list by itself');

    fs_user(12, ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    nmg_set_list([19, 4]);
    unset($GLOBALS['fs']['groups'][4]);
    update_user_meta(12, 'iarf_approval_status', 'approved', 'pending');
    nmg_check(1 === nmg_join_attempts(19, 12) && 0 === nmg_join_attempts(4, 12), 'a group that has gone is skipped at approval');
}

function nmg_test_failing_group(): void
{
    fs_reset();
    fs_group(19, 'Refusing', 'public', 'refusing');
    fs_group(4, 'Failing', 'public', 'failing');
    fs_group(5, 'Fine', 'public', 'fine');
    $GLOBALS['fs']['join_result'][19] = 'throw';
    $GLOBALS['fs']['join_result'][4] = 'false';
    fs_user(12, ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    nmg_set_list([19, 4, 5]);
    nmg_clear_log();

    $result = update_user_meta(12, 'iarf_approval_status', 'approved', 'pending');
    nmg_check(true === $result && 'approved' === get_user_meta(12, 'iarf_approval_status', true), 'a failing group does not stop the approval');
    nmg_check(nmg_is_member(5, 12) && !nmg_is_member(19, 12) && !nmg_is_member(4, 12), 'the other groups are still joined');
    nmg_check(str_contains(nmg_log_lines(), 'group 19') && str_contains(nmg_log_lines(), 'group 4'), 'each failed join leaves a line in the log');
    nmg_check(['groups' => [5], 'done' => []] === get_user_meta(12, IARF_New_Member_Groups::META, true), 'the claim keeps only the groups that were joined');
}

function nmg_test_window_edges(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fs_user(12, ['iarf_approval_status' => 'approved']);
    $at = static fn(int $seconds_ago): string => gmdate('Y-m-d H:i:s', time() - $seconds_ago);

    $GLOBALS['fs']['meta'][12]['iarf_approved_at'] = $at(0);
    nmg_check(IARF_New_Member_Groups::offered(12), 'the first steps show on the day of approval');

    $GLOBALS['fs']['meta'][12]['iarf_approved_at'] = $at(86400 * 30 - 5);
    nmg_check(IARF_New_Member_Groups::offered(12), 'the first steps show until just before 30 days');

    $GLOBALS['fs']['meta'][12]['iarf_approved_at'] = $at(86400 * 30);
    nmg_check(!IARF_New_Member_Groups::offered(12), 'the first steps stop at exactly 30 days');

    $GLOBALS['fs']['meta'][12]['iarf_approved_at'] = 'not a date';
    nmg_check(!IARF_New_Member_Groups::offered(12), 'an approval time that is not a date shows nothing');

    $GLOBALS['fs']['meta'][12]['iarf_approved_at'] = $at(60);
    $GLOBALS['fs']['meta'][12]['iarf_approval_status'] = 'suspended';
    nmg_check(!IARF_New_Member_Groups::offered(12), 'a suspended account sees nothing');

    $GLOBALS['fs']['meta'][12]['iarf_approval_status'] = 'approved';
    update_user_meta(12, IARF_New_Member_Groups::META, ['groups' => [], 'done' => ['all']]);
    nmg_check(!IARF_New_Member_Groups::offered(12), 'a member who hid the first steps does not see them again');
}

function nmg_test_mark_keeps_groups(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fs_user(12, ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    nmg_set_list([19]);
    update_user_meta(12, 'iarf_approval_status', 'approved', 'pending');

    nmg_check(IARF_New_Member_Groups::mark(12, 'email'), 'a step is marked done');
    nmg_check(['groups' => [19], 'done' => ['email']] === get_user_meta(12, IARF_New_Member_Groups::META, true), 'marking a step keeps the groups joined at approval');
    nmg_check(IARF_New_Member_Groups::mark(12, 'email'), 'marking the same step again is fine and changes nothing');
    nmg_check(IARF_New_Member_Groups::mark(12, 'all') && ['groups' => [19], 'done' => ['email', 'all']] === get_user_meta(12, IARF_New_Member_Groups::META, true), 'a second step is added to the first');
    nmg_check(!IARF_New_Member_Groups::mark(12, 'photo'), 'a step that is not one of the two is refused');
    nmg_check(!IARF_New_Member_Groups::mark(0, 'email'), 'no member, no step');
}

function nmg_test_steps_and_groups_done(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fs_group(4, 'Second', 'public', 'second');
    fs_group(7, 'Hidden one', 'hidden', 'hidden-one');
    fs_user(12, ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    $GLOBALS['fs']['current'] = 12;
    nmg_set_list([19]);
    update_user_meta(12, 'iarf_approval_status', 'approved', 'pending');

    $steps = IARF_New_Member_Groups::steps(12);
    nmg_check(false === $steps['groups']['done'] && false === $steps['email']['done'] && false === $steps['photo'], 'nothing is done at approval with only the joined group');
    nmg_check(true === $steps['show'], 'the first steps show while something is left');
    nmg_check([['id' => 19, 'name' => 'Test', 'link' => '/network/groups/test']] === $steps['groups']['joined'], 'the joined groups are named with a link');

    $GLOBALS['fs']['prefs'][12] = 'daily';
    $steps = IARF_New_Member_Groups::steps(12);
    nmg_check('daily' === $steps['email']['frequency'] && true === $steps['email']['done'], 'a frequency other than the default was chosen, so that step is done');
    unset($GLOBALS['fs']['prefs'][12]);

    $GLOBALS['fs']['members'][7][12] = true;
    $GLOBALS['fs']['grants'][7][12] = ['parent'];
    nmg_check(false === IARF_New_Member_Groups::steps(12)['groups']['done'], 'a group that came with the one above it is not a choice of the member');
    $GLOBALS['fs']['grants'][7][12] = ['parent', 'direct'];
    nmg_check(true === IARF_New_Member_Groups::steps(12)['groups']['done'], 'the same group joined by the member as well is');
    unset($GLOBALS['fs']['members'][7][12], $GLOBALS['fs']['grants'][7][12]);

    groups_join_group(4, 12);
    nmg_check(true === IARF_New_Member_Groups::steps(12)['groups']['done'], 'a group joined later counts as a group done');

    groups_join_group(7, 12);
    $GLOBALS['fs']['avatars'][12] = true;
    IARF_New_Member_Groups::mark(12, 'email');
    $all_done = IARF_New_Member_Groups::steps(12);
    nmg_check(false === $all_done['show'] && true === $all_done['photo'] && true === $all_done['email']['done'], 'the list goes away when all three are done');

    nmg_check(['groups' => [19], 'done' => ['email']] === get_user_meta(12, IARF_New_Member_Groups::META, true), 'the claim is not changed by the steps');
}

function nmg_test_left_groups(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fs_user(12, ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    $GLOBALS['fs']['current'] = 12;
    nmg_set_list([19]);
    update_user_meta(12, 'iarf_approval_status', 'approved', 'pending');

    groups_leave_group_for_test(12, 19);
    $steps = IARF_New_Member_Groups::steps(12);
    nmg_check([] === $steps['groups']['joined'] && false === $steps['groups']['done'], 'a group left after approval is not listed, and it is not a group done');
}

function nmg_test_names_are_plain(): void
{
    fs_reset();
    fs_group(30, 'Arts &amp; Crafts', 'public', 'arts-crafts');
    fs_user(12, ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    nmg_set_list([30]);
    update_user_meta(12, 'iarf_approval_status', 'approved', 'pending');

    $joined = IARF_New_Member_Groups::joined_at_approval(12);
    nmg_check('Arts & Crafts' === $joined[0]['name'] && '/network/groups/arts-crafts' === $joined[0]['link'], 'a name is plain text and the link is the group\'s path');
}

function nmg_test_admin_list_holds_every_group(): void
{
    fs_reset();
    for ($id = 1; $id <= 25; $id++) {
        fs_group($id, sprintf('Group %02d', $id), $id % 10 === 0 ? 'hidden' : ($id % 7 === 0 ? 'private' : 'public'));
    }
    nmg_set_list([3]);

    $state = IARF_New_Member_Groups::admin_state();
    nmg_check(25 === count($state['groups']), 'the administrator sees all 25 groups, past the default page');
    nmg_check(in_array('hidden', array_column($state['groups'], 'status'), true), 'the administrator sees hidden groups too');
    nmg_check([3] === $state['chosen'] && 'Group 01' === $state['groups'][0]['name'], 'the list comes with the chosen numbers and the groups by name');
}

function nmg_test_welcome_needs_groups_on(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fs_user(12, ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    nmg_set_list([19]);
    $GLOBALS['fs']['bp_groups'] = false;

    update_user_meta(12, 'iarf_approval_status', 'approved', 'pending');
    nmg_check([] === $GLOBALS['fs']['joins'] && '' === get_user_meta(12, IARF_New_Member_Groups::META, true), 'with groups switched off nothing is joined and nothing is claimed');
    $GLOBALS['fs']['bp_groups'] = true;
}

/** The group above is first on the list and brings the group below along, as the hierarchy does on a join. */
function nmg_test_group_below_one_on_the_list(): void
{
    fs_reset();
    fs_group(40, 'Above', 'public', 'above');
    fs_group(41, 'Below', 'public', 'below');
    fs_user(12, ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    nmg_set_list([40, 41]);
    add_action('groups_join_group', static function ($group_id, $user_id): void {
        if (40 !== (int) $group_id) return;
        $GLOBALS['fs']['members'][41][(int) $user_id] = true;
        $GLOBALS['fs']['grants'][41][(int) $user_id] = ['parent'];
    }, 10, 2);
    update_user_meta(12, 'iarf_approval_status', 'approved', 'pending');

    nmg_check([40, 41] === get_user_meta(12, IARF_New_Member_Groups::META, true)['groups'], 'both groups on the list are recorded, so the mail names both');
    nmg_check(IARF_Group_Hierarchy_Service::instance()->has_direct_grant(41, 12), 'the membership of the group below is the member\'s own');
}

/** Whoever was a member before is not new: a suspension that ends, or a status written for an account that never had one. */
function nmg_test_known_accounts_are_not_new(): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    nmg_set_list([19]);
    fs_user(12, ['iarf_approval_status' => 'suspended', 'iarf_registration_incomplete' => '0']);
    update_user_meta(12, 'iarf_approval_status', 'approved');
    nmg_check([] === $GLOBALS['fs']['joins'] && !IARF_New_Member_Groups::offered(12), 'an account approved again after a suspension joins nothing and gets no first steps');

    fs_user(13);
    nmg_check(iarf_user_is_approved(13), 'an account from before approvals were recorded counts as approved');
    update_user_meta(13, 'iarf_approval_status', 'approved');
    nmg_check([] === $GLOBALS['fs']['joins'] && !IARF_New_Member_Groups::offered(13), 'and is not new when a status is written for it');

    fs_user(14, [], [], gmdate('Y-m-d H:i:s'));
    update_user_meta(14, 'iarf_approval_status', 'approved');
    nmg_check([[19, 14]] === $GLOBALS['fs']['joins'] && IARF_New_Member_Groups::offered(14), 'an account made this minute and approved at once is new');
}

function nmg_test_steps_without_groups(): void
{
    fs_reset();
    fs_user(12, ['iarf_approval_status' => 'approved', 'iarf_approved_at' => gmdate('Y-m-d H:i:s')]);
    $GLOBALS['fs']['bp_groups'] = false;
    $steps = IARF_New_Member_Groups::steps(12);
    nmg_check(true === $steps['show'] && null === $steps['groups'], 'on a site without groups the first steps leave that step out');
    nmg_check(['chosen' => [], 'groups' => []] === IARF_New_Member_Groups::admin_state(), 'and the administrator\'s list is empty');
    $GLOBALS['fs']['avatars'][12] = true;
    IARF_New_Member_Groups::mark(12, 'email');
    nmg_check(false === IARF_New_Member_Groups::steps(12)['show'], 'the two other steps are enough to finish');
    $GLOBALS['fs']['bp_groups'] = true;
}

nmg_test_group_below_one_on_the_list();
nmg_test_known_accounts_are_not_new();
nmg_test_steps_without_groups();
nmg_test_list_and_save();
nmg_test_approval_by_hand();
nmg_test_automatic_approval_order();
nmg_test_address_confirmed_later();
nmg_test_completion_as_new_flag();
nmg_test_account_made_in_admin();
nmg_test_never_again();
nmg_test_empty_list_claims_nothing();
nmg_test_deleted_group();
nmg_test_failing_group();
nmg_test_window_edges();
nmg_test_mark_keeps_groups();
nmg_test_steps_and_groups_done();
nmg_test_left_groups();
nmg_test_names_are_plain();
nmg_test_admin_list_holds_every_group();
nmg_test_welcome_needs_groups_on();

@unlink($GLOBALS['nmg_log']);
if ($GLOBALS['nmg_failures'] > 0) {
    fwrite(STDERR, "FAIL New member groups: {$GLOBALS['nmg_checks']} checks, {$GLOBALS['nmg_failures']} failed\n");
    exit(1);
}
echo "PASS New member groups: {$GLOBALS['nmg_checks']} checks\n";
