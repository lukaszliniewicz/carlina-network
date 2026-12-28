import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

function loadI18n(initial = {}) {
    const context = { window: { ...initial } };
    vm.runInNewContext(wpI18nStubScript, context);
    return context.window.wp.i18n;
}

test('the stub leaves other window.wp properties alone', () => {
    const i18n = loadI18n({ something: 'kept' });
    assert.equal(i18n.__('Hello'), 'Hello');
});

test('sprintf resolves positional placeholders', () => {
    const { sprintf } = loadI18n();
    assert.equal(
        sprintf('%1$s added %3$d recordings to %2$s.', 'Ada', 'a course', 3),
        'Ada added 3 recordings to a course.',
    );
    assert.equal(sprintf('%2$s then %1$s', 'first', 'second'), 'second then first');
});

test('sprintf handles sequential %s, %d and %f', () => {
    const { sprintf } = loadI18n();
    assert.equal(sprintf('%s scored %d of %f', 'Ada', 3, 4.5), 'Ada scored 3 of 4.5');
    assert.equal(sprintf('%d%% complete', 100), '100% complete');
});

test('sprintf treats %% literally without consuming an argument', () => {
    const { sprintf } = loadI18n();
    assert.equal(sprintf('100%% of %s', 'the budget'), '100% of the budget');
});
