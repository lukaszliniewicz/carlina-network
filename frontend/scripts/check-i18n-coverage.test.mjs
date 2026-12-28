import assert from 'node:assert/strict';
import test from 'node:test';
import { countSource, evaluateCoverage, isOutOfScope } from './check-i18n-coverage.mjs';

const config = {
    messageCalls: [
        'alert',
        'confirm',
        'notify',
        'setError',
        'toast',
        'toast.error',
        'toast.success',
        'window.alert',
        'window.confirm',
    ],
    outOfScope: [],
    baseline: {},
};

const count = (filename, source) => countSource(filename, source, config).total;
const categories = (filename, source) => countSource(filename, source, config).categories;

test('counts JSX text with at least two letters', () => {
    assert.equal(count('src/example.tsx', 'export const A = () => <p>Hello there</p>;'), 1);
    assert.equal(
        count(
            'src/example.tsx',
            "export const A = () => <p>{__('Hello there', 'iarf-network')}</p>;",
        ),
        0,
    );
    assert.equal(count('src/example.tsx', 'export const A = () => <p>1 – 2</p>;'), 0);
});

test('counts listed and suffixed attribute names but never class names', () => {
    assert.equal(
        count('src/example.tsx', 'export const A = () => <button aria-label="Close dialog" />;'),
        1,
    );
    assert.equal(
        count('src/example.tsx', 'export const A = () => <Button saveLabel="Save changes" />;'),
        1,
    );
    assert.equal(
        count('src/example.tsx', 'export const A = () => <Panel emptyMessage="Nothing here" />;'),
        1,
    );
    assert.equal(
        count('src/example.tsx', 'export const A = () => <Button inputClassName="p-2" />;'),
        0,
    );
    assert.equal(count('src/example.tsx', 'export const A = () => <img src="/x" alt="" />;'), 0);
    assert.equal(
        count(
            'src/example.tsx',
            "export const A = () => <input placeholder={__('Search', 'iarf-network')} />;",
        ),
        0,
    );
});

test('counts every translatable branch without entering call arguments', () => {
    assert.equal(
        count(
            'src/example.tsx',
            'export const A = () => <input placeholder={cond ? "Search members" : "Find"} />;',
        ),
        2,
    );
    assert.equal(
        count(
            'src/example.tsx',
            "export const A = () => <p>{cond ? __('Open now') : 'Closed'}</p>;",
        ),
        1,
    );
    assert.equal(
        count('src/example.tsx', "export const A = () => <p>{ready && 'Ready to send'}</p>;"),
        1,
    );
    assert.equal(
        count('src/example.tsx', "export const A = () => <p>{name || 'Unnamed member'}</p>;"),
        1,
    );
    assert.equal(
        count('src/example.tsx', "export const A = () => <p>{name ?? 'Unnamed member'}</p>;"),
        1,
    );
    assert.equal(
        count('src/example.tsx', 'export const A = () => <p>{(cond ? "Open" : "Closed")}</p>;'),
        2,
    );
});

test('counts message-shaped object properties with sentence-like values', () => {
    assert.equal(
        count('src/example.ts', 'confirm({ title: "Delete this post?", confirmLabel: "Delete" });'),
        2,
    );
    assert.equal(count('src/example.ts', 'const x = { label: "members" };'), 0);
    assert.equal(count('src/example.ts', 'const { label } = props;'), 0);
    assert.equal(count('src/example.ts', 'const x = { badge: "New" };'), 1);
    assert.equal(count('src/example.ts', 'const x = { agenda: "Agenda" };'), 0);
    assert.equal(count('src/example.ts', 'const x = { note: "okay" };'), 0);
});

test('counts templates with substitutions only when the static text reads as a sentence', () => {
    assert.equal(count('src/example.ts', 'const x = { title: `${count} members` };'), 1);
    assert.equal(
        count('src/example.tsx', 'export const A = () => <p>{`${count} members`}</p>;'),
        1,
    );
    assert.equal(
        count('src/example.tsx', 'export const A = () => <Input label={`${count} members`} />;'),
        1,
    );
    assert.equal(count('src/example.tsx', 'const x = `${count}members`;'), 0);
    assert.equal(
        categories('src/example.ts', 'const x = { title: `${count} members` };').templates,
        1,
    );
});

test('counts conditional and literal JSX child expressions', () => {
    assert.equal(count('src/example.tsx', "export const A = () => <p>{'Save'}</p>;"), 1);
    assert.equal(
        count('src/example.tsx', "export const A = () => <p>{cond ? 'Open' : 'Closed'}</p>;"),
        2,
    );
    assert.equal(
        categories('src/example.tsx', "export const A = () => <p>{'Save'}</p>;").childExpressions,
        1,
    );
});

test('counts literal message calls and ignores dynamic ones', () => {
    assert.equal(count('src/example.ts', "toast.error('Could not save');"), 1);
    assert.equal(count('src/example.ts', 'toast.error(message);'), 0);
    assert.equal(count('src/example.ts', "notify('Saved');"), 1);
    assert.equal(count('src/example.ts', 'notify();'), 0);
    assert.equal(count('src/example.ts', 'confirm("Delete this post?");'), 1);
    assert.equal(count('src/example.ts', 'window.alert("Upload failed.");'), 1);
});

test('counts DOM text writes and document titles in components too', () => {
    assert.equal(count('src/example.ts', "node.textContent = 'Saved';"), 1);
    assert.equal(count('src/example.tsx', "node.textContent = 'Saved';"), 1);
    assert.equal(
        count('src/example.tsx', "button.textContent = copied ? 'Copied' : 'Copy unavailable';"),
        2,
    );
    assert.equal(count('src/example.tsx', 'node.textContent = value;'), 0);
    assert.equal(count('src/example.tsx', "el.setAttribute('title', 'Open menu');"), 1);
    assert.equal(count('src/example.tsx', "el.setAttribute('aria-label', 'Open menu');"), 1);
    assert.equal(count('src/example.ts', "el.setAttribute('data-title', 'Open menu');"), 0);
    assert.equal(count('src/example.ts', "document.title = 'Member profile';"), 1);
    assert.equal(count('src/example.tsx', "document.title = mode ? 'Inbox' : 'Sent';"), 2);
    assert.equal(count('src/example.tsx', 'document.title = value;'), 0);
    assert.equal(categories('src/example.tsx', 'document.title = `${name} · IARF`;').templates, 1);
});

test('ignores ARIA state, CSS and markup-only text', () => {
    assert.equal(count('src/example.ts', "el.setAttribute('aria-hidden', 'true');"), 0);
    assert.equal(count('src/example.ts', "el.setAttribute('aria-controls', 'site-sidebar');"), 0);
    assert.equal(count('src/example.ts', "el.setAttribute('aria-roledescription', 'slide');"), 1);
    assert.equal(
        count(
            'src/example.ts',
            "const x = { badge: 'bg-blue-100 text-blue-700 border-blue-200' };",
        ),
        0,
    );
    assert.equal(count('src/example.ts', "const x = { badge: 'Self-paced course' };"), 1);
    assert.equal(
        count(
            'src/example.tsx',
            'export const A = () => <style>{`@keyframes shrink { from { width: 100%; } }`}</style>;',
        ),
        0,
    );
    assert.equal(
        count(
            'src/example.ts',
            'const x = { message: `<svg viewBox="0 0 24 24"><path d="m3 7"></path></svg>` };',
        ),
        0,
    );
    assert.equal(
        count('src/example.ts', 'const x = { message: `<strong>Saved</strong> just now` };'),
        1,
    );
});

test('matches the configured out-of-scope globs', () => {
    const patterns = [
        'src/features/lms/pages/CourseWizard/**',
        'src/features/directory/pages/Admin*.tsx',
    ];
    assert.equal(isOutOfScope('src/features/lms/pages/CourseWizard/index.tsx', patterns), true);
    assert.equal(isOutOfScope('src/features/directory/pages/AdminMembers.tsx', patterns), true);
    assert.equal(isOutOfScope('src/features/directory/pages/MemberTours.tsx', patterns), false);
    assert.equal(isOutOfScope('src/features/lms/pages/CourseView/index.tsx', patterns), false);
});

test('fails only for in-scope files above their baseline', () => {
    const scoped = {
        ...config,
        outOfScope: ['src/features/lms/**'],
        baseline: { 'src/App.tsx': 1, 'src/Old.tsx': 3 },
    };
    const result = evaluateCoverage(
        new Map([
            ['src/App.tsx', 2],
            ['src/New.tsx', 1],
            ['src/Old.tsx', 1],
            ['src/features/lms/page.tsx', 9],
        ]),
        scoped,
    );
    assert.deepEqual(
        result.increased.map(([file]) => file),
        ['src/App.tsx', 'src/New.tsx'],
    );
    assert.deepEqual(
        result.outOfScope.map(([file]) => file),
        ['src/features/lms/page.tsx'],
    );
    assert.deepEqual(
        result.decreased.map(([file]) => file),
        ['src/Old.tsx'],
    );
});
