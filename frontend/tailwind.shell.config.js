import app from './tailwind.config.js';

/**
 * The shell is what the pages around the app load: the menu, the messages window and the questions
 * and notices. It shares the app's settings, and takes classes only from what it can load itself.
 * tests/shell-styles.test.mjs fails when a module of the shell is missing here.
 *
 * @type {import('tailwindcss').Config}
 */
export default {
    ...app,
    content: [
        './shell.html',
        './src/network-shell.tsx',
        './src/features/messaging/components/*.{ts,tsx}',
        './src/features/reports/ReportDialog.tsx',
        './src/shared/appearance/*.tsx',
        './src/shared/components/{Avatar,BookmarkMenu,BrowserCapabilityNoticeDialog,ErrorBoundaries,GroupAvatar,Icon,Lightbox,ProductState,ScopedPortal,ShellIcon,ShellSidebar,StandaloneNavigationToggle}.tsx',
        './src/shared/components/quoteHeading.ts',
        './src/shared/components/sidebar/*.{ts,tsx}',
        './src/shared/components/ui/*.{ts,tsx}',
        './src/shared/feedback/*.tsx',
        './src/shared/members/*.tsx',
        './src/shared/security/*.ts',
        './src/shared/time/*.tsx',
    ],
};
