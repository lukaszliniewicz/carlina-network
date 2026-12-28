import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

const meetingsApi = read('src/api/meetings.ts');
const workspace = read('src/features/directory/components/member-tabs/MemberMeetings.tsx');
const memberGroups = read('src/features/directory/components/member-tabs/MemberGroups.tsx');
const memberTabs = read('src/features/directory/profile/memberTabs.ts');
const app = read('src/App.tsx');
const routePreloads = read('src/shared/navigation/routePreloads.tsx');
const sidebarMenu = read('src/shared/components/sidebar/menu.ts');

test('the own-profile meetings route is canonical, lazy, and preserves stale shared-meeting links', () => {
    assert.match(
        memberTabs,
        /id: 'meetings',\s*label: (?:'Meetings'|__\('Meetings', 'iarf-network'\)),\s*href: `\$\{memberRoot\}\/meetings`/,
    );
    assert.doesNotMatch(memberTabs, /shared-meetings/);
    assert.match(
        app,
        /path="groups\/shared-meetings"\s+element=\{<Navigate to="\.\.\/meetings" replace \/>\}/,
    );
    assert.match(app, /path="meetings" element=\{<MemberMeetings \/>\}/);
    assert.match(routePreloads, /export const MemberMeetings/);
    assert.match(
        routePreloads,
        /if \(path\.includes\('\/groups\/shared-meetings'\) \|\| path\.includes\('\/meetings'\)\)\s*return preload\(MemberMeetings\);/,
    );
});

test('planned meetings are one typed aggregation rather than two competing profile lists', () => {
    assert.match(meetingsApi, /export interface MemberPlannedMeeting/);
    assert.match(meetingsApi, /kind: 'group' \| 'personal'/);
    assert.match(
        meetingsApi,
        /access: 'group_member' \| 'meeting_guest' \| 'private_owner' \| 'private_guest'/,
    );
    assert.match(meetingsApi, /export const getMemberPlannedMeetings/);
    assert.match(meetingsApi, /members\/me\/meetings/);
    assert.match(workspace, /useInfiniteQuery/);
    assert.match(
        workspace,
        /getMemberPlannedMeetings\(\{ view: 'planned', page: pageParam, per_page: 100 \}\)/,
    );
    assert.match(workspace, /lastPage\.meta\.has_more/);
    assert.match(workspace, /Load more meetings/);
    assert.match(workspace, /status === 'polling' \|\| !left\.meeting\.start_at/);
    assert.match(workspace, /No planned meetings/);
    assert.match(workspace, /Meetings could not be loaded/);
});

test('the groups overview and the sidebar have one calm Meetings destination', () => {
    assert.doesNotMatch(memberGroups, /MemberSharedMeetings/);
    assert.doesNotMatch(memberGroups, /shared-meetings/);
    assert.doesNotMatch(sidebarMenu, /shared-meetings/);
    assert.match(
        sidebarMenu,
        /label: __\('Meetings', 'iarf-network'\),\s*href: `\$\{me\}\/meetings`/,
    );
});

test('group entries preserve group deep links, including their scheduling workspace', () => {
    assert.match(
        workspace,
        /\/groups\/\$\{meeting\.group\?\.slug\}\/meetings\/\$\{meeting\.meeting_id\}/,
    );
    assert.match(workspace, /\$\{polling \? '\/scheduling' : ''\}/);
    assert.match(
        workspace,
        /polling[\s\S]{0,30}?__\('Choose time', 'iarf-network'\)[\s\S]{0,30}?__\('Open meeting', 'iarf-network'\)/,
    );
});

test('the unified workspace stays in the shared neutral and app-primary palette', () => {
    assert.doesNotMatch(workspace, /pink-|violet-/);
    assert.match(workspace, /<HeaderRow/);
    assert.match(workspace, /<ProductState/);
    assert.match(workspace, /<ScopedPortal(?:\s[^>]*)?>/);
    assert.match(workspace, /bg-primary/);
});

test('the sidebar Shared Topics link lands on its section inside Groups', () => {
    const sharedTopics = read(
        'src/features/directory/components/member-tabs/MemberSharedTopics.tsx',
    );
    assert.match(sidebarMenu, /groups\/shared-topics/);
    assert.match(
        app,
        /path="groups\/shared-topics"\s+element=\{\s*<Navigate\s+to="\.\.\/groups#shared-topics"\s+replace\s*\/>\s*\}/,
    );
    assert.match(sharedTopics, /export const SHARED_TOPICS_SECTION_ID = 'shared-topics'/);
    assert.match(sharedTopics, /location\.hash === `#\$\{SHARED_TOPICS_SECTION_ID\}`/);
    assert.match(sharedTopics, /section\.scrollIntoView\(\{ block: 'start' \}\)/);
    assert.match(memberGroups, /export \{ MemberSharedTopics \}/);
    // An empty list still answers the link instead of showing nothing.
    assert.match(sharedTopics, /embedded && targeted[\s\S]{0,1400}No shared discussions yet\./);
});
