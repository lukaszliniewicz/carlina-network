import test from 'node:test';
import assert from 'node:assert/strict';
import { calendarLocaleCode } from '../src/js/modules/views/calendar-locale.mjs';

test( 'the FullCalendar code is the primary subtag of the page locale, in lowercase', () => {
	assert.equal( calendarLocaleCode( 'de_DE' ), 'de' );
	assert.equal( calendarLocaleCode( 'pl-PL' ), 'pl' );
	assert.equal( calendarLocaleCode( 'fr' ), 'fr' );
	assert.equal( calendarLocaleCode( 'EN_gb' ), 'en' );
	assert.equal( calendarLocaleCode( 'zh_Hant_TW' ), 'zh' );
} );

test( 'a value that is not a plain language code gives no code', () => {
	assert.equal( calendarLocaleCode( '' ), '' );
	assert.equal( calendarLocaleCode( undefined ), '' );
	assert.equal( calendarLocaleCode( '../de' ), '' );
	assert.equal( calendarLocaleCode( 'x' ), '' );
	assert.equal( calendarLocaleCode( 'toolongcodeeeeee' ), '' );
} );
