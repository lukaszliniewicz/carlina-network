import assert from 'node:assert/strict';
import test from 'node:test';
import { ensureSearchTokens } from '../src/search/searchTokens.ts';

const TOKEN_HREF = 'https://example.test/plugins/iarf-network/inc/appearance-v1/tokens.css';

/** A page with the given resolved tokens and sheets; `added` records what the dialog loaded. */
function fakePage(tokens: Record<string, string>, sheets: string[] = []) {
    const added: string[] = [];
    return {
        added,
        page: {
            readToken: (name: string) => tokens[name] ?? '',
            hasTokenSheet: () => sheets.length > 0,
            addTokenSheet: (href: string) => {
                added.push(href);
                sheets.push(href);
            },
        },
    };
}

test('a page whose theme already resolves the tokens gets no sheet', () => {
    const { added, page } = fakePage({ '--iarf-appearance-link': '#1d4ed8' });
    assert.equal(ensureSearchTokens(TOKEN_HREF, page), false);
    assert.deepEqual(added, []);
});

test('a page without the tokens gets the sheet once', () => {
    const { added, page } = fakePage({});
    assert.equal(ensureSearchTokens(TOKEN_HREF, page), true);
    assert.equal(ensureSearchTokens(TOKEN_HREF, page), false);
    assert.deepEqual(added, [TOKEN_HREF]);
});

test('a blank token counts as missing', () => {
    const { added, page } = fakePage({ '--iarf-appearance-link': '   ' });
    assert.equal(ensureSearchTokens(TOKEN_HREF, page), true);
    assert.deepEqual(added, [TOKEN_HREF]);
});

test('no sheet is added without a token address', () => {
    const { added, page } = fakePage({});
    assert.equal(ensureSearchTokens(undefined, page), false);
    assert.deepEqual(added, []);
});
