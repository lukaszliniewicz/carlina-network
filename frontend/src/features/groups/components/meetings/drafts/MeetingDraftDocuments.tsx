import { useState, type Dispatch, type SetStateAction } from 'react';
import type { GroupSettings } from '@/api/groups';
import type { MeetingArtifactKind } from '@/api/meetings';
import type { MeetingDraftDocument, MeetingDraftDocumentResult } from '@/api/meetingDrafts';
import { useLmsConnections } from '@/features/lms/useLmsConnections';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { MeetingDraftDocuments as DocumentIntents } from '../MeetingDraftDocuments';
import type { MeetingArtifactDraft } from '../meetingModels';
import {
    artifactEditorValues,
    artifactPayload,
    type MeetingEditorValues,
} from './meetingDraftValues';
interface Props {
    groupId: number;
    values: MeetingEditorValues;
    folders: NonNullable<GroupSettings['gdrive_folders']>;
    defaultFolder?: GroupSettings['meeting_gdrive_parent'];
    onChange: (patch: Partial<MeetingEditorValues>) => void;
    onCreateDocument: (
        title: string,
        kind: MeetingArtifactKind,
    ) => Promise<MeetingDraftDocumentResult | undefined>;
    createdDocument: MeetingDraftDocument | null;
}
export function MeetingDraftDocuments({
    groupId,
    values,
    folders,
    defaultFolder,
    onChange,
    onCreateDocument,
    createdDocument,
}: Props) {
    const [nameDraft, setNameDraft] = useState({ value: '', createdId: createdDocument?.id });
    const title =
        createdDocument && nameDraft.createdId !== createdDocument.id ? '' : nameDraft.value;
    const setTitle = (value: string) => setNameDraft({ value, createdId: createdDocument?.id });
    const [kind, setKind] = useState<MeetingArtifactKind>('agenda');
    const driveConnected = useLmsConnections().google_drive;
    const destination = values.gdrive_parent_id || defaultFolder?.id || folders[0]?.id || '';
    const folderOptions = [...folders];
    if (defaultFolder?.id && !folderOptions.some((folder) => folder.id === defaultFolder.id))
        folderOptions.unshift(defaultFolder);
    if (destination && !folderOptions.some((folder) => folder.id === destination))
        folderOptions.unshift({
            id: destination,
            name: __('Current group folder', 'iarf-network'),
        });
    const artifacts = artifactEditorValues(values.artifacts || []);
    const setArtifacts: Dispatch<SetStateAction<MeetingArtifactDraft[]>> = (next) =>
        onChange({
            artifacts: artifactPayload(typeof next === 'function' ? next(artifacts) : next),
        });
    return (
        <div className="space-y-3">
            {/* Without the site's Google Drive connection no document can be made here. */}
            {(driveConnected || createdDocument) && (
                <section
                    className="rounded-xl border border-meeting-line bg-meeting-surface p-4 space-y-3"
                    aria-label={__('Create meeting material', 'iarf-network')}
                >
                    <h4 className="font-bold text-meeting-heading">
                        {__('Create a Google Doc', 'iarf-network')}
                    </h4>
                    <p className="text-sm text-meeting-muted">
                        {__(
                            'Create and attach a document now, then open it in Google Docs to write the agenda or meeting material. This saves the meeting draft.',
                            'iarf-network',
                        )}
                    </p>
                    <div className="grid gap-3 sm:grid-cols-[1fr_auto]">
                        <label className="text-sm text-meeting-body">
                            {__('Document title', 'iarf-network')}
                            <input
                                value={title}
                                onChange={(e) => setTitle(e.target.value)}
                                maxLength={200}
                                className="mt-1 block w-full rounded-lg border border-meeting-outline bg-meeting-surface p-2"
                            />
                        </label>
                        <label className="text-sm text-meeting-body">
                            {__('Material type', 'iarf-network')}
                            <select
                                value={kind}
                                onChange={(e) => setKind(e.target.value as MeetingArtifactKind)}
                                className="mt-1 block w-full rounded-lg border border-meeting-outline bg-meeting-surface p-2"
                            >
                                <option value="agenda">{__('Agenda', 'iarf-network')}</option>
                                <option value="minutes">{__('Minutes', 'iarf-network')}</option>
                                <option value="substantive">
                                    {__('Meeting material', 'iarf-network')}
                                </option>
                                <option value="other">{__('Other', 'iarf-network')}</option>
                            </select>
                        </label>
                    </div>
                    {!!folders.length && (
                        <label className="block text-sm text-meeting-body">
                            {__('Google Drive folder', 'iarf-network')}
                            <select
                                aria-label={__('Google Drive folder', 'iarf-network')}
                                value={destination}
                                onChange={(e) => onChange({ gdrive_parent_id: e.target.value })}
                                className="mt-1 block w-full rounded-lg border border-meeting-outline bg-meeting-surface p-2"
                            >
                                {folderOptions.map((folder) => (
                                    <option key={folder.id} value={folder.id}>
                                        {folder.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                    <button
                        type="button"
                        disabled={!title.trim() || !folders.length}
                        onClick={async () => {
                            const result = await onCreateDocument(title.trim(), kind);
                            if (result) setTitle('');
                        }}
                        className="rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white disabled:opacity-50"
                    >
                        {__('Create Google Doc', 'iarf-network')}
                    </button>
                    <p className="text-xs text-meeting-muted">
                        {__(
                            'People with access to the chosen group folder can see the document before the meeting is published. Removing it from the draft keeps the original file in Drive.',
                            'iarf-network',
                        )}
                    </p>
                    {!folders.length && (
                        <p className="text-sm text-meeting-muted">
                            {__(
                                'A group Google Drive folder must be configured before creating a document.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                    {createdDocument && (
                        <p role="status" className="text-sm text-meeting-body">
                            {__('Document created:', 'iarf-network')}{' '}
                            <a
                                href={createdDocument.webViewLink}
                                target="_blank"
                                rel="noreferrer"
                                className="font-bold underline"
                            >
                                {sprintf(
                                    __('Open %s in Google Docs', 'iarf-network'),
                                    createdDocument.name,
                                )}
                            </a>
                        </p>
                    )}
                </section>
            )}
            <p className="text-xs text-meeting-muted">
                {__(
                    'Additional document creation requests and meeting storage are prepared when you publish. Linked documents keep their current Drive permissions.',
                    'iarf-network',
                )}
            </p>
            <DocumentIntents
                groupId={groupId}
                typeId={values.type_id}
                storageProvider={values.storage_provider || 'gdrive'}
                gdriveParentId={values.gdrive_parent_id || ''}
                createAgenda={!!values.create_agenda}
                folders={folders}
                artifacts={artifacts}
                setArtifacts={setArtifacts}
                onDirty={() => undefined}
                onStorageProviderChange={(storage_provider) => onChange({ storage_provider })}
                onParentFolderChange={(gdrive_parent_id) => onChange({ gdrive_parent_id })}
                onCreateAgendaChange={(create_agenda) => onChange({ create_agenda })}
            />
        </div>
    );
}
