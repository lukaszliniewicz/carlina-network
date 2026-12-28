import assert from 'node:assert/strict';
import test from 'node:test';
import { QueryClient, type Query, type QueryFunction, type QueryKey } from '@tanstack/query-core';
import {
    courseDetailQueryScope,
    courseLocalizationQueryScope,
} from '../src/features/lms/query/courseQueryScopes.ts';

function query(queryKey: QueryKey, data?: unknown): Query {
    return { queryKey, state: { data } } as unknown as Query;
}

test('course detail scope matches ID aliases, exact slug aliases, and cached ID aliases', () => {
    const scope = courseDetailQueryScope(42);
    const slugScope = courseDetailQueryScope(42, 'forty-two');

    assert.equal(scope.predicate(query(['lms-course', 42])), true);
    assert.equal(scope.predicate(query(['lms-course', '42'])), true);
    assert.equal(slugScope.predicate(query(['lms-course', 'forty-two'])), true);
    assert.equal(slugScope.predicate(query(['lms-course', 'Forty-Two'])), false);
    assert.equal(courseDetailQueryScope(42, '').predicate(query(['lms-course', ''])), false);
    assert.equal(scope.predicate(query(['lms-course', 'route-slug'], { id: 42 })), true);
    assert.equal(scope.predicate(query(['lms-course', 42, 'site-default', true, false])), true);
});

test('course detail scope accepts only scalar IDs from non-array cached data', () => {
    const scope = courseDetailQueryScope(42);
    const arrayWithId = Object.assign([], { id: 42 });

    assert.equal(scope.predicate(query(['lms-course', 'route-slug'], { id: 42 })), true);
    assert.equal(scope.predicate(query(['lms-course', 'route-slug'], { id: '42' })), true);
    assert.equal(scope.predicate(query(['lms-course', 'route-slug'], arrayWithId)), false);
    assert.equal(
        scope.predicate(query(['lms-course', 'route-slug'], { id: { value: 42 } })),
        false,
    );
    assert.equal(scope.predicate(query(['lms-course', 'route-slug'], null)), false);
});

test('course detail scope rejects other namespaces and malformed key identifiers', () => {
    const scope = courseDetailQueryScope(42);
    const objectIdentifier = { toString: () => '42' };

    assert.equal(scope.predicate(query(['other-course', 42])), false);
    assert.equal(scope.predicate(query(['other-course', 'route-slug'], { id: 42 })), false);
    assert.equal(scope.predicate(query(['lms-course-localizations', 42])), false);
    assert.equal(scope.predicate(query([null, 42])), false);
    assert.equal(scope.predicate(query(['lms-course', null])), false);
    assert.equal(scope.predicate(query(['lms-course', undefined])), false);
    assert.equal(scope.predicate(query(['lms-course', objectIdentifier])), false);
});

test('invalid course IDs fail closed for both scopes', () => {
    const invalidIds: unknown[] = [
        null,
        undefined,
        '42',
        {},
        0,
        -1,
        1.5,
        Number.NaN,
        Number.POSITIVE_INFINITY,
        Number.NEGATIVE_INFINITY,
    ];

    for (const invalidId of invalidIds) {
        const detailScope = courseDetailQueryScope(invalidId as number);
        const localizationScope = courseLocalizationQueryScope(invalidId as number);

        assert.equal(detailScope.predicate(query(['lms-course', 42], { id: 42 })), false);
        assert.equal(
            localizationScope.predicate(query(['lms-course-localizations', 42, 'pl'])),
            false,
        );
    }
});

test('localization scope matches a course and an exact optional language', () => {
    const polishScope = courseLocalizationQueryScope(42, 'pl');
    const allLanguagesScope = courseLocalizationQueryScope(42);

    assert.equal(polishScope.predicate(query(['lms-course-localizations', 42, 'pl'])), true);
    assert.equal(polishScope.predicate(query(['lms-course-localizations', '42', 'pl'])), true);
    assert.equal(polishScope.predicate(query(['lms-course-localizations', 42, 'de'])), false);
    assert.equal(polishScope.predicate(query(['lms-course-localizations', null, 'pl'])), false);
    assert.equal(
        polishScope.predicate(query(['lms-course-localizations', { toString: () => '42' }, 'pl'])),
        false,
    );
    assert.equal(polishScope.predicate(query(['lms-course-localizations', 43, 'pl'])), false);
    assert.equal(allLanguagesScope.predicate(query(['lms-course-localizations', 42, 'pl'])), true);
    assert.equal(allLanguagesScope.predicate(query(['lms-course-localizations', 42, 'de'])), true);
    assert.equal(
        allLanguagesScope.predicate(query(['other-course-localizations', 42, 'pl'])),
        false,
    );
});

test('real QueryClient invalidation refetches scoped variants without collapsing keys', async () => {
    type QueryData = { key: string };

    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const queryCalls = new Map<string, number>();
    const countedQueryFn: QueryFunction<QueryData> = async ({ queryKey }) => {
        const key = JSON.stringify(queryKey);
        queryCalls.set(key, (queryCalls.get(key) ?? 0) + 1);
        return { key };
    };

    const detailVariants: QueryKey[] = [
        ['lms-course', 31],
        ['lms-course', 31, 'site-default', true, false],
        ['lms-course', 31, 'site-default', false, false],
        ['lms-course', 31, 'site-default', true, true],
        ['lms-course', 32, 'site-default', true, false],
    ];
    const localizationVariants: QueryKey[] = [
        ['lms-course-localizations', 31, 'pl'],
        ['lms-course-localizations', 31, 'de'],
        ['lms-course-localizations', 32, 'pl'],
    ];
    const seededKeys = [...detailVariants, ...localizationVariants];
    const keyString = (key: QueryKey) => JSON.stringify(key);

    client.setQueryDefaults(['lms-course'], {
        queryFn: countedQueryFn,
        staleTime: Infinity,
    });
    client.setQueryDefaults(['lms-course-localizations'], {
        queryFn: countedQueryFn,
        staleTime: Infinity,
    });

    try {
        for (const queryKey of seededKeys) {
            client.setQueryData(queryKey, { key: keyString(queryKey) });
        }

        await client.invalidateQueries({
            ...courseDetailQueryScope(31),
            refetchType: 'all',
        });
        for (const queryKey of detailVariants) {
            const expectedCalls = queryKey[1] === 31 ? 1 : 0;
            assert.equal(queryCalls.get(keyString(queryKey)) ?? 0, expectedCalls);
        }
        for (const queryKey of localizationVariants) {
            assert.equal(queryCalls.get(keyString(queryKey)) ?? 0, 0);
        }

        await client.invalidateQueries({
            ...courseLocalizationQueryScope(31, 'pl'),
            refetchType: 'all',
        });
        await client.invalidateQueries({
            ...courseLocalizationQueryScope(31),
            refetchType: 'all',
        });

        assert.equal(queryCalls.get(keyString(localizationVariants[0])) ?? 0, 2);
        assert.equal(queryCalls.get(keyString(localizationVariants[1])) ?? 0, 1);
        assert.equal(queryCalls.get(keyString(localizationVariants[2])) ?? 0, 0);

        const cachedQueries = client.getQueryCache().getAll();
        assert.equal(cachedQueries.length, seededKeys.length);
        assert.deepEqual(
            cachedQueries.map((cachedQuery) => keyString(cachedQuery.queryKey)).sort(),
            seededKeys.map(keyString).sort(),
        );
        for (const queryKey of seededKeys) {
            assert.deepEqual(client.getQueryData(queryKey), { key: keyString(queryKey) });
        }
    } finally {
        client.clear();
    }
});
