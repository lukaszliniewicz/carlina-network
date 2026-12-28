import React, { useState } from 'react';
import { useOutletContext } from 'react-router';
import GroupManageSettings from '../components/GroupManageSettings';
import GroupManagePages from '../components/GroupManagePages';
import GroupManageInvites from '../components/GroupManageInvites';
import GroupManageRequests from '../components/GroupManageRequests';
import GroupManageThemes from '../components/GroupManageThemes';
import GroupManageMeetings from '../components/GroupManageMeetings';
import Icon from '../../../shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import type { Group } from '@/types';

interface GroupManageOutletContext {
    group: Group;
}

export default function GroupManage() {
    const { group } = useOutletContext<GroupManageOutletContext>();
    const [activeTab, setActiveTab] = useState('general');

    const isPrivate = group.status === 'private' || group.status === 'hidden';

    const tabs = [
        { id: 'general', label: __('General & Features', 'iarf-network'), icon: 'cog' },
        { id: 'nav', label: __('Navigation & Pages', 'iarf-network'), icon: 'sitemap' },
        { id: 'themes', label: __('Discussion Themes', 'iarf-network'), icon: 'hashtag' },
        { id: 'meetings', label: __('Meetings', 'iarf-network'), icon: 'calendar-check' },
        { id: 'members', label: __('Members & Invites', 'iarf-network'), icon: 'user-plus' },
    ];

    if (isPrivate) {
        tabs.push({ id: 'requests', label: __('Requests', 'iarf-network'), icon: 'user-clock' });
    }

    return (
        <div className="max-w-5xl mx-auto py-4 animate-fade-in">
            <h2 className="text-2xl font-heading font-bold text-primary mb-6">
                {__('Manage Group', 'iarf-network')}
            </h2>

            <div className="flex flex-col md:flex-row gap-8 items-start">
                {/* Vertical Tabs Sidebar */}
                <div className="w-full md:w-64 flex-shrink-0 bg-white border border-gray-200 rounded-xl overflow-hidden shadow-sm">
                    <nav className="flex flex-col">
                        {tabs.map((tab) => (
                            <button
                                key={tab.id}
                                onClick={() => setActiveTab(tab.id)}
                                className={`!flex !items-center !gap-3 !px-4 !py-3 !text-sm !font-medium !transition-all !text-left !border-none !outline-none !rounded-lg !m-1 !w-[calc(100%-8px)] !shadow-none ${
                                    activeTab === tab.id
                                        ? '!bg-gray-100 !text-gray-900 !font-bold'
                                        : '!bg-transparent !text-gray-600 hover:!bg-gray-50 hover:!text-gray-900'
                                }`}
                            >
                                <Icon name={tab.icon} className="w-5 text-center" />
                                {tab.label}
                            </button>
                        ))}
                    </nav>
                </div>

                {/* Tab Content */}
                <div className="flex-1 w-full min-w-0">
                    {activeTab === 'general' && <GroupManageSettings group={group} />}
                    {activeTab === 'nav' && <GroupManagePages groupId={group.id} />}
                    {activeTab === 'themes' && <GroupManageThemes group={group} />}
                    {activeTab === 'meetings' && <GroupManageMeetings group={group} />}
                    {activeTab === 'members' && <GroupManageInvites groupId={group.id} />}
                    {activeTab === 'requests' && isPrivate && (
                        <GroupManageRequests groupId={group.id} />
                    )}
                </div>
            </div>
        </div>
    );
}
