import { wpI18nStubScript } from './wp-i18n-stub.mjs';
import { createServer } from 'node:http';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';

// The member page, opened in a browser against a small member API.
const root = path.resolve(import.meta.dirname, '../..');
const entry = `
import{installUnsavedWorkGuard}from'@/shared/unsaved/unsavedWork';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import{createBrowserRouter,RouterProvider,useLocation}from'react-router';
import MemberView from'./src/features/directory/pages/MemberView';
import{MemberProfile}from'./src/features/directory/components/member-tabs/MemberProfile';
import{RouteLoadingSessionProvider}from'./src/shared/components/RouteLoadingSessionProvider';
const Messages=()=><p>Messages {useLocation().search}</p>;
const router=createBrowserRouter([{path:'/network/members/:slug',element:<MemberView/>,children:[{index:true,element:<MemberProfile/>},{path:'*',element:<p>Section</p>}]},{path:'/network/messages',element:<Messages/>}]);
installUnsavedWorkGuard();
createRoot(document.getElementById('root')).render(<RouteLoadingSessionProvider><QueryClientProvider client={new QueryClient()}><RouterProvider router={router}/></QueryClientProvider></RouteLoadingSessionProvider>);
`;
export const field = (semantic_role, name, value, extra = {}) => ({
    id: name.length,
    semantic_role,
    name,
    type: 'textbox',
    value,
    raw_value: value,
    is_required: false,
    ...extra,
});
export const member = (extra, fields = []) => ({
    id: 12,
    name: 'Maria del Carmen López',
    slug: 'maria',
    avatar: '',
    friendship_status: 'not_friends',
    profile_semantics_managed: true,
    xprofile_groups: [{ id: 1, name: 'Base', fields }],
    ...extra,
});
/** What the server answers after storing a member's own picture. */
export const ownPicture = {
    url: '/own-cover.svg',
    srcset: '',
    width: 1600,
    height: 900,
    x: 50,
    y: 50,
};
/** A picture file as a member would pick it. */
export async function pictureFile(page, width, height) {
    const data = await page.evaluate(
        ([w, h]) => {
            const canvas = Object.assign(document.createElement('canvas'), { width: w, height: h });
            canvas.getContext('2d').fillRect(0, 0, w, h);
            return canvas.toDataURL('image/png').split(',')[1];
        },
        [width, height],
    );
    return { name: 'hills.png', mimeType: 'image/png', buffer: Buffer.from(data, 'base64') };
}
// The app's stylesheet is built elsewhere; the tab bar and the picture's frame need these utilities.
const utilities =
    '.inset-0{inset:0}.h-full{height:100%}.w-full{width:100%}.overflow-hidden{overflow:hidden}.pointer-events-none{pointer-events:none}.relative{position:relative}.absolute{position:absolute}.flex{display:flex}.inline-flex{display:inline-flex}.invisible{visibility:hidden}[class*="-left-["]{left:-10000px}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}';
let browser, server, files, current;
/** What the page asked for, and which changes are refused. */
export const api = {
    origin: '',
    requests: [],
    refuseFriendship: false,
    refuseCover: false,
    /** What the Library lists for this reader, and what the outside catalogues find. */
    library: [],
    catalogue: [],
    /** Holds the Library's answers to a look-up of books until this resolves. */
    libraryHold: null,
    /** Refuses every look-up of books while set. */
    libraryDown: false,
    /** Refuses saving the recommended books, and uploading a photo, while set. */
    refuseBooks: false,
    refuseAvatar: false,
};

export async function startMemberPage() {
    const result = await build({
        stdin: { contents: entry, sourcefile: 'header-entry.tsx', resolveDir: root, loader: 'tsx' },
        bundle: true,
        write: false,
        format: 'esm',
        outdir: 'out',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'feedback',
                setup(b) {
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, () => ({
                        contents: `window.notices=[];const note=(m)=>window.notices.push(m);export const toast={error:note,info:note,message:note};export const confirmDialog=async(o)=>{note(o.message);return window.confirmAnswer!==false};`,
                    }));
                },
            },
        ],
    });
    files = Object.fromEntries(
        result.outputFiles.map((file) => [`/${path.basename(file.path)}`, file.text]),
    );
    server = createServer((request, response) => {
        const { pathname, searchParams } = new URL(request.url, 'http://localhost');
        const json = (body, status = 200) => {
            response.writeHead(status, { 'Content-Type': 'application/json' });
            response.end(JSON.stringify(body));
        };
        if (files[pathname]) {
            response.setHeader(
                'Content-Type',
                pathname.endsWith('.css') ? 'text/css' : 'text/javascript',
            );
            response.end(files[pathname]);
            return;
        }
        if (pathname.startsWith('/wp-json/')) {
            api.requests.push(`${request.method} ${pathname.replace('/wp-json/iarf/v1/', '')}`);
            const next = { add: 'pending', remove: 'not_friends', accept: 'is_friend' }[
                pathname.split('/friends/')[1]
            ];
            if (next && api.refuseFriendship)
                return json({ message: 'Refused by the server.' }, 409);
            if (next) {
                current = { ...current, friendship_status: next };
                return json({ success: true });
            }
            const withBody = (use) => {
                let body = '';
                request.on('data', (chunk) => (body += chunk));
                request.on('end', () => use(JSON.parse(body)));
            };
            const withCover = (cover) => {
                current = { ...current, cover };
                json({ cover });
            };
            if (pathname.endsWith('/cover/picture')) {
                const parts = [];
                request.on('data', (chunk) => parts.push(chunk));
                request.on('end', () => {
                    const form = Buffer.concat(parts).toString('latin1');
                    const part = (name) => Number(form.split(`name="${name}"`)[1].match(/\d+/)[0]);
                    withCover({ picture: { ...ownPicture, x: part('x'), y: part('y') } });
                });
                return;
            }
            if (pathname.endsWith('/cover')) {
                if (api.refuseCover) return json({ message: 'Refused by the server.' }, 403);
                if (request.method === 'DELETE') return withCover(null);
                return withBody(({ art, position }) =>
                    withCover(art ? { art } : { picture: { ...ownPicture, ...position } }),
                );
            }
            if (pathname.endsWith('/recommended-books') && api.refuseBooks)
                return withBody(() => json({ message: 'Refused by the server.' }, 403));
            if (pathname.endsWith('/avatar') && api.refuseAvatar) {
                request.resume();
                request.on('end', () => json({ message: 'Refused by the server.' }, 403));
                return;
            }
            if (pathname.endsWith('/recommended-books'))
                return withBody(({ items, visibility: level }) => {
                    api.saved = { items, level };
                    const visibility = { ...current.recommended_books.visibility, level };
                    current = { ...current, recommended_books: { items, visibility } };
                    json({ recommended_books: current.recommended_books });
                });
            if (pathname.endsWith('/searches/books')) return json({ books: api.catalogue });
            if (pathname.endsWith('/free-library/v1/items')) {
                const include = [...searchParams]
                    .filter(([name]) => name.startsWith('include'))
                    .map(([, value]) => Number(value));
                const reply = () =>
                    json(api.library.filter(({ id }) => !include.length || include.includes(id)));
                // Only the look-up of the books of a list is held or refused, not a search.
                if (!include.length) return reply();
                if (api.libraryDown) return json({ message: 'Refused by the server.' }, 500);
                if (api.libraryHold) return void api.libraryHold.then(reply);
                return reply();
            }
            if (pathname.includes('thread-with')) return json({ thread_id: 5 });
            if (pathname.endsWith('/group-invites')) return json([{ id: 1 }, { id: 2 }]);
            return json(current);
        }
        if (pathname === ownPicture.url) {
            response.setHeader('Content-Type', 'image/svg+xml');
            response.end(
                '<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900"><rect width="1600" height="900" fill="teal"/></svg>',
            );
            return;
        }
        if (pathname === '/missing.jpg') {
            response.writeHead(404);
            response.end();
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(
            `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width"><title>Header</title><style>${utilities}</style><link rel="stylesheet" href="/stdin.css"></head><body style="margin:0"><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings={user_id:7,root:'/wp-json/',app_root:'/network',is_site_admin:location.hash==='#admin'};</script><script type="module" src="/stdin.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    api.origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
}

export async function stopMemberPage() {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
}

export function resetApi() {
    api.requests = [];
    api.refuseFriendship = false;
    api.refuseCover = false;
    api.library = [];
    api.catalogue = [];
    api.libraryHold = null;
    api.libraryDown = false;
    api.refuseBooks = false;
    api.refuseAvatar = false;
}

export async function open(subject, { width = 1440, suffix = '' } = {}) {
    current = subject;
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    page.setDefaultTimeout(5000);
    page.on('pageerror', (error) => console.error(String(error)));
    await page.goto(`${api.origin}/network/members/${subject.slug}${suffix}`);
    await page.getByRole('heading', { level: 1, name: subject.name }).waitFor();
    return page;
}
