/*
 * Network PWA install bridge (window.IARF_PWA). Loaded with `defer` in <head> on
 * every page except Community Tours, so it runs before the app's modules. An inline
 * catcher printed before it (iarf_network_print_pwa_install_bridge) keeps an install
 * prompt that arrives earlier in window.pwaDeferredPrompt, which the bridge reads first.
 */
(function() {
    if (window.IARF_PWA && window.IARF_PWA.__bridgeVersion) return;

    var bridgeVersion = '1.1.0';
    var script = document.currentScript;
    // Pages from a cache may lack the attribute.
    var appName = (script && script.getAttribute('data-app-name')) || 'the app';
    var deferredPrompt = window.pwaDeferredPrompt || null;
    var installed = isStandalone();

    function isStandalone() {
        return !!(
            (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) ||
            window.navigator.standalone === true ||
            (document.referrer && document.referrer.indexOf('android-app://') !== -1)
        );
    }

    function getBrowserInfo() {
        var userAgent = navigator.userAgent || '';
        var platform = navigator.platform || '';
        var maxTouchPoints = navigator.maxTouchPoints || 0;
        var isIPadOS = platform === 'MacIntel' && maxTouchPoints > 1;
        var isIOS = /iPad|iPhone|iPod/.test(userAgent) || isIPadOS;
        var isAndroid = /Android/i.test(userAgent);
        var isFirefox = /Firefox|FxiOS/i.test(userAgent);
        var isFirefoxAndroid = isFirefox && isAndroid;
        var isFirefoxDesktop = isFirefox && !isAndroid && !isIOS;
        var isSafari = /Safari/i.test(userAgent)
            && !/Chrome|Chromium|CriOS|FxiOS|Firefox|Edg|OPR|SamsungBrowser|Android/i.test(userAgent);
        var isMacOS = /Mac/i.test(platform) && !isIOS;
        var isChromiumLike = /Chrome|Chromium|CriOS|Edg|OPR|SamsungBrowser/i.test(userAgent) && !isFirefox;

        return {
            isIOS: isIOS,
            isAndroid: isAndroid,
            isFirefox: isFirefox,
            isFirefoxAndroid: isFirefoxAndroid,
            isFirefoxDesktop: isFirefoxDesktop,
            isSafari: isSafari,
            isMacOS: isMacOS,
            isChromiumLike: isChromiumLike
        };
    }

    function getInstallInstructions() {
        var browser = getBrowserInfo();

        if (browser.isIOS) {
            return "To install this app on iPhone or iPad:\n\n1. Tap the Share button.\n2. Tap 'Add to Home Screen'.\n3. Open " + appName + " from the new Home Screen icon.";
        }

        if (browser.isFirefoxDesktop) {
            return "Firefox desktop does not currently support installing this site as a standalone app. You can still bookmark or pin this page in Firefox. For the app install experience, open this site in Chrome or Edge.";
        }

        if (browser.isFirefoxAndroid) {
            return "To install this app in Firefox for Android, open the browser menu and choose 'Install' or 'Add to Home screen'. If that option is not shown, use Chrome or Edge for the app install experience.";
        }

        if (browser.isSafari && browser.isMacOS) {
            return "To install this app in Safari on macOS, choose File > Add to Dock. If that option is unavailable, use Chrome or Edge for the install prompt.";
        }

        if (browser.isAndroid) {
            return "To install this app on Android, open your browser menu and choose 'Install app' or 'Add to Home screen'.";
        }

        if (browser.isChromiumLike) {
            return "If the install prompt does not open, use the install icon in the address bar or your browser menu and choose 'Install page as app'.";
        }

        return "To install this app, use your browser menu and choose 'Install App' or 'Add to Home Screen'. If your browser does not offer app install, use Chrome or Edge.";
    }

    function getInstallMode() {
        installed = installed || isStandalone();
        if (installed) return 'installed';
        if (deferredPrompt) return 'native';
        if (getBrowserInfo().isFirefoxDesktop) return 'unsupported';
        return 'manual';
    }

    function getInstallLabel() {
        return getInstallMode() === 'unsupported' ? 'Install Help' : 'Install App';
    }

    function getState() {
        installed = installed || isStandalone();
        return {
            isInstallable: !!deferredPrompt && !installed,
            isInstalled: !!installed,
            instructions: getInstallInstructions(),
            installLabel: getInstallLabel(),
            installMode: getInstallMode()
        };
    }

    function dispatch(name) {
        try {
            window.dispatchEvent(new CustomEvent(name, { detail: getState() }));
        } catch (error) {}
    }

    function setPrompt(event) {
        deferredPrompt = event;
        window.pwaDeferredPrompt = event;
        dispatch('iarf-pwa-installable');
    }

    function clearPrompt(markInstalled) {
        deferredPrompt = null;
        window.pwaDeferredPrompt = null;
        if (markInstalled) installed = true;
        dispatch(markInstalled ? 'iarf-pwa-installed' : 'iarf-pwa-installable');
    }

    function install() {
        installed = installed || isStandalone();
        if (installed) {
            return Promise.resolve({
                prompted: false,
                outcome: 'installed',
                installed: true,
                instructions: getInstallInstructions()
            });
        }

        var prompt = deferredPrompt || window.pwaDeferredPrompt;
        if (!prompt || typeof prompt.prompt !== 'function') {
            return Promise.resolve({
                prompted: false,
                outcome: 'unavailable',
                installed: false,
                instructions: getInstallInstructions()
            });
        }

        return Promise.resolve(prompt.prompt()).then(function() {
            var userChoice = prompt.userChoice && typeof prompt.userChoice.then === 'function'
                ? prompt.userChoice
                : Promise.resolve({ outcome: 'unknown' });

            return userChoice.catch(function() {
                return { outcome: 'unknown' };
            }).then(function(choice) {
                clearPrompt(false);
                return {
                    prompted: true,
                    outcome: choice && choice.outcome ? choice.outcome : 'unknown',
                    installed: isStandalone(),
                    instructions: getInstallInstructions()
                };
            });
        }).catch(function(error) {
            clearPrompt(false);
            throw error;
        });
    }

    window.IARF_PWA = {
        __bridgeVersion: bridgeVersion,
        getState: getState,
        isInstallable: function() { return getState().isInstallable; },
        isInstalled: function() { return getState().isInstalled; },
        getInstallInstructions: getInstallInstructions,
        install: install
    };

    window.addEventListener('beforeinstallprompt', function(event) {
        if (event && typeof event.preventDefault === 'function') {
            event.preventDefault();
        }
        setPrompt(event);
    });

    window.addEventListener('appinstalled', function() {
        clearPrompt(true);
    });

    var standaloneQuery = window.matchMedia && window.matchMedia('(display-mode: standalone)');
    if (standaloneQuery && typeof standaloneQuery.addEventListener === 'function') {
        standaloneQuery.addEventListener('change', function() {
            installed = isStandalone();
            dispatch(installed ? 'iarf-pwa-installed' : 'iarf-pwa-installable');
        });
    }
})();
