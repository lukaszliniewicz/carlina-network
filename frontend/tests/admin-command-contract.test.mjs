import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const client = await readFile(new URL('../src/api/client.ts', import.meta.url), 'utf8');
const adminApi = await readFile(new URL('../src/api/admin.ts', import.meta.url), 'utf8');
const adminStats = (file) =>
    readFile(new URL(`../src/features/directory/admin-stats/${file}`, import.meta.url), 'utf8');
const purge = await adminStats('PurgeAnalytics.tsx');
const notifications = await adminStats('NotificationDefaults.tsx');

test('every state-changing API request receives an idempotency key', () => {
    assert.match(client, /interceptors\.request\.use/);
    assert.match(client, /Idempotency-Key/);
    assert.match(client, /post|put|patch|delete/i);
    assert.match(client, /randomUUID/);
});

test('destructive admin API helpers use server preview confirmations', () => {
    assert.match(adminApi, /_command_mode:\s*['"]preview['"]/);
    assert.match(adminApi, /_confirmation_token/);
    assert.match(adminApi, /previewAdminCommand/);
    assert.match(adminApi, /executeConfirmedAdminCommand/);
});

test('analytics purge and bulk preference UX confirms the server preview', () => {
    for (const command of [purge, notifications]) {
        assert.match(command, /previewAdminCommand/);
        assert.match(command, /confirmation_token/);
        assert.match(command, /confirmDialog/);
    }
    assert.match(notifications, /affected_user_count/);
    assert.match(purge, /total_rows/);
});
