import { useState } from 'react';
import { __ } from '../i18n/wordpress';

/** Supply the shell's existing toggle contract when the host theme has none. */
export default function StandaloneNavigationToggle() {
    const [hasHostToggle] = useState(() => Boolean(document.getElementById('sidebar-toggle')));
    if (hasHostToggle) return null;
    return (
        <button
            type="button"
            id="sidebar-toggle"
            className="network-navigation-toggle"
            aria-controls="iarf-network-sidebar"
            aria-expanded="false"
        >
            {__('User navigation', 'iarf-network')}
        </button>
    );
}
