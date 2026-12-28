import test from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';
import {
    constructMessageHtml,
    readMessageForEdit,
} from '../src/features/messaging/chatMessageContent.ts';
import { addQuoteHeadings } from '../src/shared/components/quoteHeading.ts';
import { RichQuote, richQuoteMarkup } from '../src/shared/components/RichQuote.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

const { window: browser } = new JSDOM('<!doctype html><body></body>');
globalThis.DOMParser ??= browser.DOMParser;
globalThis.document ??= browser.document;

// A reader's translation of the two sentences the heading is built from. Other text passes through.
const german = new Map([
    ['%s wrote:', '%s schrieb:'],
    ['Member', 'Mitglied'],
]);
let readerLanguage: 'en' | 'de' = 'en';
const i18n = installWpI18nStub();
const englishTranslate = i18n.__;
i18n.__ = (text: string, domain?: string) =>
    readerLanguage === 'de' && german.has(text)
        ? (german.get(text) as string)
        : englishTranslate(text, domain);
const inGerman = <T>(run: () => T): T => {
    readerLanguage = 'de';
    try {
        return run();
    } finally {
        readerLanguage = 'en';
    }
};

const parse = (html: string) =>
    new JSDOM(`<!doctype html><body>${html}</body>`).window.document.body;

// The English heading that was stored before this change, in the markup of a reply and of a post.
const legacyReply =
    '<div style="border-left: 4px solid #e5e7eb; padding-left: 10px; margin-bottom: 10px; font-style: italic; font-size: 0.9em;"><strong>Ann wrote:</strong><br/><p>Said</p></div>Reply';
const legacyPost =
    '<blockquote data-activity-id="7" data-author="Member" class="iarf-rich-quote"><div class="iarf-quote-header" contenteditable="false"><strong>Member</strong><span> wrote:</span></div><div class="iarf-quote-content"><p>Hi</p></div></blockquote>';

test('a reply is stored with its author and without a written heading', () => {
    const html = constructMessageHtml(
        'Reply',
        { id: 1, name: 'Ann', content: '<p>Said</p>' },
        null,
    );
    assert.doesNotMatch(html, /wrote:/);
    assert.equal(parse(html).querySelector('.iarf-chat-quote')?.getAttribute('data-author'), 'Ann');
});

test('a reply shows its heading from the author, in the reader language', () => {
    const shown = inGerman(() =>
        addQuoteHeadings(
            constructMessageHtml('Reply', { id: 1, name: 'Ann', content: '<p>Said</p>' }, null),
        ),
    );
    const body = parse(shown);
    assert.equal(body.querySelector('strong')?.textContent, 'Ann schrieb:');
    assert.equal(body.querySelector('.iarf-chat-quote p')?.textContent, 'Said');
    assert.equal(body.textContent, 'Ann schrieb:SaidReply');
});

test('a quoted name that holds markup is shown as text', () => {
    const body = parse(
        addQuoteHeadings(
            constructMessageHtml(
                '',
                { id: 1, name: 'Eve <script>x</script>', content: '<p>Hi</p>' },
                null,
            ),
        ),
    );
    assert.equal(body.querySelector('script'), null);
    assert.equal(body.querySelector('strong')?.textContent, 'Eve <script>x</script> wrote:');
});

test('a reply stored with its English heading keeps that heading and gets no second one', () => {
    const shown = inGerman(() => addQuoteHeadings(legacyReply));
    assert.equal(shown, legacyReply);
});

test('markup without a quote is returned unchanged', () => {
    assert.equal(
        addQuoteHeadings('<p>Plain <strong>text</strong></p>'),
        '<p>Plain <strong>text</strong></p>',
    );
});

test('the editor stores a quoted post with its author and without a heading', () => {
    assert.equal(
        richQuoteMarkup('<p>Hi</p>', 'Ann', 7),
        '<blockquote data-activity-id="7" data-author="Ann"><p>Hi</p></blockquote>',
    );
    assert.equal(
        richQuoteMarkup('<p>Hi</p>', '', 7),
        '<blockquote data-activity-id="7"><p>Hi</p></blockquote>',
    );
    assert.equal(
        richQuoteMarkup('<p>Hi</p>', 'Eve "<x>"', 7),
        '<blockquote data-activity-id="7" data-author="Eve &quot;&lt;x&gt;&quot;"><p>Hi</p></blockquote>',
    );
});

// A post as the editor stores it: the author is kept, the heading is not, and the text sits in its wrapper.
const storedPost =
    '<blockquote data-activity-id="7" data-author="Ann" class="iarf-rich-quote"><div class="iarf-quote-content"><p>Hi</p></div></blockquote>';

test('a quoted post shows its heading from the author, in the reader language', () => {
    const body = parse(inGerman(() => addQuoteHeadings(storedPost)));
    const header = body.querySelector('blockquote > .iarf-quote-header');
    assert.equal(header?.textContent, 'Ann schrieb:');
    assert.equal(header?.getAttribute('contenteditable'), 'false');
    assert.equal(body.querySelector('.iarf-quote-content p')?.textContent, 'Hi');
});

test('a quoted post without an author is headed Member in the reader language', () => {
    const body = parse(inGerman(() => addQuoteHeadings(richQuoteMarkup('<p>Hi</p>', '', 7))));
    assert.equal(body.querySelector('.iarf-quote-header')?.textContent, 'Mitglied schrieb:');
});

test('a quoted post stored with its heading keeps the heading it was given', () => {
    const body = parse(inGerman(() => addQuoteHeadings(legacyPost)));
    assert.equal(body.querySelectorAll('.iarf-quote-header').length, 1);
    assert.equal(body.querySelector('.iarf-quote-header')?.textContent, 'Member wrote:');
});

test('the editor serialises a quote without its heading', () => {
    const config = RichQuote.config as unknown as {
        renderHTML: (this: unknown, props: unknown) => unknown[];
    };
    const rendered = config.renderHTML.call(
        { options: { HTMLAttributes: {} } },
        { node: { attrs: { authorName: 'Ann' } }, HTMLAttributes: { 'data-author': 'Ann' } },
    );
    const markup = JSON.stringify(rendered);
    assert.doesNotMatch(markup, /wrote:|iarf-quote-header/);
    assert.match(markup, /"data-author":"Ann"/);
});

test('the editor draws the heading of a quote and keeps it in step with the author', () => {
    type FakeNode = { type: object; attrs: { authorName?: string | null } };
    type FakeView = {
        dom: HTMLElement;
        contentDOM: HTMLElement;
        update: (node: FakeNode) => boolean;
    };
    const config = RichQuote.config as unknown as {
        addNodeView: (this: unknown) => (props: { node: FakeNode }) => FakeView;
    };
    const type = { name: 'richQuote' };
    const view = config.addNodeView.call({})({ node: { type, attrs: { authorName: 'Ann' } } });

    assert.equal(view.dom.querySelector(':scope > .iarf-quote-header strong')?.textContent, 'Ann');
    assert.equal(view.contentDOM.className, 'iarf-quote-content');
    assert.equal(view.dom.lastElementChild, view.contentDOM);

    assert.equal(view.update({ type, attrs: { authorName: 'Eve' } }), true);
    assert.equal(view.dom.querySelectorAll('.iarf-quote-header').length, 1);
    assert.equal(view.dom.querySelector('.iarf-quote-header strong')?.textContent, 'Eve');
    assert.equal(view.update({ type: { name: 'paragraph' }, attrs: {} }), false);
});

test('a reply read back for editing keeps its author and its own bold text', () => {
    const stored = constructMessageHtml(
        'Reply',
        { id: 1, name: 'Ann', content: '<p><strong>Bold</strong> said</p>' },
        null,
    );
    const edit = readMessageForEdit(stored, false);
    assert.equal(edit.text, 'Reply');
    assert.equal(edit.replyingTo?.name, 'Ann');
    assert.equal(edit.replyingTo?.content, '<p><strong>Bold</strong> said</p>');
});

test('a reply stored with its English heading is read back as before', () => {
    const edit = readMessageForEdit(legacyReply, false);
    assert.equal(edit.text, 'Reply');
    assert.equal(edit.replyingTo?.name, 'Ann');
    assert.equal(edit.replyingTo?.content, '<p>Said</p>');
});
