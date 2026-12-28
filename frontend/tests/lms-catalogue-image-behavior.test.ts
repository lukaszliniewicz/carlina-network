import assert from 'node:assert/strict';
import test from 'node:test';
import type { Course, CourseSyllabusItem } from '../src/types/index.ts';
import {
    buildCatalogueImageWrite,
    catalogueCardPosition,
    hasCustomCatalogueImage,
    isCatalogueFallbackToPageCover,
    resolveCatalogueCardImage,
    resolveHeroCoverImage,
    resolvePageCoverImage,
    usesCatalogueCover,
} from '../src/features/lms/utils/catalogueImage.ts';
import {
    resolveCourseHeaderImage,
    resolveCourseHeaderImageFit,
    resolveSessionCoverImage,
    hasDistinctSessionCover,
} from '../src/features/lms/utils/sessionCoverImage.ts';

import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

test('opening a session uses its own cover without changing the item or card identity', () => {
    const course = row({ image_attachment_id: 3 });
    const session = {
        id: 9,
        title: 'Session',
        image_attachment_id: 4,
        image_url: '/session.jpg',
        image_position: { x: 17, y: 82 },
    };
    assert.equal(resolveCourseHeaderImage(course, session).url, '/session.jpg');
    assert.deepEqual(resolveCourseHeaderImage(course, session).position, { x: 17, y: 82 });
    assert.equal(resolveCatalogueCardImage(course).url, course.image_url);
    assert.equal(course.image_attachment_id, 3);
});

test('a selected occurrence always inherits its parent image and position', () => {
    const parent = {
        id: 9,
        title: 'Session',
        image_attachment_id: 4,
        image_url: '/session.jpg',
        image_position: { x: 17, y: 82 },
    };
    const occurrence = { id: 10, title: 'First time slot', parent };
    assert.equal(resolveSessionCoverImage(occurrence)?.url, '/session.jpg');
    assert.deepEqual(resolveSessionCoverImage(occurrence)?.position, { x: 17, y: 82 });
    const legacyOverride = {
        ...occurrence,
        image_attachment_id: 7,
        image_url: '/specific.jpg',
        image_position: { x: 90, y: 10 },
    };
    assert.equal(resolveSessionCoverImage(legacyOverride)?.url, '/session.jpg');
    assert.deepEqual(resolveSessionCoverImage(legacyOverride)?.position, { x: 17, y: 82 });
    assert.equal(hasDistinctSessionCover(row({ image_attachment_id: 4 }), legacyOverride), false);
    const noParentImage = { ...legacyOverride, parent: { ...parent, image_url: '' } };
    assert.equal(resolveSessionCoverImage(noParentImage), null);
    assert.equal(resolveCourseHeaderImage(row({}), noParentImage).url, row({}).image_url);
});

test('a session without artwork uses the manual item cover instead of another scheduled image', () => {
    const course = row({
        hero_image: { url: '/upcoming.jpg', source: 'session' } as Course['hero_image'],
    });
    assert.equal(
        resolveCourseHeaderImage(course, { id: 9, title: 'No artwork' }).url,
        course.image_url,
    );
    assert.equal(resolveCourseHeaderImage(course).url, '/upcoming.jpg');
    assert.equal(
        resolveCourseHeaderImage(row({ image_url: '', image_original_url: '' }), {
            id: 9,
            title: 'No artwork',
        }).url,
        '',
    );
});

test('session fit overrides inherit through occurrences and reset to the item default', () => {
    const course = row({ header_image_fit: 'cover' });
    const parent: CourseSyllabusItem = {
        id: 9,
        title: 'Session',
        image_url: '/session.jpg',
        image_fit: 'contain',
    };
    const occurrence = { id: 10, title: 'Time slot', image_fit: 'cover' as const, parent };
    assert.equal(resolveCourseHeaderImageFit(course, parent), 'contain');
    assert.equal(resolveCourseHeaderImageFit(course, occurrence), 'contain');
    assert.equal(
        resolveCourseHeaderImageFit(course, {
            ...occurrence,
            parent: { ...parent, image_fit: null },
        }),
        'cover',
    );
    assert.equal(resolveCourseHeaderImageFit(course, { ...parent, image_url: '' }), 'cover');
    assert.equal(resolveCourseHeaderImageFit(row({}), { ...parent, image_fit: null }), 'contain');
});

test('the scheduled About header uses its snapshot session fit while cards remain cover images', () => {
    const course = row({
        header_image_fit: 'cover',
        hero_image: {
            url: '/scheduled.jpg',
            source: 'session',
            image_fit: 'contain',
        } as Course['hero_image'],
    });
    assert.equal(resolveCourseHeaderImageFit(course), 'contain');
    assert.equal(
        resolveCourseHeaderImageFit({
            ...course,
            hero_image: { ...course.hero_image!, image_fit: null },
        }),
        'cover',
    );
    assert.equal(
        resolveCourseHeaderImageFit({
            ...course,
            hero_image: { ...course.hero_image!, source: 'item' },
        }),
        'cover',
    );
    assert.equal(resolveCatalogueCardImage(course).url, '/scheduled.jpg');
});

test('the outline omits repeated item artwork even when delivery variants have different URLs', () => {
    const course = row({ image_attachment_id: 3 });
    assert.equal(
        hasDistinctSessionCover(course, {
            id: 9,
            title: 'Session',
            image_attachment_id: 3,
            image_url: '/another-size.jpg',
        }),
        false,
    );
    assert.equal(
        hasDistinctSessionCover(course, {
            id: 9,
            title: 'Session',
            image_attachment_id: 4,
            image_url: '/session.jpg',
        }),
        true,
    );
    assert.equal(hasDistinctSessionCover(course, { id: 9, title: 'No image' }), false);
    assert.equal(
        hasDistinctSessionCover(course, {
            id: 9,
            title: 'Legacy identity',
            image_original_url: course.image_original_url,
            image_url: '/delivery.jpg',
        } as CourseSyllabusItem),
        false,
    );
});

const row = (fields: Partial<Course> = {}) =>
    ({
        id: 7,
        title: 'Fellowship Course',
        image_url: 'https://cdn.example/page.jpg',
        image_srcset: 'https://cdn.example/page-300.jpg 300w',
        image_original_url: 'https://cdn.example/page-original.jpg',
        image_width: 1200,
        image_height: 800,
        image_alt: 'Page alt',
        image_position: { x: 20, y: 80 },
        ...fields,
    }) as Course;

test('a scheduled hero preserves the manual cover and independent catalogue crop', () => {
    const course = row({
        cover_mode: 'schedule',
        hero_image: {
            attachment_id: 44,
            url: 'https://cdn.example/session.jpg',
            original_url: 'https://cdn.example/session-original.jpg',
            position: { x: 70, y: 30 },
            source: 'session',
            session_id: 9,
            session_title: 'Next session',
            phase: 'upcoming',
            changes_at: '2026-10-17T12:00:00Z',
        },
        catalogue_image_uses_cover: true,
        catalogue_image_position: { x: 5, y: 95 },
    });
    assert.equal(resolveHeroCoverImage(course).url, 'https://cdn.example/session.jpg');
    assert.deepEqual(resolveHeroCoverImage(course).position, { x: 70, y: 30 });
    assert.equal(resolvePageCoverImage(course).url, 'https://cdn.example/page.jpg');
    assert.equal(resolveCatalogueCardImage(course).url, 'https://cdn.example/session.jpg');
    assert.deepEqual(resolveCatalogueCardImage(course).position, { x: 5, y: 95 });
    const custom = {
        ...course,
        catalogue_image_uses_cover: false,
        catalogue_image_url: 'https://cdn.example/card.jpg',
    };
    assert.equal(resolveCatalogueCardImage(custom).url, 'https://cdn.example/card.jpg');
});

test('an explicitly empty projected hero stays empty while legacy items use their manual cover', () => {
    assert.equal(resolveHeroCoverImage(row()).url, 'https://cdn.example/page.jpg');
    const course = row({
        hero_image: {
            attachment_id: 0,
            url: '',
            position: { x: 50, y: 50 },
            source: 'item',
            session_id: 0,
            session_title: '',
            phase: 'fixed',
            changes_at: null,
        },
    });
    assert.equal(resolveHeroCoverImage(course).url, '');
});

test('legacy courses without catalogue fields fall back to the page cover image', () => {
    const course = row({});
    assert.equal(hasCustomCatalogueImage(course), false);
    assert.equal(isCatalogueFallbackToPageCover(course), true);
    const card = resolveCatalogueCardImage(course);
    assert.equal(card.url, 'https://cdn.example/page.jpg');
    assert.equal(card.srcset, 'https://cdn.example/page-300.jpg 300w');
    assert.equal(card.originalUrl, 'https://cdn.example/page-original.jpg');
    assert.deepEqual(card.position, { x: 20, y: 80 });
});

test('page and catalogue crops stay independent when both are stored', () => {
    const course = row({
        catalogue_image_url: 'https://cdn.example/card.jpg',
        catalogue_image_attachment_id: 991,
        catalogue_image_thumbnail_path: '/thumbs/card.jpg',
        catalogue_image_position: { x: 90, y: 10 },
    });
    assert.equal(hasCustomCatalogueImage(course), true);
    const card = resolveCatalogueCardImage(course);
    const page = resolvePageCoverImage(course);
    assert.equal(card.url, 'https://cdn.example/card.jpg');
    assert.deepEqual(card.position, { x: 90, y: 10 });
    assert.equal(page.url, 'https://cdn.example/page.jpg');
    assert.deepEqual(page.position, { x: 20, y: 80 });
    assert.deepEqual(catalogueCardPosition(course), { x: 90, y: 10 });
});

test('fallback reuses the page image but keeps an independent stored card crop', () => {
    const course = row({
        catalogue_image_position: { x: 5, y: 95 },
    });
    assert.equal(hasCustomCatalogueImage(course), false);
    const card = resolveCatalogueCardImage(course);
    assert.equal(card.url, 'https://cdn.example/page.jpg');
    assert.deepEqual(card.position, { x: 5, y: 95 });
});

test('out-of-range and missing positions normalize to the 0..100 centre default', () => {
    const course = row({
        catalogue_image_url: 'https://cdn.example/card.jpg',
        catalogue_image_attachment_id: 5,
        catalogue_image_position: { x: 140, y: Number.NaN },
    });
    assert.deepEqual(resolveCatalogueCardImage(course).position, { x: 100, y: 50 });
    assert.deepEqual(
        resolveCatalogueCardImage(row({ catalogue_image_position: undefined })).position,
        { x: 20, y: 80 },
    );
});

test('clearing the catalogue identity returns to the page cover without touching it', () => {
    const before = row({
        catalogue_image_url: 'https://cdn.example/card.jpg',
        catalogue_image_attachment_id: 5,
        catalogue_image_thumbnail_path: '/thumbs/card.jpg',
        catalogue_image_position: { x: 90, y: 10 },
    });
    const cleared: Course = {
        ...before,
        catalogue_image_url: '',
        catalogue_image_attachment_id: 0,
        catalogue_image_thumbnail_path: '',
        catalogue_image_position: { x: 20, y: 80 },
    };
    assert.equal(hasCustomCatalogueImage(cleared), false);
    assert.equal(resolveCatalogueCardImage(cleared).url, 'https://cdn.example/page.jpg');
    assert.equal(cleared.image_url, 'https://cdn.example/page.jpg');
    assert.deepEqual(cleared.image_position, { x: 20, y: 80 });
});

test('a realistic backend fallback projection carries the cover URL yet stays a fallback', () => {
    const course = row({
        catalogue_image_url: 'https://cdn.example/page.jpg',
        catalogue_image_uses_cover: true,
        catalogue_image_attachment_id: 901,
        catalogue_image_thumbnail_path: '',
        catalogue_image_srcset: 'https://cdn.example/page-300.jpg 300w',
        catalogue_image_position: { x: 5, y: 95 },
    });
    assert.equal(usesCatalogueCover(course), true);
    assert.equal(hasCustomCatalogueImage(course), false);
    assert.equal(isCatalogueFallbackToPageCover(course), true);
    const card = resolveCatalogueCardImage(course);
    assert.equal(card.url, 'https://cdn.example/page.jpg');
    assert.deepEqual(card.position, { x: 5, y: 95 });
});

test('a position-only edit on a fallback projection writes an empty identity with the preserved crop', () => {
    const write = buildCatalogueImageWrite(
        {
            usesCover: true,
            imageUrl: '',
            attachmentId: 0,
            thumbnailPath: '',
            position: { x: 5, y: 93 },
        },
        7,
    );
    assert.deepEqual(write, {
        catalogue_image_url: '',
        catalogue_image_attachment_id: 0,
        catalogue_image_thumbnail_path: '',
        catalogue_image_position: { x: 5, y: 93 },
        expected_revision: 7,
    });
});

test('switching a custom image back to the fallback keeps the stored card crop, never the page crop', () => {
    const write = buildCatalogueImageWrite(
        {
            usesCover: true,
            imageUrl: '',
            attachmentId: 0,
            thumbnailPath: '',
            position: { x: 90, y: 10 },
        },
        7,
    );
    assert.equal(write.catalogue_image_url, '');
    assert.equal(write.catalogue_image_attachment_id, 0);
    assert.deepEqual(write.catalogue_image_position, { x: 90, y: 10 });
});

test('a custom projection with the flag set writes its own identity and crop', () => {
    const course = row({
        catalogue_image_url: 'https://cdn.example/card.jpg',
        catalogue_image_uses_cover: false,
        catalogue_image_attachment_id: 991,
        catalogue_image_position: { x: 90, y: 10 },
    });
    assert.equal(hasCustomCatalogueImage(course), true);
    const write = buildCatalogueImageWrite(
        {
            usesCover: false,
            imageUrl: 'https://cdn.example/card.jpg',
            attachmentId: 991,
            thumbnailPath: '',
            position: { x: 90, y: 10 },
        },
        7,
    );
    assert.equal(write.catalogue_image_url, 'https://cdn.example/card.jpg');
    assert.equal(write.catalogue_image_attachment_id, 991);
});
