import { useEffect, useMemo, useRef, useState } from 'react';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import type { ReactNode } from 'react';
import { Navigate, Route, Routes, useLocation, useNavigate, useParams } from 'react-router';
import type { ContactCreateResponse } from '@/api';
import ProductState from '@/shared/components/ProductState';
import { Button, IconButton } from '@/shared/components/ui';
import { useDebouncedValue } from '@/shared/hooks/useDebouncedValue';
import { __ } from '@/shared/i18n/wordpress';
import ContactChangesPage from './ContactChangesPage';
import ContactForm from './ContactForm';
import ContactLabelsPage from './ContactLabelsPage';
import ContactOfficialPage from './ContactOfficialPage';
import ContactList from './ContactList';
import ContactRecordView from './ContactRecordView';
import ContactSettingsPage from './ContactSettingsPage';
import ContactTrashPage from './ContactTrashPage';
import QuickAdd from './QuickAdd';
import StatementGate from './StatementGate';
import { isRefused, readContactFailure } from './contactErrors';
import { readStatement } from './contactRefusals';
import type { StatementToAccept } from './contactRefusals';
import { ContactsContext, useContacts } from './contactsContext';
import type { ContactsContextValue } from './contactsContext';
import {
    BackLink,
    ErrorState,
    InlineNotice,
    LoadingText,
    Menu,
    NotAvailable,
    ReloadFailure,
} from './contactUi';
import { DEFAULT_LIST_STATE, listFilters, readListState } from './listState';
import type { ContactListState } from './listState';
import {
    useContactLabels,
    useContactList,
    useContactRecord,
    useContactSettings,
    useRefreshContacts,
} from './useContactsData';

const FULL_PAGES = new Set(['labels', 'trash', 'changes', 'settings', 'official']);
// Network's and the theme's element resets would otherwise reach into these screens.
const FRAME_CLASS =
    'iarf-contacts animate-fade-in [&_ol]:mb-0 [&_ol]:ml-0 [&_ol]:list-none [&_ol]:pl-0 [&_p]:mb-0 [&_ul]:mb-0 [&_ul]:ml-0 [&_ul]:list-none [&_ul]:pl-0 [&_li]:mb-0 [&_dd]:m-0 [&_dt]:m-0';
const NO_RIGHTS = {
    view: false,
    edit: false,
    manage: false,
    loosen: false,
    add_restrictions: false,
    settings: false,
    via: 'app' as const,
};

function RecordRoute({ listState }: { listState: unknown }) {
    const { contactId } = useParams();
    const { base } = useContacts();
    const id = Number(contactId) || 0;
    if (!id) return <Navigate to={base} replace />;
    return <ContactRecordView key={id} contactId={id} listPath={base} listState={listState} />;
}

export function EditRoute() {
    const { contactId } = useParams();
    const { base, groupId } = useContacts();
    const id = Number(contactId) || 0;
    const query = useContactRecord(groupId, id);
    if (query.isLoading) return <LoadingText />;
    // A failed refresh keeps the copy already shown: the form in it holds what the member typed.
    if (!query.data)
        return (
            <div className="p-6">
                <InlineNotice tone="error">
                    {
                        readContactFailure(
                            query.error,
                            __('This contact could not be loaded.', 'iarf-network'),
                        ).message
                    }
                </InlineNotice>
            </div>
        );
    if (!query.data.can.edit || query.data.deleted_at)
        return (
            <div className="p-6">
                <InlineNotice>{__('You cannot edit this contact.', 'iarf-network')}</InlineNotice>
            </div>
        );
    return (
        <ContactForm
            key={query.data.id}
            record={query.data}
            onCancelPath={`${base}/${query.data.id}`}
            listPath={base}
        />
    );
}

function Restricted({ allowed, children }: { allowed: boolean; children: ReactNode }) {
    if (allowed) return <>{children}</>;
    return (
        <ProductState
            kind="permission"
            title={__('Not available', 'iarf-network')}
            message={__('Only the group’s contacts managers can open this.', 'iarf-network')}
        />
    );
}

function ContactsHeader({ children }: { children?: ReactNode }) {
    return (
        <div className="mb-4 flex items-center justify-between gap-3">
            <h2 className="text-2xl font-heading font-bold text-primary">
                {__('Contacts', 'iarf-network')}
            </h2>
            {children}
        </div>
    );
}

/** Labels, trash, changes and settings: a page of its own under the header, with a way back. */
function FullPage({ back, children }: { back: ReactNode; children: ReactNode }) {
    return (
        <div>
            <div className="mb-3">{back}</div>
            <div className="rounded-xl border border-gray-200 bg-white p-4 md:p-6">{children}</div>
        </div>
    );
}

export default function ContactsWorkspace({ groupId }: { groupId: number }) {
    const location = useLocation();
    const navigate = useNavigate();
    const params = useParams();
    const splat = params['*'] ?? '';
    const base = location.pathname
        .slice(0, Math.max(0, location.pathname.length - splat.length))
        .replace(/\/+$/, '');
    const [first = ''] = splat.split('/').filter(Boolean);
    const fullPage = FULL_PAGES.has(first) ? first : '';
    const contactId = /^\d+$/.test(first) ? Number(first) : 0;
    const paneOpen = !fullPage && (contactId > 0 || first === 'new');
    const currentUserId = Number(window.IARF_Settings?.user_id) || 0;

    const [listState, setListState] = useState<ContactListState>(
        () => readListState(location.state) ?? DEFAULT_LIST_STATE,
    );
    const [notice, setNotice] = useState('');
    const [quickOpen, setQuickOpen] = useState(false);
    const listScrollRef = useRef<number | null>(null);
    const frameRef = useRef<HTMLDivElement | null>(null);
    const search = useDebouncedValue(listState.search, 300);
    const filters = listFilters(listState, currentUserId);
    const list = useContactList(groupId, search, filters);
    // The list on screen before a search or reload that failed: a query that failed has no data of
    // its own, so the last list stays until there is another.
    const [lastList, setLastList] = useState(list.data);
    if (list.data && list.data !== lastList) setLastList(list.data);
    const shown = list.data ?? lastList;
    const meta = shown?.pages[0];
    const labels = useContactLabels(groupId, !!meta);
    const refresh = useRefreshContacts(groupId);
    const failure = list.isError
        ? readContactFailure(list.error, __('Contacts could not be loaded.', 'iarf-network'))
        : null;
    // The group asks for its statement first, also when a newer one arrives mid-visit.
    const asked =
        failure?.code === 'contacts_acknowledgement_required' ? readStatement(failure.data) : null;
    const [held, setHeld] = useState<StatementToAccept | null>(null);
    if (asked && (asked.version !== held?.version || asked.statement !== held.statement))
        setHeld(asked);
    // A list fetched again after an error has nothing to show meanwhile; the statement on screen
    // holds until the answer comes, so neither the gate nor the settings page is torn down.
    const statement = asked ?? (list.isPending && list.isFetching ? held : null);
    // Whoever may change the settings reaches them before accepting, as the server allows, so a
    // statement can always be corrected. The settings answer alone decides, not the list's rights.
    const gatedSettings = useContactSettings(groupId, !!statement);

    const rowState = useMemo(() => ({ contactsList: { ...listState, search: '' } }), [listState]);

    // On a phone the record replaces the list, so the list's place is put back on return.
    useEffect(() => {
        if (!window.matchMedia('(max-width: 767px)').matches) return;
        if (paneOpen || quickOpen) {
            const top = frameRef.current?.getBoundingClientRect().top ?? 0;
            if (top < 0) frameRef.current?.scrollIntoView({ block: 'start' });
        } else if (listScrollRef.current !== null) {
            window.scrollTo(0, listScrollRef.current);
            listScrollRef.current = null;
        }
    }, [paneOpen, quickOpen, contactId]);

    const context = useMemo<ContactsContextValue | null>(
        () =>
            meta
                ? {
                      groupId,
                      base,
                      currentUserId,
                      rights: meta.rights ?? NO_RIGHTS,
                      stages: meta.stages ?? [],
                      entryKinds: meta.entry_kinds ?? [],
                      options: meta.options,
                      labels: labels.data?.items ?? [],
                      labelPeople: labels.data?.people ?? {},
                      showNotice: setNotice,
                      official: meta.official ?? null,
                  }
                : null,
        [meta, groupId, base, currentUserId, labels.data],
    );

    const settingsPage = <ContactSettingsPage groupId={groupId} currentUserId={currentUserId} />;

    if (statement) {
        if (fullPage === 'settings' && gatedSettings.isLoading) return <LoadingText />;
        const showSettings = fullPage === 'settings' && gatedSettings.isSuccess;
        // The same shape as the open workspace below, so saving the settings that end the gate
        // keeps the settings page (and its confirmation) in place.
        return (
            <ContactsContext value={null}>
                <div className={FRAME_CLASS} ref={frameRef}>
                    {showSettings && <ContactsHeader />}
                    {showSettings ? (
                        <FullPage
                            back={
                                <BackLink
                                    to={base}
                                    label={__('Back to the statement', 'iarf-network')}
                                />
                            }
                        >
                            <Routes>
                                <Route
                                    path="settings"
                                    element={<Restricted allowed>{settingsPage}</Restricted>}
                                />
                            </Routes>
                        </FullPage>
                    ) : (
                        <StatementGate
                            key={statement.version}
                            groupId={groupId}
                            initial={statement}
                            onAccepted={refresh}
                            settingsPath={gatedSettings.isSuccess ? `${base}/settings` : undefined}
                        />
                    )}
                </div>
            </ContactsContext>
        );
    }
    if (failure && (!meta || isRefused(list.error))) {
        if (failure.status === 404) return <NotAvailable />;
        return <ErrorState message={failure.message} onRetry={() => void list.refetch()} />;
    }
    if (!meta || !context) return <LoadingText label={__('Loading contacts...', 'iarf-network')} />;

    const { rights } = context;
    const items = shown?.pages.flatMap((page) => page.items) ?? [];
    const openQuick = () => {
        setQuickOpen(true);
        if (paneOpen || fullPage) navigate(base, { state: rowState });
    };
    const onQuickSaved = (response: ContactCreateResponse) => {
        setQuickOpen(false);
        if (response.visible) navigate(`${base}/${response.id}`, { state: rowState });
    };

    const moreItems = [
        {
            key: 'labels',
            label: __('Labels', 'iarf-network'),
            onSelect: () => navigate(`${base}/labels`),
        },
        ...(rights.manage
            ? [
                  {
                      key: 'trash',
                      label: __('Trash', 'iarf-network'),
                      onSelect: () => navigate(`${base}/trash`),
                  },
                  {
                      key: 'changes',
                      label: __('Changes', 'iarf-network'),
                      onSelect: () => navigate(`${base}/changes`),
                  },
              ]
            : []),
        ...(rights.steward && context.official
            ? [
                  {
                      key: 'official',
                      label: context.official.provider_name,
                      onSelect: () => navigate(`${base}/official`),
                  },
              ]
            : []),
        ...(rights.settings
            ? [
                  {
                      key: 'settings',
                      label: __('Settings', 'iarf-network'),
                      onSelect: () => navigate(`${base}/settings`),
                  },
              ]
            : []),
    ];

    const header = (
        <ContactsHeader>
            <div className="flex items-center gap-1.5">
                {rights.edit && (
                    <Menu
                        label={__('Add contact', 'iarf-network')}
                        items={[
                            {
                                key: 'quick',
                                label: __('Quick add', 'iarf-network'),
                                onSelect: openQuick,
                            },
                            {
                                key: 'full',
                                label: __('Full details', 'iarf-network'),
                                onSelect: () => {
                                    setQuickOpen(false);
                                    navigate(`${base}/new`, { state: rowState });
                                },
                            },
                        ]}
                        trigger={(props) => (
                            <Button
                                {...props}
                                variant="primary"
                                icon="plus"
                                iconAfter="chevron-down"
                                label={__('Add contact', 'iarf-network')}
                            />
                        )}
                    />
                )}
                <Menu
                    label={__('More', 'iarf-network')}
                    items={moreItems}
                    trigger={(props) => (
                        <IconButton
                            {...props}
                            variant="ghost"
                            icon="ellipsis-vertical"
                            aria-label={__('More', 'iarf-network')}
                            title={__('More', 'iarf-network')}
                        />
                    )}
                />
            </div>
        </ContactsHeader>
    );

    return (
        <ContactsContext value={context}>
            <div className={FRAME_CLASS} ref={frameRef}>
                {header}
                {fullPage ? (
                    <FullPage
                        back={
                            <BackLink
                                to={base}
                                state={rowState}
                                label={__('All contacts', 'iarf-network')}
                            />
                        }
                    >
                        <Routes>
                            <Route path="labels" element={<ContactLabelsPage />} />
                            <Route
                                path="trash"
                                element={
                                    <Restricted allowed={rights.manage}>
                                        <ContactTrashPage />
                                    </Restricted>
                                }
                            />
                            <Route
                                path="changes"
                                element={
                                    <Restricted allowed={rights.manage}>
                                        <ContactChangesPage />
                                    </Restricted>
                                }
                            />
                            <Route
                                path="settings"
                                element={
                                    <Restricted allowed={rights.settings}>
                                        {settingsPage}
                                    </Restricted>
                                }
                            />
                            <Route
                                path="official"
                                element={
                                    rights.steward && context.official ? (
                                        <ContactOfficialPage />
                                    ) : (
                                        <ProductState
                                            kind="permission"
                                            title={__('Not available', 'iarf-network')}
                                            message={__(
                                                'Only the group’s stewards and site administrators can open this.',
                                                'iarf-network',
                                            )}
                                        />
                                    )
                                }
                            />
                        </Routes>
                    </FullPage>
                ) : (
                    <div className="bg-white md:flex md:h-[min(48rem,calc(100dvh-9rem))] md:min-h-[32rem] md:overflow-hidden md:rounded-xl md:border md:border-gray-200">
                        <div
                            className={`${paneOpen ? 'hidden md:flex' : 'flex'} min-h-0 flex-col md:w-[22rem] md:shrink-0 md:overflow-y-auto md:border-r md:border-gray-200`}
                        >
                            {notice && (
                                <div className="p-3">
                                    <InlineNotice onDismiss={() => setNotice('')}>
                                        {notice}
                                    </InlineNotice>
                                </div>
                            )}
                            {failure && (
                                <div className="p-3">
                                    <ReloadFailure
                                        message={failure.message}
                                        onRetry={() => void list.refetch()}
                                    />
                                </div>
                            )}
                            <ContactList
                                state={listState}
                                onChange={(patch) =>
                                    setListState((current) => ({ ...current, ...patch }))
                                }
                                items={items}
                                total={meta.total}
                                hasMore={!!list.hasNextPage}
                                loadingMore={list.isFetchingNextPage}
                                onLoadMore={() => void list.fetchNextPage()}
                                refreshing={list.isFetching && !list.isFetchingNextPage}
                                selectedId={contactId}
                                rowState={rowState}
                                onOpen={() => {
                                    listScrollRef.current = window.scrollY;
                                    setQuickOpen(false);
                                }}
                                guidance={meta.guidance}
                                agentChanges={rights.manage ? (meta.agent_changes_7d ?? 0) : 0}
                                onAddFirst={rights.edit ? openQuick : undefined}
                                hideBodyOnPhone={quickOpen}
                                top={
                                    quickOpen ? (
                                        <QuickAdd
                                            onClose={async () => {
                                                // A half-written contact is kept until the member agrees to lose it.
                                                if (await confirmLeaving()) setQuickOpen(false);
                                            }}
                                            onSaved={onQuickSaved}
                                        />
                                    ) : undefined
                                }
                            />
                        </div>
                        <div
                            className={`${paneOpen ? 'block' : 'hidden md:block'} min-w-0 md:flex-1 md:overflow-y-auto`}
                        >
                            <Routes>
                                <Route
                                    index
                                    element={
                                        <p className="flex h-full items-center justify-center p-8 text-sm text-gray-500">
                                            {__('Choose a contact, or add one', 'iarf-network')}
                                        </p>
                                    }
                                />
                                <Route
                                    path="new"
                                    element={<ContactForm onCancelPath={base} listPath={base} />}
                                />
                                <Route
                                    path=":contactId"
                                    element={<RecordRoute listState={rowState} />}
                                />
                                <Route path=":contactId/edit" element={<EditRoute />} />
                                <Route
                                    path="*"
                                    element={
                                        <p className="p-8 text-sm text-gray-500">
                                            {__('This page does not exist.', 'iarf-network')}
                                        </p>
                                    }
                                />
                            </Routes>
                        </div>
                    </div>
                )}
            </div>
        </ContactsContext>
    );
}
