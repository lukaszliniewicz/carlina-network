/**
 * Inline browser-test bridge for the WordPress i18n singleton.
 *
 * Embedded in fixture pages inside template literals, so it must stay a plain
 * script string with no imports. Existing `window.wp` properties survive.
 */
export const wpI18nStubScript =
    'window.wp=window.wp||{};' +
    'window.wp.i18n={' +
    '__:(text)=>text,' +
    '_x:(text)=>text,' +
    '_n:(single,plural,count)=>count===1?single:plural,' +
    '_nx:(single,plural,count)=>count===1?single:plural,' +
    'sprintf:(format,...args)=>{' +
    'let next=0;' +
    'return String(format).replace(/%(?:(\\d+)\\$)?([%sdf])/g,(match,position,type)=>{' +
    'if(type==="%")return "%";' +
    'const index=position?Number(position)-1:next++;' +
    'const value=args[index];' +
    'if(type==="d")return String(Math.trunc(Number(value))||0);' +
    'if(type==="f")return String(Number(value)||0);' +
    'return String(value??"");' +
    '});' +
    '}' +
    '};';

/**
 * Installs the same bridge on a Node global so tests that import translated
 * modules directly can call them outside a browser fixture.
 */
export function installWpI18nStub() {
    const host = (globalThis.window = globalThis.window || {});
    new Function('window', wpI18nStubScript)(host);
    return host.wp.i18n;
}
