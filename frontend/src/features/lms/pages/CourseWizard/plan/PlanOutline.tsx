import { useState, type DragEvent, type KeyboardEvent, type ReactNode } from 'react';
import Icon from '@/shared/components/Icon';
import { confirmDialog, promptDialog } from '@/shared/feedback';
import RowMenu, { type RowMenuItem } from './RowMenu';
import type { OutlineState } from './outlineModel';
import type { PlanOutline as Outline } from './usePlanOutline';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

export interface OutlineUnitView {
    key: string;
    fieldKey: string;
    index: number;
    title: string;
    facts: string[];
    expanded: boolean;
}

interface Props {
    outline: Outline;
    units: OutlineUnitView[];
    /** "session" or "lesson": the outline's word for a unit. */
    noun: { one: string; many: string };
    canAddUnit: boolean;
    canDuplicate: boolean;
    renderUnit: (unit: OutlineUnitView, header: ReactNode) => ReactNode;
    onToggle: (unit: OutlineUnitView) => void;
    onAddUnit: (sectionKey: string | null) => void;
    onDuplicate: (unit: OutlineUnitView) => void;
    onDelete: (unit: OutlineUnitView) => void;
}

type DropTarget = { key: string; place: 'before' | 'after' | 'into' } | null;

/** "2 lessons" or "2 sessions". The two nouns are a fixed pair, so each form is a whole string. */
const countOf = (count: number, noun: { one: string; many: string }) =>
    noun.one === 'lesson'
        ? sprintf(_n('%d lesson', '%d lessons', count, 'iarf-network'), count)
        : sprintf(_n('%d session', '%d sessions', count, 'iarf-network'), count);

const untitledUnitLabel = (noun: { one: string }) =>
    noun.one === 'lesson'
        ? __('Untitled lesson', 'iarf-network')
        : __('Untitled session', 'iarf-network');

const addUnitToSectionLabel = (noun: { one: string }) =>
    noun.one === 'lesson'
        ? __('+ Add lesson to this section', 'iarf-network')
        : __('+ Add session to this section', 'iarf-network');

const addUnitLabel = (noun: { one: string }, atEnd: boolean) => {
    if (noun.one === 'lesson')
        return atEnd
            ? __('+ Add lesson at the end', 'iarf-network')
            : __('+ Add lesson', 'iarf-network');
    return atEnd
        ? __('+ Add session at the end', 'iarf-network')
        : __('+ Add session', 'iarf-network');
};

/**
 * "Plan & sessions" as an outline: section headings over the units, each unit
 * a summary row that opens to its editor. Units move by drag, by Alt+Up/Down on
 * a row, or from the row's menu; every move is announced.
 */
export default function PlanOutline({
    outline,
    units,
    noun,
    canAddUnit,
    canDuplicate,
    renderUnit,
    onToggle,
    onAddUnit,
    onDuplicate,
    onDelete,
}: Props) {
    const { collapsed, setCollapsed } = outline;
    const [announcement, setAnnouncement] = useState('');
    const [dragging, setDragging] = useState<string | null>(null);
    const [drop, setDrop] = useState<DropTarget>(null);
    const unitByKey = new Map(units.map((unit) => [unit.key, unit]));
    const sectionByKey = new Map(outline.state.sections.map((section) => [section.key, section]));
    const sections = outline.state.sections;
    // A section that receives a session opens, so the session is drawn where it lands.
    const openSection = (sectionKey: string | null | undefined) => {
        if (sectionKey) setCollapsed((current) => ({ ...current, [sectionKey]: false }));
    };
    const addUnitTo = (sectionKey: string | null) => {
        // Outside the sections, a new session joins the section of the session before it.
        const lastKey = outline.state.order[outline.state.order.length - 1];
        openSection(sectionKey ?? (lastKey ? outline.sectionOf(lastKey)?.key : undefined));
        onAddUnit(sectionKey);
    };

    const announceUnit = (key: string, next: OutlineState | null) => {
        if (!next) return;
        const position = next.order.indexOf(key);
        const section = next.sections.find((candidate) => candidate.unitKeys.includes(key));
        openSection(section?.key);
        const title =
            unitByKey.get(key)?.title ||
            (noun.one === 'lesson'
                ? __('Untitled lesson', 'iarf-network')
                : __('Untitled session', 'iarf-network'));
        setAnnouncement(
            section
                ? sprintf(
                      /* translators: %1$s: the title of the lesson or session that moved, %2$d: its new position, %3$s: the title of the section it joined. */
                      __('%1$s moved to position %2$d, in %3$s.', 'iarf-network'),
                      title,
                      position + 1,
                      section.title,
                  )
                : /* translators: %1$s: the title of the lesson or session that moved, %2$d: its new position. */
                  sprintf(__('%1$s moved to position %2$d.', 'iarf-network'), title, position + 1),
        );
    };

    const moveUnit = (key: string, direction: -1 | 1) =>
        announceUnit(key, outline.moveUnit(key, direction));

    const unitKeyDown = (event: KeyboardEvent, key: string) => {
        if (!event.altKey || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) return;
        event.preventDefault();
        moveUnit(key, event.key === 'ArrowUp' ? -1 : 1);
    };

    const dragOver = (event: DragEvent, key: string, kind: 'unit' | 'section') => {
        if (!dragging) return;
        event.preventDefault();
        if (kind === 'section') {
            setDrop({ key, place: 'into' });
            return;
        }
        const box = event.currentTarget.getBoundingClientRect();
        setDrop({ key, place: event.clientY < box.top + box.height / 2 ? 'before' : 'after' });
    };

    const dropHere = (event: DragEvent) => {
        event.preventDefault();
        const key = dragging;
        const target = drop;
        setDragging(null);
        setDrop(null);
        if (!key || !target || target.key === key) return;
        announceUnit(
            key,
            target.place === 'into'
                ? outline.moveUnitToSection(key, target.key)
                : outline.dropUnit(key, target.key, target.place),
        );
    };

    const unitMenu = (unit: OutlineUnitView): RowMenuItem[] => {
        const position = outline.state.order.indexOf(unit.key);
        const current = outline.sectionOf(unit.key);
        const items: RowMenuItem[] = [
            {
                kind: 'action',
                label: __('Move up', 'iarf-network'),
                disabled: position === 0 && !current,
                onSelect: () => moveUnit(unit.key, -1),
            },
            {
                kind: 'action',
                label: __('Move down', 'iarf-network'),
                disabled:
                    position === outline.state.order.length - 1 &&
                    !sections.some((section) => section.unitKeys.length === 0),
                onSelect: () => moveUnit(unit.key, 1),
            },
        ];
        if (outline.available && sections.length > 0) {
            items.push({ kind: 'label', label: __('Move to', 'iarf-network') });
            for (const section of sections)
                items.push({
                    kind: 'action',
                    id: `move-to:${section.key}`,
                    label: section.title,
                    disabled: section.key === current?.key,
                    onSelect: () =>
                        announceUnit(unit.key, outline.moveUnitToSection(unit.key, section.key)),
                });
        }
        if (canDuplicate)
            items.push({
                kind: 'action',
                label: __('Duplicate', 'iarf-network'),
                onSelect: () => onDuplicate(unit),
            });
        items.push({
            kind: 'action',
            label: __('Delete', 'iarf-network'),
            danger: true,
            onSelect: () => onDelete(unit),
        });
        return items;
    };

    const renameSection = async (key: string) => {
        const section = sectionByKey.get(key);
        if (!section) return;
        const title = await promptDialog({
            title: __('Rename section', 'iarf-network'),
            message: __('The heading learners see above these sessions.', 'iarf-network'),
            inputLabel: __('Section title', 'iarf-network'),
            initialValue: section.title,
            confirmLabel: __('Rename', 'iarf-network'),
            required: true,
        });
        if (title && title.trim() && title.trim() !== section.title)
            outline.updateSection(key, { title: title.trim() });
    };

    const describeSection = async (key: string) => {
        const section = sectionByKey.get(key);
        if (!section) return;
        const description = await promptDialog({
            title: __('Section description', 'iarf-network'),
            message: __('Optional. Plain text shown under the heading.', 'iarf-network'),
            inputLabel: __('Description', 'iarf-network'),
            initialValue: section.description,
            confirmLabel: __('Save description', 'iarf-network'),
            multiline: true,
        });
        if (description !== null && description.trim() !== section.description)
            outline.updateSection(key, { description: description.trim() });
    };

    const removeSection = async (key: string) => {
        const section = sectionByKey.get(key);
        if (!section) return;
        const count = section.unitKeys.length;
        const ok = await confirmDialog({
            title: sprintf(__('Delete the section "%s"?', 'iarf-network'), section.title),
            message: count
                ? sprintf(
                      /* translators: %s: the number of lessons or sessions in the section, such as 3 lessons. */
                      __(
                          "Its %s stay in the plan and join the section above, or stand outside any section at the top. The heading's translations are deleted with it when you save.",
                          'iarf-network',
                      ),
                      countOf(count, noun),
                  )
                : __(
                      "The heading's translations are deleted with it when you save.",
                      'iarf-network',
                  ),
            confirmLabel: __('Delete section', 'iarf-network'),
            tone: 'danger',
        });
        if (ok) {
            outline.deleteSection(key);
            setAnnouncement(sprintf(__('Section %s deleted.', 'iarf-network'), section.title));
        }
    };

    const addSection = async () => {
        const title = await promptDialog({
            title: __('Add a section', 'iarf-network'),
            message:
                noun.one === 'lesson'
                    ? __(
                          'A heading over a run of lessons, such as "Module 1 · Foundations". It starts empty at the end; move lessons into it.',
                          'iarf-network',
                      )
                    : __(
                          'A heading over a run of sessions, such as "Module 1 · Foundations". It starts empty at the end; move sessions into it.',
                          'iarf-network',
                      ),
            inputLabel: __('Section title', 'iarf-network'),
            confirmLabel: __('Add section', 'iarf-network'),
            required: true,
        });
        if (title && title.trim()) {
            outline.addSection(title.trim());
            setAnnouncement(
                sprintf(__('Section %s added at the end.', 'iarf-network'), title.trim()),
            );
        }
    };

    const sectionHeading = (key: string, continued: boolean, unitCount: number) => {
        const section = sectionByKey.get(key);
        if (!section) return null;
        const isCollapsed = Boolean(collapsed[key]);
        const contiguous = !continued && section.unitKeys.length > 0;
        const items: RowMenuItem[] = [
            {
                kind: 'action',
                label: __('Rename', 'iarf-network'),
                onSelect: () => void renameSection(key),
            },
            {
                kind: 'action',
                label: section.description
                    ? __('Edit description', 'iarf-network')
                    : __('Add a description', 'iarf-network'),
                onSelect: () => void describeSection(key),
            },
            {
                kind: 'action',
                label: __('Move section up', 'iarf-network'),
                disabled: !contiguous,
                onSelect: () => {
                    if (outline.moveSection(key, -1))
                        setAnnouncement(
                            sprintf(__('Section %s moved up.', 'iarf-network'), section.title),
                        );
                },
            },
            {
                kind: 'action',
                label: __('Move section down', 'iarf-network'),
                disabled: !contiguous,
                onSelect: () => {
                    if (outline.moveSection(key, 1))
                        setAnnouncement(
                            sprintf(__('Section %s moved down.', 'iarf-network'), section.title),
                        );
                },
            },
            {
                kind: 'action',
                label: __('Delete section', 'iarf-network'),
                danger: true,
                onSelect: () => void removeSection(key),
            },
        ];
        return (
            <div
                key={`section-${key}-${continued ? 'continued' : 'first'}`}
                onDragOver={(event) => dragOver(event, key, 'section')}
                onDrop={dropHere}
                className={`mt-6 flex items-center gap-2 border-b pb-2 first:mt-0 ${drop?.key === key && drop.place === 'into' ? 'border-primary' : 'border-gray-200'}`}
            >
                <button
                    type="button"
                    aria-expanded={!isCollapsed}
                    onClick={() => setCollapsed((current) => ({ ...current, [key]: !isCollapsed }))}
                    className="flex min-w-0 flex-1 items-center gap-2 rounded-lg py-1 text-left focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                >
                    <Icon
                        name="chevron-down"
                        className={`shrink-0 text-gray-400 transition-transform ${isCollapsed ? '-rotate-90' : ''}`}
                    />
                    <span className="min-w-0">
                        <span className="block truncate text-base font-bold text-gray-800">
                            {section.title}
                            {continued && (
                                <span className="font-normal text-gray-500">
                                    {' ' + __('(continued)', 'iarf-network')}
                                </span>
                            )}
                        </span>
                        {section.description && !continued && (
                            <span className="block truncate text-xs text-gray-500">
                                {section.description}
                            </span>
                        )}
                    </span>
                </button>
                <span className="shrink-0 text-xs font-semibold text-gray-500">
                    {unitCount
                        ? countOf(unitCount, noun)
                        : noun.one === 'lesson'
                          ? __('No lessons yet', 'iarf-network')
                          : __('No sessions yet', 'iarf-network')}
                </span>
                <RowMenu
                    label={sprintf(__('Section %s: actions', 'iarf-network'), section.title)}
                    items={items}
                />
            </div>
        );
    };

    const unitHeader = (unit: OutlineUnitView, position: number) => (
        <div
            draggable
            onDragStart={(event) => {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', unit.key);
                setDragging(unit.key);
            }}
            onDragEnd={() => {
                setDragging(null);
                setDrop(null);
            }}
            onDragOver={(event) => dragOver(event, unit.key, 'unit')}
            onDrop={dropHere}
            onKeyDown={(event) => unitKeyDown(event, unit.key)}
            className={`flex items-center gap-2 border-gray-200 bg-gray-50 px-3 py-2.5 sm:px-4 ${unit.expanded ? 'border-b' : ''} ${dragging === unit.key ? 'opacity-50' : ''}`}
        >
            <span
                aria-hidden="true"
                title={__(
                    'Drag to move. Alt+Up or Alt+Down moves it from the keyboard.',
                    'iarf-network',
                )}
                className="hidden cursor-grab text-gray-500 sm:block"
            >
                <Icon name="grip-vertical" />
            </span>
            <span className="w-7 shrink-0 text-center text-xs font-bold text-gray-500">
                {position + 1}
            </span>
            <div className="min-w-0 flex-1">
                <button
                    type="button"
                    aria-expanded={unit.expanded}
                    aria-controls={`session-${unit.fieldKey}`}
                    aria-describedby={unit.facts.length ? `facts-${unit.fieldKey}` : undefined}
                    aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"
                    onClick={() => onToggle(unit)}
                    className="block max-w-full truncate rounded-lg py-0.5 text-left font-bold text-gray-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                >
                    {unit.title || (
                        <span className="italic text-gray-500">{untitledUnitLabel(noun)}</span>
                    )}
                </button>
                {unit.facts.length > 0 && (
                    <span
                        id={`facts-${unit.fieldKey}`}
                        className="block truncate text-xs text-gray-500"
                    >
                        {unit.facts.join(' · ')}
                    </span>
                )}
            </div>
            <RowMenu
                label={sprintf(
                    __('%s: actions', 'iarf-network'),
                    unit.title || untitledUnitLabel(noun),
                )}
                items={unitMenu(unit)}
            />
            <button
                type="button"
                tabIndex={-1}
                aria-hidden="true"
                onClick={() => onToggle(unit)}
                className="p-1 text-gray-500"
            >
                <Icon
                    name="chevron-down"
                    className={`transition-transform ${unit.expanded ? 'rotate-180' : ''}`}
                />
            </button>
        </div>
    );

    const addUnitButton = (sectionKey: string | null, label: string) =>
        canAddUnit ? (
            <button
                key={`add-${sectionKey ?? 'outside'}`}
                type="button"
                onClick={() => addUnitTo(sectionKey)}
                className="ml-9 mt-1 rounded-lg px-2 py-1 text-sm font-bold text-primary hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
            >
                {label}
            </button>
        ) : null;

    const out: ReactNode[] = [];
    const lastRowOfSection = new Map<string, number>();
    outline.rows.forEach((row, rowIndex) => {
        if (row.kind === 'unit' && row.sectionKey) lastRowOfSection.set(row.sectionKey, rowIndex);
    });
    outline.rows.forEach((row, rowIndex) => {
        if (row.kind === 'section') {
            out.push(sectionHeading(row.sectionKey, row.continued, row.unitCount));
            if (row.unitCount === 0)
                out.push(addUnitButton(row.sectionKey, addUnitToSectionLabel(noun)));
            return;
        }
        const unit = unitByKey.get(row.unitKey);
        if (!unit) return;
        if (row.sectionKey && collapsed[row.sectionKey]) return;
        const indicator =
            drop?.key === unit.key
                ? drop.place === 'before'
                    ? 'shadow-[0_-3px_0_0_var(--iarf-ui-primary,#2563eb)]'
                    : 'shadow-[0_3px_0_0_var(--iarf-ui-primary,#2563eb)]'
                : '';
        out.push(
            <div
                key={unit.fieldKey}
                className={`mt-2 overflow-hidden rounded-xl border border-gray-200 bg-gray-50 ${indicator}`}
            >
                {renderUnit(unit, unitHeader(unit, row.position))}
            </div>,
        );
        if (row.sectionKey && lastRowOfSection.get(row.sectionKey) === rowIndex)
            out.push(addUnitButton(row.sectionKey, addUnitToSectionLabel(noun)));
    });

    return (
        <div>
            {outline.available && (
                <div className="mb-3 flex justify-end">
                    <button
                        type="button"
                        onClick={() => void addSection()}
                        className="rounded-lg border border-gray-200 px-3 py-1.5 text-sm font-bold text-gray-700 hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                    >
                        {__('+ Add section', 'iarf-network')}
                    </button>
                </div>
            )}
            {units.length === 0 && sections.length === 0 ? (
                <p className="rounded-xl border border-dashed border-gray-200 px-4 py-6 text-center text-sm text-gray-500">
                    {noun.one === 'lesson'
                        ? __('No lessons yet.', 'iarf-network')
                        : __('No sessions yet.', 'iarf-network')}
                </p>
            ) : (
                out
            )}
            {addUnitButton(null, addUnitLabel(noun, sections.length > 0))}
            <div aria-live="polite" className="sr-only">
                {announcement}
            </div>
        </div>
    );
}
