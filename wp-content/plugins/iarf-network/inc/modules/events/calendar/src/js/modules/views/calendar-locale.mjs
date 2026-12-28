/**
 * The FullCalendar locale code for a page language: its primary subtag in lowercase.
 *
 * @param {string} locale A WordPress locale or language tag, such as `de_DE` or `pl-PL`.
 * @return {string} The code, or an empty string when the value is not a plain language code.
 */
export function calendarLocaleCode( locale ) {
	const primary = String( locale || '' )
		.split( /[-_]/ )[ 0 ]
		.toLowerCase();
	return /^[a-z]{2,8}$/.test( primary ) ? primary : '';
}
