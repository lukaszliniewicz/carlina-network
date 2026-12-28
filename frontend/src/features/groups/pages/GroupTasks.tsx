import React, { useEffect, useRef } from 'react';
import { useOutletContext } from 'react-router';
import Icon from '../../../shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import type { Group } from '@/types';

const settings = window.IARF_Settings || {};

interface GroupTasksOutletContext {
    group: Group;
}

export default function GroupTasks() {
    const { group } = useOutletContext<GroupTasksOutletContext>();
    const containerRef = useRef<HTMLDivElement>(null);
    const rootRef = useRef<(() => void) | null>(null);

    useEffect(() => {
        if (!window.Pandatask || !containerRef.current) return;

        // Use global settings passed from PHP
        const apiSettings = window.pandatask_api_settings;

        if (!apiSettings) {
            console.error('Pandatask settings not found');
            return;
        }

        // Mount Pandatask
        const cleanup = window.Pandatask.mountBoard(containerRef.current, {
            boardName: `group_${group.id}`,
            apiSettings: apiSettings,
            embedded: true,
            currentUser: {
                id: settings.user_id,
                name: settings.user_name,
            },
        });

        rootRef.current = cleanup || null;

        return () => {
            if (rootRef.current) rootRef.current();
        };
    }, [group.id]);

    const hasSettings = !!window.pandatask_api_settings;

    if (!window.Pandatask || !hasSettings) {
        return (
            <div className="p-10 text-center text-gray-500 bg-gray-50 rounded-xl border border-gray-200">
                <Icon name="exclamation-triangle" className="text-2xl mb-2 text-yellow-500" />
                <p>
                    {!window.Pandatask
                        ? __('Task Board module is not loaded.', 'iarf-network')
                        : __('Task Board configuration missing.', 'iarf-network')}
                </p>
            </div>
        );
    }

    return (
        <div className="group-tasks-wrapper animate-fade-in min-h-[600px] relative z-0">
            <div ref={containerRef} />
        </div>
    );
}
