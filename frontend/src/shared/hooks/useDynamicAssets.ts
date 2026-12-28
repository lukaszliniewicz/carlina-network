import { useEffect } from 'react';

const cssAssetRefs = new Map<
    string,
    { count: number; link: HTMLLinkElement; ownsElement: boolean }
>();

export interface DynamicAsset {
    id: string | number;
    src: string;
}

export interface DynamicScriptAsset {
    id: string | number;
    src?: string;
    inline?: string;
}

export interface DynamicAssets {
    css?: DynamicAsset[];
    js?: DynamicScriptAsset[];
}

export default function useDynamicAssets(assets?: DynamicAssets | null): void {
    useEffect(() => {
        if (!assets) return;

        // Load Styles
        const activeStyleIds: string[] = [];
        assets.css?.forEach((style) => {
            const id = `css-${style.id}`;
            let entry = cssAssetRefs.get(id);

            if (!entry) {
                let link = document.getElementById(id) as HTMLLinkElement | null;
                const ownsElement = !link;

                if (!link) {
                    link = document.createElement('link');
                    link.id = id;
                    link.rel = 'stylesheet';
                    link.href = style.src;
                    document.head.appendChild(link);
                }

                entry = { count: 0, link, ownsElement };
                cssAssetRefs.set(id, entry);
            }

            entry.count += 1;
            activeStyleIds.push(id);
        });

        // Load Scripts Sequentially
        const loadScripts = async () => {
            if (!assets.js) return;
            for (const script of assets.js) {
                // Inline Script
                if (script.inline) {
                    const existing = document.getElementById(`js-${script.id}`);
                    if (existing) continue;

                    const s = document.createElement('script');
                    s.id = `js-${script.id}`;
                    s.text = script.inline;
                    document.body.appendChild(s);
                    continue;
                }
                // External file, unless the page already has it: WordPress names its own `<handle>-js`.
                if (
                    !document.getElementById(`js-${script.id}`) &&
                    !document.getElementById(`${script.id}-js`)
                ) {
                    await new Promise<void>((resolve) => {
                        const s = document.createElement('script');
                        s.id = `js-${script.id}`;
                        s.src = script.src || '';
                        s.async = false; // Maintain order
                        s.onload = () => resolve();
                        s.onerror = () => resolve(); // Continue even if one fails
                        document.body.appendChild(s);
                    });
                }
            }
            // Wake up jQuery plugins
            if (window.jQuery) window.jQuery(document).trigger('post-load');
        };

        loadScripts();

        // Cleanup CSS on unmount once no mounted surface still needs it.
        return () => {
            activeStyleIds.forEach((id) => {
                const entry = cssAssetRefs.get(id);
                if (!entry) return;

                entry.count -= 1;
                if (entry.count > 0) return;

                if (entry.ownsElement && entry.link?.parentNode) {
                    entry.link.parentNode.removeChild(entry.link);
                }
                cssAssetRefs.delete(id);
            });
        };
    }, [assets]);
}
