/**
 * The Network's Translations page at `${ROOT}/translations` (TR-32b): the start, a queue, an
 * item and its earlier versions, each a set of search parameters (route.ts). Where the site
 * declares a workbench, translations are reviewed there and this address goes to it.
 * A person who reviews nothing reads what reviewers do and how to become one; the provider
 * decides every request again.
 */
// The route chunk carries the shared review stylesheet, as the theme enqueues it on the
// workbench page only; the reader's form brings it along wherever it opens.
import '../../../../wp-content/plugins/iarf-network/inc/review-v1/ui/review.css';
import './translations.css';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router';
import {
    getSafeNavigationHref,
    resolveSafeNavigationUrl,
} from '@/shared/navigation/safeNavigation';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import { ReviewContext, type GoOptions, type ReviewContextValue } from './context';
import { useTranslationSummary } from './hooks';
import { entryFor, startLanguage } from './logic';
import { Failure, Loading, Notice, ViewTitle } from './parts';
import { codeOf, signInHref } from './util';
import { ReviewItemScreen } from './ReviewItemScreen';
import { ReviewQueue } from './ReviewQueue';
import { ReviewStart } from './ReviewStart';
import { ReviewVersion, ReviewVersions } from './ReviewVersions';
import { placeOf, readView, viewSearch, type TranslationView } from './route';
import type { TranslationSummary } from './types';
import { SIGNED_OUT, interfaceLang, own, word } from './words';

const ROOT = String(window.IARF_Settings?.app_root || '/network');

/** The page frame: one `.iarf-review` region inside the app's content column. */
function Frame({ children }: { children: React.ReactNode }) {
    return (
        <div className="iarf-review iarf-translations" data-iarf-translations="">
            {children}
        </div>
    );
}

/** The page's heading where there is no view yet (signed out, no role, a redirect). */
function PlainTitle() {
    return (
        <ViewTitle as="h1" size="page" className="iarf-review__title" takesFocus={false}>
            {word('Translations')}
        </ViewTitle>
    );
}

/** What reviewers do, and how to ask to become one, for a signed-in person who reviews nothing. */
function NotReviewer() {
    const contact = window.IARF_Settings?.support_contact;
    const email = contact && typeof contact.email === 'string' ? contact.email.trim() : '';
    return (
        <>
            <PlainTitle />
            <p className="iarf-translations-intro">
                {word(
                    'Reviewers read this site’s translations, correct what is wrong and confirm what is right. If you read one of our languages well and would like to help, write to us and we will set you up.',
                )}
            </p>
            {email && (
                <p>
                    <a className="iarf-review-button" href={`mailto:${email}`}>
                        {word('Write to us')}
                    </a>
                </p>
            )}
        </>
    );
}

function SignedOut({ loginUrl }: { loginUrl: string }) {
    return (
        <>
            <PlainTitle />
            <Notice kind="info">
                <p>{word('Sign in to review translations.')}</p>
            </Notice>
            <p>
                <a
                    className="iarf-review-button iarf-review-button--primary"
                    href={signInHref(loginUrl)}
                >
                    {word('Sign in')}
                </a>
            </p>
        </>
    );
}

/** The workbench declared for this site: the address goes there, with a link meanwhile. */
function ToWorkbench({ url }: { url: string }) {
    useEffect(() => {
        window.location.replace(url);
    }, [url]);
    return (
        <>
            <PlainTitle />
            <p className="iarf-review-status" role="status">
                <a href={url}>{word('Loading…')}</a>
            </p>
        </>
    );
}

/** The views, once the provider's summary is read. */
function Views({ summary, loginUrl }: { summary: TranslationSummary; loginUrl: string }) {
    const [params] = useSearchParams();
    const navigate = useNavigate();
    const view = readView(params);
    const movedRef = useRef(false);
    const [status, setStatus] = useState<{ search: string; line: string } | null>(null);

    const href = useCallback(
        (next: TranslationView) => `${ROOT}/translations${viewSearch(next)}`,
        [],
    );
    const go = useCallback(
        async (next: TranslationView, options: GoOptions = {}) => {
            if (!options.force && !(await confirmLeaving())) return false;
            const search = viewSearch(next);
            setStatus(options.status ? { search, line: options.status } : null);
            movedRef.current = true;
            navigate(`${ROOT}/translations${search}`, { replace: options.replace });
            return true;
        },
        [navigate],
    );
    const consumeMoved = useCallback(() => {
        const was = movedRef.current;
        movedRef.current = false;
        return was;
    }, []);
    const currentSearch = viewSearch(view);
    const statusLine = status && status.search === currentSearch ? status.line : '';
    const value: ReviewContextValue = useMemo(
        () => ({ summary, status: statusLine, go, href, consumeMoved, loginUrl }),
        [summary, statusLine, go, href, consumeMoved, loginUrl],
    );

    // A view without a language (or with one this person does not read) opens in theirs.
    const language = view.language && entryFor(summary, view.language) ? view.language : null;
    const fallback = startLanguage(summary, interfaceLang());
    useEffect(() => {
        if (!language && fallback && (view.name === 'start' || !view.language))
            navigate(`${ROOT}/translations${viewSearch({ ...view, language: fallback })}`, {
                replace: true,
            });
    }, [language, fallback, view, navigate]);

    if (!summary.languages.length) return <NotReviewer />;
    const place = placeOf(view);
    let screen: React.ReactNode;
    if (!language)
        screen = view.language ? <Failure code="review_forbidden" back={false} /> : <Loading />;
    else if (view.name === 'start') screen = <ReviewStart language={language} />;
    else if (view.name === 'queue')
        screen = <ReviewQueue key={viewSearch(view)} language={language} place={place} />;
    else if (view.name === 'item')
        screen = (
            <ReviewItemScreen
                key={view.ref + language}
                language={language}
                itemRef={view.ref}
                place={place}
            />
        );
    else if (view.version)
        screen = (
            <ReviewVersion
                key={`${view.ref}-${view.version}`}
                language={language}
                itemRef={view.ref}
                place={place}
                id={view.version}
            />
        );
    else screen = <ReviewVersions language={language} itemRef={view.ref} place={place} />;
    return <ReviewContext value={value}>{screen}</ReviewContext>;
}

/** Reads the provider's summary; a refusal says who may review and how to start. */
function Reviewer({ loginUrl }: { loginUrl: string }) {
    const summary = useTranslationSummary();
    if (summary.isPending)
        return (
            <>
                <PlainTitle />
                <Loading />
            </>
        );
    if (summary.error) {
        const code = codeOf(summary.error);
        if (code === 'review_forbidden') return <NotReviewer />;
        if (SIGNED_OUT.includes(code)) return <SignedOut loginUrl={loginUrl} />;
        return (
            <>
                <PlainTitle />
                <StandaloneFailure code={code} onRetry={() => void summary.refetch()} />
            </>
        );
    }
    return <Views summary={summary.data} loginUrl={loginUrl} />;
}

/** A failure before any view exists, so without the context's links. */
function StandaloneFailure({ code, onRetry }: { code: string; onRetry: () => void }) {
    return (
        <>
            <Notice kind="error">
                <p>
                    {code === 'offline'
                        ? word('Could not reach the site. Your text is still here.')
                        : own.loadFailed()}
                </p>
            </Notice>
            <p>
                <button type="button" className="iarf-review-button" onClick={onRetry}>
                    {word('Try again')}
                </button>
            </p>
        </>
    );
}

export default function TranslationsPage() {
    const settings = window.IARF_Settings;
    const workbench = resolveSafeNavigationUrl(
        settings?.translations?.workbench_url,
        window.location.origin,
    );
    const loginUrl = getSafeNavigationHref(
        settings?.login_url,
        '/wp-login.php',
        window.location.origin,
    );
    const signedIn = Number(settings?.user_id) > 0;
    let content: React.ReactNode;
    if (workbench && workbench.origin === window.location.origin)
        content = <ToWorkbench url={workbench.href} />;
    else if (!signedIn) content = <SignedOut loginUrl={loginUrl} />;
    else if (settings?.translations?.reviewer === false) content = <NotReviewer />;
    else content = <Reviewer loginUrl={loginUrl} />;
    return <Frame>{content}</Frame>;
}
