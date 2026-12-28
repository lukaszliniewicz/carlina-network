import React, { useEffect, useRef } from 'react';
import { useOutletContext } from 'react-router';
import type { MemberProfile } from '@/api';
import { __ } from '@/shared/i18n/wordpress';

const settings = window.IARF_Settings || {};

interface MemberTasksOutletContext {
    member: MemberProfile;
    isOwnProfile: boolean;
}

export default function MemberTasks() {
    const { member, isOwnProfile } = useOutletContext<MemberTasksOutletContext>();
    const containerRef = useRef<HTMLDivElement>(null);
    const rootRef = useRef<(() => void) | null>(null);

    useEffect(() => {
        if (!window.Pandatask || !containerRef.current) return;

        // Only allow on own profile for now (unless admin)
        if (!isOwnProfile && !settings.is_site_admin) return;

        const apiSettings = window.pandatask_api_settings;
        if (!apiSettings) return;

        const cleanup = window.Pandatask.mountBoard(containerRef.current, {
            boardName: `user_${member.id}`,
            apiSettings: apiSettings,
            currentUser: {
                id: settings.user_id,
                name: settings.user_name,
            },
        });

        rootRef.current = cleanup || null;

        return () => {
            if (rootRef.current) rootRef.current();
        };
    }, [member.id, isOwnProfile]);

    if (!isOwnProfile && !settings.is_site_admin) {
        return (
            <div className="p-8 text-center text-red-500">
                {__('Access denied.', 'iarf-network')}
            </div>
        );
    }

    const hasSettings = !!window.pandatask_api_settings;

    if (!window.Pandatask || !hasSettings) {
        return (
            <div className="p-8 text-center text-muted">
                {__('Tasks unavailable (Module not loaded).', 'iarf-network')}
            </div>
        );
    }

    return (
        <div className="member-tasks-wrapper animate-fade-in min-h-[600px] relative z-0">
            <div ref={containerRef} />
        </div>
    );
}
