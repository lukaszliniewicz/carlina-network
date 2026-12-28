import { useId, useMemo, useState } from 'react';
import type { CourseMaterial } from '@/types';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { Dialog } from '@/shared/components/ui';
import { isPageEmbedUrl } from '@/shared/security/sanitizePageHtml';
import { formatRecordingTime, pageEmbedCandidate, parseRecordingTime } from './textEditorValues';

const fieldLabel = 'mb-1 block text-sm font-bold text-slate-800';
const fieldInput =
    'w-full rounded-lg border border-slate-300 px-3 py-2 text-base text-slate-900 focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/30';
const fieldHelp = 'mt-1 text-sm text-slate-600';

export interface RecordingSlotChoice {
    id: number;
    label: string;
}

/** Recording time: `9:42` or `1:18:02`, optionally in one time slot's recording. */
export function RecordingTimeDialog({
    initial,
    slots,
    onSave,
    onClose,
}: {
    initial: { seek: number; slot: number | null } | null;
    slots: RecordingSlotChoice[];
    onSave: (value: { seek: number; slot: number | null; label: string }) => void;
    onClose: () => void;
}) {
    const timeId = useId();
    const helpId = useId();
    const slotId = useId();
    const [input, setInput] = useState(() => (initial ? formatRecordingTime(initial.seek) : ''));
    const [slot, setSlot] = useState(initial?.slot ? String(initial.slot) : '');
    const seconds = parseRecordingTime(input);
    const invalid = input.trim() !== '' && seconds === null;
    return (
        <Dialog
            title={
                initial
                    ? __('Edit recording time', 'iarf-network')
                    : __('Link to a recording time', 'iarf-network')
            }
            description={__(
                'Readers who follow it start the recording at that moment.',
                'iarf-network',
            )}
            onClose={onClose}
            submitLabel={initial ? __('Update', 'iarf-network') : __('Insert', 'iarf-network')}
            submitDisabled={seconds === null}
            onSubmit={() =>
                seconds !== null &&
                onSave({
                    seek: seconds,
                    slot: slot ? Number(slot) : null,
                    label: formatRecordingTime(seconds),
                })
            }
        >
            <label htmlFor={timeId} className={fieldLabel}>
                {__('Time in the recording', 'iarf-network')}
            </label>
            <input
                id={timeId}
                value={input}
                onChange={(event) => setInput(event.target.value)}
                inputMode="numeric"
                autoComplete="off"
                placeholder="9:42"
                aria-invalid={invalid || undefined}
                aria-describedby={helpId}
                className={`${fieldInput} font-mono`}
            />
            <p id={helpId} className={invalid ? `${fieldHelp} text-red-700` : fieldHelp}>
                {invalid
                    ? __(
                          'Write minutes and seconds, such as 9:42, or hours too, such as 1:18:02.',
                          'iarf-network',
                      )
                    : __('Minutes and seconds (9:42), or hours too (1:18:02).', 'iarf-network')}
            </p>
            {slots.length > 0 && (
                <div className="mt-4">
                    <label htmlFor={slotId} className={fieldLabel}>
                        {__('Recording', 'iarf-network')}
                    </label>
                    <select
                        id={slotId}
                        value={slot}
                        onChange={(event) => setSlot(event.target.value)}
                        className={fieldInput}
                    >
                        <option value="">{__("The session's recording", 'iarf-network')}</option>
                        {slots.map((choice) => (
                            <option key={choice.id} value={String(choice.id)}>
                                {choice.label}
                            </option>
                        ))}
                    </select>
                </div>
            )}
        </Dialog>
    );
}

export interface MaterialChoice {
    material: CourseMaterial;
    /** Where it belongs: this session, or the whole course. */
    scope: 'unit' | 'course';
}

const materialTitle = (material: CourseMaterial) =>
    String(material.custom_title || material.title || '').trim() ||
    sprintf(
        /* translators: %d: a material's number. */
        __('Material %d', 'iarf-network'),
        material.id,
    );

/** Material reference: one of this session's or the course's materials, optionally a page. */
export function MaterialDialog({
    choices,
    initial,
    onSave,
    onClose,
}: {
    choices: MaterialChoice[];
    initial: { resourceId: number; page: number | null } | null;
    onSave: (value: { material: CourseMaterial; page: number | null; label: string }) => void;
    onClose: () => void;
}) {
    const groupNameId = useId();
    const pageId = useId();
    const [selected, setSelected] = useState<number | null>(
        initial?.resourceId ?? (choices.length === 1 ? choices[0].material.id : null),
    );
    const [page, setPage] = useState(initial?.page ? String(initial.page) : '');
    const pageNumber = page.trim() === '' ? null : Number(page);
    const pageInvalid =
        pageNumber !== null &&
        (!Number.isInteger(pageNumber) || pageNumber < 1 || pageNumber > 999999);
    // Ids may come as strings from the course read and as numbers from a reference's mark.
    const chosen =
        choices.find((choice) => String(choice.material.id) === String(selected))?.material ?? null;
    const groups = useMemo(
        () =>
            [
                {
                    key: 'unit',
                    title: __('This session', 'iarf-network'),
                    items: choices.filter((choice) => choice.scope === 'unit'),
                },
                {
                    key: 'course',
                    title: __('The whole course', 'iarf-network'),
                    items: choices.filter((choice) => choice.scope === 'course'),
                },
            ].filter((group) => group.items.length > 0),
        [choices],
    );
    return (
        <Dialog
            title={__('Refer to a material', 'iarf-network')}
            description={__(
                "The link opens the material in the course's reader, at the page if you give one.",
                'iarf-network',
            )}
            onClose={onClose}
            submitLabel={initial ? __('Update', 'iarf-network') : __('Insert', 'iarf-network')}
            submitDisabled={!chosen || pageInvalid}
            onSubmit={() => {
                if (!chosen || pageInvalid) return;
                const title = materialTitle(chosen);
                onSave({
                    material: chosen,
                    page: pageNumber,
                    label:
                        pageNumber !== null
                            ? sprintf(
                                  /* translators: 1: a material's title, 2: a page number. */
                                  __('%1$s, p. %2$d', 'iarf-network'),
                                  title,
                                  pageNumber,
                              )
                            : title,
                });
            }}
        >
            {choices.length === 0 ? (
                <p className="text-sm text-slate-700">
                    {__(
                        'This session and the course have no materials yet. Add them under Plan & sessions first.',
                        'iarf-network',
                    )}
                </p>
            ) : (
                <>
                    {groups.map((group) => (
                        <fieldset key={group.key} className="mb-4">
                            <legend className={fieldLabel}>{group.title}</legend>
                            <div className="divide-y divide-slate-100 rounded-lg border border-slate-200">
                                {group.items.map(({ material }) => (
                                    <label
                                        key={material.id}
                                        className="flex cursor-pointer items-center gap-3 px-3 py-2.5 text-sm text-slate-900 hover:bg-slate-50"
                                    >
                                        <input
                                            type="radio"
                                            name={groupNameId}
                                            checked={String(selected) === String(material.id)}
                                            onChange={() => setSelected(material.id)}
                                            className="h-4 w-4 accent-primary"
                                        />
                                        <span className="min-w-0 flex-1 truncate">
                                            {materialTitle(material)}
                                        </span>
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                    ))}
                    <label htmlFor={pageId} className={fieldLabel}>
                        {__('Page (optional)', 'iarf-network')}
                    </label>
                    <input
                        id={pageId}
                        value={page}
                        onChange={(event) => setPage(event.target.value)}
                        inputMode="numeric"
                        autoComplete="off"
                        aria-invalid={pageInvalid || undefined}
                        className={`${fieldInput} max-w-[8rem]`}
                    />
                    {pageInvalid && (
                        <p className={`${fieldHelp} text-red-700`}>
                            {__('A page is a whole number from 1.', 'iarf-network')}
                        </p>
                    )}
                </>
            )}
        </Dialog>
    );
}

/** An embedded player or document: YouTube, Vimeo, Google Drive or Docs. */
export function EmbedDialog({
    onSave,
    onClose,
}: {
    onSave: (src: string) => void;
    onClose: () => void;
}) {
    const inputId = useId();
    const helpId = useId();
    const [input, setInput] = useState('');
    const candidate = pageEmbedCandidate(input);
    const address = candidate && isPageEmbedUrl(candidate) ? candidate : null;
    const invalid = input.trim() !== '' && address === null;
    return (
        <Dialog
            title={__('Embed a video or document', 'iarf-network')}
            onClose={onClose}
            submitLabel={__('Embed', 'iarf-network')}
            submitDisabled={!address}
            onSubmit={() => address && onSave(address)}
        >
            <label htmlFor={inputId} className={fieldLabel}>
                {__('Address', 'iarf-network')}
            </label>
            <input
                id={inputId}
                value={input}
                onChange={(event) => setInput(event.target.value)}
                type="url"
                autoComplete="off"
                aria-invalid={invalid || undefined}
                aria-describedby={helpId}
                className={fieldInput}
            />
            <p id={helpId} className={invalid ? `${fieldHelp} text-red-700` : fieldHelp}>
                {__(
                    'A YouTube or Vimeo link, or a Google Drive or Docs file shared for viewing.',
                    'iarf-network',
                )}
            </p>
        </Dialog>
    );
}

/** Import Markdown: pasted, or read from a file on this device. */
export function MarkdownDialog({
    onSave,
    onClose,
}: {
    onSave: (markdown: string) => void;
    onClose: () => void;
}) {
    const textId = useId();
    const fileId = useId();
    const [markdown, setMarkdown] = useState('');
    const [fileError, setFileError] = useState('');
    return (
        <Dialog
            title={__('Import Markdown', 'iarf-network')}
            description={__(
                'Headings, lists, emphasis, links, quotes, tables and Mermaid diagrams come across; it is inserted where the cursor is.',
                'iarf-network',
            )}
            size="lg"
            onClose={onClose}
            submitLabel={__('Insert', 'iarf-network')}
            submitDisabled={markdown.trim() === ''}
            onSubmit={() => onSave(markdown)}
        >
            <label htmlFor={textId} className={fieldLabel}>
                {__('Markdown', 'iarf-network')}
            </label>
            <textarea
                id={textId}
                value={markdown}
                onChange={(event) => setMarkdown(event.target.value)}
                rows={12}
                spellCheck={false}
                className={`${fieldInput} font-mono text-sm`}
            />
            <div className="mt-3 flex flex-wrap items-center gap-3">
                <label
                    htmlFor={fileId}
                    className="cursor-pointer rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-bold text-slate-700 hover:bg-slate-100 focus-within:ring-2 focus-within:ring-primary/30"
                >
                    {__('Read a file…', 'iarf-network')}
                    <input
                        id={fileId}
                        type="file"
                        accept=".md,.markdown,.txt,text/markdown,text/plain"
                        className="sr-only"
                        onChange={(event) => {
                            const file = event.target.files?.[0];
                            event.target.value = '';
                            if (!file) return;
                            setFileError('');
                            file.text()
                                .then(setMarkdown)
                                .catch(() =>
                                    setFileError(__('The file could not be read.', 'iarf-network')),
                                );
                        }}
                    />
                </label>
                {fileError && <span className="text-sm text-red-700">{fileError}</span>}
            </div>
        </Dialog>
    );
}
