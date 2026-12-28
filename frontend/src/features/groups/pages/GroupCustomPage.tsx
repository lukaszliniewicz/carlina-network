import React, { useState } from 'react';
import { useLocation, useNavigate, useOutletContext, useParams } from 'react-router';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getGroupPages, updateGroupPage } from '@/api';
import useDynamicAssets from '@/shared/hooks/useDynamicAssets';
import ProductState from '@/shared/components/ProductState';
import { usePicturesPending } from '@/shared/editor/picturesPending';
import { __ } from '@/shared/i18n/wordpress';
import { confirmDialog, toast } from '@/shared/feedback';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import RichTextEditor from '@/shared/components/RichTextEditor';
import Heading from '@/shared/components/ui/Heading';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import GroupPageSandbox from '../components/GroupPageSandbox';
import GroupPageConflict from '../components/GroupPageConflict';
import SafeHtml from '@/shared/components/SafeHtml';
import type { Group, GroupPage } from '@/types';
import { getApiErrorStatus } from '@/shared/utils/errors';

type PageFields = { title: string; content: string; codeMode: boolean; navigationSlug: string };

type PageEditSession = {
    slug: string;
    pageId: number;
    /** The revision the edit began from. A newer one saved since is a conflict, not a new base. */
    revision: string | number;
    /** What the page held when the edit began, to tell whether the draft has changed. */
    saved: PageFields;
};

const fieldsOf = (page: GroupPage): PageFields => ({
    title: page.title || '',
    content: page.raw_content || '',
    codeMode: Boolean(page.code_mode),
    navigationSlug: page.navigation_slug || page.slug || '',
});

export default function GroupCustomPage() {
    const { group } = useOutletContext<{ group: Group }>();
    const { tab } = useParams();
    const queryClient = useQueryClient();
    const navigate = useNavigate();
    const location = useLocation();
    // An edit belongs to the page it began on: moving to another page ends it.
    const [session, setSession] = useState<PageEditSession | null>(null);
    const picturesPending = usePicturesPending();
    const [conflict, setConflict] = useState<{ slug: string; latest: GroupPage } | null>(null);
    const isEditing = session !== null && session.slug === tab;
    const [draftTitle, setDraftTitle] = useState('');
    const [draftContent, setDraftContent] = useState('');
    const [draftCodeMode, setDraftCodeMode] = useState(false);
    const [draftNavigationSlug, setDraftNavigationSlug] = useState('');
    const {
        data: pages,
        isLoading,
        isError: pagesFailed,
        refetch: refetchPages,
    } = useQuery({
        queryKey: ['group-pages', group.id],
        queryFn: () => getGroupPages(group.id),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });

    if (session && session.slug !== tab) {
        setSession(null);
        setConflict(null);
    }
    // While it is edited, the page is known by its number: its address may be changed elsewhere.
    const page = pages?.find((p) => (isEditing ? p.id === session.pageId : p.slug === tab));

    const updateMutation = useMutation({
        mutationFn: ({
            pageId,
            revision,
        }: {
            pageId: number;
            revision: string | number;
            slug: string;
        }) => {
            if (!page) throw new Error('The group page is no longer available.');
            return updateGroupPage(pageId, {
                title: draftTitle,
                content: draftContent,
                code_mode: draftCodeMode,
                parent_id: page.parent_id || 0,
                page_type: page.page_type || 'standard',
                custom_link: page.custom_link || '',
                navigation_slug: draftNavigationSlug,
                status: page.status === 'draft' ? 'draft' : 'publish',
                expected_revision: revision,
            });
        },
        onSuccess: (result) => {
            setSession(null);
            setConflict(null);
            queryClient.invalidateQueries({ queryKey: ['group-pages', group.id] });
            queryClient.invalidateQueries({ queryKey: ['group'] });

            if (result?.slug && result.slug !== tab) {
                const segments = location.pathname.split('/');
                const trailingSlash = segments[segments.length - 1] === '';
                const tabIndex = trailingSlash ? segments.length - 2 : segments.length - 1;
                segments[tabIndex] = result.slug;
                navigate(`${segments.join('/')}${location.search}${location.hash}`, {
                    replace: true,
                });
            }
            toast.success(__('Group page saved.', 'iarf-network'));
        },
        onError: async (error: unknown, variables) => {
            if (getApiErrorStatus(error) !== 409) {
                toast.error(__('The group page could not be saved.', 'iarf-network'));
                return;
            }
            // The latest version is shown beside the draft, which waits for the member to choose.
            try {
                const latestPages = await queryClient.fetchQuery({
                    queryKey: ['group-pages', group.id],
                    queryFn: () => getGroupPages(group.id),
                    staleTime: 0,
                });
                const latest = latestPages.find((item) => item.id === variables.pageId);
                if (latest) {
                    setConflict({ slug: variables.slug, latest });
                    return;
                }
            } catch {
                // The message below says what to do.
            }
            toast.error(
                __(
                    'This page changed elsewhere. Reload the latest version before saving again.',
                    'iarf-network',
                ),
            );
        },
    });

    const startEditing = () => {
        if (!page) return;
        const saved = fieldsOf(page);
        setDraftTitle(saved.title);
        setDraftContent(saved.content);
        setDraftCodeMode(saved.codeMode);
        setDraftNavigationSlug(saved.navigationSlug);
        setSession({ slug: page.slug, pageId: page.id, revision: page.expected_revision, saved });
        setConflict(null);
    };

    const conflictHere = conflict && conflict.slug === tab ? conflict.latest : null;
    const dirty =
        isEditing &&
        session !== null &&
        (draftTitle !== session.saved.title ||
            draftContent !== session.saved.content ||
            draftCodeMode !== session.saved.codeMode ||
            draftNavigationSlug !== session.saved.navigationSlug);
    useUnsavedWork(dirty);

    const submitDraft = (revision: string | number) => {
        if (!session) return;
        updateMutation.mutate({ pageId: session.pageId, revision, slug: session.slug });
    };
    // Saves the draft over the newer version, knowingly. The newer version becomes the base for any retry.
    const keepMyVersion = () => {
        if (!conflictHere || !session) return;
        setConflict(null);
        setSession((current) =>
            current ? { ...current, revision: conflictHere.expected_revision } : current,
        );
        updateMutation.mutate({
            pageId: conflictHere.id,
            revision: conflictHere.expected_revision,
            slug: session.slug,
        });
    };
    const takeLatestVersion = async () => {
        if (!conflictHere || !session) return;
        const replace = await confirmDialog({
            title: __('Use the latest version?', 'iarf-network'),
            message: __(
                'Your edits on this page will be replaced by the latest version.',
                'iarf-network',
            ),
            confirmLabel: __('Use the latest version', 'iarf-network'),
            tone: 'danger',
        });
        if (!replace) return;
        const saved = fieldsOf(conflictHere);
        setDraftTitle(saved.title);
        setDraftContent(saved.content);
        setDraftCodeMode(saved.codeMode);
        setDraftNavigationSlug(saved.navigationSlug);
        setSession({
            slug: session.slug,
            pageId: conflictHere.id,
            revision: conflictHere.expected_revision,
            saved,
        });
        setConflict(null);
    };
    const cancelEdit = async () => {
        if (!(await confirmLeaving())) return;
        setSession(null);
        setConflict(null);
    };

    // Only server-trusted standard-page shortcodes may enqueue registered
    // assets. Code pages run in a separate opaque-origin frame.
    useDynamicAssets(page?.render_mode === 'sanitized_html' ? page?.assets : undefined);

    if (isLoading)
        return (
            <div className="p-8 text-center text-muted" role="status">
                {__('Loading page…', 'iarf-network')}
            </div>
        );
    if (!page && pagesFailed && !pages)
        return (
            <ProductState
                kind="error"
                title={__('The group page could not be loaded.', 'iarf-network')}
                message={__('Check the connection, then try again.', 'iarf-network')}
                actions={
                    <button
                        type="button"
                        onClick={() => void refetchPages()}
                        className="min-h-10 mt-4 rounded-lg border border-primary bg-white px-4 py-2 text-sm font-bold text-primary hover:bg-primary/5"
                    >
                        {__('Try again', 'iarf-network')}
                    </button>
                }
            />
        );
    if (!page) {
        return (
            <ProductState
                kind="not-found"
                title={__('Page not found', 'iarf-network')}
                message={__(
                    'This group page may have been moved, unpublished, or removed.',
                    'iarf-network',
                )}
            />
        );
    }

    return (
        <div className="group-custom-page animate-fade-in">
            {isEditing ? (
                <form
                    inert={updateMutation.isPending}
                    className="mb-6 rounded-xl border border-gray-200 bg-gray-50 p-5 shadow-inner"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (
                            session &&
                            draftTitle.trim() &&
                            !updateMutation.isPending &&
                            !conflictHere
                        ) {
                            submitDraft(session.revision);
                        }
                    }}
                >
                    {conflictHere && (
                        <GroupPageConflict
                            latest={conflictHere}
                            busy={updateMutation.isPending}
                            onKeep={keepMyVersion}
                            onUseLatest={() => void takeLatestVersion()}
                        />
                    )}
                    <div className="mb-4 flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 pb-4">
                        <Heading as="h2" size="section" weight="bold" className="text-primary">
                            {__('Edit group page', 'iarf-network')}
                        </Heading>
                        <div className="flex rounded-lg bg-gray-200 p-1 text-xs font-bold">
                            <button
                                type="button"
                                aria-pressed={!draftCodeMode}
                                onClick={() => setDraftCodeMode(false)}
                                className={`rounded-md px-3 py-2 ${!draftCodeMode ? 'bg-white text-primary shadow-sm' : 'text-gray-600'}`}
                            >
                                {__('Visual', 'iarf-network')}
                            </button>
                            <button
                                type="button"
                                aria-pressed={draftCodeMode}
                                onClick={() => setDraftCodeMode(true)}
                                className={`rounded-md px-3 py-2 ${draftCodeMode ? 'bg-white text-red-700 shadow-sm' : 'text-gray-600'}`}
                            >
                                {__('HTML / CSS / JS', 'iarf-network')}
                            </button>
                        </div>
                    </div>
                    <label className="mb-4 block">
                        <span className="mb-1 block text-xs font-bold uppercase tracking-wide text-gray-600">
                            {__('Page title', 'iarf-network')}
                        </span>
                        <input
                            value={draftTitle}
                            onChange={(event) => setDraftTitle(event.target.value)}
                            required
                            className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5"
                        />
                    </label>
                    <label className="mb-4 block">
                        <span className="mb-1 block text-xs font-bold uppercase tracking-wide text-gray-600">
                            {__('Page address', 'iarf-network')}
                        </span>
                        <input
                            value={draftNavigationSlug}
                            onChange={(event) => setDraftNavigationSlug(event.target.value)}
                            inputMode="url"
                            pattern="[a-z0-9]+(?:-[a-z0-9]+)*"
                            maxLength={80}
                            className="w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 font-mono text-sm"
                            aria-describedby="group-page-address-help"
                        />
                        <span
                            id="group-page-address-help"
                            className="mt-1 block text-xs text-gray-600"
                        >
                            {__(
                                'Changing this address keeps the old published address as an automatic redirect.',
                                'iarf-network',
                            )}
                        </span>
                    </label>
                    <div>
                        <span className="mb-1 block text-xs font-bold uppercase tracking-wide text-gray-600">
                            {__('Content', 'iarf-network')}
                        </span>
                        {draftCodeMode ? (
                            <>
                                <textarea
                                    value={draftContent}
                                    onChange={(event) => setDraftContent(event.target.value)}
                                    className="min-h-[24rem] w-full rounded-lg border border-gray-300 bg-white p-4 font-mono text-sm"
                                    spellCheck={false}
                                />
                                <p className="mt-2 text-xs text-gray-600">
                                    {__(
                                        'Code runs in an isolated frame without access to Network cookies, user data, or the parent page.',
                                        'iarf-network',
                                    )}
                                </p>
                            </>
                        ) : (
                            <div className="overflow-hidden rounded-lg border border-gray-200 bg-white">
                                <RichTextEditor
                                    value={draftContent}
                                    onChange={setDraftContent}
                                    minHeightClass="min-h-[320px]"
                                />
                            </div>
                        )}
                    </div>
                    <div className="mt-5 flex justify-end gap-3 border-t border-gray-200 pt-4">
                        <button
                            type="button"
                            onClick={() => void cancelEdit()}
                            disabled={updateMutation.isPending}
                            className="min-h-10 rounded-lg border border-gray-300 bg-white px-5 py-2 text-sm font-bold text-gray-700"
                        >
                            {__('Cancel', 'iarf-network')}
                        </button>
                        <button
                            type="submit"
                            disabled={
                                updateMutation.isPending ||
                                picturesPending ||
                                !draftTitle.trim() ||
                                Boolean(conflictHere)
                            }
                            className="min-h-10 rounded-lg bg-primary px-6 py-2 text-sm font-bold text-white disabled:opacity-50"
                        >
                            {updateMutation.isPending
                                ? __('Saving…', 'iarf-network')
                                : __('Save page', 'iarf-network')}
                        </button>
                    </div>
                </form>
            ) : (
                <div className="mb-6 flex flex-wrap items-center justify-between gap-3 border-b border-border pb-4">
                    <Heading as="h2" size="section" weight="bold" className="text-primary">
                        {page.title}
                    </Heading>
                    {page.can_manage && page.page_type === 'standard' && (
                        <button
                            type="button"
                            onClick={startEditing}
                            className="min-h-10 rounded-lg border border-primary bg-white px-4 py-2 text-sm font-bold text-primary hover:bg-primary/5"
                        >
                            {__('Edit page', 'iarf-network')}
                        </button>
                    )}
                </div>
            )}
            {!isEditing &&
                (page.render_mode === 'sandboxed_html' ? (
                    <GroupPageSandbox
                        title={`${page.title} — ${__('isolated custom content', 'iarf-network')}`}
                        document={page.sandbox_document || ''}
                    />
                ) : (
                    <SafeHtml
                        as="div"
                        className="iarf-dynamic-content prose max-w-none"
                        html={page.rendered}
                    />
                ))}
        </div>
    );
}
