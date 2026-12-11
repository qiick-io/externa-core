import { Link } from '@inertiajs/react';
import {
    ArrowDownRight,
    ArrowUpRight,
    ChevronRight,
    Minus,
} from 'lucide-react';
import { useId } from 'react';
import type { ReactNode } from 'react';
import { Card } from '@/components/ui/card';
import { cn } from '@/lib/utils';

/**
 * A change against the previous period. `direction` is what happened to the number;
 * `tone` is whether that is good news, which depends on the metric: fewer open
 * findings is good, fewer requests is neither.
 */
export type KpiDelta = {
    /** The signed change, e.g. "-2.2%" or "+2". */
    label: string;
    direction: 'up' | 'down' | 'flat';
    tone: 'good' | 'bad' | 'neutral';
};

/**
 * The delta for a KPI tile, or null when there is no previous period to compare with.
 * `isIncreaseGood` says what an increase means for this metric (more checks passing:
 * true; more exceptions: false; more requests: null, neither).
 */
export function kpiDeltaOf(
    value: number,
    previous: number | null,
    isIncreaseGood: boolean | null,
): KpiDelta | null {
    if (previous === null) {
        return null;
    }

    const change = value - previous;
    const label = changeLabelOf(change, previous);

    if (change === 0) {
        return { label, direction: 'flat', tone: 'neutral' };
    }

    const isIncrease = change > 0;

    return {
        label,
        direction: isIncrease ? 'up' : 'down',
        tone:
            isIncreaseGood === null
                ? 'neutral'
                : isIncrease === isIncreaseGood
                  ? 'good'
                  : 'bad',
    };
}

/**
 * The signed text of a change: a percentage of the previous value, or the absolute
 * change when the previous value is zero (a percentage of zero is meaningless).
 */
function changeLabelOf(change: number, previous: number): string {
    if (previous === 0) {
        return change === 0 ? '0' : `${change > 0 ? '+' : ''}${change}`;
    }

    const percent = (change / previous) * 100;

    return `${percent > 0 ? '+' : ''}${percent.toFixed(Math.abs(percent) < 10 ? 1 : 0)}%`;
}

const DELTA_ICON = { up: ArrowUpRight, down: ArrowDownRight, flat: Minus };

const DELTA_TONE_CLASS = {
    good: 'text-success',
    bad: 'text-destructive',
    neutral: 'text-muted-foreground',
};

/**
 * One key number of a dashboard row: label, large value, the change against the
 * previous period, one short secondary line, and optionally a 30-day `Sparkline` that
 * bleeds to the tile's edges. The arrow and the sign carry the direction, the colour
 * only adds whether it is good news, so colour never carries the reading alone.
 * A linked tile gives the reader one target for the records behind the number.
 */
export function KpiTile({
    label,
    value,
    delta,
    secondary,
    chart,
    href,
    className,
}: {
    label: string;
    /** The formatted value; a ratio may render its denominator muted ("25/41"). */
    value: ReactNode;
    delta?: KpiDelta | null;
    /** One short line: a breakdown, a comparison period or a scope. */
    secondary?: ReactNode;
    /** A `Sparkline` of the last 30 days; leave it out when there is no trend to show. */
    chart?: ReactNode;
    /** Destination filtered to the records this number represents. */
    href?: string;
    className?: string;
}) {
    const tileId = useId();
    const labelId = href ? `${tileId}-label` : undefined;
    const valueId = href ? `${tileId}-value` : undefined;
    const DeltaIcon = delta ? DELTA_ICON[delta.direction] : null;

    return (
        <Card
            className={cn(
                'gap-0 overflow-hidden py-0',
                href &&
                    'relative hover:bg-accent/50 has-[a:focus-visible]:outline-2 has-[a:focus-visible]:outline-offset-2 has-[a:focus-visible]:outline-ring',
                className,
            )}
        >
            {href ? (
                <Link
                    href={href}
                    aria-labelledby={`${labelId} ${valueId}`}
                    className="after:absolute after:inset-0 after:z-10 after:rounded-xl focus-visible:outline-hidden"
                >
                    <ChevronRight
                        className="absolute top-4 right-4 size-4 text-muted-foreground"
                        aria-hidden="true"
                    />
                </Link>
            ) : null}
            <div className="flex flex-col gap-1 p-4 pb-3">
                <div
                    id={labelId}
                    className={cn(
                        'text-sm text-muted-foreground',
                        href && 'pr-6',
                    )}
                >
                    {label}
                </div>
                <div className="flex flex-wrap items-baseline gap-x-2">
                    <div
                        id={valueId}
                        className="text-3xl font-semibold tracking-tight tabular-nums"
                    >
                        {value}
                    </div>
                    {delta && DeltaIcon ? (
                        <span
                            className={cn(
                                'inline-flex items-center gap-0.5 text-xs font-medium tabular-nums',
                                DELTA_TONE_CLASS[delta.tone],
                            )}
                        >
                            <DeltaIcon
                                className="size-3.5"
                                aria-hidden="true"
                            />
                            {delta.label}
                        </span>
                    ) : null}
                </div>
                {secondary ? (
                    <div className="text-xs text-muted-foreground">
                        {secondary}
                    </div>
                ) : null}
            </div>
            {chart ? <div className="mt-auto">{chart}</div> : null}
        </Card>
    );
}
