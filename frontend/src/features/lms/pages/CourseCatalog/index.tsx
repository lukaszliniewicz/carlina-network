import { confirmDialog, toast } from '@/shared/feedback';
import React, { lazy, Suspense, useCallback, useEffect, useState, useMemo, useRef } from 'react';
import { useInfiniteQuery, useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { interfaceLocale } from '@/shared/i18n';
import { Link, useLocation, useNavigate } from 'react-router';
import {
    getContentLanguages,
    getCatalogue,
    getCourses,
    getImportableCourses,
    getLmsSettings,
    getPartnerLearning,
    importCourse,
    updateLmsSettings,
} from '@/api';
import type { ImportCourseResponse } from '@/api/lms';
import { importSkippedItems, importSkippedSentence } from '../../utils/importSkipped';
import { importRefusalSentence } from '../../utils/importRefusal';
import Icon from '../../../../shared/components/Icon';
import { Button, Dialog, Heading, LoadFailed } from '@/shared/components/ui';
import TextField from '@/shared/components/ui/TextField';
import ResponsiveSelectionBar from '@/shared/components/ResponsiveSelectionBar';
import CourseGrid from './CourseGrid';
import CatalogueDonationNote from './CatalogueDonationNote';
import { keepListWithinSection } from './catalogueListPlaceholder';
import { catalogueListState } from './catalogueListState';
import { useCatalogueIntroDraft, type CatalogueHeaderDraft } from './useCatalogueIntroDraft';
import CatalogueHeader from './CatalogueHeader';
import { normalizeCoverPosition } from '@/shared/media/coverPosition';
import './catalogueHeader.css';
import './catalogueTargets.css';
import UpcomingSessionsRibbon from './UpcomingSessionsRibbon';
import MyCourseWork from './MyCourseWork';
import PartnerLearningGateway from './PartnerLearningGateway';
import {
    courseCatalogueGroup,
    isPartnerLearningFragment,
    sortRunningCourses,
} from './catalogueLayout';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
const PartnerLearningSection = lazy(() => import('./PartnerLearningSection'));
const CatalogueIntroEditor = lazy(() =>
    loadChunkWithRecovery(() => import('./CatalogueIntroEditor')),
);
const CatalogueLanguageRegistry = lazy(() =>
    loadChunkWithRecovery(() => import('./CatalogueLanguageRegistry')),
);
const CatalogueInstructorsPanel = lazy(() =>
    loadChunkWithRecovery(() => import('./CatalogueInstructorsPanel')),
);
const CatalogueSettingsPanel = lazy(() =>
    loadChunkWithRecovery(() => import('./CatalogueSettingsPanel')),
);
const CatalogueCalendar = lazy(() => loadChunkWithRecovery(() => import('./CatalogueCalendar')));
import { RouteLoading } from '@/shared/components/RouteLoading';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import type { ContentLanguage, Course, CourseLanguageAvailability } from '@/types';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import {
    courseContentLanguageMatches,
    resolveCourseContentLanguagePreference,
} from '../CourseView/contentLanguagePreference';
import {
    clearContentLanguageChoice,
    themeOwnsContentLanguage,
    writeContentLanguageChoice,
} from '../../contentLanguageChoice';
import { pageLanguagePreference, primaryLanguage } from '../../pageLanguage';
import { recordCourseEquivalents } from '@/shared/navigation/prefixedRoutes';
import { ROUTE_PREFIX } from '@/shared/navigation/routePrefix';
import CatalogueEmpty from './CatalogueEmpty';
import CatalogueVisitorNote from './CatalogueVisitorNote';

const settings = window.IARF_Settings || {};
const ROOT = settings.app_root || '/network';

/**
 * Only the prefixed catalogue asks for each course's equivalents, to link the
 * courses that have a page in its language; the server skips that work for
 * every other list.
 */
const catalogueEquivalents = (scope: string): { equivalents?: 1 } =>
    ROUTE_PREFIX && scope === 'all' ? { equivalents: 1 } : {};
const CONTENT_LANGUAGE_OWNED = themeOwnsContentLanguage(settings);
// The browser locale is a standalone-mode fallback only; the theme control
// always decides first, so this is read once for the page.
const BROWSER_LANGUAGE = typeof navigator === 'undefined' ? undefined : navigator.language;
const languageCode = (language?: ContentLanguage | string): string =>
    typeof language === 'string'
        ? language
        : language?.code || language?.language_code || language?.language || '';

type CourseScope =
    | 'all'
    | 'calendar'
    | 'mine'
    | 'instructor'
    | 'translations'
    | 'manage_languages'
    | 'manage_instructors'
    | 'manage_settings';
type CatalogFilter = 'all' | 'running' | 'archive';
type CatalogAccessFilter = '' | Course['access_mode'];

interface ToggleProps {
    label: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
}

interface ImportModalProps {
    onClose: () => void;
    onImport: (response: ImportCourseResponse) => void | Promise<void>;
}

const Toggle = ({ label, checked, onChange }: ToggleProps) => (
    <label className="catalog-type-toggle flex items-center gap-2 cursor-pointer group select-none">
        <div className="relative inline-flex items-center">
            <input
                type="checkbox"
                checked={checked}
                onChange={(e) => onChange(e.target.checked)}
                className="sr-only peer"
            />
            <div className="w-11 h-6 bg-gray-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-primary shadow-inner catalog-type-toggle-track"></div>
        </div>
        <span className="catalog-type-toggle-label font-bold text-gray-700 text-sm group-hover:text-primary transition-colors">
            {label}
        </span>
    </label>
);

// Helper component for Import Modal
const IMPORT_PAGE_SIZE = 20;

const ImportModal = ({ onClose, onImport }: ImportModalProps) => {
    const [search, setSearch] = useState('');
    const [searchedFor, setSearchedFor] = useState('');
    const candidatesQuery = useInfiniteQuery({
        queryKey: ['lms-import-candidates', searchedFor],
        queryFn: ({ pageParam }) =>
            getImportableCourses({
                search: searchedFor,
                page: pageParam,
                perPage: IMPORT_PAGE_SIZE,
            }),
        initialPageParam: 1,
        getNextPageParam: (lastPage, pages) =>
            pages.length < lastPage.totalPages ? pages.length + 1 : undefined,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const candidates = candidatesQuery.data?.pages.flatMap((page) => page.items) ?? [];

    const [selectedId, setSelectedId] = useState<number | null>(null);
    const importMutation = useMutation({
        mutationFn: importCourse,
        onSuccess: (response) => onImport(response),
        onError: (error: unknown) =>
            toast.error(
                sprintf(
                    /* translators: %s: the reason the import failed. */
                    __('Import failed: %s', 'iarf-network'),
                    importRefusalSentence(error) ??
                        getApiErrorMessage(error, __('Unknown error', 'iarf-network')),
                ),
            ),
    });

    // The choice belongs to the list it was made in: another search starts without one.
    const runSearch = () => {
        const next = search.trim();
        if (next === searchedFor) return;
        setSelectedId(null);
        setSearchedFor(next);
    };

    return (
        <Dialog
            size="lg"
            title={__('Import from Library', 'iarf-network')}
            onClose={onClose}
            onSubmit={() => {
                if (selectedId) importMutation.mutate(selectedId);
            }}
            submitLabel={
                importMutation.isPending
                    ? __('Importing...', 'iarf-network')
                    : __('Import Selected', 'iarf-network')
            }
            submitDisabled={!selectedId || importMutation.isPending}
        >
            <p className="text-sm text-gray-500 mb-4">
                {__(
                    'Select a course, webinar, or event recording created in the Library to import into the LMS.',
                    'iarf-network',
                )}
            </p>

            <div className="mb-4 flex gap-2" role="search">
                <TextField
                    type="search"
                    aria-label={__('Search the Library', 'iarf-network')}
                    placeholder={__('Search the Library', 'iarf-network')}
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            runSearch();
                        }
                    }}
                    className="flex-1"
                />
                <Button variant="default" onClick={runSearch}>
                    {__('Search', 'iarf-network')}
                </Button>
            </div>

            {candidatesQuery.isError && !candidatesQuery.data ? (
                <LoadFailed
                    query={candidatesQuery}
                    message={__('The Library courses could not be loaded.', 'iarf-network')}
                />
            ) : candidatesQuery.isPending ? (
                <div className="text-center py-8 text-gray-500">
                    {__('Loading library items...', 'iarf-network')}
                </div>
            ) : candidates.length === 0 ? (
                <div className="text-center py-8 border-2 border-dashed border-gray-200 rounded-xl text-gray-500">
                    {searchedFor
                        ? __('Nothing in the Library matches this search.', 'iarf-network')
                        : __('No importable courses found.', 'iarf-network')}
                </div>
            ) : (
                <div className="grid grid-cols-1 gap-3">
                    {candidates.map((item) => (
                        <button
                            type="button"
                            key={item.id}
                            aria-pressed={selectedId === item.id}
                            onClick={() => setSelectedId(item.id)}
                            className={`w-full p-3 rounded-lg border flex items-center gap-4 cursor-pointer text-left transition-all ${selectedId === item.id ? 'border-primary bg-blue-50 ring-1 ring-primary' : 'border-gray-200 hover:border-gray-300 hover:bg-gray-50'}`}
                        >
                            <div className="w-12 h-12 bg-gray-200 rounded overflow-hidden flex-shrink-0">
                                {item.thumbnail ? (
                                    <img
                                        src={item.thumbnail}
                                        className="w-full h-full object-cover"
                                        alt=""
                                    />
                                ) : (
                                    <div className="w-full h-full flex items-center justify-center text-gray-500">
                                        <Icon name="book" />
                                    </div>
                                )}
                            </div>
                            <div className="flex-1">
                                <div className="font-bold text-gray-800 flex items-center gap-2">
                                    {item.title}
                                    {item.type && (
                                        <span className="text-[11px] uppercase bg-gray-200 text-gray-600 px-1.5 py-0.5 rounded">
                                            {item.type}
                                        </span>
                                    )}
                                </div>
                                <div className="text-xs text-gray-500">
                                    {sprintf(
                                        /* translators: %s: the date the item was created. */
                                        __('Created: %s', 'iarf-network'),
                                        new Date(item.date).toLocaleDateString(displayLocale()),
                                    )}
                                </div>
                            </div>
                            {selectedId === item.id && (
                                <Icon name="circle-check" className="text-primary text-xl" />
                            )}
                        </button>
                    ))}
                </div>
            )}
            {candidatesQuery.hasNextPage && (
                <div className="mt-4 text-center">
                    <Button
                        variant="default"
                        onClick={() => candidatesQuery.fetchNextPage()}
                        disabled={candidatesQuery.isFetchingNextPage}
                    >
                        {candidatesQuery.isFetchingNextPage
                            ? __('Loading...', 'iarf-network')
                            : __('Show more', 'iarf-network')}
                    </Button>
                </div>
            )}
            {candidatesQuery.isFetchNextPageError && (
                <LoadFailed
                    query={candidatesQuery}
                    message={__('More courses could not be loaded.', 'iarf-network')}
                />
            )}
        </Dialog>
    );
};

export default function CourseList() {
    'use memo';
    const isLoggedIn = Number(settings.user_id) > 0;
    const isApprovedMember = isLoggedIn && settings.approval_status !== 'pending';
    const [storedScope, setStoredScope] = useState<CourseScope>(() => {
        if (!settings.is_site_admin || typeof window === 'undefined') return 'all';
        const panel = new URLSearchParams(window.location.search).get('panel');
        if (panel === 'languages') return 'manage_languages';
        if (panel === 'instructors') return 'manage_instructors';
        if (panel === 'settings') return 'manage_settings';
        return 'all';
    }); // all, mine, instructor, translations, management panels
    const location = useLocation();
    // The calendar and My Learning are linkable (?view=calendar, ?view=mine), so the address
    // decides them and Back and Forward move between them and the other sections.
    const view = new URLSearchParams(location.search).get('view');
    const scope: CourseScope =
        view === 'calendar' || (view === 'mine' && isApprovedMember) ? view : storedScope;
    // The calendar lists the public catalogue: same read, same cache entry.
    const listScope = scope === 'calendar' ? 'all' : scope;
    const isAdminPanel =
        scope === 'manage_instructors' ||
        scope === 'manage_languages' ||
        scope === 'manage_settings';
    const [showAllPast, setShowAllPast] = useState(false);
    const [showCourses, setShowCourses] = useState(true);
    const [showWebinars, setShowWebinars] = useState(true);
    const [showSeries, setShowSeries] = useState(true);
    const [showEvents, setShowEvents] = useState(true);
    const [catalogFilter, setCatalogFilter] = useState<CatalogFilter>('all');
    const initialContentLanguagePreference = useMemo(
        () =>
            // A language-prefixed catalogue reads in its prefix language, exactly like a
            // prefixed course page.
            pageLanguagePreference(window.location.search, ROUTE_PREFIX || undefined),
        [],
    );
    const automaticContentLanguagePreference = useMemo(
        () =>
            resolveCourseContentLanguagePreference({
                browserLanguage: CONTENT_LANGUAGE_OWNED ? undefined : BROWSER_LANGUAGE,
                siteLocale: settings.locale,
                documentLanguage:
                    typeof document !== 'undefined' ? document.documentElement.lang : undefined,
            }),
        [],
    );
    const [selectedContentLanguage, setSelectedContentLanguage] = useState<string | undefined>(
        () =>
            initialContentLanguagePreference.origin === 'explicit' ||
            initialContentLanguagePreference.origin === 'saved'
                ? initialContentLanguagePreference.requestedLanguage
                : undefined,
    );
    const [usesAutomaticContentLanguage, setUsesAutomaticContentLanguage] = useState(
        () =>
            initialContentLanguagePreference.origin === 'automatic' ||
            initialContentLanguagePreference.origin === 'site-default',
    );
    const [availableLanguage, setAvailableLanguage] = useState('');
    const [searchQuery, setSearchQuery] = useState('');
    const [accessFilter, setAccessFilter] = useState<CatalogAccessFilter>('');
    const [filtersOpen, setFiltersOpen] = useState(
        () => typeof window !== 'undefined' && window.matchMedia('(min-width: 1024px)').matches,
    );
    const queryClient = useQueryClient();
    const navigate = useNavigate();
    const selectScope = useCallback(
        (next: CourseScope) => {
            const params = new URLSearchParams(location.search);
            if (next === 'calendar' || next === 'mine') params.set('view', next);
            else {
                setStoredScope(next);
                params.delete('view');
            }
            const search = params.toString() ? `?${params.toString()}` : '';
            if (search === location.search) return;
            void navigate(
                { pathname: location.pathname, search, hash: location.hash },
                { preventScrollReset: true },
            );
        },
        [location.hash, location.pathname, location.search, navigate],
    );
    const partnerExpanded = isPartnerLearningFragment(location.hash);
    const togglePartnerLearning = () => {
        void navigate(
            {
                pathname: location.pathname,
                search: location.search,
                hash: partnerExpanded ? '' : '#partner-learning-heading',
            },
            { replace: true, preventScrollReset: true },
        );
    };
    const introEditor = useCatalogueIntroDraft();
    const headerMediaRef = useRef<HTMLDivElement>(null);
    const actionsRef = useRef<HTMLDetailsElement>(null);
    useEffect(() => {
        const handlePointer = (event: PointerEvent) => {
            const menu = actionsRef.current;
            if (menu?.open && event.target instanceof Node && !menu.contains(event.target)) {
                menu.open = false;
            }
        };
        const handleEscape = (event: KeyboardEvent) => {
            const menu = actionsRef.current;
            if (event.key === 'Escape' && menu?.open) {
                menu.open = false;
                menu.querySelector('summary')?.focus();
            }
        };
        document.addEventListener('pointerdown', handlePointer);
        document.addEventListener('keydown', handleEscape);
        return () => {
            document.removeEventListener('pointerdown', handlePointer);
            document.removeEventListener('keydown', handleEscape);
        };
    }, []);
    const [showImport, setShowImport] = useState(false); // Import Modal State
    const [showUserSearch, setShowUserSearch] = useState(false);
    const [instructorSearch, setInstructorSearch] = useState('');
    const [instructorGrantReason, setInstructorGrantReason] = useState('');

    const { data: translationAssignments = [] } = useQuery({
        queryKey: ['lms-course-translation-assignments'],
        queryFn: () => getCourses({ scope: 'translations' }),
        enabled: isApprovedMember,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const { data: contentLanguages = [] } = useQuery({
        queryKey: ['lms-content-languages'],
        queryFn: () => getContentLanguages().catch((): ContentLanguage[] => []),
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });

    // Do not turn a browser/site locale into a saved preference. The API resolves
    // this request per course against complete, published learner variants.
    const contentLanguage =
        (usesAutomaticContentLanguage
            ? automaticContentLanguagePreference.requestedLanguage
            : selectedContentLanguage) || 'en';

    const coursesQuery = useQuery({
        queryKey: ['lms-courses', listScope, contentLanguage, availableLanguage, isAdminPanel],
        queryFn: () =>
            isAdminPanel
                ? Promise.resolve([])
                : listScope === 'all' && !availableLanguage
                  ? getCatalogue(contentLanguage, Boolean(ROUTE_PREFIX))
                  : getCourses({
                        scope: listScope,
                        lang: contentLanguage,
                        ...(availableLanguage ? { available_language: availableLanguage } : {}),
                        ...catalogueEquivalents(listScope),
                        // The catalogue's own list reads the card fields only.
                        ...(listScope === 'all' ? { fields: 'card' } : {}),
                    }),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        placeholderData: keepListWithinSection(listScope, isAdminPanel),
        // A list that failed to load is tried again when the reader returns to the window.
        refetchOnWindowFocus: (query) => query.state.status === 'error',
    });
    const { data: courses, isLoading } = coursesQuery;
    const coursesState = catalogueListState(coursesQuery);

    // Keep the editorial upcoming strip anchored to the public catalogue rather
    // than whichever personal/admin tab happens to be selected (My Learning
    // alone shows the person's own sessions). On the default
    // catalogue view this shares the exact React Query cache key with the main
    // course request, so it does not create a duplicate network fetch.
    const { data: upcomingCatalogCourses = [] } = useQuery({
        queryKey: ['lms-courses', 'all', contentLanguage, '', false],
        queryFn: () => getCatalogue(contentLanguage, Boolean(ROUTE_PREFIX)),
        enabled: !isAdminPanel,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    // The prefixed router keeps or drops the prefix on course links from what
    // each list item says about its equivalents.
    useEffect(() => {
        courses?.forEach(recordCourseEquivalents);
        upcomingCatalogCourses.forEach(recordCourseEquivalents);
    }, [courses, upcomingCatalogCourses]);

    const nextCoverBoundary = useMemo(() => {
        const boundaries = [...(courses || []), ...upcomingCatalogCourses]
            .filter((course) => course.hero_image?.source === 'session')
            .map((course) => Date.parse(course.hero_image?.changes_at || ''))
            .filter(Number.isFinite);
        return boundaries.length ? Math.min(...boundaries) : null;
    }, [courses, upcomingCatalogCourses]);
    useEffect(() => {
        if (nextCoverBoundary === null || isAdminPanel) return;
        const refresh = () => void queryClient.invalidateQueries({ queryKey: ['lms-courses'] });
        let timer: number;
        const schedule = () => {
            const remaining = nextCoverBoundary - Date.now() + 500;
            timer = window.setTimeout(
                remaining > 2_147_483_647 ? schedule : refresh,
                remaining > 0 ? Math.min(remaining, 2_147_483_647) : 60_000,
            );
        };
        schedule();
        const onVisible = () => {
            if (document.visibilityState === 'visible' && Date.now() >= nextCoverBoundary)
                refresh();
        };
        document.addEventListener('visibilitychange', onVisible);
        return () => {
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [isAdminPanel, nextCoverBoundary, queryClient]);

    const learnerContentLanguages = useMemo(() => {
        if (!courses?.length) return contentLanguages;
        const eligibleCodes = new Set<string>();
        courses.forEach((course) => {
            (course.available_languages || []).forEach(
                (entry: CourseLanguageAvailability | string) => {
                    if (typeof entry === 'string') {
                        if (
                            entry.toLowerCase() ===
                            String(course.source_language || 'en').toLowerCase()
                        ) {
                            eligibleCodes.add(entry.toLowerCase());
                        }
                        return;
                    }
                    if (!entry.source && entry.has_translated_session !== true) return;
                    const code = entry.language || entry.language_code || '';
                    if (code) eligibleCodes.add(code.toLowerCase());
                },
            );
        });
        return contentLanguages.filter((language) =>
            eligibleCodes.has(languageCode(language).toLowerCase()),
        );
    }, [contentLanguages, courses]);

    const matchingContentLanguage = learnerContentLanguages.find((language) =>
        courseContentLanguageMatches(languageCode(language), contentLanguage),
    );
    const contentLanguageIsEligible = Boolean(matchingContentLanguage);
    const contentLanguageSelectorValue = usesAutomaticContentLanguage
        ? 'automatic'
        : matchingContentLanguage
          ? languageCode(matchingContentLanguage)
          : 'unavailable';
    const selectContentLanguage = (language: string) => {
        if (language === 'automatic') {
            setSelectedContentLanguage(undefined);
            setUsesAutomaticContentLanguage(true);
            clearContentLanguageChoice();
            return;
        }
        setSelectedContentLanguage(language);
        setUsesAutomaticContentLanguage(false);
        writeContentLanguageChoice(language);
    };

    // The header's title and intro follow the interface language of the page.
    const headerLanguage = primaryLanguage(interfaceLocale);
    const settingsQuery = useQuery({
        queryKey: [
            'lms-settings',
            scope === 'manage_settings' ? 'inspection' : 'public',
            headerLanguage,
        ],
        queryFn: () => getLmsSettings(scope === 'manage_settings', headerLanguage),
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    const {
        data: lmsSettings,
        isLoading: settingsLoading,
        failureCount: settingsFailures,
    } = settingsQuery;
    const {
        data: partnerLearning,
        isPending: partnerLearningLoading,
        isError: partnerLearningError,
        refetch: retryPartnerLearning,
    } = useQuery({
        queryKey: ['partner-learning'],
        queryFn: () => getPartnerLearning(),
        enabled:
            ((scope === 'all' && partnerExpanded) || scope === 'manage_settings') &&
            Boolean(lmsSettings?.partner_learning_enabled),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const visiblePartnerLearning = lmsSettings?.partner_learning_enabled
        ? partnerLearning
        : undefined;
    const isPartnerCatalogueScope = scope === 'all';
    const showPartnerGateway =
        isPartnerCatalogueScope &&
        catalogFilter !== 'archive' &&
        Boolean(lmsSettings?.partner_learning_enabled);
    const partnerPanel =
        showPartnerGateway && partnerExpanded ? (
            <section
                id="partner-learning-panel"
                aria-label={__('Partner learning opportunities', 'iarf-network')}
                aria-busy={partnerLearningLoading}
                className="mt-4 border-t border-border pt-8 sm:pt-10"
            >
                {partnerLearningLoading ? (
                    <p role="status" className="py-6 text-sm text-slate-600">
                        {__('Loading partner courses…', 'iarf-network')}
                    </p>
                ) : partnerLearningError ? (
                    <div role="alert" className="py-6 text-sm text-slate-700">
                        <p>{__('We could not load partner courses.', 'iarf-network')}</p>
                        <button
                            type="button"
                            onClick={() => {
                                void retryPartnerLearning();
                            }}
                            className="catalogue-text-action mt-3 font-bold text-primary hover:underline"
                        >
                            {__('Try again', 'iarf-network')}
                        </button>
                    </div>
                ) : visiblePartnerLearning?.status === 'ready' &&
                  visiblePartnerLearning.item_count > 0 ? (
                    <Suspense
                        fallback={
                            <p role="status" className="py-6 text-sm text-slate-600">
                                {__('Opening partner courses…', 'iarf-network')}
                            </p>
                        }
                    >
                        <PartnerLearningSection catalogue={visiblePartnerLearning} />
                    </Suspense>
                ) : (
                    <p role="status" className="py-6 text-sm text-slate-600">
                        {__(
                            'No partner courses are available here at the moment. Please check again later.',
                            'iarf-network',
                        )}
                    </p>
                )}
                <button
                    type="button"
                    onClick={() => {
                        togglePartnerLearning();
                        document.getElementById('partner-learning-heading')?.focus();
                    }}
                    className="catalogue-text-action mt-5 text-sm font-bold text-primary hover:underline"
                >
                    {__('Hide partner courses', 'iarf-network')}
                </button>
            </section>
        ) : undefined;
    useEffect(() => {
        if (partnerExpanded && showPartnerGateway && !isLoading)
            document.getElementById('partner-learning-heading')?.scrollIntoView({ block: 'start' });
    }, [partnerExpanded, showPartnerGateway, isLoading]);
    const introHtml = introEditor.value ?? lmsSettings?.intro_html ?? '';
    // While the header is being edited, the preview shows the stored source draft.
    const localisedHeader = introEditor.editing ? undefined : lmsSettings;
    const catalogueHeader: CatalogueHeaderDraft = introEditor.header ?? {
        title: lmsSettings?.catalogue_title || __('E-Learning Platform', 'iarf-network'),
        imageAttachmentId: Number(lmsSettings?.catalogue_image_attachment_id || 0),
        imageUrl: lmsSettings?.catalogue_image_url || '',
        imagePosition: normalizeCoverPosition(lmsSettings?.catalogue_image_position),
        overlayColor: lmsSettings?.catalogue_overlay_color || '#000000',
        overlayIntensity: lmsSettings?.catalogue_overlay_intensity ?? 80,
    };
    const beginHeaderEditing = () => {
        introEditor.begin(lmsSettings?.intro_html || '', catalogueHeader);
        if (!updateSettingsMutation.isPending) updateSettingsMutation.reset();
    };

    const updateSettingsMutation = useMutation({
        mutationFn: (input: { html: string; session: number; header: CatalogueHeaderDraft }) =>
            updateLmsSettings({
                intro_html: input.html,
                catalogue_title: input.header.title,
                catalogue_image_attachment_id: input.header.imageAttachmentId,
                catalogue_image_position: input.header.imagePosition,
                catalogue_overlay_color: input.header.overlayColor,
                catalogue_overlay_intensity: input.header.overlayIntensity,
            }),
        onSuccess: async (_response, input) => {
            await queryClient.invalidateQueries({ queryKey: ['lms-settings'] });
            introEditor.acknowledge(input.session, input.html, input.header);
            toast.success(__('Catalogue header saved.', 'iarf-network'));
        },
        onError: (error: unknown) => {
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The catalogue header could not be saved.', 'iarf-network'),
                ),
            );
        },
    });

    const canCreate = isApprovedMember && (settings.is_site_admin || settings.is_lms_instructor);

    const normalizedSearchQuery = searchQuery.trim().toLowerCase();
    const filteredCourses =
        courses?.filter((c) => {
            if (normalizedSearchQuery) {
                const instructorNames = [
                    c.instructor?.name,
                    c.instructor_name_override,
                    ...(c.contributors || []).map(
                        (contributor) => contributor.display_name || contributor.name || '',
                    ),
                    ...(c.organisers || []).map(
                        (organiser) => organiser.display_name || organiser.name || '',
                    ),
                ];
                const searchable =
                    `${c.title || ''} ${(c.description || '').replace(/<[^>]+>/g, ' ')} ${instructorNames.join(' ')}`.toLowerCase();
                if (!searchable.includes(normalizedSearchQuery)) return false;
            }
            if (accessFilter && c.access_mode !== accessFilter) return false;
            if (
                availableLanguage &&
                !(c.available_languages || []).some(
                    (entry: CourseLanguageAvailability | string) => {
                        const code =
                            typeof entry === 'string'
                                ? entry
                                : entry.language || entry.language_code || '';
                        const eligible =
                            typeof entry === 'string'
                                ? code.toLowerCase() ===
                                  String(c.source_language || 'en').toLowerCase()
                                : Boolean(entry.source || entry.has_translated_session);
                        return eligible && code === availableLanguage;
                    },
                )
            )
                return false;
            if (c.type === 'webinar') return showWebinars;
            if (c.type === 'series') return showSeries;
            if (c.type === 'event') return showEvents;
            return showCourses;
        }) || [];

    const [catalogueNow] = useState(() => Date.now());
    const activeCourses =
        catalogFilter === 'archive'
            ? []
            : sortRunningCourses(
                  filteredCourses.filter((c) => courseCatalogueGroup(c) === 'current'),
                  catalogueNow,
              );
    const selfPacedCourses =
        catalogFilter === 'archive'
            ? []
            : filteredCourses.filter((c) => courseCatalogueGroup(c) === 'self_paced');
    const pastCourses =
        catalogFilter === 'running'
            ? []
            : filteredCourses
                  .filter((c) => courseCatalogueGroup(c) === 'past')
                  .sort((a, b) => {
                      const getLatestDate = (course: Course): number => {
                          const ds =
                              course.last_session_date ||
                              course.first_session_date ||
                              course.created_at;
                          return ds ? new Date(ds).getTime() : 0;
                      };
                      return getLatestDate(b) - getLatestDate(a);
                  });

    const scopeItems = useMemo(
        () => [
            {
                id: 'all',
                label: __('Catalog', 'iarf-network'),
                icon: 'book-open',
                onSelect: () => selectScope('all'),
            },
            {
                id: 'calendar',
                label: __('Calendar', 'iarf-network'),
                icon: 'calendar-days',
                onSelect: () => selectScope('calendar'),
            },
            ...(isApprovedMember
                ? [
                      {
                          id: 'mine',
                          label: __('My Learning', 'iarf-network'),
                          icon: 'bookmark',
                          onSelect: () => selectScope('mine'),
                      },
                  ]
                : []),
            ...(canCreate
                ? [
                      {
                          id: 'instructor',
                          label: __('Instructor / Leader', 'iarf-network'),
                          icon: 'user-check',
                          onSelect: () => selectScope('instructor'),
                      },
                  ]
                : []),
            ...(translationAssignments.length
                ? [
                      {
                          id: 'translations',
                          label: __('Translations', 'iarf-network'),
                          icon: 'globe',
                          onSelect: () => selectScope('translations'),
                      },
                  ]
                : []),
            ...(settings.is_site_admin
                ? [
                      {
                          id: 'manage_languages',
                          label: __('Languages', 'iarf-network'),
                          icon: 'language',
                          onSelect: () => selectScope('manage_languages'),
                      },
                      {
                          id: 'manage_instructors',
                          label: __('Manage Instructors', 'iarf-network'),
                          icon: 'users-gear',
                          onSelect: () => selectScope('manage_instructors'),
                      },
                      {
                          id: 'manage_settings',
                          label: __('Settings', 'iarf-network'),
                          icon: 'cog',
                          onSelect: () => selectScope('manage_settings'),
                      },
                  ]
                : []),
        ],
        [canCreate, isApprovedMember, selectScope, translationAssignments.length],
    );

    const hasContentFilters = Boolean(
        searchQuery ||
        accessFilter ||
        availableLanguage ||
        !showCourses ||
        !showWebinars ||
        !showSeries ||
        !showEvents,
    );
    const hasActiveFilters = hasContentFilters || (scope !== 'calendar' && catalogFilter !== 'all');

    // P9: the past shelf opens with its newest rows; a search or the archive filter shows all.
    const PAST_SHELF_ROWS = 8;
    const visiblePastCourses =
        showAllPast || hasActiveFilters || catalogFilter === 'archive'
            ? pastCourses
            : pastCourses.slice(0, PAST_SHELF_ROWS);

    const resetCatalogFilters = () => {
        setSearchQuery('');
        setAccessFilter('');
        setAvailableLanguage('');
        setCatalogFilter('all');
        setShowCourses(true);
        setShowWebinars(true);
        setShowSeries(true);
        setShowEvents(true);
    };

    // The header's text sets its height: wait for it, or it pushes the courses down.
    const headerPending = settingsLoading && settingsFailures === 0 && scope !== 'manage_settings';

    // Match the lazy-route fallback exactly on a cold visit. Later filter and
    // scope fetches retain the existing catalogue through placeholderData.
    if ((isLoading && !courses) || headerPending) {
        return (
            <RouteLoading
                label={__('Loading courses...', 'iarf-network')}
                variant="catalog"
                suppressRecent={false}
            />
        );
    }

    return (
        <div className="iarf-lms-catalog">
            <CatalogueHeader
                header={catalogueHeader}
                description={introHtml}
                titleDisplay={localisedHeader?.catalogue_title_display}
                titleLanguage={localisedHeader?.catalogue_title_language}
                descriptionDisplay={localisedHeader?.intro_html_display}
                descriptionLanguage={localisedHeader?.intro_language}
                mediaRef={headerMediaRef}
                editing={introEditor.editing && !isAdminPanel}
                actions={
                    !isAdminPanel && (canCreate || settings.is_site_admin) ? (
                        <details className="catalogue-actions-menu" ref={actionsRef}>
                            <summary
                                role="button"
                                aria-label={__('Catalogue actions', 'iarf-network')}
                                title={__('Catalogue actions', 'iarf-network')}
                            >
                                <Icon name="ellipsis-vertical" />
                            </summary>
                            <div className="catalogue-actions-panel">
                                {settings.is_site_admin && !introEditor.editing && (
                                    <button
                                        type="button"
                                        disabled={!lmsSettings}
                                        onClick={(event) => {
                                            event.currentTarget
                                                .closest('details')
                                                ?.removeAttribute('open');
                                            beginHeaderEditing();
                                        }}
                                    >
                                        <Icon name="pen" /> {__('Edit header', 'iarf-network')}
                                    </button>
                                )}
                                {canCreate && (
                                    <>
                                        <Link to={`${ROOT}/courses/create`}>
                                            <Icon name="plus" /> {__('Create Item', 'iarf-network')}
                                        </Link>
                                        {window.IARF_Settings?.has_free_library && (
                                            <button
                                                type="button"
                                                onClick={(event) => {
                                                    event.currentTarget
                                                        .closest('details')
                                                        ?.removeAttribute('open');
                                                    setShowImport(true);
                                                }}
                                            >
                                                <Icon name="cloud-arrow-down" />{' '}
                                                {__('Import', 'iarf-network')}
                                            </button>
                                        )}
                                    </>
                                )}
                            </div>
                        </details>
                    ) : undefined
                }
            />
            <div className="catalogue-page-content">
                {introEditor.editing && !isAdminPanel && (
                    <Suspense
                        fallback={
                            <div role="status">{__('Opening header editor…', 'iarf-network')}</div>
                        }
                    >
                        <CatalogueIntroEditor
                            value={introHtml}
                            header={catalogueHeader}
                            onHeaderChange={introEditor.changeHeader}
                            getPreviewAspectRatio={() => {
                                const bounds = headerMediaRef.current?.getBoundingClientRect();
                                return bounds?.width && bounds.height
                                    ? bounds.width / bounds.height
                                    : 3;
                            }}
                            editMode={introEditor.mode}
                            onModeChange={introEditor.changeMode}
                            onChange={introEditor.change}
                            onCancel={introEditor.cancel}
                            onSave={() =>
                                updateSettingsMutation.mutate({
                                    html: introHtml,
                                    session: introEditor.session,
                                    header: catalogueHeader,
                                })
                            }
                            saving={updateSettingsMutation.isPending}
                            error={
                                updateSettingsMutation.isError
                                    ? getApiErrorMessage(
                                          updateSettingsMutation.error,
                                          __(
                                              'The catalogue header could not be saved. Your changes are still here; please try again.',
                                              'iarf-network',
                                          ),
                                      )
                                    : undefined
                            }
                        />
                    </Suspense>
                )}

                {!isAdminPanel && (
                    <UpcomingSessionsRibbon
                        // Under My Learning the person's own sessions; the list of that tab holds their courses.
                        courses={scope === 'mine' ? (courses ?? []) : upcomingCatalogCourses}
                        onShowCalendar={
                            scope === 'calendar' ? undefined : () => selectScope('calendar')
                        }
                    />
                )}

                <div className="catalogue-tabrow mb-8 flex items-center gap-3 border-b border-gray-200">
                    <div className="min-w-0 flex-1">
                        <ResponsiveSelectionBar
                            items={scopeItems}
                            activeId={scope}
                            ariaLabel={__('E-Learning sections', 'iarf-network')}
                            size="large"
                            moreLabel={__('More', 'iarf-network')}
                        />
                    </div>
                    {/* P9: beside the tabs, not in a row of its own above the first course. */}
                    {!isAdminPanel && (
                        <Button
                            onClick={() => setFiltersOpen((open) => !open)}
                            aria-expanded={filtersOpen}
                            aria-controls="course-catalog-filters"
                            variant={filtersOpen || hasActiveFilters ? 'selected' : 'default'}
                            icon="sliders"
                            label={
                                filtersOpen
                                    ? __('Hide filters', 'iarf-network')
                                    : __('Filters', 'iarf-network')
                            }
                            // On a phone the icon alone, so the Calendar tab stays in view.
                            hideLabelOnMobile
                            aria-label={
                                filtersOpen
                                    ? __('Hide filters', 'iarf-network')
                                    : __('Filters', 'iarf-network')
                            }
                            className="catalogue-filters-toggle flex-none"
                        />
                    )}
                </div>

                {scope === 'manage_instructors' && settings.is_site_admin && (
                    <Suspense
                        fallback={
                            <div role="status">{__('Loading instructors…', 'iarf-network')}</div>
                        }
                    >
                        <CatalogueInstructorsPanel
                            showUserSearch={showUserSearch}
                            setShowUserSearch={setShowUserSearch}
                            instructorSearch={instructorSearch}
                            setInstructorSearch={setInstructorSearch}
                            instructorGrantReason={instructorGrantReason}
                            setInstructorGrantReason={setInstructorGrantReason}
                        />
                    </Suspense>
                )}

                {scope === 'manage_languages' && settings.is_site_admin && (
                    <Suspense
                        fallback={
                            <div role="status">
                                {__('Loading language registry…', 'iarf-network')}
                            </div>
                        }
                    >
                        <CatalogueLanguageRegistry />
                    </Suspense>
                )}

                {scope === 'manage_settings' && settings.is_site_admin && (
                    <Suspense
                        fallback={
                            <div role="status">
                                {__('Loading catalogue settings…', 'iarf-network')}
                            </div>
                        }
                    >
                        <CatalogueSettingsPanel
                            lmsSettings={lmsSettings}
                            lmsSettingsQuery={settingsQuery}
                            partnerLearning={partnerLearning}
                        />
                    </Suspense>
                )}

                {!isAdminPanel && !isLoggedIn && <CatalogueVisitorNote />}

                {!isAdminPanel && (
                    <>
                        <div
                            className={`grid items-start gap-6 ${filtersOpen ? 'lg:grid-cols-[17rem_minmax(0,1fr)]' : 'grid-cols-1'}`}
                        >
                            {filtersOpen && (
                                <aside
                                    id="course-catalog-filters"
                                    className="course-catalog-filter-panel rounded-2xl border border-border bg-slate-50 p-4 shadow-sm lg:sticky lg:top-24"
                                >
                                    {hasActiveFilters && (
                                        <div className="mb-3 flex justify-end">
                                            <button
                                                type="button"
                                                onClick={resetCatalogFilters}
                                                className="catalogue-text-action text-xs font-bold text-primary hover:underline"
                                            >
                                                {__('Reset', 'iarf-network')}
                                            </button>
                                        </div>
                                    )}

                                    <label className="block text-[11px] font-bold uppercase tracking-wider text-gray-500">
                                        {__('Search', 'iarf-network')}
                                        <TextField
                                            icon="search"
                                            fieldSize="sm"
                                            value={searchQuery}
                                            onChange={(event) => setSearchQuery(event.target.value)}
                                            type="search"
                                            placeholder={__(
                                                'Title, description, or instructor',
                                                'iarf-network',
                                            )}
                                            shellClassName="mt-1.5 bg-white"
                                            className="font-normal normal-case tracking-normal"
                                        />
                                    </label>

                                    {scope !== 'calendar' && (
                                        <div
                                            role="group"
                                            aria-labelledby="course-filter-status-label"
                                            className="mt-3"
                                        >
                                            <div
                                                id="course-filter-status-label"
                                                className="mb-3 text-[11px] font-bold uppercase tracking-wider text-gray-500"
                                            >
                                                {__('Status', 'iarf-network')}
                                            </div>
                                            <div className="grid grid-cols-3 rounded-lg border border-gray-200 bg-white p-1">
                                                {(
                                                    [
                                                        ['all', __('All', 'iarf-network')],
                                                        ['running', __('Running', 'iarf-network')],
                                                        ['archive', __('Archive', 'iarf-network')],
                                                    ] as const
                                                ).map(([value, label]) => (
                                                    <button
                                                        key={value}
                                                        type="button"
                                                        onClick={() => setCatalogFilter(value)}
                                                        aria-pressed={catalogFilter === value}
                                                        className={`catalogue-status-option rounded-md px-2 py-1.5 text-xs font-bold transition-colors ${catalogFilter === value ? 'bg-blue-50 text-primary shadow-sm' : 'text-gray-500 hover:text-gray-800'}`}
                                                    >
                                                        {label}
                                                    </button>
                                                ))}
                                            </div>
                                        </div>
                                    )}

                                    <div
                                        role="group"
                                        aria-labelledby="course-filter-type-label"
                                        className="mt-3"
                                    >
                                        <div
                                            id="course-filter-type-label"
                                            className="mb-3 text-[11px] font-bold uppercase tracking-wider text-gray-500"
                                        >
                                            {__('Type', 'iarf-network')}
                                        </div>
                                        <div className="space-y-3">
                                            <Toggle
                                                label={__('Courses', 'iarf-network')}
                                                checked={showCourses}
                                                onChange={setShowCourses}
                                            />
                                            <Toggle
                                                label={__('Webinars', 'iarf-network')}
                                                checked={showWebinars}
                                                onChange={setShowWebinars}
                                            />
                                            <Toggle
                                                label={__('Discussion Series', 'iarf-network')}
                                                checked={showSeries}
                                                onChange={setShowSeries}
                                            />
                                            <Toggle
                                                label={__('Events', 'iarf-network')}
                                                checked={showEvents}
                                                onChange={setShowEvents}
                                            />
                                        </div>
                                    </div>

                                    <div
                                        role="group"
                                        aria-labelledby="course-filter-access-label"
                                        className="mt-3"
                                    >
                                        <div
                                            id="course-filter-access-label"
                                            className="mb-3 text-[11px] font-bold uppercase tracking-wider text-gray-500"
                                        >
                                            {__('Access', 'iarf-network')}
                                        </div>
                                        <select
                                            aria-labelledby="course-filter-access-label"
                                            value={accessFilter}
                                            onChange={(event) =>
                                                setAccessFilter(
                                                    event.target.value as CatalogAccessFilter,
                                                )
                                            }
                                            className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm text-gray-800"
                                        >
                                            <option value="">
                                                {__('Any access', 'iarf-network')}
                                            </option>
                                            <option value="public">
                                                {__('Public', 'iarf-network')}
                                            </option>
                                            <option value="members">
                                                {__('Members', 'iarf-network')}
                                            </option>
                                            <option value="enrollment">
                                                {__('Enrolment', 'iarf-network')}
                                            </option>
                                        </select>
                                    </div>

                                    {Boolean(
                                        lmsSettings?.localized_public_reads_enabled ||
                                        courses?.some(
                                            (course) =>
                                                course.feature_flags?.localized_public_reads,
                                        ),
                                    ) && (
                                        <div
                                            role="group"
                                            aria-labelledby="course-filter-language-label"
                                            className="mt-3"
                                        >
                                            <div
                                                id="course-filter-language-label"
                                                className="mb-3 text-[11px] font-bold uppercase tracking-wider text-gray-500"
                                            >
                                                {__('Language', 'iarf-network')}
                                            </div>
                                            {!CONTENT_LANGUAGE_OWNED && !ROUTE_PREFIX && (
                                                <label className="block text-xs font-bold text-gray-600">
                                                    {__('Read in', 'iarf-network')}
                                                    <select
                                                        value={contentLanguageSelectorValue}
                                                        onChange={(event) =>
                                                            selectContentLanguage(
                                                                event.target.value,
                                                            )
                                                        }
                                                        className="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-800"
                                                    >
                                                        <option value="automatic">
                                                            {__(
                                                                'Automatic — use each course’s available language',
                                                                'iarf-network',
                                                            )}
                                                        </option>
                                                        {!contentLanguageIsEligible &&
                                                            !usesAutomaticContentLanguage && (
                                                                <option
                                                                    value="unavailable"
                                                                    disabled
                                                                >
                                                                    {sprintf(
                                                                        /* translators: %s: the language code the reader asked for. */
                                                                        __(
                                                                            'Requested %s — course source where needed',
                                                                            'iarf-network',
                                                                        ),
                                                                        contentLanguage,
                                                                    )}
                                                                </option>
                                                            )}
                                                        {(learnerContentLanguages.length
                                                            ? learnerContentLanguages
                                                            : [
                                                                  {
                                                                      code: 'en',
                                                                      label: __(
                                                                          'English',
                                                                          'iarf-network',
                                                                      ),
                                                                  },
                                                              ]
                                                        ).map((language) => (
                                                            <option
                                                                key={languageCode(language)}
                                                                value={languageCode(language)}
                                                            >
                                                                {language.native_name ||
                                                                    language.english_name ||
                                                                    language.label ||
                                                                    languageCode(language)}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </label>
                                            )}
                                            <label
                                                className={
                                                    CONTENT_LANGUAGE_OWNED || ROUTE_PREFIX
                                                        ? 'block text-xs font-bold text-gray-600'
                                                        : 'mt-3 block text-xs font-bold text-gray-600'
                                                }
                                            >
                                                {__('Available in', 'iarf-network')}
                                                <select
                                                    value={availableLanguage}
                                                    onChange={(event) =>
                                                        setAvailableLanguage(event.target.value)
                                                    }
                                                    className="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-800"
                                                >
                                                    <option value="">
                                                        {__('Any language', 'iarf-network')}
                                                    </option>
                                                    {learnerContentLanguages.map((language) => (
                                                        <option
                                                            key={languageCode(language)}
                                                            value={languageCode(language)}
                                                        >
                                                            {language.native_name ||
                                                                language.english_name ||
                                                                language.label ||
                                                                languageCode(language)}
                                                        </option>
                                                    ))}
                                                </select>
                                            </label>
                                        </div>
                                    )}
                                </aside>
                            )}

                            <div className="min-w-0">
                                {scope === 'mine' && <MyCourseWork />}
                                {coursesState === 'failed' && (
                                    <LoadFailed
                                        query={coursesQuery}
                                        message={__(
                                            'We could not load the courses.',
                                            'iarf-network',
                                        )}
                                    />
                                )}
                                {scope === 'calendar' && coursesState !== 'failed' && (
                                    <Suspense
                                        fallback={
                                            <div
                                                role="status"
                                                className="py-6 text-sm text-gray-500"
                                            >
                                                {__('Loading calendar…', 'iarf-network')}
                                            </div>
                                        }
                                    >
                                        <CatalogueCalendar
                                            courses={filteredCourses}
                                            contentLanguage={contentLanguage}
                                            contentLanguages={contentLanguages}
                                            isApprovedMember={isApprovedMember}
                                            filtered={hasActiveFilters}
                                            onClearFilters={resetCatalogFilters}
                                        />
                                    </Suspense>
                                )}
                                {scope !== 'calendar' && coursesState === 'answered' && (
                                    <>
                                        {activeCourses.length > 0 || showPartnerGateway ? (
                                            <section aria-labelledby="current-learning-heading">
                                                <div className="mb-8 sm:mb-10">
                                                    <Heading
                                                        as="h2"
                                                        size="catalogue"
                                                        weight="light"
                                                        id="current-learning-heading"
                                                        className="text-gray-900"
                                                    >
                                                        {__('Running Series', 'iarf-network')}
                                                    </Heading>
                                                </div>
                                                <CourseGrid
                                                    items={activeCourses}
                                                    scope={scope}
                                                    contentLanguage={contentLanguage}
                                                    contentLanguages={contentLanguages}
                                                    lmsSettings={lmsSettings}
                                                    isApprovedMember={isApprovedMember}
                                                    timingCourses={upcomingCatalogCourses}
                                                    discoveryCard={
                                                        showPartnerGateway ? (
                                                            <PartnerLearningGateway
                                                                expanded={partnerExpanded}
                                                                onToggle={togglePartnerLearning}
                                                                filtered={hasActiveFilters}
                                                            />
                                                        ) : undefined
                                                    }
                                                    discoveryPanel={partnerPanel}
                                                />
                                                {showPartnerGateway && !partnerExpanded && (
                                                    <div id="partner-learning-panel" hidden />
                                                )}
                                            </section>
                                        ) : (
                                              catalogFilter === 'archive'
                                                  ? pastCourses.length === 0
                                                  : selfPacedCourses.length === 0
                                          ) ? (
                                            <CatalogueEmpty
                                                scope={scope}
                                                isArchive={catalogFilter === 'archive'}
                                                hasPast={pastCourses.length > 0}
                                                isFiltered={
                                                    hasContentFilters || catalogFilter === 'running'
                                                }
                                                onClear={resetCatalogFilters}
                                                onBrowse={() => selectScope('all')}
                                            />
                                        ) : null}

                                        {selfPacedCourses.length > 0 && (
                                            <section
                                                aria-labelledby="self-paced-learning-heading"
                                                className="mt-16 border-t border-gray-200 pt-8"
                                            >
                                                <div className="mb-8 sm:mb-10">
                                                    <Heading
                                                        as="h2"
                                                        size="catalogue"
                                                        weight="light"
                                                        id="self-paced-learning-heading"
                                                        className="text-gray-900"
                                                    >
                                                        {__('At your own pace', 'iarf-network')}
                                                    </Heading>
                                                    <p className="mt-2 text-sm text-gray-500">
                                                        {__(
                                                            'Start whenever you like and work through the course in your own time.',
                                                            'iarf-network',
                                                        )}
                                                    </p>
                                                </div>
                                                <CourseGrid
                                                    items={selfPacedCourses}
                                                    scope={scope}
                                                    contentLanguage={contentLanguage}
                                                    contentLanguages={contentLanguages}
                                                    lmsSettings={lmsSettings}
                                                    isApprovedMember={isApprovedMember}
                                                    timingCourses={upcomingCatalogCourses}
                                                />
                                            </section>
                                        )}

                                        {/* P9: after the courses on offer, not above the first of them. */}
                                        <CatalogueDonationNote
                                            href={window.IARF_Settings?.donation_url ?? ''}
                                        />

                                        {pastCourses.length > 0 && (
                                            <section
                                                aria-labelledby="past-learning-heading"
                                                className="mt-12 border-t border-gray-200 pt-8"
                                            >
                                                <div className="mb-8 sm:mb-10">
                                                    <Heading
                                                        as="h2"
                                                        size="catalogue"
                                                        weight="light"
                                                        id="past-learning-heading"
                                                        className="text-gray-900"
                                                    >
                                                        {__(
                                                            'Past courses and webinars',
                                                            'iarf-network',
                                                        )}
                                                    </Heading>
                                                </div>
                                                <CourseGrid
                                                    items={visiblePastCourses}
                                                    layout="list"
                                                    scope={scope}
                                                    contentLanguage={contentLanguage}
                                                    contentLanguages={contentLanguages}
                                                    lmsSettings={lmsSettings}
                                                    isApprovedMember={isApprovedMember}
                                                    timingCourses={upcomingCatalogCourses}
                                                />
                                                {visiblePastCourses.length < pastCourses.length && (
                                                    <div className="catalogue-shelf-more">
                                                        <Button
                                                            onClick={() => setShowAllPast(true)}
                                                            icon="chevron-down"
                                                            label={sprintf(
                                                                /* translators: %d: how many more past courses there are. */
                                                                _n(
                                                                    'Show %d more',
                                                                    'Show %d more',
                                                                    pastCourses.length -
                                                                        visiblePastCourses.length,
                                                                    'iarf-network',
                                                                ),
                                                                pastCourses.length -
                                                                    visiblePastCourses.length,
                                                            )}
                                                        />
                                                    </div>
                                                )}
                                            </section>
                                        )}
                                    </>
                                )}
                            </div>
                        </div>
                    </>
                )}
            </div>
            {showImport && (
                <ImportModal
                    onClose={() => setShowImport(false)}
                    onImport={async (response) => {
                        setShowImport(false);
                        queryClient.invalidateQueries({ queryKey: ['lms-courses'] });
                        // What the import left out is read before the question about the editor.
                        const question = __(
                            'Would you like to open the course editor now?',
                            'iarf-network',
                        );
                        if (
                            await confirmDialog({
                                title: __('Course imported', 'iarf-network'),
                                message: [
                                    ...importSkippedItems(response).map(importSkippedSentence),
                                    question,
                                ].join('\n'),
                                confirmLabel: __('Open editor', 'iarf-network'),
                                cancelLabel: __('Stay here', 'iarf-network'),
                            })
                        ) {
                            navigate(`${ROOT}/courses/${response.id}/manage/content`);
                        }
                    }}
                />
            )}
        </div>
    );
}
