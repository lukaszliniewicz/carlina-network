import type { ProfileVisibilityLevel } from '@/api';
import { __ } from '@/shared/i18n/wordpress';

type LevelText = { icon: string; label: string; short?: string; note: string };

/** How a member reads each level while choosing who sees one of their fields. */
export const levelText = (level: ProfileVisibilityLevel): LevelText =>
    ({
        public: {
            icon: 'globe',
            label: __('Everyone, including visitors', 'iarf-network'),
            short: __('Everyone', 'iarf-network'),
            note: __('Also shown on public pages, such as an event you speak at.', 'iarf-network'),
        },
        loggedin: {
            icon: 'users',
            label: __('All members', 'iarf-network'),
            note: __('Any signed-in member.', 'iarf-network'),
        },
        friends: {
            icon: 'user-check',
            label: __('My friends', 'iarf-network'),
            note: __('Members you are friends with here.', 'iarf-network'),
        },
        adminsonly: {
            icon: 'lock',
            label: __('Only me', 'iarf-network'),
            note: __('Site administrators can still see it.', 'iarf-network'),
        },
    })[level];

/** The same level as a statement: fixed by the site, or read by an administrator. */
export const levelStatement = (level: ProfileVisibilityLevel, own: boolean): string =>
    ({
        public: __('Visible to everyone', 'iarf-network'),
        loggedin: __('Visible to all members', 'iarf-network'),
        friends: own
            ? __('Visible to your friends', 'iarf-network')
            : __("Visible to the member's friends", 'iarf-network'),
        adminsonly: own
            ? __('Visible to you and administrators', 'iarf-network')
            : __('Visible to the member and administrators', 'iarf-network'),
    })[level];
