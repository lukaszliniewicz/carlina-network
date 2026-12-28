import assert from 'node:assert/strict';
import path from 'node:path';
import { before, beforeEach, test } from 'node:test';
import { build } from 'esbuild';

const root = path.resolve(import.meta.dirname, '..');
let bundle, find;
/** What the server answers, and what was asked of it. */
const site = { targets: [], teaches: false, asked: [] };
globalThis.mentionSite = site;

before(async () => {
    const stubs = {
        '@/api': `export default {get:async(url,config)=>{const site=globalThis.mentionSite;site.asked.push(url);
            if(url.includes('courses/'))return {data:{is_instructor:site.teaches}};
            return {data:[{id:3,name:'Pola Nowak',mention_name:'pola',asked:config.params}]}}};`,
        '@/api/directory': `export const getDirectorySchema=async()=>{const site=globalThis.mentionSite;site.asked.push('schema');
            if(site.targets===null)throw Error('Unavailable');return {mention_targets:site.targets}};`,
        '@/shared/i18n/wordpress': `export const __=(text)=>text;`,
        '@/shared/i18n/countryNames': `export const countryName=(name)=>name==='Germany'?'Deutschland':name;`,
    };
    const result = await build({
        entryPoints: [path.join(root, 'src/shared/components/mentionItems.ts')],
        bundle: true,
        write: false,
        format: 'esm',
        plugins: [
            {
                name: 'site',
                setup(b) {
                    b.onResolve({ filter: /^@\// }, ({ path: name }) => ({
                        path: name,
                        namespace: 'site',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'site' }, ({ path: name }) => ({
                        contents: stubs[name],
                    }));
                },
            },
        ],
    });
    bundle = result.outputFiles[0].text;
});

/** A fresh page: groups and course rights are remembered for as long as one is open. */
async function visit(pathname, administrator) {
    globalThis.window = {
        location: { pathname },
        IARF_Settings: { is_site_admin: administrator },
    };
    const source = `${bundle}\n// ${pathname} ${administrator} ${Math.random()}`;
    ({ findMentionItems: find } = await import(
        `data:text/javascript;base64,${Buffer.from(source).toString('base64')}`
    ));
}
const ids = async (query, actions = {}) => (await find(query, actions)).map(({ id }) => id);

beforeEach(() => {
    site.targets = [
        { id: 'country:Germany', label: 'Germany', kind: 'country', icon: 'globe' },
        { id: 'country:Poland', label: 'Poland', kind: 'country', icon: 'globe' },
        { id: 'org:Polar', label: 'Polar Circle', kind: 'org', icon: 'building' },
        { id: 'badge:individual', label: 'Individual members', kind: 'badge', icon: 'user' },
        ...Array.from({ length: 8 }, (_, index) => ({
            id: `chapter:Hill ${index}`,
            label: `Hill ${index}`,
            kind: 'chapter',
            icon: 'users',
        })),
    ];
    site.teaches = false;
    site.asked = [];
});

test('administrators find the groups the directory is set up with, in their own language', async () => {
    await visit('/network', true);
    assert.deepEqual(await ids('pol'), ['country:Poland', 'org:Polar', 'pola']);
    assert.deepEqual(await ids('deutsch'), ['country:Germany', 'pola']);
    assert.deepEqual(await ids('individual'), ['badge:individual', 'pola']);
    assert.equal((await ids('hill')).length, 6, 'five of a kind and one member');
    assert.equal(site.asked.filter((url) => url === 'schema').length, 1);
});

test('nobody else is offered groups, or asks for them', async () => {
    await visit('/network', false);
    assert.deepEqual(await ids('pol'), ['pola']);
    assert.equal(site.asked.includes('schema'), false);
});

test('a failed read is tried again with the next letter', async () => {
    await visit('/network', true);
    const { targets } = site;
    site.targets = null;
    assert.deepEqual(await ids('pol'), ['pola']);
    site.targets = targets;
    assert.deepEqual(await ids('pol'), ['country:Poland', 'org:Polar', 'pola']);
});

test('a bare @ shows what the page allows and fetches no members', async () => {
    await visit('/network/groups/4', true);
    const actions = { enableNotificationAudience: true, onSubjectCommand() {} };
    assert.deepEqual(await ids('', actions), ['only', 'except', 'subject', 'group', 'everyone']);
    assert.deepEqual(site.asked, []);
    await visit('/network/groups/4', false);
    assert.deepEqual(await ids(''), ['group']);
});

test('course participants are offered to those who teach the course', async () => {
    await visit('/courses/12', false);
    assert.equal((await ids('cour')).includes('course:participants'), false);
    site.teaches = true;
    await visit('/courses/12', false);
    assert.equal((await ids('cour')).includes('course:participants'), true);
    await ids('course');
    assert.equal(site.asked.filter((url) => url.includes('courses/12')).length, 2);
});
