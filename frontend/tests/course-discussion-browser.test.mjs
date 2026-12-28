import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, mkdir } from 'node:fs/promises';
import path from 'node:path';
import { tmpdir } from 'node:os';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import { course as courseFixture } from './helpers/course-timezone-fixture.mjs';
import { collectStaticAssets } from '../scripts/bundle-report.mjs';
const root = path.resolve(import.meta.dirname, '..');
let directory, server, origin, browser;
const apiFixture = `
const call=(kind,...args)=>window.fixtureCall(kind,...args);
export const getCourse=(id)=>call('course',id);
export const getCourseActivity=(id,options)=>call('activity',id,options);
export const getCourseText=()=>{throw new Error('Unexpected course-text call')};
export const getLmsSettings=()=>Promise.resolve({});
export const getContentLanguages=()=>Promise.resolve([]);
export const getCourseWork=()=>{throw new Error('Unexpected course-work call')};
export const getOccurrenceActivities=()=>{throw new Error('Unexpected session-activities call')};
export const getSyllabusActivities=()=>{throw new Error('Unexpected session-activities call')};
export const getLearningRecord=()=>{throw new Error('Unexpected learning-record call')};
export const enrollCourse=()=>{throw new Error('Unexpected enrollment')};
export const updateCourseProgress=()=>{throw new Error('Unexpected progress')};
export const claimCourseTranslationInvitation=()=>{throw new Error('Unexpected invitation')};
export default {post:(route,payload)=>call('post',route,payload)};
`;
const composerFixture = `import React,{useState} from 'react';
export default function Composer({isOpen,onPost,onClose,title,isPosting}){
 const [text,setText]=useState('');if(!isOpen)return null;
 const input=()=>({content:text,tags:['fixture'],title:'Subject',notification_subject:'Notice',notification_audience:{mode:'all',user_ids:[]},attachments:[]});
 const send=()=>{window.pendingPost=onPost(input()).then(()=>{window.postSettled='success'},()=>{window.postSettled='failure'});};
 return <section aria-label={title}><textarea aria-label="Draft" value={text} onChange={e=>setText(e.target.value)}/><button disabled={isPosting} onClick={send}>Send fixture post</button><button onClick={()=>{const execute=onPost;const data=input();window.preparedPost=()=>execute(data);}}>Prepare fixture post</button><button onClick={onClose}>Close fixture composer</button></section>;
}`;
const leafNames = new Set([
    'CourseResourcesPanel',
    'CourseLanguageDialog',
    'CourseStudents',
    'MaterialCard',
    'CourseNotifications',
    'CourseContributorProfiles',
    'CourseCover',
    'CourseTextQuickEdit',
    'CoursePreviewAccessPanel',
    'CourseCalendarHeaderButton',
    'PendingEditorDialog',
    'CourseRecordingDialog',
    'ResponsiveNavigationMenu',
    'LocalizedMediaPlayer',
    'CourseWorkPanel',
    'LearningRecordPanel',
]);
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-course-discussion-'));
    const plugins = [
        {
            name: 'controlled-collaborators',
            setup(b) {
                b.onResolve({ filter: /^@\/api$/ }, () => ({ path: 'api', namespace: 'fixture' }));
                b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                    path: 'feedback',
                    namespace: 'fixture',
                }));
                b.onResolve({ filter: /.*/ }, (args) => {
                    const name = path.basename(args.path);
                    if (name === 'LazyPostUpdateModal')
                        return { path: 'composer', namespace: 'fixture' };
                    if (name === 'ActivityItem')
                        return { path: 'activity-card', namespace: 'fixture' };
                    if (leafNames.has(name)) return { path: name, namespace: 'fixture' };
                });
                b.onLoad({ filter: /.*/, namespace: 'fixture' }, (args) => ({
                    loader: 'tsx',
                    resolveDir: root,
                    contents:
                        args.path === 'api'
                            ? apiFixture
                            : args.path === 'feedback'
                              ? `export const toast={error:m=>window.toasts.push(m),success:m=>window.toasts.push(m),warning:m=>window.toasts.push(m)};`
                              : args.path === 'composer'
                                ? composerFixture
                                : args.path === 'activity-card'
                                  ? `import React from 'react';export default function Card({item,readOnly}){return <article data-testid="discussion-post" data-read-only={readOnly?'yes':'no'}>{item.content?.rendered}</article>}`
                                  : `import React from 'react';export function SessionActivities(){return null};export function CourseLanguageLoading(){return null};export function CourseLanguageFailure(){return null};export default function Leaf(){return null;}`,
                }));
                if (process.env.IARF_COURSE_DISCUSSION_BASELINE)
                    b.onLoad({ filter: /CourseView\/index\.tsx$/ }, async (args) => ({
                        loader: 'tsx',
                        resolveDir: path.dirname(args.path),
                        contents: await readFile(
                            process.env.IARF_COURSE_DISCUSSION_BASELINE,
                            'utf8',
                        ),
                    }));
            },
        },
    ];
    await build({
        bundle: true,
        minify: true,
        format: 'esm',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        outfile: path.join(directory, 'main.js'),
        plugins,
        stdin: {
            resolveDir: root,
            loader: 'tsx',
            contents: `
 import React from 'react';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import{MemoryRouter,Routes,Route,useNavigate}from'react-router';import CourseView from './src/features/lms/pages/CourseView/index.tsx';import{RouteLoadingSessionProvider}from'./src/shared/components/RouteLoadingSessionProvider';
 const q=new QueryClient({defaultOptions:{queries:{retry:false,refetchOnWindowFocus:false},mutations:{retry:false}}});const invalidate=q.invalidateQueries.bind(q);q.invalidateQueries=(filters,...args)=>{window.invalidations.push(filters.queryKey);return invalidate(filters,...args);};
 function App(){const navigate=useNavigate();window.goTo=(id,tab='discussion')=>navigate('/courses/'+id+'/'+tab+'?lang=en');return <Routes><Route path="/courses/:id/:tab?" element={<CourseView/>}/></Routes>};
 createRoot(document.getElementById('root')).render(<QueryClientProvider client={q}><RouteLoadingSessionProvider><MemoryRouter initialEntries={['/courses/1/discussion?lang=en']}><App/></MemoryRouter></RouteLoadingSessionProvider></QueryClientProvider>);
 `,
        },
    });
    const manifest = JSON.parse(
        await readFile(path.join(root, 'dist/.vite/manifest.json'), 'utf8'),
    );
    const styles = collectStaticAssets(manifest, 'index.html').css;
    const styleSources = new Map(
        await Promise.all(
            styles.map(async (asset) => [asset, await readFile(path.join(root, 'dist', asset))]),
        ),
    );
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
            if (url.pathname === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            const asset = styles.find((p) => url.pathname === '/' + p);
            if (asset) {
                res.setHeader('Content-Type', 'text/css');
                res.end(styleSources.get(asset));
                return;
            }
            if (url.pathname !== '/') {
                res.writeHead(404).end();
                return;
            }
            const course = {
                ...courseFixture,
                syllabus: [],
                type: 'self-paced',
                capabilities: {
                    ...courseFixture.capabilities,
                    can_join_discussion: true,
                    can_view_participants: false,
                },
                available_languages: [],
            };
            res.setHeader('Content-Type', 'text/html');
            res.end(`<!doctype html><html lang="en"><head>${styles.map((p) => `<link rel="stylesheet" href="/${p}">`).join('')}</head><body><div class="iarf-network" data-iarf-app="network" id="root"></div><script>
  ${wpI18nStubScript}
  window.IARF_Settings={app_root:'/network',user_id:7,locale:'en',approval_status:'approved',timezone:'UTC',capabilities:{actions:{}}};
  window.invalidations=[];window.toasts=[];window.calls=[];window.posts=[];window.postSettled=null;window.holdFeed=false;window.deny=false;window.readOnly=false;
  window.fixtureCall=(kind,...args)=>{window.calls.push({kind,args});if(kind==='course'){const id=Number(args[0]);return Promise.resolve({...${JSON.stringify(course)},id,slug:String(id),title:'Fixture course '+id,capabilities:{...${JSON.stringify(course.capabilities)},can_read_discussion:!window.deny,can_join_discussion:!window.deny&&!window.readOnly}});}if(kind==='activity'){const [id,{page,type}]=args;const announced=[1,2].map((n)=>({id:Number(id)*100+n*20,action:'Title',content:{rendered:'Course '+id+' post '+n+'-0'},iarf_activity_tags:['type:announcement']}));if(type==='announcement')return Promise.resolve({activities:announced,has_more:false});const rows=Array.from({length:page===1?20:2},(_,i)=>({id:Number(id)*100+page*20+i,action:'Title',content:{rendered:'Course '+id+' post '+page+'-'+i},iarf_activity_tags:i===0?['type:announcement']:['type:discussion']}));const feed={activities:rows,has_more:page===1};return window.holdFeed&&Number(id)===2?new Promise(resolve=>{window.releaseFeed=()=>resolve(feed)}):Promise.resolve(feed);}if(kind==='post'){if(args[0]!=='iarf/v1/activity')throw new Error('Unexpected POST route');window.posts.push(args[1]);return new Promise((resolve,reject)=>{window.releasePost=()=>resolve({data:{success:true}});window.rejectPost=()=>reject(new Error('Fixture post failed'));});}throw new Error('Unexpected fixture operation '+kind);};
  </script><script type="module" src="/main.js"></script></body></html>`);
        } catch (e) {
            res.writeHead(500).end(String(e));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});
async function ready(page) {
    await page.getByRole('button', { name: 'New Post', exact: true }).waitFor();
    await page.getByRole('button', { name: 'All', exact: true }).waitFor();
}
async function open(page, text) {
    await page.getByRole('button', { name: 'New Post', exact: true }).click();
    await page.getByRole('textbox', { name: 'Draft', exact: true }).fill(text);
}
async function navigate(page, id, tab = 'discussion') {
    await page.evaluate(([id, tab]) => window.goTo(id, tab), [id, tab]);
    if (tab === 'discussion') await ready(page);
}
async function settleReact(page) {
    await page.evaluate(
        () => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))),
    );
}
async function startPost(page) {
    await page.getByRole('button', { name: 'Send fixture post' }).click();
    await page.waitForFunction(() => window.posts.length === 1);
}
for (const width of [1280, 390]) {
    const cases = [
        [
            'pagination and filter retain reads and canonical payload',
            async (page) => {
                await page.getByText('Course 1 post 1-0', { exact: true }).waitFor();
                await page.getByRole('button', { name: 'Load More', exact: true }).click();
                await page.getByText('Course 1 post 2-1', { exact: true }).waitFor();
                assert.equal(await page.locator('[data-testid=discussion-post]').count(), 22);
                assert.equal(
                    await page.locator('[data-testid=discussion-post][data-read-only=no]').count(),
                    22,
                );
                await page.getByRole('button', { name: 'Announcements', exact: true }).click();
                await page
                    .getByText('Course 1 post 1-1', { exact: true })
                    .waitFor({ state: 'detached' });
                await page.getByText('Course 1 post 2-0', { exact: true }).waitFor();
                assert.equal(await page.locator('[data-testid=discussion-post]').count(), 2);
                await open(page, 'Original A');
                await startPost(page);
                const payload = await page.evaluate(() => window.posts[0]);
                assert.equal(payload.tags, 'fixture,course-1,type:discussion');
                assert.equal(payload.hide_sitewide, true);
                assert.equal(payload.notification_subject, 'Notice');
                assert.deepEqual(payload.notification_audience, { mode: 'all', user_ids: [] });
                assert.deepEqual(payload.attachments, []);
                assert.deepEqual(
                    await page.evaluate(() =>
                        window.calls
                            .filter((c) => c.kind === 'activity')
                            .map((c) => [c.args[1].page, c.args[1].type ?? 'all'].join(' ')),
                    ),
                    ['1 all', '2 all', '1 announcement'],
                );
                await page.evaluate(() => window.releasePost());
                await page.waitForFunction(() => window.postSettled === 'success');
                await page
                    .getByRole('textbox', { name: 'Draft', exact: true })
                    .waitFor({ state: 'hidden' });
                assert.equal(
                    await page.getByRole('textbox', { name: 'Draft', exact: true }).count(),
                    0,
                );
            },
        ],
        [
            'prepared A command cannot retarget or close B draft',
            async (page) => {
                await open(page, 'Original A');
                await page.getByRole('button', { name: 'Prepare fixture post' }).click();
                await navigate(page, 2);
                await page
                    .getByRole('textbox', { name: 'Draft', exact: true })
                    .waitFor({ state: 'detached' });
                await open(page, 'New B');
                await page.evaluate(() => {
                    window.preparedPromise = window.preparedPost().catch(() => {});
                });
                await page.waitForFunction(() => window.posts.length === 1);
                assert.match(await page.evaluate(() => window.posts[0].tags), /course-1/);
                await page.evaluate(() => window.releasePost());
                await page.evaluate(() => window.preparedPromise);
                await settleReact(page);
                assert.equal(
                    await page.getByRole('textbox', { name: 'Draft', exact: true }).inputValue(),
                    'New B',
                );
                assert.deepEqual(await page.evaluate(() => window.invalidations.at(-1)), [
                    'course-activity',
                    1,
                    'course-1',
                ]);
            },
        ],
        [
            'late A acknowledgement preserves a reopened A draft after A-B-A',
            async (page) => {
                await open(page, 'Old A');
                await startPost(page);
                await navigate(page, 2);
                await navigate(page, 1);
                await open(page, 'New A');
                await page.evaluate(() => window.releasePost());
                await page.evaluate(() => window.pendingPost);
                await settleReact(page);
                assert.equal(
                    await page.getByRole('textbox', { name: 'Draft', exact: true }).inputValue(),
                    'New A',
                );
            },
        ],
        [
            'retired post rejection does not notify or clear B',
            async (page) => {
                await open(page, 'Old A');
                await startPost(page);
                await navigate(page, 2);
                await open(page, 'New B');
                await page.evaluate(() => window.rejectPost());
                await page.evaluate(() => window.pendingPost);
                await settleReact(page);
                assert.equal(await page.evaluate(() => window.postSettled), 'failure');
                assert.equal(
                    await page.getByRole('textbox', { name: 'Draft', exact: true }).inputValue(),
                    'New B',
                );
                assert.deepEqual(await page.evaluate(() => window.toasts), []);
            },
        ],
        [
            'B pending feed never displays A discussion',
            async (page) => {
                await page.getByText('Course 1 post 1-0', { exact: true }).waitFor();
                await page.evaluate(() => {
                    window.holdFeed = true;
                });
                await navigate(page, 2);
                assert.equal(await page.getByText('Course 1 post 1-0', { exact: true }).count(), 0);
                await page.evaluate(() => window.releaseFeed());
                await page.getByText('Course 2 post 1-0', { exact: true }).waitFor();
            },
        ],
        [
            'current failure retains its draft and permits retry',
            async (page) => {
                await open(page, 'Retry A');
                await startPost(page);
                await page.evaluate(() => window.rejectPost());
                await page.evaluate(() => window.pendingPost);
                await settleReact(page);
                assert.equal(
                    await page.getByRole('textbox', { name: 'Draft', exact: true }).inputValue(),
                    'Retry A',
                );
                assert.equal(await page.evaluate(() => window.toasts.length), 1);
                await page.getByRole('button', { name: 'Send fixture post' }).click();
                await page.waitForFunction(() => window.posts.length === 2);
                assert.deepEqual(
                    await page.evaluate(() => window.posts[1]),
                    await page.evaluate(() => window.posts[0]),
                );
                await page.evaluate(() => window.releasePost());
                await page.waitForFunction(() => window.postSettled === 'success');
                await page
                    .getByRole('textbox', { name: 'Draft', exact: true })
                    .waitFor({ state: 'hidden' });
            },
        ],
        [
            'denied discussion keeps its read and composer gates',
            async (page) => {
                await page.evaluate(() => {
                    window.deny = true;
                    window.goTo(2);
                });
                await page.getByText('Enrolment required for this discussion').waitFor();
                assert.equal(
                    await page.getByRole('button', { name: 'New Post', exact: true }).count(),
                    0,
                );
                assert.equal(await page.locator('[data-testid=discussion-post]').count(), 0);
                assert.equal(
                    await page.evaluate(
                        () =>
                            window.calls.filter(
                                (call) => call.kind === 'activity' && Number(call.args[0]) === 2,
                            ).length,
                    ),
                    0,
                );
            },
        ],
        [
            'a reader who may not post sees the posts without New Post',
            async (page) => {
                // Course staff analysts read the discussion but do not post in it.
                await page.evaluate(() => {
                    window.readOnly = true;
                    window.goTo(3, 'discussion');
                });
                await page.getByText('Course 3 post 1-0', { exact: true }).waitFor();
                await page
                    .getByText('You can read this discussion but not post in it.', { exact: true })
                    .waitFor();
                assert.equal(await page.locator('[data-testid=discussion-post]').count(), 20);
                // Each post is drawn without Reply, Like or poll voting.
                assert.equal(
                    await page.locator('[data-testid=discussion-post][data-read-only=yes]').count(),
                    20,
                );
                assert.equal(
                    await page.getByRole('button', { name: 'New Post', exact: true }).count(),
                    0,
                );
                assert.equal(
                    await page.getByText('Enrolment required for this discussion').count(),
                    0,
                );
            },
        ],
        [
            'same-course tab navigation keeps draft and filter without refetch',
            async (page) => {
                await page.getByRole('button', { name: 'Announcements', exact: true }).click();
                await page.getByText('Course 1 post 2-0', { exact: true }).waitFor();
                await open(page, 'Retained A');
                await navigate(page, 1, 'about');
                await navigate(page, 1);
                assert.equal(
                    await page.getByRole('textbox', { name: 'Draft', exact: true }).inputValue(),
                    'Retained A',
                );
                assert.equal(await page.locator('[data-testid=discussion-post]').count(), 2);
                assert.equal(
                    await page.evaluate(
                        () => window.calls.filter((c) => c.kind === 'activity').length,
                    ),
                    2,
                );
            },
        ],
    ];
    for (const [name, run] of cases)
        test(`Course discussion ${name} (${width}px)`, async () => {
            const page = await browser.newPage({ viewport: { width, height: 900 } });
            page.setDefaultTimeout(5000);
            const errors = [];
            page.on('pageerror', (e) => errors.push(e.message));
            await page.route('**/*', (route) => {
                const url = route.request().url();
                if (
                    url.startsWith(origin + '/') ||
                    url.startsWith('data:') ||
                    url.startsWith('blob:')
                )
                    return route.continue();
                errors.push('External request refused');
                return route.abort();
            });
            try {
                await page.goto(origin);
                await ready(page);
                await run(page);
                assert.deepEqual(errors, []);
                if (process.env.IARF_DISCUSSION_SCREENSHOTS) {
                    await mkdir(process.env.IARF_DISCUSSION_SCREENSHOTS, { recursive: true });
                    await page.screenshot({
                        path: path.join(
                            process.env.IARF_DISCUSSION_SCREENSHOTS,
                            `${width}-${name.replaceAll(/[^a-zA-Z0-9]+/g, '-')}.png`,
                        ),
                        animations: 'disabled',
                    });
                }
            } catch (error) {
                throw new Error(
                    error.message +
                        '\nFixture diagnostics: ' +
                        JSON.stringify(
                            await page.evaluate(() => ({
                                text: document.body.innerText,
                                calls: window.calls,
                            })),
                        ) +
                        ' pageErrors: ' +
                        JSON.stringify(errors),
                    { cause: error },
                );
            } finally {
                await page.close();
            }
        });
}
