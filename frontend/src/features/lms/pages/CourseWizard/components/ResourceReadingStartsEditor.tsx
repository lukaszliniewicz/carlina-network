import React, { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import type { CourseMediaTrack } from '@/types';
import { getLibraryDocumentResource } from '../../../utils/resourceDocumentResourceApi';
import type { ResourceDocumentOption } from '../../../utils/resourceDocumentTranslations';
import type { ResourceReadingStart } from '../../../utils/courseResourcesApi';
import { readyEditorSource } from '../courseEditorMedia';
import ResourceContentsPicker from './ResourceContentsPicker';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface Props {
    courseId: number;
    resourceId: number;
    primaryItemId: number;
    options: ResourceDocumentOption[];
    mediaTracks: CourseMediaTrack[];
    value: ResourceReadingStart[];
    onChange: (value: ResourceReadingStart[]) => void;
    disabled?: boolean;
}

export default function ResourceReadingStartsEditor({
    courseId,
    resourceId,
    primaryItemId,
    options,
    mediaTracks,
    value,
    onChange,
    disabled,
}: Props) {
    const [open, setOpen] = useState(false);
    const [versionId, setVersionId] = useState(0);
    const requests = JSON.stringify([
        ...(primaryItemId ? [{ item_id: primaryItemId, version_ids: [] }] : []),
        ...options.map((option) => ({
            item_id: option.library_item_id,
            version_ids: option.version_ids,
        })),
    ]);
    const working = mediaTracks
        .filter(
            (track) =>
                track.entity_type === 'attachment' &&
                Number(track.entity_id) === resourceId &&
                track.role === 'main',
        )
        .map((track) => ({
            id: Number(readyEditorSource(track)?.library_version_id || 0),
            label: track.language_code
                ? sprintf(__('%s · uploaded document', 'iarf-network'), track.language_code)
                : __('Original · uploaded document', 'iarf-network'),
        }))
        .filter((version) => version.id > 0);
    const workingKey = JSON.stringify(working);

    const { data: versions = [], isError } = useQuery({
        queryKey: ['resource-reading-formats', courseId, resourceId, requests, workingKey],
        enabled: open,
        staleTime: 0,
        retry: false,
        queryFn: async () => {
            const input = JSON.parse(requests) as Array<{ item_id: number; version_ids: number[] }>;
            const items = await Promise.all(
                input.map((request) =>
                    getLibraryDocumentResource(request.item_id, request.version_ids),
                ),
            );
            const all = new Map<number, { id: number; label: string }>();
            items.forEach((item) =>
                item.versions.forEach((version) =>
                    all.set(version.id, {
                        id: version.id,
                        label: `${item.title} · ${version.file_type || 'Document'} · ${version.language_codes.join(', ')}`,
                    }),
                ),
            );
            (JSON.parse(workingKey) as Array<{ id: number; label: string }>).forEach((version) =>
                all.set(version.id, version),
            );
            return [...all.values()];
        },
    });
    const selectedVersionId = versions.some((version) => version.id === versionId)
        ? versionId
        : versions[0]?.id || 0;
    const error = isError
        ? __(
              'Available formats could not be checked. Retry after saving or reloading the material.',
              'iarf-network',
          )
        : '';

    return (
        <div className="mt-3 border-t border-gray-200 pt-3">
            <button
                type="button"
                aria-expanded={open}
                onClick={() => setOpen(!open)}
                className="text-xs font-semibold text-primary"
            >
                {open
                    ? __('Hide reading position', 'iarf-network')
                    : value.length
                      ? __('Edit assigned reading position', 'iarf-network')
                      : __('Choose a starting chapter', 'iarf-network')}
            </button>
            {open && (
                <div className="mt-2 space-y-2">
                    <label className="block text-xs text-gray-600">
                        {__('Document and format', 'iarf-network')}
                        <select
                            value={selectedVersionId}
                            onChange={(event) => setVersionId(Number(event.target.value))}
                            disabled={disabled || !versions.length}
                            className="mt-1 w-full rounded border border-gray-300 bg-white p-2 text-sm"
                        >
                            <option value={0}>{__('Choose a document', 'iarf-network')}</option>
                            {versions.map((version) => (
                                <option key={version.id} value={version.id}>
                                    {version.label}
                                </option>
                            ))}
                        </select>
                    </label>
                    {selectedVersionId > 0 && (
                        <ResourceContentsPicker
                            key={selectedVersionId}
                            courseId={courseId}
                            versionId={selectedVersionId}
                            value={value.find((start) => start.version_id === selectedVersionId)}
                            disabled={disabled}
                            onChange={(start) =>
                                onChange([
                                    ...value.filter(
                                        (entry) => entry.version_id !== selectedVersionId,
                                    ),
                                    ...(start ? [start] : []),
                                ])
                            }
                        />
                    )}
                    {!versions.length && !error && (
                        <p className="text-xs text-gray-500">
                            {__(
                                'Save the material and finish its upload before choosing a chapter.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                    {error && (
                        <p role="alert" className="text-xs text-red-700">
                            {error}
                        </p>
                    )}
                    <p className="text-xs text-gray-500">
                        {__(
                            'Save the syllabus to apply these reading positions to the draft.',
                            'iarf-network',
                        )}
                    </p>
                </div>
            )}
        </div>
    );
}
