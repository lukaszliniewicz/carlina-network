import classicTheme from '@fullcalendar/react/themes/classic';
import type { ClassNameGenerator, PluginInput } from '@fullcalendar/react';
import '@fullcalendar/react/skeleton.css';
import '@fullcalendar/react/themes/classic/theme.css';
import '@fullcalendar/react/themes/classic/palette.css';

const defaults = classicTheme.optionDefaults ?? {};
const withClass =
    <T>(original: ClassNameGenerator<T> | undefined, extra: ClassNameGenerator<T>) =>
    (info: T) =>
        [
            typeof original === 'function' ? original(info) : original,
            typeof extra === 'function' ? extra(info) : extra,
        ]
            .filter(Boolean)
            .join(' ');

// Keep app-owned styling hooks while retaining the theme's layout and focus states.
const networkCalendarTheme: PluginInput = {
    ...classicTheme,
    name: 'iarf-classic',
    optionDefaults: {
        ...defaults,
        className: withClass(defaults.className, 'iarf-fc'),
        headerToolbarClass: withClass(defaults.headerToolbarClass, 'iarf-fc-header-toolbar'),
        toolbarSectionClass: `${defaults.toolbarSectionClass || ''} iarf-fc-toolbar-chunk`,
        toolbarTitleClass: `${defaults.toolbarTitleClass || ''} iarf-fc-toolbar-title`,
        buttonClass: withClass(
            defaults.buttonClass,
            (info) =>
                `iarf-fc-button iarf-fc-button-primary${info.isSelected ? ' iarf-fc-button-active' : ''}`,
        ),
        viewClass: withClass(defaults.viewClass, (info) => `iarf-fc-${info.view.type}-view`),
        eventClass: withClass(defaults.eventClass, 'iarf-fc-event iarf-fc-daygrid-event'),
        eventInnerClass: withClass(defaults.eventInnerClass, 'iarf-fc-event-main'),
        eventBeforeClass: withClass(defaults.eventBeforeClass, 'iarf-fc-daygrid-event-dot'),
    },
};

export default networkCalendarTheme;
