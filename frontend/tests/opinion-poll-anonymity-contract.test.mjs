import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

const composer = read('src/shared/components/PostUpdateModal.tsx');
const pollCard = read('src/features/polls/components/PollCard.tsx');
const activityApi = read('src/api/activity.ts');

test('anonymous opinion polls are presented as final ballots in the composer', () => {
    assert.match(
        composer,
        /const pollIsAnonymous = useWatch\(\{ control, name: 'poll\.is_anonymous' \}\)/,
    );
    assert.match(composer, /setValue\('poll\.allow_vote_change', false/);
    assert.match(composer, /disabled=\{pollIsAnonymous\}/);
    assert.match(composer, /Anonymous ballots are final\./);
    assert.match(
        composer.replace(/\s+/g, ' '),
        /does not link their account to the option or options they selected/,
    );
});

test('anonymous poll cards never offer vote editing or voter attribution', () => {
    const flatCard = pollCard.replace(/\s+/g, ' ');
    assert.match(
        flatCard,
        /const canUpdateVote = !readOnly && !poll\.is_anonymous && poll\.has_voted && poll\.allow_vote_change/,
    );
    assert.match(pollCard, /!poll\.is_anonymous && poll\.allow_vote_change/);
    assert.match(pollCard, /showResults && !poll\.is_anonymous && opt\.voters\?\.length > 0/);
});

test('a course reader who may not take part sees a poll without voting', () => {
    const flatCard = pollCard.replace(/\s+/g, ' ');
    assert.match(
        flatCard,
        /const showVoting = !readOnly && \(!poll\.has_voted \|\| canUpdateVote\)/,
    );
});

test('opinion poll results distinguish respondents from selections', () => {
    assert.match(activityApi, /selection_count: number/);
    assert.match(activityApi, /respondent_count: number/);
    assert.match(
        pollCard,
        /const selectionCount = poll\.selection_count \?\? poll\.total_votes \?\? 0/,
    );
    assert.match(pollCard, /const respondentCount = poll\.respondent_count \?\? selectionCount/);
    assert.match(pollCard, /Respondent/);
    assert.match(pollCard, /Selections/);
    assert.match(pollCard, /opt\.vote_count \/ respondentCount/);
});
