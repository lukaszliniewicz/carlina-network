// The whole event form modal, as the template prints it with its PHP tags removed, so that a
// behaviour test saves and reads the same controls a member sees. Printed labels are dropped with
// the PHP that prints them; the tests look at controls, not at the words.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const calendarRoot = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..', '..' );

export function eventFormPage() {
	const template = fs.readFileSync(
		path.join( calendarRoot, 'includes/templates/event-form.php' ),
		'utf8'
	);
	return template.replace( /<\?php[\s\S]*?\?>/g, '' );
}
