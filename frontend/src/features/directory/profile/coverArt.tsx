import React from 'react';
import type { CoverName } from './coverNames';

/** Drawn covers. Every colour is a CSS variable, so a site's own theme decides how they look. */

const WIDTH = 2400;
const HEIGHT = 600;
const tone = (name: string) => `var(--cover-${name})`;
const at = (value: number) => value.toFixed(1);

const wave = (height: (x: number) => number): string => {
    let path = '';
    for (let x = -30; x <= WIDTH + 30; x += 30) path += `${path ? 'L' : 'M'}${x} ${at(height(x))}`;
    return path;
};
const land = (height: (x: number) => number) =>
    `${wave(height)}L${WIDTH + 30} ${HEIGHT}L-30 ${HEIGHT}Z`;
const range = (count: number) => Array.from({ length: count }, (_, index) => index);

const Ground = ({ fill }: { fill: string }) => <rect width={WIDTH} height={HEIGHT} fill={fill} />;
const Fade = ({ id, from, to, down }: { id: string; from: string; to: string; down?: boolean }) => (
    <>
        <defs>
            <linearGradient id={id} x2={down ? 0 : 1} y2={down ? 1 : 0.4}>
                <stop stopColor={from} />
                <stop offset="1" stopColor={to} />
            </linearGradient>
        </defs>
        <Ground fill={`url(#${id})`} />
    </>
);

const currents = (id: string) => (
    <>
        <Fade id={id} from={tone('night')} to={tone('main')} />
        {range(46).map((index) => {
            const t = index / 45;
            return (
                <path
                    key={index}
                    d={wave(
                        (x) =>
                            90 +
                            t * 420 +
                            Math.sin(x / 380 + t * 2.6) * (70 - 60 * t) +
                            Math.sin(x / 910 - t * 3) * 110 * (0.35 + t),
                    )}
                    fill="none"
                    stroke={tone('pale')}
                    strokeOpacity={at(0.12 + 0.5 * Math.sin(t * Math.PI))}
                    strokeWidth="1.6"
                />
            );
        })}
    </>
);

const tide = () => (
    <>
        <Ground fill={tone('pale')} />
        {['soft', 'mid', 'main', 'deep', 'night'].map((name, index) => (
            <path
                key={name}
                d={land(
                    (x) =>
                        150 +
                        index * 92 +
                        Math.sin(x / (330 + index * 60) + index * 1.5) * (54 - index * 4) +
                        Math.sin(x / 1100 + index) * 40,
                )}
                fill={tone(name)}
            />
        ))}
    </>
);

const ORBITS: Array<[number, number, number, string, number]> = [
    [420, 330, 300, 'soft', 0.75],
    [820, 250, 360, 'mid', 0.45],
    [1330, 400, 430, 'main', 0.5],
    [1820, 210, 330, 'deep', 0.55],
    [2160, 420, 250, 'soft', 0.8],
];
const orbits = () => (
    <>
        <Ground fill={tone('mist')} />
        {ORBITS.map(([x, y, radius, name, opacity]) => (
            <g key={x}>
                <circle cx={x} cy={y} r={radius} fill={tone(name)} opacity={opacity} />
                {[1, 2, 3].map((ring) => (
                    <circle
                        key={ring}
                        cx={x}
                        cy={y}
                        r={radius + ring * 34}
                        fill="none"
                        stroke={tone(name)}
                        strokeOpacity={0.5 - ring * 0.12}
                        strokeWidth="2"
                    />
                ))}
            </g>
        ))}
    </>
);

const contourRing = (cx: number, cy: number, stretch: number, phase: number, ring: number) => {
    let path = '';
    for (let degrees = 0; degrees <= 360; degrees += 6) {
        const angle = (degrees * Math.PI) / 180;
        const radius =
            ring *
            30 *
            (1 +
                0.16 * Math.sin(2 * angle + phase) +
                0.1 * Math.sin(3 * angle + phase * 2 + ring * 0.05));
        path += `${path ? 'L' : 'M'}${at(cx + radius * stretch * Math.cos(angle))} ${at(cy + radius * Math.sin(angle))}`;
    }
    return `${path}Z`;
};
const contours = (id: string) => (
    <>
        <Fade id={id} from={tone('night')} to={tone('slate')} />
        {(
            [
                [640, 330, 1.5, 0.4],
                [1720, 250, 1.7, 2.1],
            ] as const
        ).flatMap(([cx, cy, stretch, phase]) =>
            range(23).map((index) => (
                <path
                    key={`${cx}-${index}`}
                    d={contourRing(cx, cy, stretch, phase, index + 1)}
                    fill="none"
                    stroke={tone('soft')}
                    strokeOpacity={(0.5 - (index + 1) * 0.017).toFixed(2)}
                    strokeWidth="1.7"
                />
            )),
        )}
    </>
);

const FOLDS = 'deep main mid soft main deep mid pale main night deep mid'.split(' ');
const folds = () => (
    <>
        <Ground fill={tone('night')} />
        {FOLDS.map((name, index) => {
            const left = index * 230 - 260;
            const width = 150 + ((index * 67) % 130);
            const lean = index % 2 ? 230 : -170;
            return (
                <path
                    key={left}
                    d={`M${left} 0H${left + width}L${left + width + lean} ${HEIGHT}H${left + lean}Z`}
                    fill={tone(name)}
                    opacity="0.82"
                />
            );
        })}
    </>
);

const reeds = (id: string) => (
    <>
        <Fade id={id} from={tone('mist')} to={tone('pale')} />
        {range(150).map((index) => {
            const x = index * 16.5 + Math.sin(index / 9) * 60;
            const bend = Math.sin(index / 14) * 70;
            const strong = index % 7 === 0;
            return (
                <path
                    key={index}
                    d={`M${at(x)} 0Q${at(x + bend)} 300 ${at(x + bend * 0.3)} 600`}
                    fill="none"
                    stroke={tone(strong ? 'night' : 'main')}
                    strokeOpacity={at(0.25 + 0.4 * Math.abs(Math.sin(index / 11)))}
                    strokeWidth={strong ? 3.4 : 1.7}
                />
            );
        })}
    </>
);

const MOSAIC_TONES = ['night', 'deep', 'main', 'mid', 'soft', 'pale', 'slate'];
const mosaic = () => {
    const size = 150;
    // A fixed seed: the same picture for everybody, every time.
    let seed = 7;
    const pick = (count: number) => {
        seed = (Math.imul(seed, 1103515245) + 12345) & 0x7fffffff;
        return Math.floor((seed / 0x7fffffff) * count) % count;
    };
    return range(64).map((index) => {
        const x = (index % 16) * size;
        const y = Math.floor(index / 16) * size;
        const back = MOSAIC_TONES[pick(7)];
        const drawn = MOSAIC_TONES[pick(7)];
        const front = drawn === back ? (back === 'pale' ? 'main' : 'pale') : drawn;
        const [right, low] = [x + size, y + size];
        const [corner, start, end] = [
            [`${x} ${y}`, `${right} ${y}`, `${x} ${low}`],
            [`${right} ${y}`, `${right} ${low}`, `${x} ${y}`],
            [`${right} ${low}`, `${x} ${low}`, `${right} ${y}`],
            [`${x} ${low}`, `${x} ${y}`, `${right} ${low}`],
        ][pick(4)];
        return (
            <g key={index}>
                <rect x={x} y={y} width={size + 0.5} height={size + 0.5} fill={tone(back)} />
                <path d={`M${corner}L${start}A${size} ${size} 0 0 1 ${end}Z`} fill={tone(front)} />
            </g>
        );
    });
};

const horizon = (id: string) => (
    <>
        <Fade id={id} from={tone('slate')} to={tone('soft')} down />
        <circle cx="1640" cy="455" r="150" fill="#fff" opacity="0.5" />
        {(
            [
                [430, 'mid', 0.5],
                [480, 'main', 0.65],
                [530, 'deep', 0.85],
            ] as const
        ).map(([level, name, opacity], index) => (
            <path
                key={name}
                d={land((x) => level + Math.sin(x / (520 + index * 170) + index * 2) * 26)}
                fill={tone(name)}
                opacity={opacity}
            />
        ))}
    </>
);

const COVERS: Record<CoverName, (id: string) => React.ReactNode> = {
    currents,
    tide,
    orbits,
    contours,
    folds,
    reeds,
    mosaic,
    horizon,
};

export const CoverArt = React.memo(function CoverArt({ name }: { name: CoverName }) {
    const id = React.useId();
    return (
        <svg viewBox={`0 0 ${WIDTH} ${HEIGHT}`} preserveAspectRatio="xMidYMid slice" aria-hidden>
            {COVERS[name](id)}
        </svg>
    );
});
