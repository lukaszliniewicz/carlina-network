import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8');
const api = read('../src/api/roster.ts');
const generator = read('../src/features/groups/components/roster/GenerateBlocksModal.tsx');
const page = read('../src/features/groups/pages/GroupRoster.tsx');
const controller = read(
    '../../wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-roster-controller.php',
);

test('duty generation exposes the local-date timezone contract in API and UI', () => {
    assert.match(api, /IANA zone/);
    assert.match(api, /rosters\/\$\{id\}\/generate/);
    assert.match(generator, /Roster timezone/);
    assert.match(generator, /getTimezones\(\)/);
    assert.match(generator, /daylight-saving changes/);
});

test('roster manager operations use an explicit roster, role, assignment target, and safe readback', () => {
    assert.match(controller, /\$this->rest_base . '\/\(\?P<roster_id>/);
    assert.match(controller, /assign_roster_member/);
    assert.match(controller, /next_unassigned/);
    assert.match(controller, /rest_assignment_overlap/);
    assert.match(controller, /verified_item_id/);
    assert.match(controller, /create_missing_only/);
    assert.match(controller, /'gaps' => array/);
    assert.match(controller, /rest_roster_immutable/);
});

test('roster instructions remain visible while viewing duty blocks', () => {
    assert.match(page, /Roster instructions/);
    assert.match(page, /aria-label=\{__\('Roster instructions', 'iarf-network'\)\}/);
});
