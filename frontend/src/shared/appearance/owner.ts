import { createContext, use } from 'react';
import type { LocaleContext } from './boundary';
export interface OwnerContext {
    owner: HTMLElement | null;
    localeContext?: LocaleContext;
}
export const AppearanceContext = createContext<OwnerContext>({ owner: null });
export const useAppearanceOwner = () => use(AppearanceContext);
