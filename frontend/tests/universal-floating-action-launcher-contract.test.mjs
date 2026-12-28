import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (file) => fs.readFileSync(path.join(frontendRoot, file), 'utf8');

test('one shared launcher owns full-app and ordinary-page message entry presentation', () => {
    const fullLauncher = read('src/features/messaging/components/QuickMessagesShellLauncher.tsx');
    const shellLauncher = read(
        'src/features/messaging/components/QuickMessagesShellLauncherLite.tsx',
    );
    const universal = read('src/features/messaging/components/UniversalFloatingActionLauncher.tsx');
    const chrome = read('src/styles/network-shell-chrome.css');
    const loader = read('src/features/messaging/components/useQuickMessagesWidgetLoader.ts');
    const loaderBoundary = read(
        'src/features/messaging/components/QuickMessagesWidgetLoaderBoundary.tsx',
    );

    assert.match(fullLauncher, /import UniversalFloatingActionLauncher/);
    assert.match(shellLauncher, /import UniversalFloatingActionLauncher/);
    assert.match(
        fullLauncher,
        /<UniversalFloatingActionLauncher[\s\S]*onOpenMessages=\{handleOpen\}/,
    );
    assert.match(
        shellLauncher,
        /<UniversalFloatingActionLauncher[\s\S]*onOpenMessages=\{handleOpen\}/,
    );
    assert.match(fullLauncher, /onRequestCloseMessages=\{close\}/);
    assert.match(shellLauncher, /onRequestCloseMessages=\{close\}/);
    assert.match(universal, /const isSingleAction = capabilities\.length === 1/);
    assert.match(universal, /if \(isSingleAction\) \{[\s\S]*handleOpenMessages\(\)/);
    assert.match(universal, /if \(translator\.available\) \{/);
    assert.match(universal, /id: 'messages'/);
    assert.match(universal, /id: 'translate'/);
    assert.match(
        chrome,
        /\.iarf-network\s+\.iarf-universal-action-button\s*{[\s\S]*background:\s*var\(--iarf-ui-primary, #246fbd\)/,
    );
    assert.match(
        chrome,
        /\.iarf-network\s+\.iarf-universal-action-button\s*{[\s\S]*height:\s*3\.5rem[\s\S]*width:\s*3\.5rem/,
    );
    assert.match(universal, /insetInlineEnd/);
    assert.match(universal, /width: 'min\(19rem, calc\(100vw - 1rem\)\)'/);
    assert.match(
        chrome,
        /\.iarf-network\s+\.iarf-universal-action-launcher\s*{[^}]*position:\s*fixed/,
    );
    assert.match(
        chrome,
        /\.iarf-network\s+\.iarf-universal-action-launcher\s*{[^}]*z-index:\s*10010/,
    );
    assert.match(universal, /role="dialog"/);
    assert.match(universal, /aria-labelledby=\{`\$\{menuId\}-title`\}/);
    assert.match(chrome, /@media\s*\(prefers-reduced-motion:\s*reduce\)/);
    assert.match(
        chrome,
        /\.iarf-network\s+\.iarf-universal-action-icon--spin\s*{[\s\S]*animation:\s*none/,
    );
    assert.match(fullLauncher, /messagesOpen=\{isReady\}/);
    assert.match(fullLauncher, /messagesLoading=\{isLoading\}/);
    assert.match(shellLauncher, /messagesOpen=\{isReady\}/);
    assert.match(shellLauncher, /messagesLoading=\{isLoading\}/);
    assert.match(fullLauncher, /QuickMessagesWidgetLoaderBoundary onError=\{handleWidgetError\}/);
    assert.match(shellLauncher, /QuickMessagesWidgetLoaderBoundary onError=\{handleWidgetError\}/);
    assert.match(loader, /setLoadState\('loading'\)/);
    assert.match(loader, /const \[attemptId, setAttemptId\] = useState\(0\)/);
    assert.match(loader, /setAttemptId\(\(current\) => current \+ 1\)/);
    assert.match(loader, /setWidget\(\(\) => createWidget\(\)\)/);
    assert.match(
        loader,
        /const \[chunkRecoveryRequired, setChunkRecoveryRequired\] = useState\(false\)/,
    );
    assert.match(
        loader,
        /const handleLoadFailure = useCallback\(\(requiresChunkRecovery: boolean\)/,
    );
    assert.match(loader, /setChunkRecoveryRequired\(requiresChunkRecovery\)/);
    assert.match(loader, /setLoadState\('idle'\)/);
    assert.match(loader, /current === 'loading' \? 'ready' : current/);
    assert.match(
        loaderBoundary,
        /componentDidCatch\(error: Error, errorInfo: ErrorInfo\)[\s\S]*this\.props\.onError\(error, errorInfo\.componentStack \|\| ''\)/,
    );
    assert.match(fullLauncher, /handleLoadFailure\(isChunkLoadError\(error, componentStack\)\)/);
    assert.match(shellLauncher, /handleLoadFailure\(isChunkLoadError\(error, componentStack\)\)/);
    assert.match(fullLauncher, /requestUserInitiatedChunkRecovery\(\)/);
    assert.match(shellLauncher, /requestUserInitiatedChunkRecovery\(\)/);
});

test('translator bridge has a durable handshake and rejects malformed state', () => {
    const universal = read('src/features/messaging/components/UniversalFloatingActionLauncher.tsx');

    assert.match(universal, /id="iarf-universal-action-launcher"/);
    assert.match(universal, /data-iarf-action-launcher-owner', 'network-v1'/);
    assert.match(
        universal,
        /if \(root\.getAttribute\('data-iarf-action-launcher-owner'\) === 'network-v1'\)/,
    );
    assert.match(universal, /iarf-action-launcher-owner-change/);
    assert.match(universal, /data-iarf-translate-available/);
    assert.match(universal, /data-iarf-translate-state/);
    assert.match(universal, /new MutationObserver\(syncTranslatorSnapshot\)/);
    assert.match(
        universal,
        /document\.addEventListener\('iarf-translate-state', handleTranslatorState\)/,
    );
    assert.match(universal, /candidate\.version !== 1/);
    assert.match(universal, /typeof candidate\.available !== 'boolean'/);
    assert.match(universal, /!isTranslatorState\(candidate\.state\)/);
    assert.match(universal, /new CustomEvent\('iarf-translate-request'/);
    assert.match(universal, /version: 1,[\s\S]*action,[\s\S]*source: 'universal-launcher'/);
});

test('universal launcher keeps action-palette accessibility and message/translation mutual exclusion', () => {
    const universal = read('src/features/messaging/components/UniversalFloatingActionLauncher.tsx');
    const widget = read('src/features/messaging/components/QuickMessagesWidget.tsx');

    assert.match(universal, /aria-expanded=\{isSingleAction \? undefined : isMenuOpen\}/);
    assert.match(universal, /aria-controls=\{isSingleAction \? undefined : menuId\}/);
    assert.match(universal, /aria-haspopup=\{isSingleAction \? undefined : 'dialog'\}/);
    assert.match(universal, /aria-label=\{__\('Close quick actions', 'iarf-network'\)\}/);
    assert.match(universal, /id="iarf-universal-action-button"/);
    assert.match(universal, /menuCloseButtonRef\.current\?\.focus\(\)/);
    assert.match(universal, /event\.key !== 'Escape'/);
    assert.match(universal, /pointerdown/);
    assert.match(universal, /queueMicrotask\(\(\) => launcherButtonRef\.current\?\.focus\(\)\)/);
    assert.match(universal, /dispatchTranslatorRequest\('close'\);[\s\S]*onOpenMessages\(\)/);
    assert.match(
        universal,
        /onRequestCloseMessages\?\.\(\);[\s\S]*dispatchTranslatorRequest\('open'\)/,
    );
    assert.match(
        universal,
        /if \(snapshot\.state === 'open'\) \{[\s\S]*onRequestCloseMessages\?\.\(\)/,
    );
    assert.match(universal, /unreadLabel\(unreadCount\)/);
    assert.match(universal, /messagesRecoveryRequired/);
    assert.match(universal, /Reload to restore messages/);
    assert.match(universal, /Refresh this page to restore messages/);
    assert.match(universal, /onRecoverMessages\?\.\(\)/);
    assert.match(widget, /onClose\?: \(\) => void/);
    assert.match(widget, /const handleClose = useCallback/);
    assert.match(widget, /onClick=\{handleClose\}/);
    assert.doesNotMatch(widget, /onClick=\{\(\) => setIsOpen\(!isOpen\)\}/);
});

test('on phones the page keeps room for the launcher at its end', () => {
    const chrome = read('src/styles/network-shell-chrome.css');
    const universal = read('src/features/messaging/components/UniversalFloatingActionLauncher.tsx');

    // The launcher marks <html> while mounted; the room follows that mark only.
    assert.match(
        universal,
        /root\.setAttribute\('data-iarf-action-launcher-owner', 'network-v1'\)/,
    );
    const phone = chrome.slice(chrome.lastIndexOf('@media (max-width: 767px)'));
    assert.match(phone, /\.iarf-universal-action-button \{\s*height: 3rem;\s*width: 3rem;/);
    assert.match(
        phone,
        /html\[data-iarf-action-launcher-owner='network-v1'\] #colophon::after \{[\s\S]*?height: calc\(4rem \+ env\(safe-area-inset-bottom, 0px\)\);/,
    );
    // Without a footer the room is padding, so content loading above it causes no layout shift.
    assert.match(
        phone,
        /html\[data-iarf-action-launcher-owner='network-v1'\] body:not\(:has\(#colophon\)\) \{\s*padding-bottom: calc\(4rem \+ env\(safe-area-inset-bottom, 0px\)\);/,
    );
});

test('the launcher publishes its reserve as root custom properties and zeroes it when hidden', () => {
    const universal = read('src/features/messaging/components/UniversalFloatingActionLauncher.tsx');
    const chrome = read('src/styles/network-shell-chrome.css');

    assert.match(universal, /--iarf-launcher-reserve-block-end/);
    assert.match(universal, /--iarf-launcher-reserve-inline-end/);
    assert.match(universal, /root\.style\.setProperty\(LAUNCHER_RESERVE_BLOCK_END/);
    assert.match(universal, /root\.style\.setProperty\(LAUNCHER_RESERVE_INLINE_END/);
    assert.match(universal, /getBoundingClientRect\(\)/);
    assert.match(universal, /window\.innerHeight - rect\.top/);
    assert.match(universal, /window\.innerWidth - rect\.left/);
    assert.match(universal, /style\.direction === 'rtl' \? rect\.right/);
    assert.match(universal, /style\.visibility !== 'hidden'/);
    assert.match(universal, /new ResizeObserver\(publishLauncherReserve\)/);
    assert.match(universal, /addEventListener\('resize', publishLauncherReserve\)/);
    assert.match(universal, /new MutationObserver\(publishLauncherReserve\)/);
    assert.match(universal, /useLayoutEffect\(/);
    // Unmount and messages-open both publish the zero reserve.
    assert.match(universal, /setProperty\(LAUNCHER_RESERVE_BLOCK_END, '0px'\)/);
    assert.match(universal, /if \(owner && !messagesOpen\)/);
    // Untouched documents still compute 0px from the stylesheet defaults.
    assert.match(
        chrome,
        /:root\s*{[\s\S]*?--iarf-launcher-reserve-block-end:\s*0px;[\s\S]*?--iarf-launcher-reserve-inline-end:\s*0px;/,
    );
});

test('the launcher steps aside while the phone sidebar is open', () => {
    const chrome = read('src/styles/network-shell-chrome.css');
    const sidebar = read('src/shared/components/sidebar/SidebarFrame.tsx');

    assert.match(sidebar, /isOpen && 'mobile-active'/);
    const tablet = chrome.slice(
        chrome.indexOf('@media (max-width: 1023px)'),
        chrome.indexOf('@media (max-width: 767px)'),
    );
    assert.match(
        tablet,
        /body:has\(\.iarf-network \.sidebar\.mobile-active\) \.iarf-network \.iarf-universal-action-launcher \{\s*pointer-events: none;\s*visibility: hidden;/,
    );
});
