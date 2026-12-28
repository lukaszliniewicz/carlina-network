import { useEffect, useId, useState } from 'react';
import { __ } from '../i18n/wordpress';
import type {} from './boundary';

/** One origin preference; a compatible document host supplies its own control. */
export default function AppearanceControl() {
    const id = useId();
    const runtime = window.IARFAppearanceV1;
    const compatible =
        runtime?.version?.split('.')[0] === '1' &&
        typeof runtime.getState === 'function' &&
        typeof runtime.subscribe === 'function' &&
        typeof runtime.setPreference === 'function';
    const [state, setState] = useState(() => (compatible ? runtime.getState() : null));
    useEffect(() => (compatible ? runtime.subscribe(setState) : undefined), [compatible, runtime]);
    if (compatible && runtime.scope === 'document') return null;
    const labels = {
        system: __('System', 'iarf-network'),
        light: __('Light', 'iarf-network'),
        dark: __('Dark', 'iarf-network'),
    };
    return (
        <details
            className="iarf-appearance-control"
            data-iarf-appearance="v1"
            data-iarf-product="network"
            onKeyDown={(event) => {
                if (event.key === 'Escape') {
                    event.currentTarget.open = false;
                    event.currentTarget.querySelector('summary')?.focus();
                    event.stopPropagation();
                }
            }}
        >
            <summary>
                <span aria-hidden="true">◐</span>
                <span>{__('Appearance', 'iarf-network')}</span>
            </summary>
            <div className="iarf-appearance-panel">
                <fieldset disabled={!state} aria-describedby={`${id}-status`}>
                    <legend>{__('Appearance', 'iarf-network')}</legend>
                    {(['system', 'light', 'dark'] as const).map((value) => (
                        <label key={value}>
                            <input
                                type="radio"
                                name={id}
                                value={value}
                                checked={(state?.preference ?? 'system') === value}
                                onChange={() => {
                                    if (compatible) runtime.setPreference(value);
                                }}
                            />
                            <span>{labels[value]}</span>
                        </label>
                    ))}
                </fieldset>
                <p id={`${id}-status`} className="iarf-appearance-status" aria-live="polite">
                    {!state
                        ? __(
                              'Appearance follows your system when the controls are unavailable.',
                              'iarf-network',
                          )
                        : state.mode === 'dark'
                          ? __('Currently dark.', 'iarf-network')
                          : __('Currently light.', 'iarf-network')}
                    {state?.persistence === 'consent-required' && (
                        <span>
                            {__(
                                'For this visit only. Allow Usability & UI Preferences cookies to remember your choice.',
                                'iarf-network',
                            )}
                        </span>
                    )}
                    {state?.persistence === 'unavailable' && (
                        <span>
                            {__(
                                'For this visit only. Browser storage is unavailable.',
                                'iarf-network',
                            )}
                        </span>
                    )}
                </p>
            </div>
        </details>
    );
}
