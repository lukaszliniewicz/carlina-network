/** The round number a chart of counts reaches up to; half of it is a whole number too. */
export const columnTop = (highest: number): number => {
    if (!(highest > 2)) return 2;
    const magnitude = 10 ** Math.floor(Math.log10(highest));
    const step = [1, 2, 3, 4, 5, 6, 8, 10].find((size) => size * magnitude >= highest) ?? 10;
    const top = step * magnitude;
    return top % 2 === 0 ? top : top + 1;
};

/** Which columns carry a label below, so that at most `most` stand side by side. */
export const labelledColumns = (count: number, most = 6): number[] => {
    if (count <= most) return Array.from({ length: count }, (_, index) => index);
    const step = Math.ceil((count - 1) / (most - 1));
    return Array.from({ length: Math.ceil(count / step) }, (_, index) => index * step);
};
