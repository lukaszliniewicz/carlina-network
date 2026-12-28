import type { CourseMaterial, CourseSyllabusItem } from '@/types';
import { Link } from 'react-router';
import Heading from '@/shared/components/ui/Heading';
import { __, sprintf } from '@/shared/i18n/wordpress';
import MaterialCard from '../../components/MaterialCard';
import {
    formatHumanLanguageList,
    getAccessibleVersions,
    asSafeHttpUrl,
} from '../../utils/resourceDocumentTranslations';

interface LessonResourceGroup {
    id: string;
    title: string;
    materials: CourseMaterial[];
}

interface SessionResourceGroup {
    id: string;
    title: string;
    materials: CourseMaterial[];
    lessons: LessonResourceGroup[];
}

const getSessionResourceGroups = (syllabus: CourseSyllabusItem[]): SessionResourceGroup[] =>
    syllabus.flatMap((session) => {
        const lessons = (session.occurrences ?? []).flatMap((occurrence) => {
            const materials = occurrence.attachments ?? [];
            return materials.length > 0
                ? [
                      {
                          id: String(occurrence.id),
                          title: occurrence.title,
                          materials,
                      },
                  ]
                : [];
        });
        const materials = session.attachments ?? [];

        return materials.length > 0 || lessons.length > 0
            ? [
                  {
                      id: String(session.id),
                      title: session.title,
                      materials,
                      lessons,
                  },
              ]
            : [];
    });

const collectResourceLanguages = (materials: CourseMaterial[]): string[] => {
    const seen = new Set<string>();
    const out: string[] = [];
    materials.forEach((material) => {
        (material.document_choices ?? []).forEach((choice) => {
            if (choice.available === false || choice.catalogue_only) return;
            const hosted = getAccessibleVersions(choice).filter(
                (version) =>
                    asSafeHttpUrl(version.reader_url) || asSafeHttpUrl(version.download_url),
            );
            hosted
                .flatMap((version) => version.language_codes ?? [])
                .forEach((code) => {
                    const key = String(code || '')
                        .trim()
                        .toLowerCase();
                    if (key && !seen.has(key)) {
                        seen.add(key);
                        out.push(key);
                    }
                });
        });
    });
    return out;
};

const ResourceList = ({ materials }: { materials: CourseMaterial[] }) => (
    <div className="overflow-hidden rounded-lg border border-gray-200 bg-white divide-y divide-gray-200">
        {materials.map((material) => (
            <MaterialCard key={material.id} att={material} />
        ))}
    </div>
);

interface CourseResourcesPanelProps {
    courseMaterials: CourseMaterial[];
    syllabus: CourseSyllabusItem[];
    contentHref: string;
}

const CourseResourcesPanel = ({
    courseMaterials,
    syllabus,
    contentHref,
}: CourseResourcesPanelProps) => {
    const sessionGroups = getSessionResourceGroups(syllabus);
    const hasResources = courseMaterials.length > 0 || sessionGroups.length > 0;
    const allMaterials = [
        ...courseMaterials,
        ...sessionGroups.flatMap((session) => [
            ...session.materials,
            ...session.lessons.flatMap((lesson) => lesson.materials),
        ]),
    ];
    const availableLanguages = collectResourceLanguages(allMaterials);
    const languageDiscovery =
        availableLanguages.length > 1 ? formatHumanLanguageList(availableLanguages) : '';

    return (
        <div className="animate-fade-in">
            <div className="mb-6 border-b border-gray-100 pb-4">
                <Heading as="h2" size="page" weight="bold" className="text-gray-900">
                    {__('Resources', 'iarf-network')}
                </Heading>
                <p className="mt-2 text-sm leading-6 text-gray-500">
                    {__(
                        'Course files, session materials, and lesson files in one place.',
                        'iarf-network',
                    )}
                </p>
                {languageDiscovery && (
                    <p className="mt-2 text-sm leading-6 text-gray-500">
                        {sprintf(
                            /* translators: %s: list of languages the resources are available in. */
                            __(
                                'Available languages: %s. Choose a language on each resource where alternatives are available.',
                                'iarf-network',
                            ),
                            languageDiscovery,
                        )}
                    </p>
                )}
            </div>

            {courseMaterials.length > 0 && (
                <section
                    aria-labelledby="course-resources-global"
                    className="mb-8 flex flex-col gap-4"
                >
                    <Heading
                        as="h3"
                        size="widget"
                        weight="bold"
                        id="course-resources-global"
                        className="uppercase tracking-wider text-gray-500"
                    >
                        {__('Course files', 'iarf-network')}
                    </Heading>
                    <ResourceList materials={courseMaterials} />
                </section>
            )}

            {sessionGroups.length > 0 && (
                <section
                    aria-labelledby="course-resources-sessions"
                    className="flex flex-col gap-6"
                >
                    <Heading
                        as="h3"
                        size="widget"
                        weight="bold"
                        id="course-resources-sessions"
                        className="uppercase tracking-wider text-gray-500"
                    >
                        {__('Session and lesson files', 'iarf-network')}
                    </Heading>
                    {sessionGroups.map((session) => (
                        <section
                            key={session.id}
                            aria-label={session.title}
                            className="flex flex-col gap-3"
                        >
                            <Heading as="h4" size="card" weight="bold" className="text-gray-800">
                                {session.title}
                            </Heading>
                            {session.materials.length > 0 && (
                                <ResourceList materials={session.materials} />
                            )}
                            {session.lessons.map((lesson) => (
                                <div key={lesson.id} className="flex flex-col gap-2">
                                    <h5 className="text-sm font-semibold text-gray-700">
                                        {lesson.title}
                                    </h5>
                                    <ResourceList materials={lesson.materials} />
                                </div>
                            ))}
                        </section>
                    ))}
                </section>
            )}

            {!hasResources && (
                <section
                    aria-labelledby="course-resources-empty"
                    role="status"
                    className="rounded-xl border border-gray-200 bg-gray-50 p-8 text-center"
                >
                    <Heading
                        as="h3"
                        size="card"
                        weight="bold"
                        id="course-resources-empty"
                        className="text-gray-900"
                    >
                        {__('No course files are available', 'iarf-network')}
                    </Heading>
                    <p className="mx-auto mt-2 max-w-xl text-sm leading-6 text-gray-500">
                        {__(
                            'This course does not currently have any published course, session, or lesson files.',
                            'iarf-network',
                        )}
                    </p>
                    <Link to={contentHref} className="course-plain-link mt-4">
                        {__('Back to course content', 'iarf-network')}
                    </Link>
                </section>
            )}
        </div>
    );
};

export default CourseResourcesPanel;
