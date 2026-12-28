import React, { useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import Button from '@/shared/components/ui/Button';
import { getApiErrorMessage } from '@/shared/utils/errors';
import {
    getResourceNavigation,
    resolveResourceReadingStart,
    type ResourceNavigationEntry,
    type ResourceReadingStart,
} from '../../../utils/courseResourcesApi';
import ResourceStartPicker from './ResourceStartPicker';
import './resourceAuthoring.css';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface Props {
    courseId: number;
    versionId: number;
    value?: ResourceReadingStart;
    onChange: (start: ResourceReadingStart | null) => void;
    disabled?: boolean;
}

const flatten = (
    entries: ResourceNavigationEntry[],
    depth = 0,
): Array<ResourceNavigationEntry & { depth: number }> =>
    entries.flatMap((entry) => [
        ...(entry.target ? [{ ...entry, depth }] : []),
        ...flatten(entry.children || [], depth + 1),
    ]);

export default function ResourceContentsPicker({
    courseId,
    versionId,
    value,
    onChange,
    disabled,
}: Props) {
    const queryClient = useQueryClient();
    const queryKey = ['resource-navigation', courseId, versionId];
    const {
        data: navigation,
        isFetching,
        error: queryError,
    } = useQuery({
        queryKey,
        queryFn: () => getResourceNavigation(courseId, versionId),
        enabled: versionId > 0,
        staleTime: 0,
        retry: false,
        refetchOnWindowFocus: false,
    });
    const [preparing, setPreparing] = useState(false);
    const [error, setError] = useState('');
    const busy = preparing || isFetching;
    const failure =
        error ||
        (queryError
            ? getApiErrorMessage(queryError, __('Contents could not be loaded.', 'iarf-network'))
            : '');
    const prepare = async () => {
        setPreparing(true);
        setError('');
        try {
            queryClient.setQueryData(
                queryKey,
                await getResourceNavigation(courseId, versionId, true),
            );
        } catch (problem) {
            setError(
                getApiErrorMessage(problem, __('Contents could not be prepared.', 'iarf-network')),
            );
        } finally {
            setPreparing(false);
        }
    };
    const entries = flatten(navigation?.entries || []);
    const selected = value?.version_id === versionId ? value : undefined;
    const { data: preview, isError: previewStale } = useQuery({
        queryKey: ['resource-start-preview', courseId, versionId, selected],
        queryFn: () => resolveResourceReadingStart(courseId, selected!),
        enabled: Boolean(selected),
        staleTime: 0,
        retry: false,
        refetchOnWindowFocus: false,
    });
    const previewPath = selected ? preview?.reader_path : navigation?.reader_path;

    return (
        <div className="lms-resource-contents" aria-busy={busy}>
            <div className="lms-resource-reading-row">
                <ResourceStartPicker
                    options={entries.map((entry) => ({
                        id: entry.id,
                        label: entry.label,
                        depth: entry.depth,
                        detail:
                            entry.target?.type === 'pdf'
                                ? sprintf(
                                      __('Page %s', 'iarf-network'),
                                      entry.target.page_label || entry.target.page,
                                  )
                                : undefined,
                    }))}
                    value={selected?.toc_entry_id}
                    selectedLabel={selected?.label}
                    disabled={disabled || busy || (!entries.length && !selected)}
                    onChange={(id) => {
                        if (id === null) {
                            onChange(null);
                            return;
                        }
                        const entry = entries.find((item) => item.id === id);
                        if (!entry || !navigation) return;
                        onChange({
                            version_id: versionId,
                            toc_entry_id: entry.id,
                            toc_revision: navigation.toc_revision,
                            source_fingerprint: navigation.source_fingerprint,
                            label: entry.label,
                            target: entry.target || undefined,
                        });
                    }}
                />
                {previewPath && (
                    <a
                        href={previewPath}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="lms-resource-preview"
                    >
                        {__('Preview reading position ↗', 'iarf-network')}
                    </a>
                )}
            </div>
            {busy && (
                <p role="status" className="lms-resource-hint">
                    {__('Loading contents…', 'iarf-network')}
                </p>
            )}
            {navigation?.availability === 'needs_preparation' && (
                <div>
                    <Button disabled={disabled || busy} onClick={() => void prepare()}>
                        {__('Load document contents', 'iarf-network')}
                    </Button>
                </div>
            )}
            {navigation && ['empty', 'unavailable'].includes(navigation.availability) && (
                <p className="lms-resource-hint">
                    {__(
                        'Chapter selection is unavailable for this file. Readers will start at the beginning.',
                        'iarf-network',
                    )}
                </p>
            )}
            {previewStale && (
                <p role="alert" className="lms-resource-notice">
                    {__(
                        'This reading position needs to be selected again before it can be previewed or saved.',
                        'iarf-network',
                    )}
                </p>
            )}
            {failure && (
                <p role="alert" className="lms-resource-error">
                    {failure}
                </p>
            )}
            {entries.length > 0 && (
                <p className="lms-resource-hint">
                    {__(
                        'Readers can continue through the rest of the document. Set a start separately for each format or translation.',
                        'iarf-network',
                    )}
                </p>
            )}
        </div>
    );
}
