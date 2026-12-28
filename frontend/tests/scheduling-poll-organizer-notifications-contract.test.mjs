import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

const commonApi = read('src/api/common.ts');
const settings = read('src/features/directory/components/member-tabs/NotificationTopics.tsx');

test('notification API models scheduling-poll organiser channels independently', () => {
    assert.match(commonApi, /interface SchedulingPollOrganizerNotificationPreferences/);
    assert.match(commonApi, /email_enabled: boolean/);
    assert.match(
        commonApi,
        /scheduling_poll_organizer: SchedulingPollOrganizerNotificationPreferences/,
    );
    assert.match(
        commonApi,
        /scheduling_poll_organizer\?: Partial<SchedulingPollOrganizerNotificationPreferences>/,
    );
});

test('notification settings expose organiser email, push, and in-app controls', () => {
    assert.match(settings, /Scheduling polls you organise/);
    assert.match(settings, /email_enabled/);
    assert.match(settings, /push_enabled/);
    assert.match(settings, /in_app_enabled/);
    assert.match(settings, /At most one email per poll each hour/);
    assert.match(
        settings.replace(/\s+/g, ' '),
        /These settings apply whatever you choose for your groups/,
    );
});

test('organiser notification defaults keep email and in-app on while push remains opt-in', () => {
    assert.match(
        settings,
        /POLL_DEFAULTS = \{ email_enabled: true, push_enabled: false, in_app_enabled: true \}/,
    );
});
