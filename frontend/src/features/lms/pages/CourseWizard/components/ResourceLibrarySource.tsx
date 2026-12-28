import type {
    CourseResourceLibraryCandidate,
    ResourceReadingStart,
} from '../../../utils/courseResourcesApi';
import { humanLanguageName } from '../../../utils/resourceDocumentTranslations';
import LibraryWorkPicker from './LibraryWorkPicker';
import ResourceContentsPicker from './ResourceContentsPicker';
import { __ } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';

export interface LibraryResourceSelection {
    work: CourseResourceLibraryCandidate | null;
    versionId: number;
    readingStart: ResourceReadingStart | null;
}

interface Props {
    courseId: number;
    value: LibraryResourceSelection;
    onChange: (selection: LibraryResourceSelection) => void;
    audience: string;
    publicCourse: boolean;
    disabled?: boolean;
}

const formatLabel = (version: CourseResourceLibraryCandidate['versions'][number]) => {
    const format =
        version.file_type === 'application/epub+zip'
            ? 'EPUB'
            : version.file_type === 'application/pdf'
              ? 'PDF'
              : version.file_type?.toUpperCase();
    const role = version.version_role?.replaceAll('_', ' ');
    return [
        format,
        humanLanguageName(version.language_code),
        role ? role[0].toUpperCase() + role.slice(1) : '',
    ]
        .filter(Boolean)
        .join(' · ');
};

/** Library choices stay controlled by the composer; searching never mutates the draft. */
export default function ResourceLibrarySource({
    courseId,
    value,
    onChange,
    audience,
    publicCourse,
    disabled,
}: Props) {
    const { work, versionId, readingStart } = value;
    return (
        <>
            <LibraryWorkPicker
                courseId={courseId}
                value={work}
                disabled={disabled}
                onChange={(selected) =>
                    onChange({
                        work: selected,
                        versionId: Number(selected?.versions[0]?.id || 0),
                        readingStart: null,
                    })
                }
            />
            {work && (
                <>
                    {work.content_access === 'private' && (
                        <p role="status" className="lms-resource-notice">
                            {interpolate(
                                /* translators: <audience/> is the audience, shown in bold. */
                                __('Audience after publication: <audience/>.', 'iarf-network'),
                                {
                                    audience: <strong>{audience}</strong>,
                                },
                            )}{' '}
                            {publicCourse
                                ? __(
                                      'Anyone will be able to read this course copy.',
                                      'iarf-network',
                                  )
                                : __(
                                      'This course copy follows the saved course access setting.',
                                      'iarf-network',
                                  )}{' '}
                            {__('Your original Library work stays private.', 'iarf-network')}
                        </p>
                    )}
                    {work.content_access === 'members_only' && (
                        <p role="status" className="lms-resource-notice">
                            {__(
                                'Library member access is required to open this file, including from a public course.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                    <label className="lms-resource-field">
                        {__('Format', 'iarf-network')}
                        <select
                            value={versionId}
                            disabled={disabled}
                            className="lms-resource-format"
                            onChange={(event) =>
                                onChange({
                                    ...value,
                                    versionId: Number(event.target.value),
                                    readingStart: null,
                                })
                            }
                        >
                            {work.versions.map((version) => (
                                <option key={version.id} value={version.id}>
                                    {formatLabel(version)}
                                </option>
                            ))}
                        </select>
                    </label>
                    {versionId > 0 && (
                        <ResourceContentsPicker
                            key={versionId}
                            courseId={courseId}
                            versionId={versionId}
                            value={readingStart || undefined}
                            onChange={(start) => onChange({ ...value, readingStart: start })}
                            disabled={disabled}
                        />
                    )}
                </>
            )}
        </>
    );
}
