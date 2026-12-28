import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

const api = read('src/api/common.ts');
const panel = read('src/features/directory/components/member-tabs/MemberEmailSubscriptions.tsx');
const adminEmail = read('src/features/directory/pages/AdminEmail.tsx');
const memberService = read(
    '../wp-content/plugins/iarf-network/inc/notifications/email/class-email-member-subscription-service.php',
);

test('member email subscription contract exposes all streams and legacy update mapping', () => {
    for (const stream of [
        'account',
        'security',
        'conversation',
        'activity',
        'reminder',
        'scheduling_poll',
        'library_share',
        'digest',
        'calendar_subscription',
        'newsletter',
        'operational_roster',
    ]) {
        assert.match(memberService, new RegExp(`'${stream}'`));
    }
    assert.match(api, /email_subscriptions\?:/);
    assert.match(api, /global_optional\?: boolean/);
    assert.match(api, /streams\?: Record<string, boolean>/);
    assert.match(memberService, /\['messages'\]\['email_frequency'\]/);
    assert.match(memberService, /network_digest_frequency/);
    assert.match(memberService, /digest_composite_projection/);
    assert.match(memberService, /stream:digest/);
    assert.match(memberService, /'delivery_allowed'/);
    assert.match(memberService, /'content_policy_enabled'/);
    assert.match(memberService, /scheduling_poll_organizer/);
    assert.match(memberService, /Scheduling poll summaries/);
    assert.match(memberService, /Calendar and course reminders/);
    assert.match(adminEmail, /scheduling_poll: __\('Scheduling poll'/);
    assert.match(adminEmail, /library_share: __\('Library sharing'/);
    assert.match(panel, /checked={globalEnabled && digest\.enabled}/);
    assert.match(panel, /checked={globalEnabled && calendar\.enabled}/);
    assert.match(panel, /section_cadence_or_eligibility/);
    assert.match(panel, /You follow %d Calendar categor/);
    assert.match(panel, /Choose what to follow in the Calendar/);
    assert.match(api, /delivery_allowed: boolean/);
    assert.match(api, /content_policy_enabled: boolean/);
    assert.match(api, /DirectMessageNotificationPreferences/);
    assert.doesNotMatch(api, /messages: NotificationChannelPreferences/);
});

test('admin email configuration keeps mandatory streams fixed while optional streams remain configurable', () => {
    assert.match(
        adminEmail,
        /mandatoryStreams = new Set\(\['account', 'security', 'operational_roster'\]\)/,
    );
    assert.match(adminEmail, /const mandatory = mandatoryStreams\.has\(stream\)/);
    assert.match(adminEmail, /Mandatory · always enabled/);
    assert.match(adminEmail, /mandatory \? \(\s*<span/);
    assert.match(adminEmail, /updateStreamEnabled\(\s*stream,\s*event\.target\.checked,?\s*\)/);
});

test('member email subscription UI is accessible and does not handle suppression PII', () => {
    assert.match(panel, /aria-labelledby="email-subscriptions-heading"/);
    assert.match(panel, /describedBy="email-subscriptions-global-description"/);
    assert.match(panel, /role="alert"/);
    assert.match(panel, /role="status"/);
    assert.match(panel, /checked={global.enabled}/);
    assert.match(
        panel,
        /streamDisabled = \(category: EmailSubscriptionCategory\) =>\s*!subscriptions\.suppression_available \|\|\s*!category\.configurable \|\|\s*!globalEnabled/,
    );
    // Server labels and reason codes are English identifiers; the panel shows its own strings.
    assert.doesNotMatch(
        panel,
        /\{category\.(label|description)\}|\{[a-z]+\.(reason|delivery_pause_reason)\}/,
    );
    assert.doesNotMatch(panel, /email_hash|provider_event_id|token/);
});
