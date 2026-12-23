import { compact } from '@/components/finance/charts';
import { money, number } from '@/lib/format';
import { useEffect, useRef, useState } from 'react';
import './comparison-chart.css';

export type Measure = 'people' | 'money';

export interface FairLine {
    year: number;
    color: string;
    /** Position of the first value on the x axis; the rest follow one per day. */
    start: number;
    values: number[];
    /** The fair on sale now: drawn thicker, and its last value is today. */
    current: boolean;
}

export const show = (value: number, measure: Measure) => (measure === 'money' ? money.format(value) : number.format(value));

/** Value of a fair at a position: nothing before it opened, its final total after it ended. */
export function valueAt(line: FairLine, x: number): number | null {
    if (x < line.start) return null;
    const i = x - line.start;
    if (i < line.values.length) return line.values[i];
    return line.current ? null : line.values[line.values.length - 1];
}

function niceTicks(max: number): number[] {
    const raw = Math.max(1, max) / 4;
    const power = 10 ** Math.floor(Math.log10(raw));
    const step = Math.max(1, [1, 2, 2.5, 5, 10].map((s) => s * power).find((s) => s >= raw) ?? raw);
    return Array.from({ length: Math.ceil(Math.max(1, max) / step) + 1 }, (_, i) => i * step);
}

/**
 * Accumulated registrations or sales of each fair on a shared day axis, with a crosshair that reads every fair at once.
 */
export default function ComparisonChart({
    lines,
    measure,
    describe,
    axis,
    marker,
}: {
    lines: FairLine[];
    measure: Measure;
    /** Name of a position, e.g. "Día 30 de ventas". */
    describe: (x: number) => string;
    axis: (x: number) => string;
    /** Position of today in the current fair. */
    marker: number | null;
}) {
    const ref = useRef<HTMLDivElement>(null);
    const [width, setWidth] = useState(720);
    const [hover, setHover] = useState<number | null>(null);

    useEffect(() => {
        if (!ref.current) return;
        const observer = new ResizeObserver(([entry]) => setWidth(Math.max(280, Math.floor(entry.contentRect.width))));
        observer.observe(ref.current);
        return () => observer.disconnect();
    }, []);

    const height = 320;
    const pad = { top: 20, right: 44, bottom: 28, left: 52 };
    const innerW = width - pad.left - pad.right;
    const innerH = height - pad.top - pad.bottom;

    const min = Math.min(...lines.map((l) => l.start));
    const max = Math.max(...lines.map((l) => l.start + l.values.length - 1), min + 1);
    const ticks = niceTicks(Math.max(...lines.map((l) => l.values[l.values.length - 1])));
    const top = ticks[ticks.length - 1];
    const x = (v: number) => pad.left + ((v - min) / (max - min)) * innerW;
    const y = (v: number) => pad.top + innerH - (v / top) * innerH;

    const every = [7, 15, 30, 60, 90].find((s) => (max - min) / s <= innerW / 64) ?? 120;
    const days: number[] = [];
    for (let d = Math.ceil(min / every) * every; d <= max; d += every) days.push(d);

    // End labels, pushed apart when two fairs finish close together.
    const labels = lines
        .map((l) => ({ line: l, x: x(l.start + l.values.length - 1), y: y(l.values[l.values.length - 1]) }))
        .sort((a, b) => a.y - b.y);
    labels.forEach((l, i) => {
        const above = labels.slice(0, i).filter((o) => Math.abs(o.x - l.x) < 40);
        for (const o of above) if (l.y - o.y < 14) l.y = o.y + 14;
    });

    const pick = (clientX: number, target: Element) => {
        const rect = target.getBoundingClientRect();
        setHover(Math.min(max, Math.max(min, Math.round(min + ((clientX - rect.left) / rect.width) * (max - min)))));
    };
    const onKey = (e: React.KeyboardEvent) => {
        const step = { ArrowLeft: -1, ArrowRight: 1, PageUp: -10, PageDown: 10 }[e.key];
        if (e.key === 'Escape') setHover(null);
        if (!step) return;
        e.preventDefault();
        setHover(Math.min(max, Math.max(min, (hover ?? marker ?? min) + step)));
    };

    return (
        <div ref={ref} className="fair-lines relative">
            <ul className="mb-2 flex flex-wrap gap-x-4 gap-y-1 text-sm">
                {lines.map((l) => (
                    <li key={l.year} className="flex items-center gap-2">
                        <span className="w-5 rounded-full" style={{ background: l.color, height: l.current ? 4 : 2 }} aria-hidden />
                        {l.year}
                        {l.current && <span className="text-muted-foreground">(en venta)</span>}
                    </li>
                ))}
            </ul>
            <svg
                width={width}
                height={height}
                role="img"
                tabIndex={0}
                aria-label="Acumulado de cada feria por día. Usa las flechas para recorrerlo; los datos también están en la tabla."
                className="focus-visible:ring-ring rounded-md outline-none focus-visible:ring-2"
                onKeyDown={onKey}
                onBlur={() => setHover(null)}
            >
                {ticks.map((t) => (
                    <g key={t}>
                        <line x1={pad.left} x2={width - pad.right} y1={y(t)} y2={y(t)} className="stroke-border" />
                        <text x={pad.left - 8} y={y(t)} dy="0.32em" textAnchor="end" className="fill-muted-foreground text-[11px] tabular-nums">
                            {measure === 'money' ? compact.format(t) : number.format(t)}
                        </text>
                    </g>
                ))}
                {days.map((d) => (
                    <text key={d} x={x(d)} y={height - 8} textAnchor="middle" className="fill-muted-foreground text-[11px] tabular-nums">
                        {axis(d)}
                    </text>
                ))}
                {marker !== null && (
                    <g>
                        <line
                            x1={x(marker)}
                            x2={x(marker)}
                            y1={pad.top}
                            y2={pad.top + innerH}
                            className="stroke-muted-foreground"
                            strokeWidth={1.5}
                            strokeDasharray="6 4"
                        />
                        <text x={x(marker)} y={12} textAnchor="middle" className="fill-muted-foreground text-[11px]">
                            Hoy
                        </text>
                    </g>
                )}
                {[...lines].reverse().map((l) => (
                    <polyline
                        key={l.year}
                        fill="none"
                        stroke={l.color}
                        strokeWidth={l.current ? 3.5 : 2}
                        strokeLinejoin="round"
                        strokeLinecap="round"
                        points={l.values.map((v, i) => `${x(l.start + i)},${y(v)}`).join(' ')}
                    />
                ))}
                {labels.map((l) => (
                    <text key={l.line.year} x={l.x + 6} y={l.y} dy="0.32em" className="fill-foreground text-[12px] font-medium">
                        {l.line.year}
                    </text>
                ))}
                {hover !== null && (
                    <g>
                        <line x1={x(hover)} x2={x(hover)} y1={pad.top} y2={pad.top + innerH} className="stroke-foreground/50" />
                        {lines.map((l) => {
                            const v = valueAt(l, hover);
                            return v === null ? null : (
                                <circle key={l.year} cx={x(hover)} cy={y(v)} r={4.5} fill={l.color} className="stroke-background" strokeWidth={2} />
                            );
                        })}
                    </g>
                )}
                <rect
                    x={pad.left}
                    y={pad.top}
                    width={innerW}
                    height={innerH}
                    fill="transparent"
                    onPointerMove={(e) => pick(e.clientX, e.currentTarget)}
                    onPointerDown={(e) => pick(e.clientX, e.currentTarget)}
                    onPointerLeave={() => setHover(null)}
                />
            </svg>
            {hover !== null && (
                <div
                    role="status"
                    className="bg-popover text-popover-foreground pointer-events-none absolute top-10 z-10 min-w-40 rounded-md border px-3 py-2 text-xs shadow-md"
                    style={x(hover) > width / 2 ? { right: width - x(hover) + 12 } : { left: x(hover) + 12 }}
                >
                    <div className="mb-1 font-medium">{describe(hover)}</div>
                    {lines.map((l) => {
                        const v = valueAt(l, hover);
                        return (
                            <div key={l.year} className="flex items-center justify-between gap-4">
                                <span className="text-muted-foreground flex items-center gap-1.5">
                                    <span className="h-0.5 w-3 rounded-full" style={{ background: l.color }} aria-hidden />
                                    {l.year}
                                </span>
                                <span className="font-semibold tabular-nums">{v === null ? '—' : show(v, measure)}</span>
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
