import assert from 'node:assert/strict';
import test from 'node:test';
import { hasActivityCardShortcode } from '../src/features/activity/utils/activityCardShortcode.ts';
import { fetchStoredActivityText } from '../src/features/activity/utils/activityEditPayload.ts';

test('the card shortcodes mark a post whose body is a card', () => {
    assert.equal(hasActivityCardShortcode('[free-library-activity-card item_id="42"]'), true);
    assert.equal(
        hasActivityCardShortcode('[free-library-comment-activity-card item_id="42"]'),
        true,
    );
    assert.equal(hasActivityCardShortcode('[iarf-cal-activity-card event_id="5"]'), true);
});

test('square brackets in ordinary text do not make a post a card', () => {
    assert.equal(hasActivityCardShortcode('<p>See [the report] and [sic]</p>'), false);
    assert.equal(hasActivityCardShortcode('<p>Budget notes</p>'), false);
});

test('the stored text is read from the edit context, which BuddyPress answers with it', async () => {
    const requests: Array<{ url: string; config?: { params?: Record<string, string> } }> = [];
    const client = {
        get: async (url: string, config?: { params?: Record<string, string> }) => {
            requests.push({ url, config });
            // BuddyPress answers the read of one activity with a list of one.
            return {
                data: [
                    {
                        content: {
                            raw: '<p>Stored <em>text</em></p>',
                            rendered: '<p>Stored <em>text</em></p>',
                        },
                    },
                ],
            };
        },
    };

    const raw = await fetchStoredActivityText(client, 5001);

    assert.equal(raw, '<p>Stored <em>text</em></p>');
    assert.equal(requests[0].url, 'buddypress/v1/activity/5001');
    assert.deepEqual(requests[0].config, { params: { context: 'edit' } });
});

test('an answer without the stored text is refused, so the editor never opens the rendered HTML', async () => {
    const client = {
        get: async () => ({ data: { content: { rendered: '<p>Rendered only</p>' } } }),
    };

    await assert.rejects(fetchStoredActivityText(client, 5001));
    await assert.rejects(fetchStoredActivityText({ get: async () => ({ data: [] }) }, 5001));
    await assert.rejects(
        fetchStoredActivityText({ get: async () => ({ data: [{ content: {} }] }) }, 5001),
    );
});
