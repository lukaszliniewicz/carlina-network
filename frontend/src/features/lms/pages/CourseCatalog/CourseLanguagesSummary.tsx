import { useEffect, useId, useRef, useState } from 'react';
import type { PointerEvent as ReactPointerEvent } from 'react';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';

export type CourseLanguageEntry = {
    code: string;
    name: string;
    level: 'text' | 'subtitled' | 'dubbed';
    updatePending: boolean;
};

const levelIcon = (level: CourseLanguageEntry['level']) =>
    level === 'dubbed'
        ? 'audio-description'
        : level === 'subtitled'
          ? 'closed-captioning'
          : 'file-lines';

const levelText = (entry: CourseLanguageEntry) =>
    [
        entry.level === 'dubbed'
            ? __('dubbed', 'iarf-network')
            : entry.level === 'subtitled'
              ? __('subtitles', 'iarf-network')
              : '',
        entry.updatePending ? __('update pending', 'iarf-network') : '',
    ]
        .filter(Boolean)
        .join(' · ');

/**
 * The languages a course can be followed in, as one line on a catalogue card. One language is
 * plain text; several fold into a pill that names the reader's language (or the first one) and
 * lists every version on hover, click, tap or Enter.
 */
export default function CourseLanguagesSummary({
    entries,
    currentLanguage,
}: {
    entries: CourseLanguageEntry[];
    currentLanguage: string;
}) {
    const [open, setOpen] = useState(false);
    const [pinned, setPinned] = useState(false);
    const rootRef = useRef<HTMLDivElement>(null);
    const closeTimerRef = useRef<number | undefined>(undefined);
    const panelId = useId();

    useEffect(() => () => window.clearTimeout(closeTimerRef.current), []);
    useEffect(() => {
        if (!open) return undefined;
        const close = () => {
            setOpen(false);
            setPinned(false);
        };
        const onPointerDown = (event: PointerEvent) => {
            if (!rootRef.current?.contains(event.target as Node)) close();
        };
        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') close();
        };
        document.addEventListener('pointerdown', onPointerDown);
        document.addEventListener('keydown', onKeyDown);
        return () => {
            document.removeEventListener('pointerdown', onPointerDown);
            document.removeEventListener('keydown', onKeyDown);
        };
    }, [open]);

    if (entries.length === 0) return null;

    const label = __('Available languages', 'iarf-network');
    const lead = entries.find((entry) => entry.code === currentLanguage) || entries[0];

    if (entries.length === 1) {
        const detail = levelText(lead);
        return (
            <div className="mb-3 flex items-center gap-1.5 text-xs font-medium text-gray-600">
                <Icon name="language" className="text-gray-500" />
                <span className="sr-only">{label}: </span>
                <span lang={lead.code}>{lead.name}</span>
                {detail && <span>· {detail}</span>}
            </div>
        );
    }

    const onPointerEnter = (event: ReactPointerEvent) => {
        if (event.pointerType !== 'mouse') return;
        window.clearTimeout(closeTimerRef.current);
        setOpen(true);
    };
    const onPointerLeave = (event: ReactPointerEvent) => {
        if (event.pointerType !== 'mouse' || pinned) return;
        closeTimerRef.current = window.setTimeout(() => setOpen(false), 150);
    };

    return (
        <div className="mb-3">
            <div
                ref={rootRef}
                className="relative inline-block"
                onPointerEnter={onPointerEnter}
                onPointerLeave={onPointerLeave}
                onBlur={(event) => {
                    if (rootRef.current?.contains(event.relatedTarget as Node | null)) return;
                    setOpen(false);
                    setPinned(false);
                }}
            >
                <button
                    type="button"
                    aria-expanded={open}
                    aria-controls={open ? panelId : undefined}
                    onClick={() => {
                        window.clearTimeout(closeTimerRef.current);
                        setPinned(!pinned);
                        setOpen(!pinned);
                    }}
                    className="catalogue-language-pill relative inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 transition-colors hover:border-gray-300 hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
                >
                    <Icon name="language" className="text-gray-500" />
                    <span className="sr-only">{label}: </span>
                    <span lang={lead.code}>{lead.name}</span>
                    <span>+{entries.length - 1}</span>
                    <Icon
                        name="chevron-down"
                        className={`text-[10px] text-gray-400 transition-transform ${open ? 'rotate-180' : ''}`}
                    />
                </button>
                {open && (
                    <div
                        id={panelId}
                        role="group"
                        aria-label={label}
                        className="absolute left-0 top-full z-20 mt-1.5 min-w-[13rem] rounded-lg border border-gray-200 bg-white p-1.5 shadow-lg"
                    >
                        <ul className="m-0 list-none p-0">
                            {entries.map((entry) => {
                                const detail = levelText(entry);
                                return (
                                    <li
                                        key={`${entry.code}-${entry.level}`}
                                        className={`m-0 flex items-center gap-2 whitespace-nowrap rounded px-2 py-1.5 text-xs ${entry.code === currentLanguage ? 'bg-blue-50 text-blue-900' : 'text-gray-700'}`}
                                    >
                                        <Icon
                                            name={levelIcon(entry.level)}
                                            className="text-gray-500"
                                        />
                                        <span lang={entry.code} className="font-bold">
                                            {entry.name}
                                        </span>
                                        {detail && (
                                            <span className="ml-auto pl-4 text-gray-600">
                                                {detail}
                                            </span>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                )}
            </div>
        </div>
    );
}
