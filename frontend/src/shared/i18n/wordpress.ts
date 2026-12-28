/** Vite bridge: all product chunks use WordPress's registered singleton. */
type HostI18n = {
    __: (text: string, domain?: string) => string;
    _x: (text: string, context: string, domain?: string) => string;
    _n: (single: string, plural: string, count: number, domain?: string) => string;
    _nx: (
        single: string,
        plural: string,
        count: number,
        context: string,
        domain?: string,
    ) => string;
    sprintf: (format: string, ...args: unknown[]) => string;
};
const host = () => (window as unknown as Window & { wp: { i18n: HostI18n } }).wp.i18n;
export const __: HostI18n['__'] = (...args) => host().__(...args);
export const _x: HostI18n['_x'] = (...args) => host()._x(...args);
export const _n: HostI18n['_n'] = (...args) => host()._n(...args);
export const _nx: HostI18n['_nx'] = (...args) => host()._nx(...args);
export const sprintf: HostI18n['sprintf'] = (...args) => host().sprintf(...args);
