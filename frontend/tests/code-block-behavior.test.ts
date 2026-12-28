import assert from 'node:assert/strict';
import test from 'node:test';
import {
    commonCodeLanguages,
    normalizeCodeLanguage,
} from '../src/shared/components/codeBlockContent.ts';

test('code language normalization keeps safe arbitrary labels round-trippable', () => {
    assert.equal(normalizeCodeLanguage(' foo.bar '), 'foo.bar');
    assert.equal(normalizeCodeLanguage('shell/bash'), 'shell/bash');
    assert.equal(normalizeCodeLanguage('c++'), 'c++');
    assert.equal(normalizeCodeLanguage(''), null);
});

test('code language normalization rejects HTML, CSS, and control syntax', () => {
    assert.equal(normalizeCodeLanguage('<img src=x onerror=alert(1)>'), null);
    assert.equal(normalizeCodeLanguage('javascript:alert(1)'), null);
    assert.equal(normalizeCodeLanguage('foo; color:red'), null);
    assert.equal(normalizeCodeLanguage('foo" onmouseover="alert(1)'), null);
});

test('code language choices list the common languages in a fixed order', () => {
    // The labels are translated through window.wp.i18n, which only exists in the app.
    const scope = globalThis as unknown as { window?: unknown };
    const previousWindow = scope.window;
    scope.window = { wp: { i18n: { __: (text: string) => text } } };
    try {
        const languages = commonCodeLanguages();
        assert.deepEqual(
            languages.map((language) => language.value),
            ['', 'json', 'javascript', 'typescript', 'php', 'css', 'html', 'shell', 'sql', 'yaml'],
        );
        assert.equal(languages[0]?.label, 'Plain text');
        assert.equal(
            languages.find((language) => language.value === 'shell')?.label,
            'Shell / Bash',
        );
    } finally {
        if (previousWindow === undefined) delete scope.window;
        else scope.window = previousWindow;
    }
});
