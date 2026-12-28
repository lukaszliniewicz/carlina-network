import assert from 'node:assert/strict';
import test from 'node:test';
import {
    humanLanguageName,
    formatHumanLanguageList,
    normalizeDocumentOptions,
    getChoiceVersionActions,
} from '../src/features/lms/utils/resourceDocumentTranslations.ts';

test('readable language names and bounded editor options', () => {
    assert.equal(humanLanguageName('de'), 'German');
    assert.equal(formatHumanLanguageList(['en', 'de', 'EN']), 'English, German');
    const options = Array.from({ length: 30 }, (_, i) => ({
        library_item_id: i + 1,
        version_ids: [100 + i],
    }));
    assert.equal(normalizeDocumentOptions(options).length, 20);
});

test('invalid pins fail closed and actual file language precedes default format', () => {
    const choice = {
        versions: [
            {
                id: 101,
                language_codes: ['en'],
                reader_url: '/library/reader/101',
                download_url: '/dl/101.pdf',
            },
            {
                id: 150,
                language_codes: ['de'],
                reader_url: '/library/reader/150',
                download_url: '/dl/150.pdf',
            },
        ],
    };
    assert.equal(getChoiceVersionActions(choice, [999]).version, null);
    assert.equal(getChoiceVersionActions(choice, [-1]).version, null);
    assert.equal(getChoiceVersionActions(choice, [], 'de-AT').version?.id, 150);
    assert.equal(getChoiceVersionActions(choice, [101], 'de').version?.id, 101);
});
