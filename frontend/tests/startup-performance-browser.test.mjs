import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { mkdtemp, readFile, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { createServer } from 'node:http';
import { build } from 'esbuild';
import { chromium } from 'playwright';

const root = path.resolve(import.meta.dirname, '..');
const directory = await mkdtemp(path.join(tmpdir(), 'iarf-startup-'));
await build({
    stdin: {
        contents: `
import React,{Suspense,lazy} from 'react';import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider,useQuery}from'@tanstack/react-query';
import{BrowserRouter}from'react-router';
import Sidebar from './src/shared/components/Sidebar';
import { useSidebarDrawer } from './src/shared/components/sidebar/useSidebarDrawer';
import{RouteLoadingSessionProvider}from'./src/shared/components/RouteLoadingSessionProvider';
import{RouteLoading,RouteSuspenseFallback}from'./src/shared/components/RouteLoading';
import{useAnalytics}from'./src/shared/hooks/useAnalytics';
import NetworkNavLink from './src/shared/navigation/NetworkNavLink';
import{navigateNetworkPath}from'./src/shared/navigation/navigateNetworkPath';
const client=new QueryClient({defaultOptions:{queries:{retry:false}}});
function Analytics(){useAnalytics(client);return null}
function Content(){
 const q=useQuery({queryKey:['core'],queryFn:()=>fetch('/rest/core').then(r=>r.json())});
 const child=useQuery({queryKey:['dependent'],enabled:!!q.data,queryFn:()=>fetch('/rest/dependent').then(r=>r.json())});
 return q.isPending||child.isPending?<RouteLoading/>:<h1>Route ready</h1>;
}
const Lazy=lazy(()=>new Promise(resolve=>{window.releaseLazy=()=>resolve({default:Content});if(!window.mode.has('lazy'))window.releaseLazy()}));
function Menu(){return <Sidebar drawer={useSidebarDrawer()}/>}
window.navigateTaskDocument=(replace=false)=>navigateNetworkPath('/network/members/fixture/tasks?mode=open#task-2',{replace});
const app=createRoot(document.getElementById('root'));window.unmountActual=()=>app.unmount();
app.render(<RouteLoadingSessionProvider><Analytics/><QueryClientProvider client={client}><BrowserRouter>
<NetworkNavLink to="/network/members/fixture/tasks?mode=open#task-2">Task document</NetworkNavLink>
<Menu/><Suspense fallback={<RouteSuspenseFallback/>}><Lazy/></Suspense>
</BrowserRouter></QueryClientProvider></RouteLoadingSessionProvider>);
`,
        loader: 'tsx',
        resolveDir: root,
    },
    bundle: true,
    format: 'esm',
    jsx: 'automatic',
    outfile: path.join(directory, 'main.js'),
    alias: { '@': path.join(root, 'src') },
    logLevel: 'silent',
    plugins: [
        {
            name: 'inert-services',
            setup(b) {
                b.onResolve({ filter: /^@\/api(\/client)?$/ }, () => ({
                    path: 'api',
                    namespace: 'fixture',
                }));
                b.onResolve({ filter: /^@\/shared\/hooks\/usePWA$/ }, () => ({
                    path: 'pwa',
                    namespace: 'fixture',
                }));
                b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: p }) => ({
                    loader: 'js',
                    contents:
                        p === 'pwa'
                            ? "export const usePWA=()=>({installApp(){},installLabel:'Install',isSubscribed:true,subscribeToPush(){},loading:false,isApp:true})"
                            : `const call=(p,o={})=>fetch('/rest/'+p,o).then(async r=>({data:await r.json()}));
export default{get:call,post:p=>call(p,{method:'POST'})};export const silentRequestConfig=()=>({});
export const getBookmarks=async()=>[];export const addBookmark=async()=>({});export const deleteBookmark=async()=>({});export const updateBookmark=async()=>({});export const updateUserGroupOrder=async()=>({});`,
                }));
            },
        },
    ],
});
const server = createServer(async (req, res) => {
    const url = new URL(req.url, 'http://localhost');
    if (url.pathname.endsWith('/tasks')) {
        res.writeHead(301, { Location: url.pathname + '/' + url.search }).end();
        return;
    }
    if (url.pathname.endsWith('/tasks/')) {
        res.setHeader('Content-Type', 'text/html');
        res.end('<h1>Task destination</h1>');
        return;
    }
    if (url.pathname.startsWith('/rest/')) {
        if (url.pathname === '/rest/core') await new Promise((resolve) => setTimeout(resolve, 500));
        if (url.pathname === '/rest/dependent')
            await new Promise((resolve) => setTimeout(resolve, 200));
        res.setHeader('Content-Type', 'application/json');
        res.end(
            JSON.stringify(
                url.pathname.includes('tours') || url.pathname.includes('buddypress')
                    ? []
                    : { count: 2, ready: true },
            ),
        );
        return;
    }
    res.setHeader('Content-Type', url.pathname.endsWith('.js') ? 'text/javascript' : 'text/html');
    res.end(
        url.pathname === '/main.js'
            ? await readFile(path.join(directory, 'main.js'))
            : `<!doctype html><html><meta charset="utf-8"><div id="root"></div><script>
window.mode=new URLSearchParams(location.search);window.requests=[];new MutationObserver(()=>{if(!window.routeReadyAt&&[...document.querySelectorAll('h1')].some(h=>h.textContent==='Route ready'))window.routeReadyAt=performance.now()}).observe(document.documentElement,{childList:true,subtree:true});${wpI18nStubScript}
window.IARF_Settings={user_id:mode.has('anon')?0:8,user_slug:'fixture',user_name:'Fixture',root:'/rest/',nonce:'inert',app_root:'/network',approval_status:mode.has('anon')?'pending':'approved',has_community_tours:true,initial_groups:[],initial_bookmarks:[]};
const nativeFetch=window.fetch;window.fetch=(url,options={})=>{window.requests.push({url:String(url),at:performance.now(),keepalive:options.keepalive,body:options.body});if(mode.has('busy')&&String(url).includes('/core'))return new Promise(()=>{});return nativeFetch(url,options)};
</script><script type="module" src="/main.js"></script></html>`,
    );
});
await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const origin = 'http://127.0.0.1:' + server.address().port;
const browser = await chromium.launch({ headless: true });
const errors = [],
    receipts = [];
const auxiliary = (requests) =>
    requests.filter((r) => /unread-count|\/tours|analytics\/visit/.test(r.url));
async function open(query = '', pathname = '/network/activity') {
    const page = await browser.newPage({ viewport: { width: 1200, height: 900 } });
    page.on('pageerror', (error) => {
        errors.push(error.message);
        console.error('Browser error:', error.message);
    });
    await page.goto(origin + pathname + '?' + query);
    await page.getByRole('link', { name: 'Notifications', exact: true }).count();
    return page;
}
try {
    const lazy = await open('lazy');
    await lazy.waitForFunction(() => typeof window.releaseLazy === 'function');
    await lazy.waitForTimeout(450);
    assert.equal(
        auxiliary(await lazy.evaluate(() => window.requests)).length,
        0,
        'Suspense must block auxiliary startup',
    );
    await lazy.evaluate(() => window.releaseLazy());
    await lazy.getByRole('heading', { name: 'Route ready' }).waitFor();
    // Timed in the page, not after a round trip: on a loaded machine the quiet
    // interval can end before the test reads the requests.
    const ready = await lazy.evaluate(() => ({
        at: window.routeReadyAt,
        requests: window.requests,
    }));
    assert.ok(ready.at > 0, 'the route was seen becoming ready');
    assert.equal(
        auxiliary(ready.requests).filter((r) => r.at < ready.at).length,
        0,
        'quiet interval follows dependent route queries',
    );
    await lazy.waitForFunction(
        () =>
            window.requests.filter((r) => /unread-count|analytics\/visit/.test(r.url)).length === 3,
    );
    await lazy.waitForTimeout(450);
    assert.equal(
        auxiliary(await lazy.evaluate(() => window.requests)).length,
        3,
        'two counts and the visit; tours wait until their panel is opened',
    );
    receipts.push({
        case: 'lazy + dependent route',
        requests: await lazy.evaluate(() => window.requests),
    });
    await lazy.close();

    const intent = await open('busy');
    await intent.waitForFunction(() => window.requests.some((r) => r.url === '/rest/core'));
    await intent.getByRole('link', { name: 'Notifications', exact: true }).click();
    await intent.waitForFunction(() =>
        window.requests.some((r) => r.url.includes('notifications/unread-count')),
    );
    assert.equal(
        (await intent.evaluate(() => window.requests)).some((r) =>
            /messages\/unread-count|\/tours|analytics\/visit/.test(r.url),
        ),
        false,
    );
    receipts.push({
        case: 'notification intent while busy',
        requests: await intent.evaluate(() => window.requests),
    });
    await intent.close();

    const messages = await open('busy', '/network/messages');
    await messages.waitForFunction(() =>
        window.requests.some((r) => r.url.includes('messages/unread-count')),
    );
    assert.equal(
        (await messages.evaluate(() => window.requests)).some((r) =>
            /notifications\/unread-count|\/tours|analytics\/visit/.test(r.url),
        ),
        false,
    );
    receipts.push({
        case: 'message route intent while busy',
        requests: await messages.evaluate(() => window.requests),
    });
    await messages.close();

    const fallback = await open('busy');
    await fallback.waitForFunction(
        () => window.requests.some((r) => r.url.includes('analytics/visit')),
        { timeout: 10000 },
    );
    const fallbackRequests = await fallback.evaluate(() => window.requests);
    assert.ok(auxiliary(fallbackRequests).every((r) => r.at >= 7900 && r.at < 10000));
    receipts.push({ case: 'bounded fallback', requests: fallbackRequests });
    await fallback.close();

    const leaving = await open('busy');
    await leaving.waitForFunction(() => window.requests.some((r) => r.url === '/rest/core'));
    await leaving.evaluate(() => {
        window.unmountActual();
    });
    await leaving.waitForFunction(() =>
        window.requests.some((r) => r.url.includes('analytics/visit')),
    );
    await leaving.waitForTimeout(350);
    const exitRequests = await leaving.evaluate(() => window.requests);
    const visits = exitRequests.filter((r) => r.url.includes('analytics/visit'));
    assert.equal(visits.length, 1);
    assert.equal(visits[0].keepalive, true);
    assert.equal(
        exitRequests.some((r) => /unread-count|\/tours/.test(r.url)),
        false,
    );
    receipts.push({
        case: 'unmount before idle retains the visit',
        requests: exitRequests,
    });
    await leaving.close();

    const anon = await open('anon');
    await anon.getByRole('heading', { name: 'Route ready' }).waitFor();
    await anon.waitForTimeout(500);
    assert.equal(auxiliary(await anon.evaluate(() => window.requests)).length, 0);
    await anon.close();
    for (const action of ['link', 'assign', 'replace']) {
        const page = await open('busy');
        await page.getByRole('link', { name: 'Task document', exact: true }).waitFor();
        const navigations = [];
        page.on('request', (request) => {
            if (request.isNavigationRequest())
                navigations.push({
                    url: request.url(),
                    redirected: Boolean(request.redirectedFrom()),
                });
        });
        if (action === 'link')
            await page.getByRole('link', { name: 'Task document', exact: true }).click();
        else
            await page.evaluate(
                (replace) => window.navigateTaskDocument(replace),
                action === 'replace',
            );
        await page.getByRole('heading', { name: 'Task destination' }).waitFor();
        assert.equal(new URL(page.url()).pathname, '/network/members/fixture/tasks/');
        assert.equal(new URL(page.url()).search, '?mode=open');
        assert.equal(new URL(page.url()).hash, '#task-2');
        assert.equal(navigations.length, 1);
        assert.equal(navigations[0].redirected, false);
        receipts.push({ case: 'canonical task document ' + action, navigations });
        await page.close();
    }
    assert.deepEqual(errors, []);
    await writeFile(path.join(directory, 'results.json'), JSON.stringify(receipts, null, 2));
    console.log(JSON.stringify({ directory, cases: 9, acceptance: 'passed', receipts }));
} finally {
    await browser.close();
    await new Promise((resolve) => server.close(resolve));
}
