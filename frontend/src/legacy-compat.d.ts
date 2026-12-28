declare module '*.css' {
    const styles: Record<string, string>;
    export default styles;
}

declare module 'tippy.js/dist/tippy.css';

interface Window {
    jQuery?: (target: Document) => {
        trigger: (eventName: string) => void;
    };
    Pandatask?: {
        mountGroupWorkLogs?: (
            container: HTMLElement,
            options: { groupId: number; apiSettings: Record<string, unknown> },
        ) => void | (() => void);
        mountBoard: (
            container: HTMLElement,
            options: {
                boardName: string;
                apiSettings: Record<string, unknown>;
                embedded?: boolean;
                currentUser: {
                    id?: number;
                    name?: string;
                };
            },
        ) => void | (() => void);
    };
    pandatask_api_settings?: Record<string, unknown>;
    IARF_NETWORK_SHELL_MODE?: boolean;
}
