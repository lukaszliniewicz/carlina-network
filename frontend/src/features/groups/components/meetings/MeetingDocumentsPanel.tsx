import { useState } from 'react';
import type { GroupMeeting } from '@/api';
import type { Group } from '@/types';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { ArtifactCreator, ArtifactRow } from './MeetingArtifacts';

export function MeetingDocumentsPanel({
    group,
    meeting,
    canManage,
    panelId,
    labelledBy,
}: {
    group: Group;
    meeting: GroupMeeting;
    canManage: boolean;
    panelId?: string;
    labelledBy?: string;
}) {
    const [managing, setManaging] = useState(false);
    const manageDocuments = canManage && managing;
    const driveFolderUrl =
        meeting.gdrive_folder_url ||
        (meeting.gdrive_folder_id
            ? `https://drive.google.com/drive/folders/${meeting.gdrive_folder_id}`
            : '');
    return (
        <div
            role="tabpanel"
            id={panelId}
            aria-labelledby={labelledBy}
            className="p-5 sm:p-7 max-w-4xl mx-auto space-y-5"
        >
            <section className="bg-meeting-surface border border-meeting-line rounded-xl p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div className="flex items-start gap-3">
                    <div className="w-10 h-10 rounded-lg bg-meeting-info-surface text-primary flex items-center justify-center shrink-0">
                        <Icon name="folder-open" />
                    </div>
                    <div>
                        <h4 className="font-bold text-meeting-heading">
                            {meeting.gdrive_folder_name ||
                                (meeting.storage_provider === 'gdrive'
                                    ? __('Meeting folder', 'iarf-network')
                                    : __('Private meeting storage', 'iarf-network'))}
                        </h4>
                        <p className="text-sm text-meeting-muted">
                            {meeting.storage_provider === 'gdrive'
                                ? __('Google Drive meeting folder', 'iarf-network')
                                : driveFolderUrl
                                  ? __(
                                        'Private local storage; previous Drive folder retained',
                                        'iarf-network',
                                    )
                                  : __('Private local storage', 'iarf-network')}
                        </p>
                    </div>
                </div>
                {driveFolderUrl && (
                    <a
                        href={driveFolderUrl}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex items-center gap-2 text-sm font-bold text-primary hover:underline"
                    >
                        {__('Open folder', 'iarf-network')}{' '}
                        <Icon name="arrow-up-right-from-square" className="text-xs" />
                    </a>
                )}
            </section>

            <section className="bg-meeting-surface border border-meeting-line rounded-xl overflow-hidden">
                <div className="px-4 sm:px-5 py-4 border-b border-meeting-line flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <div>
                        <h4 className="font-bold text-meeting-heading">
                            {__('Documents and materials', 'iarf-network')}
                        </h4>
                        <p className="text-sm text-meeting-muted">
                            {__(
                                'Open agendas, minutes, recordings, transcripts, and supporting files.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                    {canManage && (
                        <button
                            type="button"
                            onClick={() => setManaging((value) => !value)}
                            className={`px-3 py-2 rounded-lg text-sm font-bold border ${manageDocuments ? 'bg-gray-900 text-white border-gray-900' : 'bg-meeting-surface text-meeting-body border-meeting-outline hover:bg-meeting-inset'}`}
                        >
                            {manageDocuments
                                ? __('Done managing', 'iarf-network')
                                : __('Manage documents', 'iarf-network')}
                        </button>
                    )}
                </div>
                {manageDocuments && (
                    <div className="px-4 sm:px-5 py-3 bg-meeting-warning-surface border-b border-amber-100 text-sm text-amber-900">
                        {__(
                            'Management mode is on. You can rename, classify, share, add, or delete meeting documents.',
                            'iarf-network',
                        )}
                    </div>
                )}
                <div className="divide-y divide-meeting-line-soft">
                    {(meeting.artifacts || []).map((artifact) => (
                        <ArtifactRow
                            key={artifact.id}
                            group={group}
                            meeting={meeting}
                            artifact={artifact}
                            manageMode={manageDocuments}
                        />
                    ))}
                    {(meeting.artifacts || []).length === 0 && (
                        <div className="p-8 text-center text-sm text-meeting-muted">
                            {__('No documents or materials have been added yet.', 'iarf-network')}
                        </div>
                    )}
                </div>
                {manageDocuments && <ArtifactCreator group={group} meeting={meeting} />}
            </section>
        </div>
    );
}
