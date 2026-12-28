import { useEffect, useId, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import Button from '@/shared/components/ui/Button';
import TextField from '@/shared/components/ui/TextField';
import { getApiErrorMessage } from '@/shared/utils/errors';
import {
    searchCourseResourceLibrary,
    type CourseResourceLibraryCandidate,
} from '../../../utils/courseResourcesApi';
import {
    RESOURCE_LIBRARY_ACCESS_LABELS,
    type ResourceLibraryScope,
} from '../../../utils/courseResources';
import { humanLanguageName } from '../../../utils/resourceDocumentTranslations';
import './resourceAuthoring.css';
import { __ } from '@/shared/i18n/wordpress';

interface Props {
    courseId: number;
    value: CourseResourceLibraryCandidate | null;
    onChange: (work: CourseResourceLibraryCandidate | null) => void;
    disabled?: boolean;
}

/** Search is local to the picker; it never marks the course draft as busy or dirty. */
export default function LibraryWorkPicker({ courseId, value, onChange, disabled }: Props) {
    const searchId = useId();
    const [search, setSearch] = useState('');
    const [submitted, setSubmitted] = useState('');
    const [scope, setScope] = useState<ResourceLibraryScope>('catalogue');
    const changeRef = useRef<HTMLButtonElement>(null);
    const previousSelectionRef = useRef(value?.library_item_id);
    const {
        data: results,
        error,
        isFetching,
        refetch,
    } = useQuery({
        queryKey: ['course-resource-library', courseId, scope, submitted],
        staleTime: 0,
        queryFn: () => searchCourseResourceLibrary(courseId, submitted, scope),
        enabled: scope === 'private' || submitted.length >= 2,
        retry: false,
        refetchOnWindowFocus: false,
    });
    useEffect(() => {
        if (previousSelectionRef.current !== value?.library_item_id) {
            if (value) changeRef.current?.focus();
            else document.getElementById(searchId)?.focus();
        }
        previousSelectionRef.current = value?.library_item_id;
    }, [value, searchId]);
    const submitSearch = () => {
        const term = search.trim();
        if (disabled || isFetching || (scope === 'catalogue' && term.length < 2)) return;
        if (submitted === term) void refetch();
        else setSubmitted(term);
    };

    if (value) {
        return (
            <div className="lms-resource-selection">
                <div className="lms-resource-selection__copy">
                    <span className="lms-resource-selection__label" role="status">
                        {__('✓ Selected work', 'iarf-network')}
                    </span>
                    <strong>{value.title}</strong>
                    <span className="lms-resource-hint">
                        {[
                            humanLanguageName(value.language_code),
                            RESOURCE_LIBRARY_ACCESS_LABELS[value.content_access],
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </span>
                </div>
                <button
                    ref={changeRef}
                    type="button"
                    disabled={disabled}
                    onClick={() => onChange(null)}
                    className="iarf-ui-button iarf-ui-button--ghost iarf-ui-button--sm"
                >
                    {__('Change work', 'iarf-network')}
                </button>
            </div>
        );
    }

    return (
        <div className="lms-resource-library">
            <div
                role="group"
                aria-label={__('Library source', 'iarf-network')}
                className="lms-resource-source"
            >
                {(['catalogue', 'private'] as const).map((kind) => (
                    <Button
                        key={kind}
                        aria-pressed={scope === kind}
                        variant={scope === kind ? 'selected' : 'default'}
                        disabled={disabled}
                        onClick={() => {
                            setScope(kind);
                            setSearch('');
                            setSubmitted('');
                        }}
                    >
                        {kind === 'catalogue'
                            ? __('Library catalogue', 'iarf-network')
                            : __('My private works', 'iarf-network')}
                    </Button>
                ))}
            </div>
            <div className="lms-resource-search-row">
                <label className="lms-resource-field" htmlFor={searchId}>
                    {__('Find a Library work', 'iarf-network')}
                    <TextField
                        id={searchId}
                        type="search"
                        value={search}
                        disabled={disabled}
                        onChange={(event) => setSearch(event.target.value)}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter' && !event.nativeEvent.isComposing) {
                                event.preventDefault();
                                event.stopPropagation();
                                submitSearch();
                            }
                        }}
                    />
                </label>
                <Button
                    disabled={
                        disabled ||
                        isFetching ||
                        (scope === 'catalogue' && search.trim().length < 2)
                    }
                    onClick={submitSearch}
                    aria-busy={isFetching}
                >
                    {isFetching ? __('Searching…', 'iarf-network') : __('Search', 'iarf-network')}
                </Button>
            </div>
            <p className="lms-resource-hint">
                {scope === 'private'
                    ? __(
                          'Use a file you own to create a course copy. Your original Library work stays private.',
                          'iarf-network',
                      )
                    : __('Linked works keep their Library access settings.', 'iarf-network')}
            </p>
            {isFetching && (
                <p role="status" className="lms-resource-hint">
                    {__('Searching the Library…', 'iarf-network')}
                </p>
            )}
            {error && (
                <p role="alert" className="lms-resource-error">
                    {getApiErrorMessage(
                        error,
                        __('The Library search could not be completed. Try again.', 'iarf-network'),
                    )}
                </p>
            )}
            {!isFetching &&
                !error &&
                (submitted || scope === 'private') &&
                results?.length === 0 && (
                    <p role="status" className="lms-resource-hint">
                        {scope === 'private'
                            ? __(
                                  'No matching private PDF or EPUB works are available to copy.',
                                  'iarf-network',
                              )
                            : __(
                                  'No matching Library works are available to link.',
                                  'iarf-network',
                              )}
                    </p>
                )}
            {!isFetching && !error && Boolean(results?.length) && (
                <ul
                    className="lms-resource-work-list"
                    aria-label={__('Library search results', 'iarf-network')}
                >
                    {results?.map((work) => (
                        <li key={work.library_item_id}>
                            <button
                                type="button"
                                disabled={disabled}
                                onClick={() => onChange(work)}
                                className="lms-resource-work-option"
                            >
                                <strong>{work.title}</strong>
                                <span className="lms-resource-hint">
                                    {[
                                        humanLanguageName(work.language_code),
                                        RESOURCE_LIBRARY_ACCESS_LABELS[work.content_access],
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
