import React, { lazy, Suspense, useLayoutEffect, useRef, useState } from 'react';
import Button from '@/shared/components/ui/Button';
import TextField from '@/shared/components/ui/TextField';
import { useResourceUploadOperation } from '../useResourceUploadOperation';
import { getApiErrorMessage } from '@/shared/utils/errors';
import {
    createCourseResource,
    resourceRequestKey,
    type CourseResource,
} from '../../../utils/courseResourcesApi';
import { resourceCreatePayload } from '../courseAuthoringPayloads';
import ResourceInstructionsEditor from './ResourceInstructionsEditor';
import { syllabusPairFrom, type SyllabusRevisionPair } from '../plan/syllabusToken';
import type { LibraryResourceSelection } from './ResourceLibrarySource';
import { useLmsConnections } from '@/features/lms/useLmsConnections';
import './resourceAuthoring.css';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';

const ResourceLibrarySource = lazy(() => import('./ResourceLibrarySource'));

interface Props {
    courseId: number;
    syllabusId: number | null;
    revision: number;
    accessMode: string;
    sourceLanguage: string;
    disabled?: boolean;
    onSaved: (resource: CourseResource) => void;
    onRemoved?: (id: number) => void;
    onRevision: (revision: number, syllabusRevision?: SyllabusRevisionPair) => void;
    onBusyChange?: (busy: boolean) => void;
}

type Operation = 'saving' | 'uploading' | 'checking' | 'canceling';
// Phases the server resumes with the file, as its answer to a retry says.
const RESUMABLE_PHASES = ['uploading', 'finalizing', 'reconciliation_required'];

const operationLabels = (): Record<Operation, string> => ({
    saving: __('Adding to draft…', 'iarf-network'),
    uploading: __('Uploading…', 'iarf-network'),
    checking: __('Checking upload…', 'iarf-network'),
    canceling: __('Canceling upload…', 'iarf-network'),
});
export default function ResourceComposer({
    courseId,
    syllabusId,
    revision,
    accessMode,
    sourceLanguage,
    disabled,
    onSaved,
    onRemoved,
    onRevision,
    onBusyChange,
}: Props) {
    const [open, setOpen] = useState(false);
    const [sourceChoice, setSourceChoice] = useState<'upload' | 'library' | 'link'>('upload');
    const connections = useLmsConnections();
    // Uploads and Library works need the Library; without it the composer offers links only.
    const source = connections.library ? sourceChoice : 'link';
    const [title, setTitle] = useState('');
    const [instructions, setInstructions] = useState('');
    const [url, setUrl] = useState('');
    const [file, setFile] = useState<File | null>(null);
    const fileInputRef = useRef<HTMLInputElement>(null);
    const [library, setLibrary] = useState<LibraryResourceSelection>({
        work: null,
        versionId: 0,
        readingStart: null,
    });
    const { work: selected, versionId, readingStart: start } = library;
    const [operation, setOperation] = useState<Operation | null>(null);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const privateCopy = source === 'library' && selected?.content_access === 'private';
    const mutationKeyRef = useRef(resourceRequestKey());
    const latestRevisionRef = useRef(revision);
    useLayoutEffect(() => {
        latestRevisionRef.current = Math.max(latestRevisionRef.current, revision);
    }, [revision]);
    const {
        upload,
        percent,
        hasRetainedUpload,
        saveUpload,
        inspectUpload,
        cancelUpload,
        resetUpload,
        retainFailure,
    } = useResourceUploadOperation({
        courseId,
        syllabusId,
        revision,
        sourceLanguage,
        onSaved,
        onRemoved,
        onRevision,
    });
    const busy = operation !== null;
    const locked = Boolean(disabled) || busy;
    const fieldsLocked = locked || Boolean(upload);
    const resumable = Boolean(upload?.can_retry) && RESUMABLE_PHASES.includes(upload?.phase ?? '');
    const run = async (kind: Operation, work: () => Promise<void>) => {
        setOperation(kind);
        onBusyChange?.(true);
        setError('');
        setMessage('');
        try {
            await work();
        } catch (problem) {
            retainFailure(problem);
            setError(
                getApiErrorMessage(
                    problem,
                    source === 'upload'
                        ? __(
                              'The upload could not be completed. Resume the interrupted upload to check its status before retrying.',
                              'iarf-network',
                          )
                        : __('The resource could not be saved. Try again.', 'iarf-network'),
                ),
            );
        } finally {
            setOperation(null);
            onBusyChange?.(false);
        }
    };
    const inspect = () =>
        run('checking', async () => {
            const result = await inspectUpload();
            setMessage(
                result.phase === 'completed'
                    ? __('File ready in the draft. Publish the course when ready.', 'iarf-network')
                    : __(
                          'Upload checked. Select the same file to resume, or cancel this draft resource.',
                          'iarf-network',
                      ),
            );
        });
    const save = () =>
        run(source === 'upload' ? 'uploading' : 'saving', async () => {
            if (syllabusId === null || !courseId)
                throw new Error(
                    __('Save this course item before adding a resource.', 'iarf-network'),
                );
            if (source === 'upload') {
                if (!file) throw new Error(__('Choose a PDF or EPUB file.', 'iarf-network'));
                await saveUpload(file, title, instructions);
                setMessage(
                    __('File ready in the draft. Publish the course when ready.', 'iarf-network'),
                );
                return;
            }
            if (source === 'library' && !selected)
                throw new Error(__('Choose a Library work.', 'iarf-network'));
            if (source === 'library' && versionId < 1)
                throw new Error(__('Choose a Library file.', 'iarf-network'));
            const resourceTitle = title.trim() || (source === 'library' ? selected?.title : '');
            if (!resourceTitle) throw new Error(__('Enter a resource title.', 'iarf-network'));
            const result = await createCourseResource(
                courseId,
                resourceCreatePayload({
                    title: resourceTitle,
                    description: instructions,
                    syllabusId,
                    expectedRevision: latestRevisionRef.current,
                    idempotencyKey: mutationKeyRef.current,
                    source,
                    libraryItemId: selected?.library_item_id ?? 0,
                    versionId,
                    privateCopy,
                    url,
                    readingStart: start,
                }),
            );
            if (result.resource) onSaved(result.resource);
            latestRevisionRef.current = result.content_revision;
            onRevision(result.content_revision, syllabusPairFrom(result));
            mutationKeyRef.current = resourceRequestKey();
            setMessage(
                privateCopy
                    ? __(
                          'Course copy saved to the draft. Publish the course when ready.',
                          'iarf-network',
                      )
                    : __(
                          'Resource saved to the draft. Publish the course when ready.',
                          'iarf-network',
                      ),
            );
            setTitle('');
            setInstructions('');
            setLibrary({ work: null, versionId: 0, readingStart: null });
            setUrl('');
        });
    const audience =
        accessMode === 'public'
            ? __('Public', 'iarf-network')
            : accessMode === 'members'
              ? __('Approved Network members', 'iarf-network')
              : __('Enrolled participants and course staff', 'iarf-network');
    const canAdd =
        !locked &&
        upload?.phase !== 'completed' &&
        upload?.phase !== 'canceled' &&
        (source === 'upload'
            ? Boolean(file)
            : source === 'library'
              ? Boolean(selected && versionId)
              : Boolean(title.trim() && url.trim()));

    return (
        <div className="lms-resource-composer">
            {open ? (
                <div className="lms-resource-composer__header">
                    <h4>{__('Add a resource', 'iarf-network')}</h4>
                    <Button
                        variant="ghost"
                        size="sm"
                        disabled={locked}
                        onClick={() => setOpen(false)}
                        aria-label={__('Close resource form', 'iarf-network')}
                    >
                        {__('Close', 'iarf-network')}
                    </Button>
                </div>
            ) : (
                <Button
                    variant="soft"
                    disabled={disabled || !courseId || syllabusId === null}
                    onClick={() => setOpen(true)}
                    aria-expanded={false}
                >
                    {__('+ Add resource', 'iarf-network')}
                </Button>
            )}
            {syllabusId === null && (
                <p className="lms-resource-hint">
                    {__(
                        'Save this course item to give its resources a permanent location.',
                        'iarf-network',
                    )}
                </p>
            )}
            {open && (
                <div className="lms-resource-stack">
                    <div
                        role="group"
                        aria-label={__('Resource source', 'iarf-network')}
                        className="lms-resource-source"
                    >
                        {(connections.library
                            ? (['upload', 'library', 'link'] as const)
                            : (['link'] as const)
                        ).map((kind) => (
                            <Button
                                key={kind}
                                aria-pressed={source === kind}
                                variant={source === kind ? 'selected' : 'default'}
                                disabled={fieldsLocked}
                                onClick={() => {
                                    setSourceChoice(kind);
                                    setLibrary((value) => ({ ...value, readingStart: null }));
                                    setError('');
                                    setMessage('');
                                    mutationKeyRef.current = resourceRequestKey();
                                }}
                            >
                                {kind === 'upload'
                                    ? __('Upload file', 'iarf-network')
                                    : kind === 'library'
                                      ? __('Library work', 'iarf-network')
                                      : __('External link', 'iarf-network')}
                            </Button>
                        ))}
                    </div>
                    {source === 'upload' && (
                        <>
                            <p className="lms-resource-hint">
                                {interpolate(
                                    /* translators: <audience/> is the audience, shown in bold. */
                                    __(
                                        'Audience: <audience/>. Uploads follow the saved course access setting.',
                                        'iarf-network',
                                    ),
                                    {
                                        audience: <strong>{audience}</strong>,
                                    },
                                )}
                            </p>
                            <label className="lms-resource-file">
                                <span className="lms-resource-field-label">
                                    {__('PDF or EPUB, up to 100 MB', 'iarf-network')}
                                </span>
                                <input
                                    ref={fileInputRef}
                                    type="file"
                                    accept=".pdf,.epub,application/pdf,application/epub+zip"
                                    disabled={locked}
                                    onChange={(event) => setFile(event.target.files?.[0] || null)}
                                />
                            </label>
                        </>
                    )}
                    {source === 'link' && (
                        <>
                            <label className="lms-resource-field">
                                {__('Web address', 'iarf-network')}
                                <TextField
                                    type="url"
                                    value={url}
                                    disabled={locked}
                                    onChange={(event) => setUrl(event.target.value)}
                                    placeholder={__('https://', 'iarf-network')}
                                />
                            </label>
                            <label className="lms-resource-field">
                                {__('Title', 'iarf-network')}
                                <TextField
                                    value={title}
                                    disabled={locked}
                                    onChange={(event) => setTitle(event.target.value)}
                                />
                            </label>
                        </>
                    )}
                    {source === 'library' && (
                        <Suspense
                            fallback={
                                <p role="status" className="lms-resource-hint">
                                    {__('Loading Library…', 'iarf-network')}
                                </p>
                            }
                        >
                            <ResourceLibrarySource
                                courseId={courseId}
                                value={library}
                                audience={audience}
                                publicCourse={accessMode === 'public'}
                                disabled={locked}
                                onChange={(selection) => {
                                    if (
                                        selection.work?.library_item_id !==
                                        selected?.library_item_id
                                    )
                                        setTitle('');
                                    setLibrary(selection);
                                }}
                            />
                        </Suspense>
                    )}
                    {(source !== 'library' || selected) &&
                        (source === 'link' ? (
                            <ResourceInstructionsEditor
                                value={instructions}
                                onChange={setInstructions}
                                disabled={fieldsLocked}
                            />
                        ) : (
                            <details className="lms-resource-details">
                                <summary>
                                    {__('Custom title and instructions', 'iarf-network')}{' '}
                                    <span className="lms-resource-hint">
                                        {__('(optional)', 'iarf-network')}
                                    </span>
                                </summary>
                                <div className="lms-resource-details__body">
                                    <label className="lms-resource-field">
                                        {__('Custom title', 'iarf-network')}
                                        <TextField
                                            value={title}
                                            disabled={fieldsLocked}
                                            onChange={(event) => setTitle(event.target.value)}
                                            placeholder={
                                                selected?.title ||
                                                file?.name.replace(/\.(pdf|epub)$/i, '') ||
                                                __('Defaults to the file name', 'iarf-network')
                                            }
                                        />
                                    </label>
                                    <ResourceInstructionsEditor
                                        value={instructions}
                                        onChange={setInstructions}
                                        disabled={fieldsLocked}
                                    />
                                </div>
                            </details>
                        ))}
                    {source === 'upload' && percent > 0 && (
                        <div>
                            <progress
                                max={100}
                                value={percent}
                                aria-label={__('File upload progress', 'iarf-network')}
                                className="w-full"
                            />
                            <p className="lms-resource-hint">
                                {sprintf(__('%s%% transferred', 'iarf-network'), percent)}
                            </p>
                        </div>
                    )}
                    {message && (
                        <p role="status" className="text-sm text-green-800">
                            {message}
                        </p>
                    )}
                    {error && (
                        <p role="alert" className="lms-resource-error">
                            {error}
                        </p>
                    )}
                    {upload && (
                        <p className="lms-resource-hint">
                            {sprintf(
                                __('Upload: %s.', 'iarf-network'),
                                upload.phase.replaceAll('_', ' '),
                            )}
                            {upload.reconciliation_reason
                                ? ' ' +
                                  __(
                                      'Resume the interrupted upload to check its status.',
                                      'iarf-network',
                                  )
                                : ''}
                        </p>
                    )}
                    <div className="lms-resource-actions">
                        {(!upload || resumable) && (
                            <Button
                                variant="primary"
                                disabled={!canAdd}
                                onClick={() => void save()}
                            >
                                {operation
                                    ? operationLabels()[operation]
                                    : upload
                                      ? __('Resume upload', 'iarf-network')
                                      : privateCopy
                                        ? __('Add course copy to draft', 'iarf-network')
                                        : __('Add to draft', 'iarf-network')}
                            </Button>
                        )}
                        {source === 'upload' && hasRetainedUpload && (
                            <Button disabled={locked} onClick={() => void inspect()}>
                                {upload
                                    ? __('Check upload status', 'iarf-network')
                                    : __('Resume interrupted upload', 'iarf-network')}
                            </Button>
                        )}
                        {upload?.can_cancel === true && (
                            <Button
                                variant="ghost"
                                disabled={locked}
                                onClick={() =>
                                    void run('canceling', async () => {
                                        await cancelUpload();
                                        setMessage(
                                            __(
                                                'Draft resource removed. Stored files have been retained.',
                                                'iarf-network',
                                            ),
                                        );
                                    })
                                }
                            >
                                {__('Cancel upload', 'iarf-network')}
                            </Button>
                        )}
                        {upload && ['completed', 'canceled'].includes(upload.phase) && (
                            <Button
                                variant="primary"
                                disabled={locked}
                                onClick={() => {
                                    resetUpload();
                                    setTitle('');
                                    setInstructions('');
                                    setFile(null);
                                    setMessage('');
                                    setError('');
                                    if (fileInputRef.current) fileInputRef.current.value = '';
                                }}
                            >
                                {__('Add another resource', 'iarf-network')}
                            </Button>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
