import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const pluginFile = path.resolve(
    frontendRoot,
    '..',
    'wp-content/plugins/iarf-network/iarf-network.php',
);
const source = fs.readFileSync(pluginFile, 'utf8');
const pwaFile = (name) =>
    fs.readFileSync(
        path.resolve(frontendRoot, '..', 'wp-content/plugins/iarf-network/assets/pwa', name),
        'utf8',
    );
const serviceWorkerClient = pwaFile('service-worker-client.js');
const installBridge = pwaFile('install-bridge.js');

test('global Network PWA fallback prompt is app-scoped and suppressed on Community Tours pages', () => {
    const client = serviceWorkerClient;
    assert.match(client, /function\s+shouldSuppressFallbackPrompt\s*\(/);
    assert.match(
        client,
        /var\s+shouldShowFallbackPrompt\s*=\s*!!script\s*&&\s*script\.getAttribute\('data-fallback-prompt'\)\s*===\s*'true';/,
    );
    assert.match(
        source,
        /\$should_show_fallback_prompt\s*=\s*iarf_network_is_full_app_request\(\)\s*\|\|\s*iarf_network_current_post_has_embed_shortcode\(\)/,
    );
    assert.match(
        source,
        /'data-fallback-prompt'\s*=>\s*\$should_show_fallback_prompt \? 'true' : 'false'/,
    );
    assert.match(client, /community-tour-active/);
    assert.match(client, /community-tour-root/);
    assert.match(client, /path\.indexOf\('\/tours\/'\)\s*===\s*0/);
    assert.match(client, /return\s+!shouldShowFallbackPrompt\s*\|\|\s*isCommunityTourPage;/);
    assert.match(client, /if\s*\(\s*shouldSuppressFallbackPrompt\(\)\s*\)\s*return;/);
    assert.match(client, /window\.IARF_TOAST\.show\(\{/);
    assert.match(client, /id:\s*'pwa-update'/);
    assert.match(client, /placement:\s*'top'/);
    assert.match(client, /position:fixed;top:calc\(env\(safe-area-inset-top, 0px\)/);
    assert.doesNotMatch(client, /bottom:1rem/);
});

test('the update prompt rules are shared between the app hook, the fallback client and the worker', () => {
    const client = serviceWorkerClient;
    const policy = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/utils/pwaUpdatePolicy.ts'),
        'utf8',
    );
    const hook = fs.readFileSync(path.join(frontendRoot, 'src/shared/hooks/usePWA.ts'), 'utf8');
    const worker = fs.readFileSync(path.join(frontendRoot, 'src/sw.ts'), 'utf8');

    // One dismissed-build key and one build-id protocol in every implementation.
    for (const source of [client, policy]) {
        assert.match(source, /iarf-pwa-update-dismissed-build-v1/);
        assert.match(source, /IARF_GET_BUILD_ID/);
        assert.match(source, /IARF_BUILD_ID/);
    }
    assert.match(worker, /IARF_GET_BUILD_ID/);
    assert.match(worker, /IARF_BUILD_ID/);
    assert.match(worker, /precacheManifest[\s\S]*?hash/);
    assert.match(hook, /from '@\/shared\/utils\/pwaUpdatePolicy'/);
    assert.match(hook, /rememberDismissedPWABuild/);
    assert.match(hook, /isPWABuildDismissed/);

    // Silent application only when the page is left, in both; looking at another tab is not leaving.
    for (const source of [client, hook]) {
        assert.match(source, /pagehide/);
        assert.match(source, /SKIP_WAITING/);
    }
    assert.doesNotMatch(hook, /visibilitychange/);

    // A worker already waiting at load is silent; mid-session arrivals prompt.
    assert.match(client, /showFallbackPrompt\(reg\.waiting, true\)/);
    assert.match(client, /showFallbackPrompt\(worker, false\)/);
    assert.match(hook, /markSilent\(registration\.waiting\)/);
    assert.match(hook, /considerInSessionUpdate/);
});

test('the PWA scripts are cached files with content-versioned addresses', () => {
    assert.match(
        source,
        /function iarf_network_pwa_script_url\( \$file \) \{[\s\S]*?md5_file\( \$path \)[\s\S]*?add_query_arg\( 'ver', \$hash/,
    );
    assert.match(
        source,
        /'id'\s*=>\s*'iarf-network-pwa-install-bridge',\s*'src'\s*=>\s*iarf_network_pwa_script_url\( 'install-bridge\.js' \),\s*'defer'\s*=>\s*true,\s*'data-app-name'\s*=>\s*iarf_network_short_name\(\),/,
    );
    assert.match(
        source,
        /'id'\s*=>\s*'iarf-network-pwa-service-worker',\s*'src'\s*=>\s*iarf_network_pwa_script_url\( 'service-worker-client\.js' \),\s*'defer'\s*=>\s*true,/,
    );
    assert.doesNotMatch(source, /if \('serviceWorker' in navigator\)/, 'no inline copy remains');
    assert.doesNotMatch(source, /window\.IARF_PWA\s*=\s*\{/, 'no inline bridge remains');
});

test('Network React layout routes PWA updates through the shared toast service', () => {
    const layoutSource = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/components/Layout.tsx'),
        'utf8',
    );

    assert.match(layoutSource, /function\s+PWAUpdateToast\s*\(/);
    assert.match(layoutSource, /<PWAUpdateToast\s*\/>/);
    assert.match(layoutSource, /toast\.show\(\{/);
    assert.match(layoutSource, /id:\s*'pwa-update'/);
    assert.match(layoutSource, /duration:\s*null/);
    assert.match(layoutSource, /placement:\s*'top'/);
    assert.doesNotMatch(layoutSource, /fixed bottom-4 left-4 right-4/);
});

test('browser capability failures use the shared modal instead of direct alerts', () => {
    const layoutSource = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/components/Layout.tsx'),
        'utf8',
    );
    const shellSource = fs.readFileSync(path.join(frontendRoot, 'src/network-shell.tsx'), 'utf8');
    const dialogSource = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/components/BrowserCapabilityNoticeDialog.tsx'),
        'utf8',
    );
    const noticeSource = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/utils/browserCapabilityNotice.ts'),
        'utf8',
    );
    const installSource = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/hooks/useAppInstall.ts'),
        'utf8',
    );

    assert.match(layoutSource, /<BrowserCapabilityNoticeDialog\s*\/>/);
    assert.match(shellSource, /<BrowserCapabilityNoticeDialog\s*\/>/);
    assert.match(dialogSource, /BROWSER_CAPABILITY_NOTICE_EVENT/);
    assert.match(dialogSource, /stopImmediatePropagation/);
    assert.match(noticeSource, /window\.dispatchEvent\(event\)/);
    assert.match(noticeSource, /if\s*\(\s*!event\.defaultPrevented\s*\)/);
    assert.match(installSource, /showBrowserCapabilityNotice/);
    assert.doesNotMatch(installSource, /alert\(/);
});

test('Network service worker registration keeps a stable physical root worker URL', () => {
    assert.match(source, /home_url\(\s*'\/service-worker\.js'\s*\)/);
    assert.match(source, /'data-service-worker-url'\s*=>\s*\$sw_url,/);
    assert.doesNotMatch(source, /add_query_arg\(\s*'v',\s*\$sw_version,\s*home_url/);
    assert.match(
        serviceWorkerClient,
        /navigator\.serviceWorker\.register\(serviceWorkerUrl,\s*\{\s*scope:\s*serviceWorkerScope,\s*updateViaCache:\s*'none'\s*\}\s*\)/,
    );
    assert.doesNotMatch(
        serviceWorkerClient,
        /navigator\.serviceWorker\.register\('\/\?iarf_pwa_sw=1'/,
    );
});

test('Network install prompt is owned by a lightweight global PWA bridge', () => {
    assert.match(source, /function\s+iarf_network_print_pwa_install_bridge\s*\(/);
    assert.match(installBridge, /var\s+bridgeVersion\s*=\s*'1\.1\.0'/);
    assert.match(installBridge, /var deferredPrompt = window\.pwaDeferredPrompt \|\| null;/);
    assert.match(installBridge, /window\.IARF_PWA\s*=\s*\{/);
    assert.match(installBridge, /window\.addEventListener\('beforeinstallprompt'/);
    assert.match(installBridge, /install:\s*install/);
    assert.match(
        installBridge,
        /Firefox desktop does not currently support installing this site as a standalone app/,
    );
    assert.match(installBridge, /installLabel:\s*getInstallLabel\(\)/);
    assert.match(installBridge, /installMode:\s*getInstallMode\(\)/);
    // Until the deferred bridge runs, an inline catcher keeps the prompt for it.
    assert.match(
        source,
        /wp_print_inline_script_tag\(\s*"window\.addEventListener\('beforeinstallprompt',function\(e\)\{if\(window\.IARF_PWA&&window\.IARF_PWA\.__bridgeVersion\)return;e\.preventDefault\(\);window\.pwaDeferredPrompt=e;\}\);"/,
    );
    assert.match(source, /manifest\.webmanifest[\s\S]*iarf_network_print_pwa_install_bridge\(\)/);
});

test('React app and shell consume the PWA bridge instead of owning prompt capture', () => {
    const mainSource = fs.readFileSync(path.join(frontendRoot, 'src/main.tsx'), 'utf8');
    const installSource = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/hooks/useAppInstall.ts'),
        'utf8',
    );
    const bridgeClientSource = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/utils/pwaInstallBridge.ts'),
        'utf8',
    );

    assert.doesNotMatch(mainSource, /beforeinstallprompt|pwaDeferredPrompt/);
    assert.match(installSource, /requestPWAInstall/);
    assert.match(installSource, /bindPWAInstallEvents/);
    assert.doesNotMatch(installSource, /pwaDeferredPrompt|'beforeinstallprompt'/);
    // The inline bridge's text is English only; the client's translated strings win.
    assert.match(bridgeClientSource, /installLabel: getInstallActionLabel\(\),/);
    assert.match(
        bridgeClientSource,
        /instructions: getManualInstallInstructions\(\),\n\s+installLabel/,
    );
    assert.doesNotMatch(bridgeClientSource, /state\.(instructions|installLabel) \|\|/);
    assert.match(
        bridgeClientSource,
        /return \{ \.\.\.result, instructions: getManualInstallInstructions\(\) \}/,
    );
    assert.match(bridgeClientSource, /window\.IARF_PWA/);
    assert.match(bridgeClientSource, /window\.pwaDeferredPrompt/);
    assert.match(bridgeClientSource, /getInstallBrowserInfo/);
    assert.match(bridgeClientSource, /Install Help/);
});

test('push reconciliation has one owner', () => {
    const update = fs.readFileSync(path.join(frontendRoot, 'src/shared/hooks/usePWA.ts'), 'utf8');
    const owner = fs.readFileSync(
        path.join(frontendRoot, 'src/shared/hooks/usePushSubscription.ts'),
        'utf8',
    );
    assert.doesNotMatch(update, /pushManager/);
    assert.match(owner, /showBrowserCapabilityNotice/);
    assert.doesNotMatch(owner, /alert\(/);
});
