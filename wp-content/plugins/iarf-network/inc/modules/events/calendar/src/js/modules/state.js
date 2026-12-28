/**
 * Centralized state management for the calendar application.
 */

const state = {
	container: null,
	currentView: 'list',
	currentMode: 'normal',
	currentMonth: new Date(),
	currentMonthAnchor: '',
	events: [],
	eventLoadRequestId: 0,
	eventLoadController: null,
	allCategories: [],
	allOrganisers: [],
	preset: '',
	embedded: false,
	worship: {
		preset: '',
		embedded: false,
		filters: {
			search: '',
			type: '',
			region: '',
			country: '',
			language: '',
			organisation: '',
			community: '',
			offering: '',
		},
		state: {
			date: '',
			mode: 'list',
			timezone: 'browser_detected',
		},
		truncated: false,
		listHasMore: false,
	},
	filters: {
		categories: [],
		organisers: [],
		search: '',
		upcoming: true,
	},
	displayTimezone: 'browser_detected',
	detectedTimezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
	locale: ( window.iarf_cal_data && window.iarf_cal_data.locale ) || 'en-US',
	timezones: ( window.iarf_cal_data && window.iarf_cal_data.timezones ) || [],
	atts: {},
	designOptions: ( window.iarf_cal_data &&
		window.iarf_cal_data.design_options ) || {
		title_link_only: false,
		time_options: [ 'dropdown', 'local', 'utc' ],
		first_day: 0,
	},
};

export default state;
