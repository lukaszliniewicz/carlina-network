import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium, firefox } from 'playwright';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, origin;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-language-switch-'));
    await build({
        stdin: {
            contents: `
            import React from 'react'; import {createRoot} from 'react-dom/client';
            import {BrowserRouter,Routes,Route,Link,useLocation,useNavigate} from 'react-router';
            import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
            import {CourseProvider} from './src/features/lms/pages/CourseView/CourseContext.tsx';
            import {useCourseContext} from './src/features/lms/pages/CourseView/courseContextState.ts';
            import CourseLanguageControl,{CourseLanguageLoading,CourseLanguageFailure} from './src/features/lms/pages/CourseView/CourseLanguageDialog.tsx';
            import {mountFeedbackSystem} from './src/shared/feedback/index.ts';
            const client=new QueryClient({defaultOptions:{queries:{retry:false}}});
            const choices=[['en','English'],['de','German'],['ja','Japanese']].map(([code,name])=>({code,name,summary:'Course text, audio and captions',source:code==='en',updatePending:false}));
            function Content(){
                const c=useCourseContext(),location=useLocation(),navigate=useNavigate();
                const requested=new URLSearchParams(location.search).get('lang')||'en';
                const requestedName=choices.find(x=>x.code===requested)?.name||requested;
                if(c.courseLoadFailed)return <CourseLanguageFailure language={c.languageLoadFailed?requestedName:null} onRetry={c.reloadCourse}/>;
                return <>
                    <output data-testid="location">{location.search}</output>
                    {c.isLanguageChanging&&<CourseLanguageLoading language={requestedName}/>}
                    <h1>{c.isLoading?'Loading course':c.course?.title||'Course not found'}</h1>
                    <CourseLanguageControl choices={choices} currentLanguage={c.course?.resolved_language||'en'} onChoose={language=>{localStorage.setItem('iarf-content-language',language);const params=new URLSearchParams(location.search);params.set('lang',language);navigate({pathname:location.pathname,search:'?'+params});}}/>
                    <Link to="/network/courses/43?lang=en">Another course</Link>
                </>;
            }
            mountFeedbackSystem();
            createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><BrowserRouter useTransitions><Routes><Route path="/network/courses/:id" element={<CourseProvider><Content/></CourseProvider>}/></Routes></BrowserRouter></QueryClientProvider>);
        `,
            resolveDir: root,
            sourcefile: 'language-switch-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        const pathname = new URL(req.url, 'http://localhost').pathname;
        if (pathname === '/main.js' || pathname === '/main.css') {
            res.setHeader(
                'Content-Type',
                pathname.endsWith('.js') ? 'text/javascript' : 'text/css',
            );
            res.end(await readFile(path.join(directory, pathname.slice(1))));
            return;
        }
        res.setHeader('Content-Type', 'text/html');
        res.end(
            '<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/main.css"></head><body><div id="root"></div><script>window.wp={i18n:{__:(text)=>text,sprintf:(format,...args)=>args.reduce((text,value)=>text.replace("%s",String(value)),format)}};window.IARF_Settings={root:location.origin+"/wp-json/",nonce:"fixture",user_id:1};</script><script type="module" src="/main.js"></script></body></html>',
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
});
after(async () => {
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

async function choose(page, language) {
    await page.getByRole('button', { name: /^Course language:/ }).click();
    await page.getByRole('radio', { name: new RegExp(`^${language}`) }).check();
    await page.getByRole('button', { name: `Use ${language}`, exact: true }).click();
}

for (const [name, engine] of Object.entries({ chromium, firefox })) {
    test(`${name}: language changes show progress, retain old content and recover without reload`, async () => {
        const browser = await engine.launch({ headless: true });
        try {
            const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
            const errors = [];
            page.on('pageerror', (error) => errors.push(error.message));
            let failJapanese = true,
                germanStarted,
                releaseGerman;
            const started = new Promise((resolve) => {
                germanStarted = resolve;
            });
            const gate = new Promise((resolve) => {
                releaseGerman = resolve;
            });
            const requests = [];
            await page.route('**/*', async (route) => {
                const url = new URL(route.request().url());
                if (url.origin !== origin) return route.abort();
                if (url.pathname.startsWith('/wp-json/iarf-lms/v1/courses/')) {
                    const language = url.searchParams.get('lang') || 'en';
                    requests.push(language);
                    if (language === 'de') {
                        germanStarted();
                        await gate;
                    }
                    if (language === 'ja' && failJapanese)
                        return route.fulfill({
                            status: 503,
                            json: { message: 'Temporary failure' },
                        });
                    return route.fulfill({
                        json: {
                            id: 42,
                            title: `${language.toUpperCase()} course`,
                            source_language: 'en',
                            resolved_language: language,
                            capabilities: { can_view_content: true },
                        },
                    });
                }
                return route.continue();
            });
            await page.goto(`${origin}/network/courses/42?lang=en`);
            await page.getByRole('heading', { name: 'EN course', exact: true }).waitFor();
            await choose(page, 'German');
            await started;
            const loadingNotice = page.getByText('Loading the course in German…', { exact: true });
            await loadingNotice.waitFor();
            assert.equal(await page.getByRole('heading', { level: 1 }).textContent(), 'EN course');
            assert.equal(new URL(page.url()).searchParams.get('lang'), 'de');
            releaseGerman();
            await page.getByRole('heading', { name: 'DE course', exact: true }).waitFor();
            await loadingNotice.waitFor({ state: 'detached' });
            await choose(page, 'Japanese');
            await page
                .getByRole('alert')
                .getByRole('heading', { name: 'Could not load this course in Japanese' })
                .waitFor();
            const failedJapaneseReads = requests.filter((language) => language === 'ja').length;
            assert.ok(failedJapaneseReads > 0);
            assert.equal(new URL(page.url()).searchParams.get('lang'), 'ja');
            assert.equal(await page.getByRole('heading', { name: 'DE course' }).count(), 0);
            failJapanese = false;
            await page.getByRole('button', { name: 'Try again', exact: true }).click();
            await page.getByRole('heading', { name: 'JA course', exact: true }).waitFor();
            await page.goBack();
            await page.getByRole('heading', { name: 'DE course', exact: true }).waitFor();
            await page.goForward();
            await page.getByRole('heading', { name: 'JA course', exact: true }).waitFor();
            assert.equal(
                await page.evaluate(() => localStorage.getItem('iarf-content-language')),
                'ja',
            );
            assert.equal(
                requests.filter((language) => language === 'ja').length,
                failedJapaneseReads + 1,
            );
            assert.deepEqual(errors, []);
        } finally {
            await browser.close();
        }
    });
}
