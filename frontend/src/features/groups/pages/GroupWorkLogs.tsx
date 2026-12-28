import { useEffect, useRef } from 'react';
import { useOutletContext } from 'react-router';
import { __ } from '@/shared/i18n/wordpress';
import type { Group } from '@/types';

export default function GroupWorkLogs() {
    const { group } = useOutletContext<{ group: Group }>();
    const containerRef = useRef<HTMLDivElement>(null);
    const mount = window.Pandatask?.mountGroupWorkLogs;
    const apiSettings = window.pandatask_api_settings;

    useEffect(() => {
        if (!mount || !apiSettings || !containerRef.current) return;
        const cleanup = mount(containerRef.current, { groupId: group.id, apiSettings });
        return typeof cleanup === 'function' ? cleanup : undefined;
    }, [group.id, apiSettings, mount]);

    if (!mount || !apiSettings) {
        return (
            <div
                role="status"
                className="rounded-xl border border-border bg-white p-6 text-gray-600"
            >
                {__('Work logs are unavailable. Reload this page to try again.', 'iarf-network')}
            </div>
        );
    }

    return <div ref={containerRef} className="min-w-0" />;
}
