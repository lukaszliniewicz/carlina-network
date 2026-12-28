import type { CourseContributor } from '@/types';
import { _x } from '@/shared/i18n/wordpress';

const roleLabels = (): Record<string, [singular: string, plural: string]> => ({
    instructor: [
        _x('Instructor', 'course contributor role', 'iarf-network'),
        _x('Instructors', 'course contributor group', 'iarf-network'),
    ],
    speaker: [
        _x('Speaker', 'course contributor role', 'iarf-network'),
        _x('Speakers', 'course contributor group', 'iarf-network'),
    ],
    host: [
        _x('Host', 'course contributor role', 'iarf-network'),
        _x('Hosts', 'course contributor group', 'iarf-network'),
    ],
    assistant: [
        _x('Assistant', 'course contributor role', 'iarf-network'),
        _x('Assistants', 'course contributor group', 'iarf-network'),
    ],
    leader: [
        _x('Leader', 'course contributor role', 'iarf-network'),
        _x('Leaders', 'course contributor group', 'iarf-network'),
    ],
    facilitator: [
        _x('Facilitator', 'course contributor role', 'iarf-network'),
        _x('Facilitators', 'course contributor group', 'iarf-network'),
    ],
    moderator: [
        _x('Moderator', 'course contributor role', 'iarf-network'),
        _x('Moderators', 'course contributor group', 'iarf-network'),
    ],
    guest: [
        _x('Guest', 'course contributor role', 'iarf-network'),
        _x('Guests', 'course contributor group', 'iarf-network'),
    ],
    author: [
        _x('Author', 'course contributor role', 'iarf-network'),
        _x('Authors', 'course contributor group', 'iarf-network'),
    ],
    editor: [
        _x('Editor', 'course contributor role', 'iarf-network'),
        _x('Editors', 'course contributor group', 'iarf-network'),
    ],
    translator: [
        _x('Translator', 'course contributor role', 'iarf-network'),
        _x('Translators', 'course contributor group', 'iarf-network'),
    ],
    translation_editor: [
        _x('Translation editor', 'course contributor role', 'iarf-network'),
        _x('Translation editors', 'course contributor group', 'iarf-network'),
    ],
    compiler: [
        _x('Compiler', 'course contributor role', 'iarf-network'),
        _x('Compilers', 'course contributor group', 'iarf-network'),
    ],
    contributor: [
        _x('Contributor', 'course contributor role', 'iarf-network'),
        _x('Contributors', 'course contributor group', 'iarf-network'),
    ],
    corporate_author: [
        _x('Corporate author', 'course contributor role', 'iarf-network'),
        _x('Corporate authors', 'course contributor group', 'iarf-network'),
    ],
    illustrator: [
        _x('Illustrator', 'course contributor role', 'iarf-network'),
        _x('Illustrators', 'course contributor group', 'iarf-network'),
    ],
});

export const publicRoleLabel = (role = 'instructor') =>
    roleLabels()[role]?.[0] || `${role.charAt(0).toUpperCase()}${role.slice(1)}`;

export const contributorTabLabel = (contributors: CourseContributor[] = []) => {
    const roles = [
        ...new Set(
            contributors
                .map((contributor) => contributor.role)
                .filter((role) => role !== 'organiser'),
        ),
    ];

    if (roles.length === 1) {
        const labels = roleLabels()[roles[0]] || [
            publicRoleLabel(roles[0]),
            `${publicRoleLabel(roles[0])}s`,
        ];
        return contributors.length === 1 ? labels[0] : labels[1];
    }
    if (roles.length === 2 && roles.includes('instructor') && roles.includes('leader')) {
        return _x('Instructors & Leaders', 'course contributor group', 'iarf-network');
    }
    return _x('Course Team', 'course contributor group', 'iarf-network');
};
