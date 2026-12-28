/*
 * Network service worker registration and the update prompt outside the app.
 * Loaded with `defer` at the end of every page. The page passes the worker's URL
 * (data-service-worker-url) and whether the fallback update prompt may show here
 * (data-fallback-prompt: full app routes and posts that embed the app).
 *
 * The update rules here mirror usePWAUpdate in the React app (N-03): a worker
 * already waiting at document load is applied silently when the page is left,
 * an update arriving mid-session prompts once per build, and a dismissal is
 * remembered for that build in local storage. A page reloads only when the
 * member pressed Reload in it: a new worker claims every open tab, and another
 * tab may hold a half-written text. The storage key and
 * build-id protocol below are pinned to the app's by pwa-contract.test.mjs, so
 * the two prompts never disagree or both show.
 */
if ('serviceWorker' in navigator) {
    (function() {
        var script = document.currentScript;
        var serviceWorkerUrl = (script && script.getAttribute('data-service-worker-url')) || window.location.origin + '/service-worker.js';
        // The worker's folder is the site's root: `/` at the root of the domain, `/blog/` in a subdirectory.
        var serviceWorkerScope = new URL('./', serviceWorkerUrl).pathname;
        var refreshIcon = "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"1em\" height=\"1em\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\" focusable=\"false\" style=\"width:1em;height:1em;\"><path d=\"M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8\"/><path d=\"M21 3v5h-5\"/><path d=\"M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16\"/><path d=\"M8 16H3v5\"/></svg>";
        var closeIcon = "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"1em\" height=\"1em\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\" focusable=\"false\" style=\"width:1em;height:1em;\"><path d=\"M18 6 6 18\"/><path d=\"m6 6 12 12\"/></svg>";
        var shouldShowFallbackPrompt = !!script && script.getAttribute('data-fallback-prompt') === 'true';
        // The page passes the prompt's words, translated, in data-prompt-strings. English stands in for any it lacks.
        var promptStrings = {
            title: 'Update available',
            message: 'A fresh version is ready.',
            reload: 'Reload',
            later: 'Later',
            heading: 'Update Available',
            dismiss: 'Dismiss update notification'
        };
        try {
            var translatedStrings = JSON.parse((script && script.getAttribute('data-prompt-strings')) || '{}');
            Object.keys(promptStrings).forEach(function(key) {
                if (typeof translatedStrings[key] === 'string') promptStrings[key] = translatedStrings[key];
            });
        } catch (error) {
            // A page that passes no readable strings gets the English prompt.
        }
        var escapeHtml = function(text) {
            return String(text).replace(/[&<>"']/g, function(character) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[character];
            });
        };
        var pendingWorker = null;
        var pendingBuildId = null;
        var fallbackPromptTimer = null;
        var fallbackDomBuildId = null;
        var reloadRequested = false;
        var refreshing = false;

        var DISMISSED_BUILD_KEY = 'iarf-pwa-update-dismissed-build-v1';
        var BUILD_ID_REQUEST_TYPE = 'IARF_GET_BUILD_ID';
        var BUILD_ID_RESPONSE_TYPE = 'IARF_BUILD_ID';
        var silentWorkers = [];
        var buildIdCache = [];
        var presentedBuildIds = [];
        var buildIdRequestSequence = 0;

        function readDismissedBuild() {
            try {
                return window.localStorage.getItem(DISMISSED_BUILD_KEY);
            } catch (e) {
                return null;
            }
        }

        function rememberDismissedBuild(buildId) {
            if (!buildId) return;
            try {
                window.localStorage.setItem(DISMISSED_BUILD_KEY, buildId);
            } catch (e) {}
        }

        function markSilentWorker(worker) {
            if (worker && silentWorkers.indexOf(worker) === -1) {
                silentWorkers.push(worker);
            }
        }

        function skipWaitingSilently() {
            for (var i = 0; i < silentWorkers.length; i++) {
                try {
                    silentWorkers[i].postMessage({ type: 'SKIP_WAITING' });
                } catch (e) {}
            }
        }

        window.addEventListener('pagehide', skipWaitingSilently);

        function requestBuildId(worker, callback) {
            for (var i = 0; i < buildIdCache.length; i++) {
                if (buildIdCache[i].worker === worker) {
                    callback(buildIdCache[i].buildId);
                    return;
                }
            }

            var fallback = worker.scriptURL || 'unknown-worker';
            var finished = false;
            var timer = null;
            var channel = null;

            function finish(buildId) {
                if (finished) return;
                finished = true;
                if (timer !== null) window.clearTimeout(timer);
                if (channel) {
                    try { channel.port1.close(); } catch (e) {}
                }
                var resolved = buildId || fallback;
                buildIdCache.push({ worker: worker, buildId: resolved });
                callback(resolved);
            }

            if (typeof MessageChannel === 'undefined') {
                finish(fallback);
                return;
            }

            try {
                channel = new MessageChannel();
            } catch (e) {
                finish(fallback);
                return;
            }

            buildIdRequestSequence += 1;
            var requestId = 'iarf-pwa-build-' + Date.now() + '-' + buildIdRequestSequence;
            timer = window.setTimeout(function() { finish(fallback); }, 1500);
            channel.port1.onmessage = function(event) {
                var data = event.data || {};
                if (data.type === BUILD_ID_RESPONSE_TYPE &&
                    (data.requestId === requestId || data.requestId == null) &&
                    typeof data.buildId === 'string' && data.buildId) {
                    finish(data.buildId);
                }
            };

            try {
                worker.postMessage({ type: BUILD_ID_REQUEST_TYPE, requestId: requestId }, [channel.port2]);
            } catch (e) {
                finish(fallback);
            }
        }

        function activateUpdate(worker) {
            if (!worker || refreshing) return;
            if (worker.state === 'activated') {
                // Another tab already handed over to this worker.
                refreshing = true;
                window.location.reload();
                return;
            }
            reloadRequested = true;
            worker.postMessage({ type: 'SKIP_WAITING' });

            // Safety fallback reload in case statechange/controllerchange is missed
            window.setTimeout(function() {
                if (!refreshing) {
                    refreshing = true;
                    window.location.reload();
                }
            }, 4000);
        }

        function dispatchUpdateEvent(worker, isInitial) {
            window.IARF_PWA_WAITING_WORKER = worker;
            try {
                window.dispatchEvent(new CustomEvent('iarf-pwa-update-available', { detail: { worker: worker, initial: !!isInitial } }));
            } catch (e) {}
        }

        function shouldSuppressFallbackPrompt() {
            var path = window.location.pathname;
            var isCommunityTourPage = document.body.classList.contains('community-tour-active') ||
                                      !!document.getElementById('community-tour-root') ||
                                      path.indexOf('/tours/') === 0;

            return !shouldShowFallbackPrompt || isCommunityTourPage;
        }

        function scheduleFallbackPrompt() {
            if (fallbackPromptTimer) window.clearTimeout(fallbackPromptTimer);
            fallbackPromptTimer = window.setTimeout(function() {
                if (window.IARF_PWA_UPDATE_UI_READY || !pendingWorker || !pendingBuildId) return;
                if (fallbackDomBuildId === pendingBuildId) return;

                if (window.IARF_TOAST && typeof window.IARF_TOAST.show === 'function') {
                    fallbackDomBuildId = pendingBuildId;
                    window.IARF_TOAST.show({
                        id: 'pwa-update',
                        kind: 'info',
                        title: promptStrings.title,
                        message: promptStrings.message,
                        duration: null,
                        placement: 'top',
                        action: {
                            label: promptStrings.reload,
                            onClick: function() { activateUpdate(pendingWorker); }
                        },
                        secondaryAction: {
                            label: promptStrings.later,
                            onClick: function() {}
                        },
                        onDismiss: function() {
                            rememberDismissedBuild(pendingBuildId);
                            markSilentWorker(pendingWorker);
                            fallbackDomBuildId = null;
                        }
                    });
                    return;
                }

                fallbackDomBuildId = pendingBuildId;
                var wide = window.matchMedia && window.matchMedia('(min-width: 640px)').matches;
                var topOffset = wide ? '92px' : '72px';
                var toast = document.createElement('div');
                toast.className = 'iarf-network';
                toast.setAttribute('role', 'status');
                toast.style.cssText = 'position:fixed;top:calc(env(safe-area-inset-top, 0px) + ' + topOffset + ' + 0.5rem);' + (wide ? 'left:auto;right:1rem;width:min(24rem,calc(100vw - 2rem));' : 'left:1rem;right:1rem;') + 'z-index:10000;max-width:24rem;background:#fff;border-left:4px solid #246FBD;border-radius:0.5rem;padding:1rem;box-shadow:0 10px 25px -5px rgba(0,0,0,.1),0 8px 10px -6px rgba(0,0,0,.1);font-family:inherit;color:#111827;';
                toast.innerHTML = '<div style="display:flex;gap:.75rem;align-items:flex-start;"><div style="width:2.5rem;height:2.5rem;border-radius:9999px;background:#dbeafe;color:#246FBD;display:flex;align-items:center;justify-content:center;flex-shrink:0;">' + refreshIcon + '</div><div style="min-width:0;flex:1;"><div style="display:flex;align-items:flex-start;justify-content:space-between;gap:.75rem;"><h4 style="margin:0;font-size:.875rem;font-weight:700;line-height:1.25;">' + escapeHtml(promptStrings.heading) + '</h4><button type="button" data-iarf-update-dismiss aria-label="' + escapeHtml(promptStrings.dismiss) + '" style="background:transparent;border:0;padding:.25rem;margin:-.25rem;cursor:pointer;color:#6b7280;box-shadow:none;">' + closeIcon + '</button></div><p style="margin:.25rem 0 0;font-size:.875rem;color:#4b5563;line-height:1.35;">' + escapeHtml(promptStrings.message) + '</p><div style="display:flex;align-items:center;gap:.75rem;margin-top:.75rem;"><button type="button" data-iarf-update-reload style="display:inline-flex;align-items:center;gap:.5rem;border:0;border-radius:.375rem;background:#246FBD;color:#fff;padding:.5rem .75rem;font-size:.75rem;font-weight:700;cursor:pointer;">' + refreshIcon + escapeHtml(promptStrings.reload) + '</button><button type="button" data-iarf-update-later style="background:transparent;border:0;padding:0;color:#6b7280;font-size:.75rem;font-weight:600;cursor:pointer;box-shadow:none;">' + escapeHtml(promptStrings.later) + '</button></div></div></div>';

                var close = function(dismissed) {
                    if (dismissed) {
                        rememberDismissedBuild(pendingBuildId);
                        markSilentWorker(pendingWorker);
                    }
                    fallbackDomBuildId = null;
                    if (toast.parentNode) toast.parentNode.removeChild(toast);
                };

                toast.querySelector('[data-iarf-update-reload]').addEventListener('click', function() {
                    close(false);
                    activateUpdate(pendingWorker);
                });
                toast.querySelector('[data-iarf-update-dismiss]').addEventListener('click', function() { close(true); });
                toast.querySelector('[data-iarf-update-later]').addEventListener('click', function() { close(true); });
                document.body.appendChild(toast);
            }, 1500);
        }

        function showFallbackPrompt(worker, isInitial) {
            if (!worker) return;

            // A worker already waiting when this document loaded applies
            // silently at the next navigation, without asking (N-03).
            if (isInitial) {
                markSilentWorker(worker);
                dispatchUpdateEvent(worker, true);
                return;
            }

            if (!navigator.serviceWorker.controller) return;
            pendingWorker = worker;
            dispatchUpdateEvent(worker, false);

            requestBuildId(worker, function(buildId) {
                if (readDismissedBuild() === buildId) {
                    markSilentWorker(worker);
                    return;
                }
                if (presentedBuildIds.indexOf(buildId) !== -1) return;
                presentedBuildIds.push(buildId);
                pendingBuildId = buildId;

                // Do not paint the global PHP fallback UI over React-owned or fullscreen app surfaces.
                if (shouldSuppressFallbackPrompt()) return;
                scheduleFallbackPrompt();
            });
        }

        navigator.serviceWorker.addEventListener('controllerchange', function() {
            if (!reloadRequested || !navigator.serviceWorker.controller || refreshing) return;

            var controller = navigator.serviceWorker.controller;
            var reloadPage = function() {
                if (!refreshing) {
                    refreshing = true;
                    window.location.reload();
                }
            };

            if (controller.state === 'activated') {
                reloadPage();
            } else {
                controller.addEventListener('statechange', function handleState() {
                    if (controller.state === 'activated') {
                        controller.removeEventListener('statechange', handleState);
                        reloadPage();
                    }
                });
            }
        });

        window.addEventListener('load', function() {
            navigator.serviceWorker.getRegistration(serviceWorkerScope)
                .then(function(existingRegistration) {
                    // Keep the same script URL across reloads, including legacy version queries.
                    // A different query installs another worker even when its bytes are identical.
                    var worker = existingRegistration && (existingRegistration.installing || existingRegistration.waiting || existingRegistration.active);
                    if (worker) {
                        var existingUrl = new URL(worker.scriptURL);
                        var targetUrl = new URL(serviceWorkerUrl);
                        if (existingUrl.origin === targetUrl.origin && existingUrl.pathname === targetUrl.pathname) {
                            serviceWorkerUrl = worker.scriptURL;
                        }
                    }

                    // Bypass the HTTP cache so a stable URL still picks up every deployment.
                    return navigator.serviceWorker.register(serviceWorkerUrl, { scope: serviceWorkerScope, updateViaCache: 'none' });
                })
                .then(function(reg) {
                    console.log('SW Registered', reg);

                    if (reg.waiting) {
                        showFallbackPrompt(reg.waiting, true);
                    }

                    reg.addEventListener('updatefound', function() {
                        var worker = reg.installing;
                        if (!worker) return;
                        worker.addEventListener('statechange', function() {
                            if (worker.state === 'installed') {
                                showFallbackPrompt(worker, false);
                            }
                        });
                    });

                    var lastUpdateCheck = 0;
                    var checkForUpdate = function() {
                        var now = Date.now();
                        if (now - lastUpdateCheck < 60000) return;
                        lastUpdateCheck = now;
                        reg.update().catch(function(err) {
                            console.warn('SW Update Check Failed', err);
                        });
                    };

                    checkForUpdate();
                    window.addEventListener('focus', checkForUpdate);
                    document.addEventListener('visibilitychange', function() {
                        if (document.visibilityState === 'visible') {
                            checkForUpdate();
                        }
                    });
                })
                .catch(err => console.error('SW Registration Failed', err));
        });
    })();
}
