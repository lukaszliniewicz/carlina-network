/** What PHP tells the page about this site and reader. */
export const settings = window.IARF_Settings || {};

export const ROOT = settings.app_root || '/network';
export const REGISTER_URL = settings.register_url || '/register';
