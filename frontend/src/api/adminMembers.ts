import client from './client';
import type { User } from '../types';
import type { XProfileGroup } from './members';

export interface AdminUser extends User {
    login: string;
    approval_status: string;
    registration_incomplete?: boolean;
    address_state?: 'unconfirmed' | 'confirmed' | '';
    approval_email_status?: 'sent' | 'failed' | 'processing' | 'skipped' | '';
}

export interface AdminUserPage {
    users: AdminUser[];
    total: number;
    page: number;
    per_page: number;
    total_pages: number;
}

export interface AccountSuspension {
    /** UTC. Empty, like the reason, when the record of the suspension is gone. */
    at: string;
    by: number;
    /** Empty when that account is gone. */
    by_name: string;
    reason: string;
    hide_posts: boolean;
}

export interface AdminUserProfile extends AdminUser {
    account_email?: string;
    suspension?: AccountSuspension | null;
    can_suspend?: boolean;
    /** The groups that have no other administrator. */
    sole_admin_groups?: string[];
    /** Null for accounts approved automatically, or before this was kept. */
    approved_by?: { id: number; name: string } | null;
    xprofile_groups: XProfileGroup[];
}

export const adminGetUsers = (
    params: {
        status: 'all' | 'pending' | 'address_overdue' | 'suspended';
        search: string;
        page: number;
        per_page: number;
    },
    signal?: AbortSignal,
): Promise<AdminUserPage> =>
    client.get<AdminUserPage>('iarf/v1/admin/users', { params, signal }).then((res) => res.data);

export const adminGetUser = (id: number, signal?: AbortSignal): Promise<AdminUserProfile> =>
    client.get<AdminUserProfile>(`iarf/v1/admin/users/${id}`, { signal }).then((res) => res.data);

export const adminSuspendUser = (
    id: number,
    body: { reason: string; notify: boolean; hide_posts: boolean },
): Promise<{ success: true; email_sent: boolean; suspension: AccountSuspension }> =>
    client.post(`iarf/v1/admin/users/${id}/suspend`, body).then((res) => res.data);

export const adminRestoreUser = (id: number): Promise<{ success: true }> =>
    client.post(`iarf/v1/admin/users/${id}/restore`).then((res) => res.data);
