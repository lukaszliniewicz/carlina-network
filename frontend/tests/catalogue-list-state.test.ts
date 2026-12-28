import assert from 'node:assert/strict';
import test from 'node:test';
import { catalogueListState } from '../src/features/lms/pages/CourseCatalog/catalogueListState.ts';

// The query's flags as React Query gives them: isLoadingError is set only when no list is held.

test('a first load still in progress is not an answer', () => {
    assert.equal(catalogueListState({ isLoading: true, isLoadingError: false }), 'loading');
});

test('a first load that failed is not an answer, so no "No courses" is said', () => {
    const state = catalogueListState({ isLoading: false, isLoadingError: true });
    assert.equal(state, 'failed');
    assert.notEqual(state, 'answered');
});

test('a list that came back is an answer, even an empty one', () => {
    assert.equal(catalogueListState({ isLoading: false, isLoadingError: false }), 'answered');
});

test('a failed refresh keeps the list in view', () => {
    // A refresh that fails after a list was loaded leaves isLoadingError false.
    assert.equal(catalogueListState({ isLoading: false, isLoadingError: false }), 'answered');
});
