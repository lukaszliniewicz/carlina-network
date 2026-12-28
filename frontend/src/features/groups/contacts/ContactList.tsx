import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { Link } from 'react-router';
import type { ContactSummary } from '@/api';
import Icon from '@/shared/components/Icon';
import ProductState from '@/shared/components/ProductState';
import { Button, TextField, joinClasses } from '@/shared/components/ui';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { LevelMark } from './Sensitivity';
import { useContacts } from './contactsContext';
import { FollowUpDate, LockMark, inputClass, quietLinkClass } from './contactUi';
import { activeFilterCount, DEFAULT_LIST_STATE } from './listState';
import type { ContactListState } from './listState';

function rowDetail(contact: ContactSummary): string {
    if (contact.kind === 'organisation') return __('Organisation', 'iarf-network');
    const role = contact.affiliation?.role_title || '';
    const organisation = contact.affiliation?.organisation.display_name || '';
    return [role, organisation].filter(Boolean).join(', ');
}

function GuidanceStrip({ text }: { text: string }) {
    const [open, setOpen] = useState(false);
    const id = useId();
    const paragraphs = text
        .split(/\n\s*\n/)
        .map((part) => part.trim())
        .filter(Boolean);
    return (
        <div className="border-b border-gray-200">
            <button
                type="button"
                aria-expanded={open}
                aria-controls={id}
                onClick={() => setOpen((value) => !value)}
                className="flex min-h-[2.75rem] w-full items-center justify-between gap-2 px-4 py-2 text-left text-sm text-gray-700 hover:text-gray-900"
            >
                <span>{__('How this group keeps its contacts', 'iarf-network')}</span>
                <Icon
                    name={open ? 'chevron-up' : 'chevron-down'}
                    aria-hidden="true"
                    className="text-gray-500"
                />
            </button>
            <div
                id={id}
                hidden={!open}
                className={
                    open ? 'space-y-2 px-4 pb-3 text-sm leading-relaxed text-gray-700' : 'hidden'
                }
            >
                {paragraphs.map((paragraph, index) => (
                    // Paragraph order is the guidance itself; there is no other identity.
                    // eslint-disable-next-line @eslint-react/no-array-index-key
                    <p key={index} className="whitespace-pre-line">
                        {paragraph}
                    </p>
                ))}
            </div>
        </div>
    );
}

function Segments({
    value,
    onChange,
}: {
    value: ContactListState['kind'];
    onChange: (value: ContactListState['kind']) => void;
}) {
    const choices: Array<{ value: ContactListState['kind']; label: string }> = [
        { value: 'all', label: __('All', 'iarf-network') },
        { value: 'person', label: __('People', 'iarf-network') },
        { value: 'organisation', label: __('Organisations', 'iarf-network') },
    ];
    return (
        <div
            role="group"
            aria-label={__('Show', 'iarf-network')}
            className="grid grid-cols-3 rounded-lg border border-gray-200 bg-gray-50 p-0.5"
        >
            {choices.map((choice) => (
                <button
                    key={choice.value}
                    type="button"
                    aria-pressed={value === choice.value}
                    onClick={() => onChange(choice.value)}
                    className={joinClasses(
                        'min-h-[2.5rem] rounded-md px-2 text-sm md:min-h-[2rem]',
                        value === choice.value
                            ? 'bg-white font-medium text-gray-900 shadow-sm'
                            : 'text-gray-600 hover:text-gray-900',
                    )}
                >
                    {choice.label}
                </button>
            ))}
        </div>
    );
}

function Filters({
    state,
    onChange,
}: {
    state: ContactListState;
    onChange: (patch: Partial<ContactListState>) => void;
}) {
    const { stages, labels } = useContacts();
    const [open, setOpen] = useState(false);
    const panelId = useId();
    const stageId = useId();
    const labelId = useId();
    const sortId = useId();
    const count = activeFilterCount(state);
    const selectClass = `${inputClass} py-1.5`;
    return (
        <div>
            <div className="flex items-center justify-between gap-2">
                <button
                    type="button"
                    aria-expanded={open}
                    aria-controls={panelId}
                    onClick={() => setOpen((value) => !value)}
                    className="inline-flex min-h-[2.75rem] items-center gap-1.5 text-sm font-medium text-gray-700 hover:text-gray-900 md:min-h-[2rem]"
                >
                    <Icon
                        name={open ? 'chevron-up' : 'chevron-down'}
                        aria-hidden="true"
                        className="text-gray-500"
                    />
                    {count > 0
                        ? sprintf(
                              /* translators: %d: number of filters in use. */
                              __('Filters (%d)', 'iarf-network'),
                              count,
                          )
                        : __('Filters', 'iarf-network')}
                </button>
                {(count > 0 || state.sort !== 'name') && (
                    <button
                        type="button"
                        onClick={() =>
                            onChange({
                                stage: '',
                                label: 0,
                                due: false,
                                mine: false,
                                sort: DEFAULT_LIST_STATE.sort,
                            })
                        }
                        className="min-h-[2.75rem] text-sm text-primary hover:underline md:min-h-[2rem]"
                    >
                        {__('Clear', 'iarf-network')}
                    </button>
                )}
            </div>
            {open && (
                <div id={panelId} className="mt-2 grid grid-cols-2 gap-x-3 gap-y-2.5">
                    <div>
                        <label htmlFor={stageId} className="block text-xs text-gray-600">
                            {__('Stage', 'iarf-network')}
                        </label>
                        <select
                            id={stageId}
                            value={state.stage}
                            onChange={(event) => onChange({ stage: event.target.value })}
                            className={selectClass}
                        >
                            <option value="">{__('Any', 'iarf-network')}</option>
                            {stages.map((stage) => (
                                <option key={stage.id} value={stage.id}>
                                    {stage.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label htmlFor={labelId} className="block text-xs text-gray-600">
                            {__('Label', 'iarf-network')}
                        </label>
                        <select
                            id={labelId}
                            value={state.label || ''}
                            onChange={(event) =>
                                onChange({ label: Number(event.target.value) || 0 })
                            }
                            className={selectClass}
                        >
                            <option value="">{__('Any', 'iarf-network')}</option>
                            {labels.map((label) => (
                                <option key={label.id} value={label.id}>
                                    {label.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <label className="col-span-2 flex min-h-[2.75rem] items-center gap-2.5 text-sm text-gray-800 md:min-h-0">
                        <input
                            type="checkbox"
                            className="h-4 w-4 rounded text-primary"
                            checked={state.due}
                            onChange={(event) => onChange({ due: event.target.checked })}
                        />
                        {__('Follow-ups due', 'iarf-network')}
                    </label>
                    <label className="col-span-2 flex min-h-[2.75rem] items-center gap-2.5 text-sm text-gray-800 md:min-h-0">
                        <input
                            type="checkbox"
                            className="h-4 w-4 rounded text-primary"
                            checked={state.mine}
                            onChange={(event) => onChange({ mine: event.target.checked })}
                        />
                        {__('I am the lead', 'iarf-network')}
                    </label>
                    <div className="col-span-2">
                        <label htmlFor={sortId} className="block text-xs text-gray-600">
                            {__('Sort by', 'iarf-network')}
                        </label>
                        <select
                            id={sortId}
                            value={state.sort}
                            onChange={(event) =>
                                onChange({ sort: event.target.value as ContactListState['sort'] })
                            }
                            className={selectClass}
                        >
                            <option value="name">{__('Name', 'iarf-network')}</option>
                            <option value="updated">
                                {__('Recently updated', 'iarf-network')}
                            </option>
                            <option value="due">{__('Follow-up date', 'iarf-network')}</option>
                        </select>
                    </div>
                </div>
            )}
        </div>
    );
}

export default function ContactList({
    state,
    onChange,
    items,
    total,
    hasMore,
    loadingMore,
    onLoadMore,
    refreshing,
    selectedId,
    rowState,
    onOpen,
    guidance,
    agentChanges = 0,
    onAddFirst,
    top,
    hideBodyOnPhone = false,
}: {
    state: ContactListState;
    onChange: (patch: Partial<ContactListState>) => void;
    items: ContactSummary[];
    total: number;
    hasMore: boolean;
    loadingMore: boolean;
    onLoadMore: () => void;
    refreshing: boolean;
    selectedId: number;
    rowState: unknown;
    onOpen: () => void;
    guidance: string;
    /** Changes by agents and connected apps in the last seven days; shown to managers only. */
    agentChanges?: number;
    onAddFirst?: () => void;
    top?: ReactNode;
    hideBodyOnPhone?: boolean;
}) {
    const { base } = useContacts();
    const narrowed =
        state.search.trim().length >= 2 || activeFilterCount(state) > 0 || state.kind !== 'all';
    const countText = narrowed
        ? sprintf(
              /* translators: %d: number of contacts that match the search and filters. */
              _n('%d contact matches', '%d contacts match', total, 'iarf-network'),
              total,
          )
        : sprintf(
              /* translators: %d: number of contacts. */
              _n('%d contact', '%d contacts', total, 'iarf-network'),
              total,
          );

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            {top}
            <div
                className={joinClasses(
                    'min-h-0 flex-1 flex-col',
                    hideBodyOnPhone ? 'hidden md:flex' : 'flex',
                )}
            >
                {agentChanges > 0 && (
                    <p className="border-b border-gray-200 px-4 py-2 text-xs leading-relaxed text-gray-500">
                        {sprintf(
                            /* translators: %d: number of changes. */
                            _n(
                                'Agents and connected apps made %d change in the last 7 days.',
                                'Agents and connected apps made %d changes in the last 7 days.',
                                agentChanges,
                                'iarf-network',
                            ),
                            agentChanges,
                        )}{' '}
                        <Link
                            to={`${base}/changes`}
                            state={{ contactsChanges: { via: 'external' } }}
                            className={quietLinkClass}
                        >
                            {__('Review them', 'iarf-network')}
                        </Link>
                    </p>
                )}
                {guidance.trim() && <GuidanceStrip text={guidance} />}
                <div className="space-y-2.5 border-b border-gray-200 p-3">
                    <TextField
                        aria-label={__('Search contacts', 'iarf-network')}
                        icon="search"
                        type="search"
                        value={state.search}
                        autoComplete="off"
                        onChange={(event) => onChange({ search: event.target.value })}
                        placeholder={__(
                            'Search by name, organisation, email, role or label',
                            'iarf-network',
                        )}
                    />
                    <Segments value={state.kind} onChange={(kind) => onChange({ kind })} />
                    <Filters state={state} onChange={onChange} />
                </div>
                <p
                    className="px-4 pb-1 pt-2.5 text-xs text-gray-500"
                    aria-live="polite"
                    aria-atomic="true"
                >
                    {countText}
                    {refreshing && (
                        <span className="sr-only">{__('Updating...', 'iarf-network')}</span>
                    )}
                </p>
                <div className="min-h-0 flex-1 md:overflow-y-auto">
                    {items.length === 0 ? (
                        narrowed ? (
                            <ProductState
                                kind="empty"
                                live="off"
                                title={__('Nothing matches', 'iarf-network')}
                                message={__('Try other words, or fewer filters.', 'iarf-network')}
                                actions={
                                    <Button
                                        label={__('Clear search and filters', 'iarf-network')}
                                        onClick={() => onChange({ ...DEFAULT_LIST_STATE })}
                                    />
                                }
                            />
                        ) : (
                            <ProductState
                                kind="empty"
                                live="off"
                                title={__('No contacts yet', 'iarf-network')}
                                message={__(
                                    'People and organisations this group works with will be listed here.',
                                    'iarf-network',
                                )}
                                actions={
                                    onAddFirst ? (
                                        <Button
                                            variant="primary"
                                            label={__('Add the first contact', 'iarf-network')}
                                            onClick={onAddFirst}
                                        />
                                    ) : undefined
                                }
                            />
                        )
                    ) : (
                        <ul>
                            {items.map((contact) => {
                                const selected = contact.id === selectedId;
                                const detail = rowDetail(contact);
                                return (
                                    <li key={contact.id}>
                                        <Link
                                            to={`${base}/${contact.id}`}
                                            state={rowState}
                                            onClick={onOpen}
                                            aria-current={selected ? 'page' : undefined}
                                            className={joinClasses(
                                                'relative flex items-center gap-3 border-b border-gray-100 px-4 py-2.5 no-underline hover:bg-gray-50',
                                                selected && 'bg-gray-50',
                                            )}
                                        >
                                            {selected && (
                                                <span
                                                    aria-hidden="true"
                                                    className="absolute inset-y-0 left-0 w-1 bg-primary"
                                                />
                                            )}
                                            <span className="min-w-0 flex-1">
                                                <span className="flex min-w-0 items-baseline gap-2">
                                                    <span className="truncate text-sm font-medium text-gray-900">
                                                        {contact.display_name}
                                                    </span>
                                                    {contact.level && (
                                                        <LevelMark level={contact.level} />
                                                    )}
                                                    {contact.official === 'linked' && (
                                                        <span className="shrink-0 rounded-full border border-primary/40 px-1.5 text-[0.6875rem] font-medium leading-4 text-primary">
                                                            {__('Official', 'iarf-network')}
                                                        </span>
                                                    )}
                                                </span>
                                                {detail && (
                                                    <span className="block truncate text-xs text-gray-500">
                                                        {detail}
                                                    </span>
                                                )}
                                            </span>
                                            <span className="flex shrink-0 items-center gap-2 text-xs">
                                                {/* A level already says the record is limited. */}
                                                {contact.restricted && !contact.level && (
                                                    <LockMark />
                                                )}
                                                <FollowUpDate date={contact.next_step_due} />
                                            </span>
                                        </Link>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                    {hasMore && (
                        <div className="p-3 text-center">
                            <Button
                                label={
                                    loadingMore
                                        ? __('Loading...', 'iarf-network')
                                        : __('Load more', 'iarf-network')
                                }
                                disabled={loadingMore}
                                onClick={onLoadMore}
                            />
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
