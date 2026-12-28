import assert from 'node:assert/strict';
import test from 'node:test';
import {
    buildDocumentResourceParams,
    chooseDocumentChoice,
    cloneDocumentOptions,
    getChoiceItemId,
    getChoiceVersionActions,
    isCatalogueOnlyDescriptor,
    isExternalOnlyVersion,
    normalizeDocumentOptions,
    reorderDocumentOptions,
    withPreservedDocumentOptions,
    type LearnerDocumentChoice,
} from '../src/features/lms/utils/resourceDocumentTranslations.ts';

const englishA: LearnerDocumentChoice = {
    library_item_id: 11,
    title: 'Essay',
    language_codes: ['en'],
    edition_label: 'First English edition',
    contributors: [{ name: 'A. Translator', role: 'translator' }],
    provenance: { supplier: 'Library digitisation programme' },
    permalink: 'https://example/library/11',
    metadata_only: false,
    versions: [
        {
            id: 101,
            language_codes: ['en'],
            file_type: 'pdf',
            label: 'PDF',
            reader_url: 'https://example/reader/11',
            download_url: 'https://example/dl/11.pdf',
        },
    ],
    preferred_languages: ['en'],
    label: 'English complete',
    suitability: 'complete',
    scope_note: '',
    is_primary: true,
    available: true,
};

const englishB: LearnerDocumentChoice = {
    library_item_id: 12,
    title: 'Essay',
    language_codes: ['en'],
    edition_label: 'Second English edition',
    contributors: [{ name: 'B. Translator', role: 'translator' }],
    permalink: 'https://example/library/12',
    metadata_only: false,
    versions: [
        {
            id: 102,
            language_codes: ['en'],
            file_type: 'pdf',
            label: 'PDF',
            reader_url: 'https://example/reader/12',
            download_url: 'https://example/dl/12.pdf',
        },
    ],
    preferred_languages: ['en'],
    label: 'English assignment subset',
    suitability: 'assignment_subset',
    scope_note: 'Chapters 1-2 only',
    available: true,
};

const german: LearnerDocumentChoice = {
    library_item_id: 13,
    title: 'Aufsatz',
    language_codes: ['de'],
    edition_label: 'Deutsche Ausgabe',
    contributors: [{ name: 'C. Übersetzer', role: 'translator' }],
    permalink: 'https://example/library/13',
    metadata_only: false,
    versions: [
        {
            id: 103,
            language_codes: ['de'],
            file_type: 'pdf',
            label: 'PDF',
            reader_url: 'https://example/reader/13',
            download_url: 'https://example/dl/13.pdf',
        },
    ],
    preferred_languages: ['de'],
    label: 'German complete',
    suitability: 'complete',
    scope_note: '',
    available: true,
};

const externalOnly: LearnerDocumentChoice = {
    library_item_id: 14,
    title: 'External scan',
    language_codes: ['fr'],
    contributors: [],
    metadata_only: true,
    versions: [
        {
            id: 104,
            language_codes: ['fr'],
            file_type: null,
            label: null,
            reader_url: null,
            download_url: null,
            external_url: 'https://extern.example/doc',
        },
    ],
    preferred_languages: ['fr'],
    label: '',
    suitability: 'supplementary',
    scope_note: '',
    available: true,
    catalogue_only: true,
};

const catalogueOnly: LearnerDocumentChoice = {
    library_item_id: 15,
    title: 'Catalogue record',
    language_codes: [],
    contributors: [],
    metadata_only: true,
    versions: [],
    preferred_languages: [],
    label: '',
    suitability: 'unknown',
    scope_note: '',
    available: true,
    catalogue_only: true,
};

const multiFormat: LearnerDocumentChoice = {
    library_item_id: 16,
    title: 'Essay (two formats)',
    language_codes: ['en'],
    edition_label: 'Dual-format edition',
    contributors: [{ name: 'D. Translator', role: 'translator' }],
    permalink: 'https://example/library/16',
    metadata_only: false,
    versions: [
        {
            id: 201,
            language_codes: ['en'],
            file_type: 'pdf',
            label: 'PDF',
            reader_url: 'https://example/reader/201',
            download_url: 'https://example/dl/201.pdf',
            external_url: null,
        },
        {
            id: 202,
            language_codes: ['en'],
            file_type: 'epub',
            label: 'EPUB',
            reader_url: 'https://example/reader/202',
            download_url: 'https://example/dl/202.epub',
            external_url: null,
        },
    ],
    preferred_languages: ['en'],
    label: 'English dual format',
    suitability: 'complete',
    scope_note: '',
    available: true,
};

test('duplicate English choices stay separate records selected by library item id', () => {
    const snapshot = { choices: [englishA, englishB] };
    const first = chooseDocumentChoice(snapshot, null, 11);
    const second = chooseDocumentChoice(snapshot, null, 12);
    assert.equal(first.activeItemId, 11);
    assert.equal(second.activeItemId, 12);
    assert.notEqual(first.activeItemId, second.activeItemId);
});

test('legacy item_id alias still resolves when library_item_id is absent', () => {
    const legacy = { ...englishA, library_item_id: 0, item_id: 11 };
    assert.equal(getChoiceItemId(legacy), 11);
    assert.equal(chooseDocumentChoice({ choices: [legacy] }, null, 11).activeItemId, 11);
});

test('German selection resolves; missing language falls back to original', () => {
    const snapshot = { choices: [englishA, englishB, german], document_requested_language: 'de' };
    assert.equal(chooseDocumentChoice(snapshot, null, 13).activeItemId, 13);
    const fallback = chooseDocumentChoice(
        {
            choices: [englishA, englishB, german],
            document_requested_language: 'pl',
            document_fallback_used: true,
            document_selection_reason: 'fallback_to_primary',
        },
        { library_item_id: 11 },
    );
    assert.equal(fallback.activeItemId, 11);
    assert.equal(fallback.isFallback, true);
    assert.equal(fallback.reason, 'fallback_to_primary');
});

test('explicit choice of an unauthorized id never creates an option', () => {
    const resolved = chooseDocumentChoice({ choices: [englishA] }, { library_item_id: 11 }, 999);
    assert.equal(resolved.activeItemId, 11);
});

test('external-only choice exposes no Download and keeps its external address', () => {
    assert.equal(isCatalogueOnlyDescriptor(externalOnly), true);
    assert.equal(isExternalOnlyVersion(externalOnly.versions[0]), true);
    const actions = getChoiceVersionActions(externalOnly);
    assert.equal(actions.hasDownload, false);
    assert.equal(actions.downloadUrl, '');
    assert.equal(actions.externalUrl, 'https://extern.example/doc');
});

test('catalogue-only choice with no versions has no addressable file', () => {
    assert.equal(isCatalogueOnlyDescriptor(catalogueOnly), true);
    const actions = getChoiceVersionActions(catalogueOnly);
    assert.equal(actions.version, null);
    assert.equal(actions.hasDownload, false);
    assert.equal(actions.readerUrl, '');
});

test('reader and Download come from the same descriptor version', () => {
    const actionsA = getChoiceVersionActions(englishA);
    assert.equal(actionsA.readerUrl, 'https://example/reader/11');
    assert.equal(actionsA.downloadUrl, 'https://example/dl/11.pdf');
    const pinned = getChoiceVersionActions(multiFormat, [202]);
    assert.equal(pinned.version?.id, 202);
    assert.equal(pinned.version?.file_type, 'epub');
    assert.equal(pinned.readerUrl, 'https://example/reader/202');
    assert.equal(pinned.downloadUrl, 'https://example/dl/202.epub');
});

test('multi-format choice keeps per-format Open/Download parity', () => {
    const pdf = getChoiceVersionActions(multiFormat, [201]);
    const epub = getChoiceVersionActions(multiFormat, [202]);
    assert.equal(pdf.readerUrl, 'https://example/reader/201');
    assert.equal(pdf.downloadUrl, 'https://example/dl/201.pdf');
    assert.equal(epub.readerUrl, 'https://example/reader/202');
    assert.equal(epub.downloadUrl, 'https://example/dl/202.epub');
    assert.notEqual(pdf.downloadUrl, epub.downloadUrl);
});

test('document-resource params use bracket array pins with viewing context', () => {
    assert.deepEqual(buildDocumentResourceParams([102, 102, 0]), {
        context: 'view',
        version_ids: [102],
    });
    assert.deepEqual(buildDocumentResourceParams([]), { context: 'view' });
});

test('payload clone and reorder preserve document_options without touching primary', () => {
    const options = normalizeDocumentOptions([
        {
            library_item_id: 12,
            version_ids: [102, 102, 0],
            preferred_languages: ['EN', 'en'],
            label: 'B',
            suitability: 'assignment_subset',
            scope_note: 'ch 1-2',
        },
        {
            library_item_id: 13,
            version_ids: [],
            preferred_languages: ['de'],
            label: 'C',
            suitability: 'complete',
            scope_note: '',
        },
    ]);
    assert.deepEqual(options[0].version_ids, [102]);
    assert.deepEqual(options[0].preferred_languages, ['en']);
    const target = { library_item_id: 11, file_version_id: 101, title: 'x' };
    const preserved = withPreservedDocumentOptions(target, options);
    assert.equal(preserved.library_item_id, 11);
    assert.deepEqual(preserved.document_options, options);
    const reordered = reorderDocumentOptions(options, 0, 1);
    assert.equal(reordered[0].library_item_id, 13);
    assert.equal(reordered[1].library_item_id, 12);
    const cloned = cloneDocumentOptions(options);
    assert.deepEqual(cloned, options);
    assert.notEqual(cloned?.[0], options[0]);
});
