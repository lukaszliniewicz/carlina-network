import fs from 'node:fs';
import { compile } from 'sass';

// Contracts inspect emitted CSS, not the authoring syntax or repetition count.
export function readAppearanceSource(file) {
    if (!file.endsWith('.scss')) return fs.readFileSync(file, 'utf8');
    return compile(file, { style: 'expanded' }).css.replace(
        /\[(data-iarf-(?:appearance|mode))=(v1|dark|light)\]/g,
        "[$1='$2']",
    );
}
