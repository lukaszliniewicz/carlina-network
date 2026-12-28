/**
 * Description segments keep their place when one is cleared.
 *
 * Segments are rejoined with a newline. A cleared segment stays in the
 * array as an empty paragraph, so the segments after it keep their
 * positions instead of shifting up one row.
 */

/** The segments with one index replaced; earlier indexes never move. */
export function replaceDescriptionSegment(
    segments: string[],
    index: number,
    value: string,
): string[] {
    const length = Math.max(segments.length, index + 1);
    return Array.from({ length }, (_, segmentIndex) =>
        segmentIndex === index ? value : (segments[segmentIndex] ?? ''),
    );
}

/** Join segments without dropping empty ones, so positions are preserved. */
export function joinDescriptionSegments(segments: string[]): string {
    return segments.map((segment) => (segment.trim() ? segment : '<p></p>')).join('\n');
}
