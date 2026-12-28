import { useRef } from 'react';
import DraftNotice from '@/shared/drafts/DraftNotice';
import type { AssessmentArtifact, AssessmentAttemptResponse, AssessmentItem } from '@/api';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { formatFileSize } from '@/shared/i18n/locale';
import { isTextAnswer } from './answers';
import { questionTypeLabel, scanStatusLabel } from './labels';

/** One question as a learner meets it. It knows nothing of a stored attempt: AttemptQuestion adds that. */
export function Question({
    item,
    index,
    value,
    showPoints,
    response,
    artifacts = [],
    uploadsOff = false,
    editable,
    onChange,
    onCommit,
    onUpload,
    onRemoveArtifact,
    busy,
    restoredAt,
    onDiscardRestored,
}: {
    item: AssessmentItem;
    index: number;
    value: unknown;
    showPoints: boolean;
    /** What the server holds for this question: its feedback and points, once released. */
    response?: AssessmentAttemptResponse;
    artifacts?: AssessmentArtifact[];
    /** The place for files is shown, and takes none. */
    uploadsOff?: boolean;
    editable: boolean;
    onChange: (value: unknown) => void;
    onCommit: (value: unknown) => void;
    onUpload?: (file: File) => void;
    onRemoveArtifact?: (artifactId: number) => void;
    busy: boolean;
    /** When the text shown was kept on this device, if it was not yet held by the server. */
    restoredAt?: number;
    onDiscardRestored?: () => void;
}) {
    const selectedOne =
        typeof value === 'object' && value
            ? String((value as { selected_option_uuid?: string }).selected_option_uuid || '')
            : '';
    const selectedMany =
        typeof value === 'object' && value
            ? (value as { selected_option_uuids?: string[] }).selected_option_uuids || []
            : [];
    const text =
        typeof value === 'object' && value ? String((value as { text?: string }).text || '') : '';
    const maxFiles = item.settings?.max_files || 5;
    const accepted = item.settings?.accepted_file_types?.length
        ? item.settings.accepted_file_types.map((type) => `.${type}`).join(',')
        : undefined;
    const promptId = `question-${item.item_uuid}`;
    const fileInputRef = useRef<HTMLInputElement>(null);

    return (
        <section
            className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6"
            aria-labelledby={promptId}
        >
            <div className="mb-4 flex items-start justify-between gap-4">
                <div className="flex min-w-0 items-start gap-3">
                    <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-blue-50 text-sm font-bold text-primary">
                        {index + 1}
                    </span>
                    <div>
                        <div className="flex flex-wrap items-center gap-2 text-[11px] font-bold uppercase tracking-wider text-gray-500">
                            <span>{questionTypeLabel(item.item_type)}</span>
                            {item.settings?.required !== false && (
                                <span className="text-red-600">
                                    {__('Required', 'iarf-network')}
                                </span>
                            )}
                        </div>
                        <SafeHtml
                            as="div"
                            id={promptId}
                            className="prose mt-2 max-w-none font-medium text-gray-900"
                            html={item.prompt}
                        />
                        {item.guidance && (
                            <SafeHtml
                                as="div"
                                className="prose prose-sm mt-2 max-w-none text-gray-500"
                                html={item.guidance}
                            />
                        )}
                    </div>
                </div>
                {showPoints && (
                    <span className="shrink-0 text-xs font-semibold text-gray-500">
                        {sprintf(
                            /* translators: %s: the points the activity is worth. */
                            _n('%s point', '%s points', Number(item.points), 'iarf-network'),
                            item.points,
                        )}
                    </span>
                )}
            </div>

            {['single_choice', 'true_false'].includes(item.item_type) && (
                <fieldset className="min-w-0 space-y-2" aria-labelledby={promptId}>
                    {item.options.map((option) => (
                        <label
                            key={option.option_uuid}
                            className={`flex cursor-pointer items-start gap-3 rounded-xl border p-3 transition ${selectedOne === option.option_uuid ? 'border-blue-300 bg-blue-50' : 'border-gray-200 hover:bg-gray-50'} ${!editable ? 'cursor-default' : ''}`}
                        >
                            <input
                                type="radio"
                                name={promptId}
                                disabled={!editable || busy}
                                checked={selectedOne === option.option_uuid}
                                onChange={() => {
                                    const next = { selected_option_uuid: option.option_uuid };
                                    onChange(next);
                                    onCommit(next);
                                }}
                                className="mt-1"
                            />
                            <SafeHtml
                                className="prose prose-sm max-w-none"
                                html={option.option_text}
                            />
                        </label>
                    ))}
                </fieldset>
            )}

            {item.item_type === 'multiple_response' && (
                <fieldset className="min-w-0 space-y-2" aria-labelledby={promptId}>
                    {item.options.map((option) => {
                        const checked = selectedMany.includes(String(option.option_uuid));
                        return (
                            <label
                                key={option.option_uuid}
                                className={`flex cursor-pointer items-start gap-3 rounded-xl border p-3 transition ${checked ? 'border-blue-300 bg-blue-50' : 'border-gray-200 hover:bg-gray-50'} ${!editable ? 'cursor-default' : ''}`}
                            >
                                <input
                                    type="checkbox"
                                    name={promptId}
                                    disabled={!editable || busy}
                                    checked={checked}
                                    onChange={() => {
                                        const nextValues = checked
                                            ? selectedMany.filter(
                                                  (uuid) => uuid !== option.option_uuid,
                                              )
                                            : [...selectedMany, String(option.option_uuid)];
                                        const next = { selected_option_uuids: nextValues };
                                        onChange(next);
                                        onCommit(next);
                                    }}
                                    className="mt-1"
                                />
                                <SafeHtml
                                    className="prose prose-sm max-w-none"
                                    html={option.option_text}
                                />
                            </label>
                        );
                    })}
                </fieldset>
            )}

            {editable && restoredAt !== undefined && onDiscardRestored && isTextAnswer(item) && (
                <DraftNotice keptAt={restoredAt} onDiscard={onDiscardRestored} className="mb-2" />
            )}
            {['short_answer', 'long_answer'].includes(item.item_type) && (
                <textarea
                    aria-labelledby={promptId}
                    value={text}
                    disabled={!editable || busy}
                    rows={item.item_type === 'long_answer' ? 10 : 4}
                    onChange={(event) => onChange({ text: event.target.value })}
                    onBlur={(event) => onCommit({ text: event.target.value })}
                    className="w-full rounded-xl border border-gray-300 bg-white p-3 text-sm leading-6 text-gray-900 outline-none transition focus:border-primary focus:ring-2 focus:ring-blue-100 disabled:bg-gray-50"
                    placeholder={__('Write your response…', 'iarf-network')}
                />
            )}

            {item.item_type === 'file_submission' && (
                <div className="space-y-3">
                    {artifacts.map((artifact) => (
                        <div
                            key={artifact.id}
                            className="flex items-center gap-3 rounded-xl border border-gray-200 bg-gray-50 p-3"
                        >
                            <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-white text-primary shadow-sm">
                                <Icon name="file-lines" />
                            </span>
                            <div className="min-w-0 flex-1">
                                <div className="truncate text-sm font-semibold text-gray-900">
                                    {artifact.filename}
                                </div>
                                <div className="text-xs text-gray-500">
                                    {formatFileSize(artifact.bytes)} ·{' '}
                                    {artifact.scan_status === 'accepted'
                                        ? __('Validated upload', 'iarf-network')
                                        : scanStatusLabel(artifact.scan_status)}
                                </div>
                            </div>
                            {artifact.download_url && (
                                <a
                                    className="rounded-lg p-2 text-gray-500 hover:bg-white hover:text-primary"
                                    href={artifact.download_url}
                                    aria-label={sprintf(
                                        /* translators: %s: the name of the uploaded file. */
                                        __('Download %s', 'iarf-network'),
                                        artifact.filename,
                                    )}
                                >
                                    <Icon name="download" />
                                </a>
                            )}
                            {editable && (
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => onRemoveArtifact?.(artifact.id)}
                                    className="rounded-lg p-2 text-gray-500 hover:bg-red-50 hover:text-red-600"
                                    aria-label={sprintf(
                                        /* translators: %s: the name of the uploaded file. */
                                        __('Remove %s', 'iarf-network'),
                                        artifact.filename,
                                    )}
                                >
                                    <Icon name="trash" />
                                </button>
                            )}
                        </div>
                    ))}
                    {editable && artifacts.length < maxFiles && (
                        <>
                            <button
                                type="button"
                                disabled={busy || uploadsOff}
                                onClick={() => fileInputRef.current?.click()}
                                className="flex w-full cursor-pointer items-center justify-center gap-2 rounded-xl border-2 border-dashed border-gray-300 bg-gray-50 px-4 py-6 text-sm font-bold text-gray-600 transition enabled:hover:border-primary enabled:hover:bg-blue-50 enabled:hover:text-primary disabled:cursor-default"
                            >
                                <Icon name="cloud-arrow-up" />{' '}
                                {busy
                                    ? __('Uploading…', 'iarf-network')
                                    : __('Add file', 'iarf-network')}
                            </button>
                            <input
                                ref={fileInputRef}
                                type="file"
                                className="hidden"
                                accept={accepted}
                                disabled={busy || uploadsOff}
                                onChange={(event) => {
                                    const file = event.currentTarget.files?.[0];
                                    if (file) onUpload?.(file);
                                    event.currentTarget.value = '';
                                }}
                            />
                        </>
                    )}
                    <p className="text-xs text-gray-500">
                        {sprintf(
                            /* translators: 1: maximum number of files, 2: maximum size of each file in MB, 3: the accepted file types in brackets, or empty. */
                            _n(
                                'Up to %1$d file, %2$d MB each%3$s. Files are private to you and authorized course graders.',
                                'Up to %1$d files, %2$d MB each%3$s. Files are private to you and authorized course graders.',
                                maxFiles,
                                'iarf-network',
                            ),
                            maxFiles,
                            item.settings?.max_file_size_mb || 20,
                            accepted ? ` (${accepted})` : '',
                        )}
                    </p>
                </div>
            )}

            {(response?.feedback || response?.points != null) && (
                <div className="mt-5 rounded-xl border border-emerald-200 bg-emerald-50 p-4">
                    <div className="mb-1 flex items-center justify-between text-xs font-bold uppercase tracking-wide text-emerald-800">
                        <span>{__('Feedback', 'iarf-network')}</span>
                        {response.points != null && (
                            <span>
                                {sprintf(
                                    /* translators: 1: points earned, 2: points available. */
                                    _n(
                                        '%1$s/%2$s point',
                                        '%1$s/%2$s points',
                                        Number(item.points),
                                        'iarf-network',
                                    ),
                                    response.points,
                                    item.points,
                                )}
                            </span>
                        )}
                    </div>
                    {response.feedback ? (
                        <SafeHtml
                            as="div"
                            className="prose prose-sm max-w-none text-emerald-950"
                            html={response.feedback}
                        />
                    ) : (
                        <p className="text-sm text-emerald-900">
                            {__('This response has been graded.', 'iarf-network')}
                        </p>
                    )}
                </div>
            )}
        </section>
    );
}
