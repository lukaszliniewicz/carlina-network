import assert from 'node:assert/strict';
import test from 'node:test';
import {
    YOUTUBE_DESCRIPTION_MAX_LENGTH,
    youtubeDescriptionDefault,
} from '../src/features/lms/pages/CourseWizard/components/youtubeMetadata.ts';

// Runs without a document, so this exercises the text path; the browser path reads the same markup.

test('paragraphs and list items keep a blank line between them', () => {
    assert.equal(youtubeDescriptionDefault('<p>First.</p><p>Second.</p>'), 'First.\n\nSecond.');
    assert.equal(youtubeDescriptionDefault('<ul><li>One</li><li>Two</li></ul>'), 'One\n\nTwo');
    assert.equal(youtubeDescriptionDefault('<h2>Title</h2><div>Body</div>'), 'Title\n\nBody');
});

test('a line break stays a line break', () => {
    assert.equal(
        youtubeDescriptionDefault('First.<br>Second.<br/>Third.'),
        'First.\nSecond.\nThird.',
    );
});

test('inline markup does not split words or add spaces inside them', () => {
    assert.equal(
        youtubeDescriptionDefault('<p>Plain <strong>bold</strong> text</p>'),
        'Plain bold text',
    );
});

test('runs of blank lines collapse to one, and the result is trimmed', () => {
    assert.equal(youtubeDescriptionDefault('\n <p>a</p>\n\n\n<p>b</p>\n '), 'a\n\nb');
    assert.equal(youtubeDescriptionDefault(''), '');
});

test('the description stays within its length', () => {
    const long = youtubeDescriptionDefault(`<p>${'a'.repeat(6000)}</p>`);
    assert.equal(long.length, YOUTUBE_DESCRIPTION_MAX_LENGTH);
});
