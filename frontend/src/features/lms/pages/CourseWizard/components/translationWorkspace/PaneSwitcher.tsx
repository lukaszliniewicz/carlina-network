import { __ } from '@/shared/i18n/wordpress';
import type { DesktopPane, MobilePane } from './useWorkspaceLayout';

/** Which of source and translation are shown: one at a time on a narrow screen. */
export default function PaneSwitcher({
    mobilePane,
    setMobilePane,
    desktopPane,
    setDesktopPane,
}: {
    mobilePane: MobilePane;
    setMobilePane: (pane: MobilePane) => void;
    desktopPane: DesktopPane;
    setDesktopPane: (pane: DesktopPane) => void;
}) {
    return (
        <>
            <div
                className="col-span-full flex items-center justify-center gap-1 border-b border-gray-200 bg-white p-2 lg:hidden"
                aria-label={__('Translation pane', 'iarf-network')}
            >
                <button
                    type="button"
                    onClick={() => setMobilePane('source')}
                    aria-pressed={mobilePane === 'source'}
                    className={`rounded-md px-4 py-2 text-sm font-bold ${mobilePane === 'source' ? 'bg-gray-800 text-white' : 'bg-gray-100 text-gray-600'}`}
                >
                    {__('Source', 'iarf-network')}
                </button>
                <button
                    type="button"
                    onClick={() => setMobilePane('target')}
                    aria-pressed={mobilePane === 'target'}
                    className={`rounded-md px-4 py-2 text-sm font-bold ${mobilePane === 'target' ? 'bg-primary text-white' : 'bg-gray-100 text-gray-600'}`}
                >
                    {__('Target', 'iarf-network')}
                </button>
            </div>
            <div
                className="col-span-full hidden items-center justify-center gap-1 border-b border-gray-200 bg-white p-2 lg:flex"
                aria-label={__('Desktop translation layout', 'iarf-network')}
            >
                <button
                    type="button"
                    onClick={() => setDesktopPane('source')}
                    aria-pressed={desktopPane === 'source'}
                    className={`rounded-md px-3 py-1.5 text-xs font-bold ${desktopPane === 'source' ? 'bg-gray-800 text-white' : 'text-gray-600 hover:bg-gray-100'}`}
                >
                    {__('Source only', 'iarf-network')}
                </button>
                <button
                    type="button"
                    onClick={() => setDesktopPane('both')}
                    aria-pressed={desktopPane === 'both'}
                    className={`rounded-md px-3 py-1.5 text-xs font-bold ${desktopPane === 'both' ? 'bg-blue-100 text-primary' : 'text-gray-600 hover:bg-gray-100'}`}
                >
                    {__('Side by side', 'iarf-network')}
                </button>
                <button
                    type="button"
                    onClick={() => setDesktopPane('target')}
                    aria-pressed={desktopPane === 'target'}
                    className={`rounded-md px-3 py-1.5 text-xs font-bold ${desktopPane === 'target' ? 'bg-primary text-white' : 'text-gray-600 hover:bg-gray-100'}`}
                >
                    {__('Target only', 'iarf-network')}
                </button>
            </div>
        </>
    );
}
