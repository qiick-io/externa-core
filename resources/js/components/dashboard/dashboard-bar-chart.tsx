import { Bar, BarChart, CartesianGrid, XAxis, YAxis } from 'recharts';
import { useTranslation } from 'react-i18next';
import { CardTableScroll } from '@/components/layout/card-table-scroll';
import {
    ChartContainer,
    ChartTooltip,
    ChartTooltipContent,
} from '@/components/ui/chart';
import type { ChartConfig } from '@/components/ui/chart';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatNumber } from '@/lib/format';

/**
 * One-series bar chart on the shadcn ChartContainer: theme-coloured bars and the chart
 * tooltip (ChartTooltipContent) instead of recharts' default one. `data` rows carry a
 * `count` and the category under `categoryKey`. A textual summary table sits under the
 * chart so the series stays available without relying on the canvas alone (KI-08).
 */
export function DashboardBarChart({
    data,
    categoryKey,
    label,
    summaryTitle,
    color,
    tickFormatter,
}: {
    data: Array<Record<string, unknown>>;
    categoryKey: string;
    label: string;
    /** Distinct summary-region name (card title); falls back to `label`. */
    summaryTitle?: string;
    color: string;
    tickFormatter?: (value: string) => string;
}) {
    const { t } = useTranslation();
    const chartConfig = { count: { label, color } } satisfies ChartConfig;
    const summaryName = summaryTitle || label || t('dashboard.chartCount');

    return (
        <div className="flex h-full min-h-0 w-full flex-col gap-3">
            <ChartContainer
                config={chartConfig}
                className="aspect-auto min-h-0 w-full flex-1"
            >
                <BarChart data={data} accessibilityLayer>
                    <CartesianGrid vertical={false} />
                    <XAxis
                        dataKey={categoryKey}
                        tickLine={false}
                        axisLine={false}
                        tickMargin={8}
                        tickFormatter={tickFormatter}
                    />
                    <YAxis
                        allowDecimals={false}
                        tickLine={false}
                        axisLine={false}
                        width={32}
                    />
                    <ChartTooltip
                        cursor={false}
                        content={<ChartTooltipContent />}
                    />
                    <Bar dataKey="count" fill="var(--color-count)" radius={4} />
                </BarChart>
            </ChartContainer>
            <CardTableScroll
                label={t('dashboard.chartDataSummaryNamed', {
                    label: summaryName,
                })}
                data-test="dashboard-chart-summary"
                className="max-h-28 shrink-0 rounded-md border"
            >
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>
                                {t('dashboard.chartCategory')}
                            </TableHead>
                            <TableHead className="w-[6rem] text-right tabular-nums">
                                {label || t('dashboard.chartCount')}
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody className="[&_td]:h-10">
                        {data.map((row, rowIndex) => {
                            const categoryRaw = row[categoryKey];
                            const categoryText =
                                typeof categoryRaw === 'string' ||
                                typeof categoryRaw === 'number'
                                    ? String(categoryRaw)
                                    : '';
                            const displayCategory = tickFormatter
                                ? tickFormatter(categoryText)
                                : categoryText;
                            const countRaw = row.count;
                            const countText =
                                typeof countRaw === 'number'
                                    ? formatNumber(countRaw)
                                    : typeof countRaw === 'string'
                                      ? countRaw
                                      : '';

                            return (
                                <TableRow key={`${categoryText}-${rowIndex}`}>
                                    <TableCell className="max-w-0 truncate">
                                        {displayCategory}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {countText}
                                    </TableCell>
                                </TableRow>
                            );
                        })}
                    </TableBody>
                </Table>
            </CardTableScroll>
        </div>
    );
}
