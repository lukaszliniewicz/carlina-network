import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import test from 'node:test';

const here = path.dirname(fileURLToPath(import.meta.url));
const frontendRoot = path.resolve(here, '..');
const repoRoot = path.resolve(frontendRoot, '..');
const readFrontend = (relative) => readFileSync(path.join(frontendRoot, relative), 'utf8');
const readRepo = (relative) => readFileSync(path.join(repoRoot, relative), 'utf8');

test('E-Learning catalogue uses a quiet text-first upcoming-session ribbon above navigation', () => {
    const catalogue = readFrontend('src/features/lms/pages/CourseCatalog/index.tsx');
    const ribbon = readFrontend('src/features/lms/pages/CourseCatalog/UpcomingSessionsRibbon.tsx');

    assert.match(
        catalogue,
        /courses=\{scope === 'mine' \? \(courses \?\? \[\]\) : upcomingCatalogCourses\}/,
    );
    assert.ok(
        catalogue.indexOf('<UpcomingSessionsRibbon') < catalogue.indexOf('<ResponsiveSelectionBar'),
        'Upcoming ribbon should appear before the E-Learning section menu',
    );
    assert.doesNotMatch(ribbon, /<img\b/);
    assert.match(ribbon, /aria-label=\{__\('Coming up', 'iarf-network'\)\}/);
    assert.match(
        ribbon,
        /index === 0\s*\? 'flex'\s*:\s*index === 1\s*\? 'hidden sm:flex'\s*:\s*'hidden lg:flex'/,
    );
    assert.match(ribbon, /courseSessionPath\(course, sessionId\)/);
    assert.match(ribbon, /formatDateTime\(startsAt/);
    assert.match(ribbon, /Times shown in your timezone/);
});

test('upcoming ribbon flattens parent sessions from every published course and sorts them globally', () => {
    const ribbon = readFrontend('src/features/lms/pages/CourseCatalog/UpcomingSessionsRibbon.tsx');
    // The choice of sessions lives in liveMeetings.ts, beside the course page's (rule 3 of
    // the lessons plan); tests/lms-live-meetings.test.ts covers its behaviour.
    const meetings = readFrontend('src/features/lms/utils/liveMeetings.ts');

    assert.match(ribbon, /course\.status === 'published' && course\.is_completed != 1/);
    assert.match(ribbon, /flatMap<UpcomingSessionCard>/);
    assert.match(ribbon, /catalogueSessionMeetings\(course, now\)/);
    assert.match(meetings, /course\.upcoming_sessions \?\? \[\]/);
    assert.match(meetings, /const sessionId = Number\(session\.session_id \|\| 0\)/);
    assert.match(meetings, /Number\(session\.occurrence_id \|\| 0\)/);
    assert.match(meetings, /const title = String\(session\.title \|\| ''\)/);
    assert.match(meetings, /unitMeetsLive\(\{ \.\.\.schedule, dated: true \}, course\)/);
    assert.match(
        ribbon,
        /sort\(\(left, right\) => left\.startsAt\.getTime\(\) - right\.startsAt\.getTime\(\)\)/,
    );
    assert.match(ribbon, /const sessions = allSessions\.slice\(0, Math\.max\(1, limit\)\)/);
    assert.match(ribbon, /courseSessionPath\(course, sessionId\)/);
});

test('catalogue Join goes to the join address, only for viewers, and never carries a meeting link', () => {
    const ribbon = readFrontend('src/features/lms/pages/CourseCatalog/UpcomingSessionsRibbon.tsx');
    const grid = readFrontend('src/features/lms/pages/CourseCatalog/CourseGrid.tsx');
    const meetings = readFrontend('src/features/lms/utils/liveMeetings.ts');

    assert.match(meetings, /CATALOGUE_JOIN_LEAD_MS = 30 \* 60_000/);
    for (const [name, source] of [
        ['ribbon', ribbon],
        ['course card', grid],
    ]) {
        assert.match(source, /coursePath\(course, 'join'\)/, `${name} Join uses the join address`);
        assert.match(
            source,
            /course\.capabilities\?\.can_view_content/,
            `${name} offers Join only to someone who may view the content`,
        );
        assert.doesNotMatch(source, /zoom_join_url|joinUrl|manual_zoom/, `${name} has no link`);
    }
});

test('catalogue filters do not carry redundant Find learning title copy', () => {
    const catalogue = readFrontend('src/features/lms/pages/CourseCatalog/index.tsx');

    assert.doesNotMatch(catalogue, />Find learning</);
    assert.doesNotMatch(catalogue, />Search and combine filters</);
    assert.match(
        catalogue,
        /<label className="block text-\[11px\] font-bold uppercase tracking-wider text-gray-500">\s*\{__\('Search', 'iarf-network'\)\}/,
    );
});

test('course catalogue projection exposes chronological parent-session summaries using occurrence timing', () => {
    const projection = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php',
    );
    const routes = readRepo('wp-content/plugins/iarf-network/inc/lms/api/routes.php');
    const localization = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php',
    );
    const types = readFrontend('src/types/index.ts');

    assert.match(projection, /private function project_upcoming_sessions/);
    assert.match(projection, /\$children\[\$parent_id\]\[\] = \$row/);
    assert.match(projection, /\$parents\[\$id\] = \$row/);
    assert.match(
        projection,
        /\$occurrences = \(array\) \( \$children\[\$session_id\] \?\? \[\] \)/,
    );
    assert.match(projection, /'session_id'\s*=> \(int\) \$session_id/);
    assert.match(projection, /'occurrence_id'\s*=> max\( 0, \$occurrence_id \)/);
    assert.match(
        projection,
        /'title'\s*=> sanitize_text_field\( \(string\) \( \$parent\['title'\]/,
    );
    assert.match(projection, /'start_time'\s*=> \$start_time/);
    assert.match(projection, /\$course->upcoming_sessions = \$this->project_upcoming_sessions/);
    assert.match(projection, /\$syllabus_rows_for_upcoming = \$syllabus_rows/);
    assert.match(routes, /upcoming_sessions\[\]\.start_time are RFC3339 UTC instants/);
    assert.match(
        localization,
        /\$course->upcoming_sessions\[\$index\]\['title'\] = sanitize_text_field/,
    );

    assert.match(types, /export interface CourseUpcomingSession/);
    assert.match(types, /session_id: number;/);
    assert.match(types, /occurrence_id\?: number;/);
    assert.match(types, /upcoming_sessions\?: CourseUpcomingSession\[\];/);
});
