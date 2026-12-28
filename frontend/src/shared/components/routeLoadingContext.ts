import { createContext } from 'react';
import { RouteLoadingLifecycle } from './routeLoadingContract';

export const RouteLoadingLifecycleContext = createContext<RouteLoadingLifecycle | null>(null);
