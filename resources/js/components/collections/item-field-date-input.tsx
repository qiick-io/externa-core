import { CalendarIcon } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

import {
    toDateInputValue,
    toDatetimeLocalValue,
    toTimeInputValue,
} from '@/components/collections/item-field-choice-inputs';
import { TimePicker } from '@/components/admin/time-picker';
import { Button } from '@/components/ui/button';
import { Calendar } from '@/components/ui/calendar';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { fieldControlHeight } from '@/lib/field-control-chrome';
import { parsePickerTime } from '@/lib/collection-field-types/parsers';
import { formatDateTime } from '@/lib/format';
import { cn } from '@/lib/utils';

type DateMode = 'date' | 'time' | 'datetime';

type DefaultValue =
    | string
    | number
    | boolean
    | string[]
    | number[]
    | Array<Record<string, unknown>>
    | Record<string, unknown>
    | null;

function pad(part: number): string {
    return String(part).padStart(2, '0');
}

function initialWire(
    mode: DateMode,
    defaultValue: DefaultValue,
    includeSeconds: boolean,
): string {
    if (mode === 'date') {
        return toDateInputValue(defaultValue);
    }

    if (mode === 'time') {
        return toTimeInputValue(defaultValue, includeSeconds);
    }

    return toDatetimeLocalValue(defaultValue, includeSeconds);
}

function parseWireDate(wire: string, mode: DateMode): Date | undefined {
    if (!wire) {
        return undefined;
    }

    if (mode === 'time') {
        const [hours, minutes, seconds = '0'] = wire.split(':');
        const next = new Date();
        next.setHours(
            Number(hours) || 0,
            Number(minutes) || 0,
            Number(seconds) || 0,
            0,
        );

        return Number.isNaN(next.getTime()) ? undefined : next;
    }

    const normalized =
        mode === 'date'
            ? `${wire}T00:00:00`
            : wire.length === 16
              ? `${wire}:00`
              : wire;
    const next = new Date(normalized);

    return Number.isNaN(next.getTime()) ? undefined : next;
}

function toWire(date: Date, mode: DateMode, includeSeconds: boolean): string {
    const ymd = `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
    const hm = `${pad(date.getHours())}:${pad(date.getMinutes())}`;
    const hms = includeSeconds ? `${hm}:${pad(date.getSeconds())}` : hm;

    if (mode === 'date') {
        return ymd;
    }

    if (mode === 'time') {
        return hms;
    }

    return `${ymd}T${hms}`;
}

function formatDisplay(
    date: Date,
    mode: DateMode,
    includeSeconds: boolean,
): string {
    if (mode === 'date') {
        return formatDateTime(date, {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
        });
    }

    if (mode === 'time') {
        return formatDateTime(date, {
            hour: '2-digit',
            minute: '2-digit',
            second: includeSeconds ? '2-digit' : undefined,
            hour12: false,
        });
    }

    return formatDateTime(date, {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        second: includeSeconds ? '2-digit' : undefined,
        hour12: false,
    });
}

function timePartFromDate(date: Date, includeSeconds: boolean): string {
    const hm = `${pad(date.getHours())}:${pad(date.getMinutes())}`;

    return includeSeconds ? `${hm}:${pad(date.getSeconds())}` : hm;
}

function applyTimeToDate(
    base: Date,
    timeValue: string,
    includeSeconds: boolean,
): Date {
    const [hours, minutes, seconds = '0'] = timeValue.split(':');
    const next = new Date(base);
    next.setHours(
        Number(hours) || 0,
        Number(minutes) || 0,
        includeSeconds ? Number(seconds) || 0 : 0,
        0,
    );

    return next;
}

/** Preserve the stored clock precision and notify the surrounding item form on edits. */
export function DateFieldInput({
    id,
    name,
    mode,
    includeSeconds,
    defaultValue,
    readonly,
    hasError,
}: {
    id: string;
    name: string;
    mode: DateMode;
    includeSeconds: boolean;
    defaultValue: DefaultValue;
    readonly: boolean;
    hasError?: boolean;
}) {
    const { t } = useTranslation();
    const [wire, setWire] = useState(() =>
        initialWire(mode, defaultValue, includeSeconds),
    );
    const [open, setOpen] = useState(false);
    const [timeDraft, setTimeDraft] = useState<string | null>(null);
    const hiddenRef = useRef<HTMLInputElement>(null);

    const selected = parseWireDate(wire, mode);

    const syncHidden = (next: string): void => {
        setWire(next);

        if (!hiddenRef.current) {
            return;
        }

        hiddenRef.current.value = next;
        hiddenRef.current.dispatchEvent(new Event('input', { bubbles: true }));
    };

    const commitDate = (next: Date | undefined): void => {
        setTimeDraft(null);
        syncHidden(next ? toWire(next, mode, includeSeconds) : '');
    };

    const updateTime = (draft: string) => {
        const time = draft === '' ? '' : parsePickerTime(draft, includeSeconds);
        setTimeDraft(time === null ? draft : null);

        if (time === null) {
            return;
        }

        if (mode === 'time') {
            syncHidden(time);
        } else if (selected) {
            commitDate(applyTimeToDate(selected, time, includeSeconds));
        }
    };

    if (mode === 'time') {
        return (
            <div className="relative w-full">
                <TimePicker
                    id={id}
                    label={t('datePicker.timeLabel')}
                    isLabelHidden
                    hasSeconds={includeSeconds}
                    value={timeDraft ?? wire}
                    readOnly={readonly}
                    hasError={hasError}
                    onChange={updateTime}
                />
                <input ref={hiddenRef} type="hidden" name={name} value={wire} />
            </div>
        );
    }

    return (
        <div className="w-full">
            <Popover open={open} onOpenChange={setOpen}>
                <PopoverTrigger asChild>
                    <Button
                        type="button"
                        id={id}
                        variant="outline"
                        disabled={readonly}
                        aria-invalid={hasError}
                        className={cn(
                            fieldControlHeight,
                            'w-full justify-between font-normal',
                            !selected && 'text-muted-foreground',
                            readonly &&
                                'disabled:cursor-default disabled:bg-muted/50 disabled:opacity-100',
                        )}
                    >
                        <span className="truncate">
                            {selected
                                ? formatDisplay(selected, mode, includeSeconds)
                                : mode === 'date'
                                  ? t('collections.items.date.pickDate')
                                  : t('collections.items.date.pickDateTime')}
                        </span>
                        <CalendarIcon className="size-4 shrink-0 opacity-50" />
                    </Button>
                </PopoverTrigger>
                <PopoverContent
                    className="w-auto overflow-hidden p-0"
                    align="start"
                >
                    <Calendar
                        mode="single"
                        selected={selected}
                        defaultMonth={selected}
                        onSelect={(next) => {
                            if (!next) {
                                commitDate(undefined);

                                return;
                            }

                            if (mode === 'datetime' && selected) {
                                next = applyTimeToDate(
                                    next,
                                    timePartFromDate(selected, includeSeconds),
                                    includeSeconds,
                                );
                            } else if (mode === 'datetime' && !selected) {
                                next.setHours(0, 0, 0, 0);
                            }

                            commitDate(next);

                            if (mode === 'date') {
                                setOpen(false);
                            }
                        }}
                    />
                    {mode === 'datetime' ? (
                        <div className="border-t p-3">
                            <TimePicker
                                label={t('datePicker.timeLabel')}
                                hasSeconds={includeSeconds}
                                value={
                                    timeDraft ??
                                    (selected
                                        ? timePartFromDate(
                                              selected,
                                              includeSeconds,
                                          )
                                        : '')
                                }
                                disabled={readonly || !selected}
                                onChange={updateTime}
                            />
                        </div>
                    ) : null}
                    {wire ? (
                        <div className="border-t p-2">
                            <Button
                                type="button"
                                variant="ghost"
                                className="w-full"
                                disabled={readonly}
                                onClick={() => {
                                    commitDate(undefined);
                                    setOpen(false);
                                }}
                            >
                                {t('common.clear')}
                            </Button>
                        </div>
                    ) : null}
                </PopoverContent>
            </Popover>
            <input ref={hiddenRef} type="hidden" name={name} value={wire} />
        </div>
    );
}
