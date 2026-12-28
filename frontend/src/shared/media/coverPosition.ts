export type CoverPosition = { x: number; y: number };

export const normalizeCoverPosition = (
    position?: Partial<CoverPosition> | null,
): CoverPosition => ({
    x:
        typeof position?.x === 'number' && Number.isFinite(position.x)
            ? Math.max(0, Math.min(100, position.x))
            : 50,
    y:
        typeof position?.y === 'number' && Number.isFinite(position.y)
            ? Math.max(0, Math.min(100, position.y))
            : 50,
});

export const coverObjectPosition = (position?: Partial<CoverPosition> | null) => {
    const { x, y } = normalizeCoverPosition(position);
    return `${x}% ${y}%`;
};
