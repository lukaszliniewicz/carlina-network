import { startEarlyRead } from '@/api/earlyReads';
import {
    catalogueRead,
    contentLanguagesRead,
    courseRead,
    lmsSettingsRead,
    type Read,
} from '@/api/courseReads';
import type { LmsSettings } from '@/api/lms';
import { pageLanguagePreference, primaryLanguage } from '@/features/lms/pageLanguage';
import { courseReadLanguage } from '@/features/lms/pages/CourseView/prefixedContentLanguage';
import { shareTokenFromHash } from '@/features/lms/share/shareLinks';
import { sameSlug } from '@/features/lms/utils/permalinks';
import {
    resolveCourseHeaderImage,
    resolveCourseHeaderLayout,
    type HeaderSession,
} from '@/features/lms/utils/sessionCoverImage';
import { interfaceLocale } from '@/shared/i18n';
import { resolveRoutePrefix } from '@/shared/navigation/prefixedRoutes';
import type { Course } from '@/types';

/**
 * Runs before the app on course pages and the catalogue: starts the reads the page is about to
 * make, and the header's picture as soon as they name it. Nothing is drawn here.
 */
const start = <T>({ path, params }: Read) => startEarlyRead<T>(path, params);

const preloadImage = (url: string | undefined, srcset = '', sizes = '') => {
    if (!url) return;
    const image = new Image();
    image.fetchPriority = 'high';
    if (sizes) image.sizes = sizes;
    if (srcset) image.srcset = srcset;
    image.src = url;
};

const sessionAt = (course: Course, slug: string): HeaderSession | null => {
    for (const unit of course.syllabus ?? []) {
        if (sameSlug(unit.slug, slug) || String(unit.id) === slug) return unit;
        const slot = unit.occurrences?.find(
            (row) => sameSlug(row.slug, slug) || String(row.id) === slug,
        );
        if (slot) return { ...slot, parent: unit };
    }
    return null;
};

/** Pages under a course that do not begin with the learner's read of it. */
const OTHER_PAGES = new Set(['manage', 'edit', 'join']);

function startReads() {
    const settings = window.IARF_Settings;
    // Without pretty permalinks the REST root is a query of its own.
    if (!settings?.root || settings.root.includes('?')) return;
    const { hash, pathname, search } = window.location;
    const under = pathname.split(`${settings.app_root || '/network'}/courses`)[1];
    if (under === undefined) return;
    const [id = '', tab = '', session = ''] = under
        .split('/')
        .filter(Boolean)
        .map(decodeURIComponent);
    const prefix = resolveRoutePrefix(settings, pathname);

    if (!id) {
        // The administration panels read other things, and may change these.
        if (new URLSearchParams(search).has('panel')) return;
        const language = pageLanguagePreference(search, prefix || undefined).requestedLanguage;
        void start(catalogueRead(language || 'en', Boolean(prefix)));
        void start(contentLanguagesRead);
        void start<LmsSettings>(lmsSettingsRead(primaryLanguage(interfaceLocale)))
            .then((answer) => preloadImage(answer.catalogue_image_url || undefined))
            .catch(() => undefined);
        return;
    }
    const query = new URLSearchParams(search);
    // A share or invitation link decides what may be read: the app opens it first.
    if (
        id === 'create' ||
        OTHER_PAGES.has(tab) ||
        (tab === 'work' && session) ||
        query.has('view') ||
        shareTokenFromHash(hash) ||
        hash.includes('translator-invite=')
    )
        return;

    const { origin, requestedLanguage, useSiteDefaultFallback } = pageLanguagePreference(
        search,
        settings.content_language,
    );
    const language = courseReadLanguage({
        origin,
        requestedLanguage,
        signedIn: Number(settings.user_id) > 0,
    });
    void start(lmsSettingsRead());
    void start(contentLanguagesRead);
    void start<Course>(courseRead(id, language, { useSiteDefaultFallback }))
        .then((course) => {
            // Which session "Content" opens at is the app's to decide.
            if (tab === 'content' && !session) return;
            const open = tab === 'content' ? sessionAt(course, session) : null;
            const image = resolveCourseHeaderImage(course, open);
            preloadImage(
                image.url,
                image.srcset,
                resolveCourseHeaderLayout(course, open) === 'split'
                    ? '(min-width: 768px) 48vw, 100vw'
                    : '100vw',
            );
        })
        .catch(() => undefined);
}

try {
    startReads();
} catch {
    // The app makes every one of these reads itself.
}
