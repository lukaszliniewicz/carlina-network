import { useState } from 'react';
import { Button, Heading } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import CoursesTab from '../admin-stats/CoursesTab';
import LogTab from '../admin-stats/LogTab';
import MemberDemographics from '../admin-stats/MemberDemographics';
import OverviewTab from '../admin-stats/OverviewTab';
import SettingsTab from '../admin-stats/SettingsTab';
import UsersTab from '../admin-stats/UsersTab';
import '../admin-stats/admin-stats.css';

const TABS = [
    { id: 'overview', label: () => __('Overview', 'iarf-network'), Tab: OverviewTab },
    { id: 'courses', label: () => __('Courses', 'iarf-network'), Tab: CoursesTab },
    { id: 'users', label: () => __('Users', 'iarf-network'), Tab: UsersTab },
    {
        id: 'demographics',
        label: () => __('Demographics', 'iarf-network'),
        Tab: MemberDemographics,
    },
    { id: 'log', label: () => __('Log', 'iarf-network'), Tab: LogTab },
    { id: 'settings', label: () => __('Settings', 'iarf-network'), Tab: SettingsTab },
] as const;

export default function AdminStats() {
    const [activeId, setActiveId] = useState<(typeof TABS)[number]['id']>('overview');
    const [days, setDays] = useState(30);
    const { Tab } = TABS.find(({ id }) => id === activeId) ?? TABS[0];

    return (
        <div className="network-analytics max-w-6xl mx-auto py-8 px-4">
            <div className="flex flex-col md:flex-row justify-between items-start md:items-center mb-8 gap-4">
                <Heading as="h1" size="page" className="text-primary">
                    {__('Network Analytics', 'iarf-network')}
                </Heading>
                <div className="flex max-w-full bg-gray-100 p-1 rounded-lg overflow-x-auto">
                    {TABS.map(({ id, label }) => (
                        <Button
                            key={id}
                            onClick={() => setActiveId(id)}
                            variant={activeId === id ? 'selected' : 'ghost'}
                            aria-pressed={activeId === id}
                            size="sm"
                            label={label()}
                        />
                    ))}
                </div>
            </div>
            <Tab days={days} onDaysChange={setDays} />
        </div>
    );
}
