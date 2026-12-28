import type { MemberProfile as MemberProfileData } from '@/api';

export const settings = window.IARF_Settings || {};

export interface MemberOutletContext {
    member: MemberProfileData;
    isEditing: boolean;
    setIsEditing: (value: boolean) => void;
    canEditProfile: boolean;
    isOwnProfile: boolean;
    isSiteAdmin: boolean;
}

export interface EmbeddedMemberSectionProps {
    embedded?: boolean;
}

export interface MemberEditProfileProps {
    member: MemberProfileData;
    isOwnProfile: boolean;
    onCancel: () => void;
}

export interface BuddyPressNotification {
    id: number;
    is_new?: boolean | 0 | 1 | '0' | '1';
    date_notified?: string;
    date?: string;
    date_gmt?: string;
    bp_formatted?: {
        link?: string;
        text?: string;
    };
    description?: { rendered?: string };
}

export interface PrivacyRequest {
    id: number | string;
    action_name: string;
    status: string;
    /** GMT, as WordPress keeps it. */
    created_at?: string;
}

export interface PrivacyStatusResponse {
    requests: PrivacyRequest[];
    privacy_policy_url?: string;
}

export type { PushDevice, PushDevicesResponse } from '@/shared/push/pushDevices';

export const isNotificationUnread = (note: BuddyPressNotification) =>
    note.is_new === true || note.is_new === 1 || note.is_new === '1';
export const getNotificationTimestamp = (note: BuddyPressNotification) => {
    const raw = note?.date_notified || note?.date || note?.date_gmt || '';
    const time = raw ? new Date(raw).getTime() : NaN;
    return Number.isNaN(time) ? 0 : time;
};
