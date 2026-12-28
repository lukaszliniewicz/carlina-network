import { __ } from '../../../shared/i18n/wordpress.ts';
import type { ContactEntryKind } from '../../../api/groupContacts.ts';

export function entryKindLabel(kind: ContactEntryKind): string {
    switch (kind) {
        case 'meeting':
            return __('Meeting', 'iarf-network');
        case 'call':
            return __('Call', 'iarf-network');
        case 'email':
            return __('Email', 'iarf-network');
        case 'message':
            return __('Message', 'iarf-network');
        case 'event':
            return __('Event', 'iarf-network');
        case 'note':
            return __('Note', 'iarf-network');
        default:
            return String(kind);
    }
}
