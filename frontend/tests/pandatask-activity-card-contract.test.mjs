import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (path) => readFileSync(new URL(`../${path}`, import.meta.url), 'utf8');

test('Pandatask board activity is one rich Network widget backed by permissioned board data', () => {
    const item = read('src/features/activity/components/ActivityItem.tsx');
    const factory = read('src/shared/components/ActivityCardFactory.tsx');
    const card = read('src/shared/components/TaskBoardActivityCard.tsx');

    assert.match(item, /'pandatask_board_activity'/);
    assert.match(
        factory,
        /case 'pandatask_board_activity':[\s\S]*<TaskBoardActivityCard groupId=\{groupId\} groupSlug=\{activity\.group_slug\}/,
    );
    assert.match(factory, /activity\.item_id \|\| activity\.primary_item_id/);
    assert.match(card, /pandatask\/v1\/boards\/\$\{boardName\}\/activity/);
    assert.match(card, /queryKey:\s*\['pandatask-board-activity', groupId, boardName\]/);
    assert.match(card, /params:\s*\{ limit: 50 \}/);
    assert.match(card, /staleTime:\s*30_000/);
});

test('task-board widget exposes current counts, recent events, task links and expandable activity', () => {
    const card = read('src/shared/components/TaskBoardActivityCard.tsx');

    assert.match(card, /data-pandatask-board-card=\{groupId\}/);
    assert.match(card, /board\.summary\.open/);
    assert.match(card, /board\.summary\.in_progress/);
    assert.match(card, /board\.summary\.due_today/);
    assert.match(card, /board\.summary\.overdue/);
    assert.match(card, /previewCount = board\.settings\?\.preview_count \|\| 3/);
    assert.match(card, /groups\/\$\{encodeURIComponent\(groupSlug\)\}\/tasks/);
    assert.match(card, /open_task=/);
    assert.match(card, /aria-expanded=\{historyOpen\}/);
    assert.match(card, /pandatask-board-history-/);
    assert.match(card, /<ol className="[^"]*list-none[^"]*"/);
    assert.match(card, /event\.event_data\?\.changes/);
});

test('IARF realtime bridge refreshes the board widget and feed from identifier-only board events', () => {
    const bridge = read('src/shared/realtime/RealtimeBridge.tsx');

    assert.match(
        bridge,
        /socket\.on\('task_board_activity_changed', handleTaskBoardActivityChanged\)/,
    );
    assert.match(bridge, /\['pandatask-board-activity', groupId\]/);
    assert.match(bridge, /\['group-activity', groupId\]/);
    assert.match(bridge, /\['single-activity', activityId\]/);
});

test('Network group settings expose Pandatask board-widget controls without owning Pandatask storage', () => {
    const api = read('src/api/groups.ts');
    const settings = read('src/features/groups/components/GroupManageSettings.tsx');

    assert.match(
        api,
        /task_settings:[\s\S]*feed_widget_enabled: boolean;[\s\S]*preview_count: 3 \| 5 \| 8/,
    );
    assert.match(settings, /Show task-board activity widget/);
    assert.match(settings, /Recent events shown/);
    assert.match(settings, /task_settings\.feed_widget_enabled/);
    assert.match(settings, /task_settings\.preview_count/);
});
