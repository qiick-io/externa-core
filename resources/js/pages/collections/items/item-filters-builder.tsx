import { Filter, Plus, X } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Trans, useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    countActiveFilterRules,
    emptyFilterRule,
    isFilterableFieldType,
    operatorNeedsValue,
    FILTER_OPERATORS,
} from '@/lib/item-list-filters';
import type { FilterOperator, FilterRule } from '@/lib/item-list-filters';
import type { CollectionFieldRow } from '@/types';

type ItemFiltersBuilderProps = {
    fields: CollectionFieldRow[];
    rules: FilterRule[];
    onChange: (rules: FilterRule[]) => void;
    onApply: () => void;
    onClear: () => void;
    showHasDraft?: boolean;
    hasDraft?: boolean;
    onHasDraftChange?: (value: boolean) => void;
    showInReview?: boolean;
    inReview?: boolean;
    onInReviewChange?: (value: boolean) => void;
};

/**
 * Popover filter builder for collection items list (AND multi-field).
 */
export function ItemFiltersBuilder({
    fields,
    rules,
    onChange,
    onApply,
    onClear,
    showHasDraft = false,
    hasDraft = false,
    onHasDraftChange,
    showInReview = false,
    inReview = false,
    onInReviewChange,
}: ItemFiltersBuilderProps) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);

    const filterableFields = useMemo(
        () => fields.filter((field) => isFilterableFieldType(field.type)),
        [fields],
    );

    const statusActiveCount =
        (showHasDraft && hasDraft ? 1 : 0) + (showInReview && inReview ? 1 : 0);
    const activeCount = countActiveFilterRules(rules) + statusActiveCount;
    const showStatusFilters = showHasDraft || showInReview;

    const updateRule = (id: string, patch: Partial<FilterRule>): void => {
        onChange(
            rules.map((rule) =>
                rule.id === id ? { ...rule, ...patch } : rule,
            ),
        );
    };

    const removeRule = (id: string): void => {
        onChange(rules.filter((rule) => rule.id !== id));
    };

    const addRule = (): void => {
        const defaultField = filterableFields[0]?.name ?? '';
        onChange([...rules, emptyFilterRule(defaultField)]);
    };

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    aria-label={t('a11y.filters')}
                >
                    <Filter className="size-4" />
                    {t('a11y.filters')}
                    {activeCount > 0 ? (
                        <Badge className="min-w-5 rounded-full px-1.5 tabular-nums">
                            {activeCount}
                        </Badge>
                    ) : null}
                </Button>
            </PopoverTrigger>
            <PopoverContent
                className="w-[min(100vw-2rem,28rem)] space-y-3 p-3"
                align="start"
            >
                <div className="flex items-center justify-between gap-2">
                    <p className="text-sm font-medium">{t('a11y.filters')}</p>
                    {activeCount > 0 ? (
                        <Button
                            type="button"
                            variant="ghost"
                            className="px-2"
                            onClick={() => {
                                onClear();
                                setOpen(false);
                            }}
                        >
                            <X className="mr-1 size-3" />
                            {t('collections.items.filters.clearAll')}
                        </Button>
                    ) : null}
                </div>

                {showStatusFilters ? (
                    <div className="flex flex-wrap items-center gap-2">
                        {showHasDraft ? (
                            <Select
                                value={hasDraft ? 'yes' : 'all'}
                                onValueChange={(value) =>
                                    onHasDraftChange?.(value === 'yes')
                                }
                            >
                                <SelectTrigger
                                    className="w-auto min-w-28"
                                    data-test="filter-has-draft"
                                    aria-label={t(
                                        'collections.itemsList.hasDraft',
                                    )}
                                >
                                    <SelectValue>
                                        {hasDraft
                                            ? t(
                                                  'collections.itemsList.hasDraft',
                                              )
                                            : t(
                                                  'collections.itemsList.hasDraftAny',
                                              )}
                                    </SelectValue>
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        {t('collections.itemsList.filterAll')}
                                    </SelectItem>
                                    <SelectItem value="yes">
                                        {t('collections.itemsList.hasDraft')}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        ) : null}
                        {showInReview ? (
                            <Select
                                value={inReview ? 'yes' : 'all'}
                                onValueChange={(value) =>
                                    onInReviewChange?.(value === 'yes')
                                }
                            >
                                <SelectTrigger
                                    className="w-auto min-w-28"
                                    data-test="filter-in-review"
                                    aria-label={t(
                                        'collections.itemsList.inReview',
                                    )}
                                >
                                    <SelectValue>
                                        {inReview
                                            ? t(
                                                  'collections.itemsList.inReview',
                                              )
                                            : t(
                                                  'collections.itemsList.inReviewAny',
                                              )}
                                    </SelectValue>
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">
                                        {t('collections.itemsList.filterAll')}
                                    </SelectItem>
                                    <SelectItem value="yes">
                                        {t('collections.itemsList.inReview')}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        ) : null}
                    </div>
                ) : null}

                <div className="space-y-2">
                    <p className="text-sm font-medium">
                        {t('collections.items.filters.fieldFilters')}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        <Trans
                            i18nKey="collections.items.filters.rulesHint"
                            components={{ code: <code className="text-xs" /> }}
                        />
                    </p>

                    {filterableFields.length === 0 ? (
                        <p className="text-xs text-muted-foreground">
                            {t('collections.items.filters.noFilterableFields')}
                        </p>
                    ) : (
                        <div className="space-y-2">
                            {rules.map((rule) => (
                                <div
                                    key={rule.id}
                                    className="flex flex-wrap items-center gap-2"
                                >
                                    <Select
                                        value={rule.field}
                                        onValueChange={(value) =>
                                            updateRule(rule.id, {
                                                field: value,
                                            })
                                        }
                                    >
                                        <SelectTrigger
                                            className="min-w-24 flex-1"
                                            aria-label={t('a11y.filterField')}
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {filterableFields.map((field) => (
                                                <SelectItem
                                                    key={field.name}
                                                    value={field.name}
                                                >
                                                    {field.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <Select
                                        value={rule.operator}
                                        onValueChange={(value) =>
                                            updateRule(rule.id, {
                                                operator:
                                                    value as FilterOperator,
                                            })
                                        }
                                    >
                                        <SelectTrigger
                                            className="min-w-28"
                                            aria-label={t(
                                                'a11y.filterOperator',
                                            )}
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {FILTER_OPERATORS.map((op) => (
                                                <SelectItem
                                                    key={op}
                                                    value={op}
                                                >
                                                    {t(
                                                        `collections.itemsList.operators.${op.slice(1)}`,
                                                    )}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    {operatorNeedsValue(rule.operator) ? (
                                        <Input
                                            className="min-w-24 flex-1"
                                            value={rule.value}
                                            placeholder={
                                                rule.operator === '_in'
                                                    ? 'a, b, c'
                                                    : t(
                                                          'collections.items.filters.value',
                                                      )
                                            }
                                            aria-label={t('a11y.filterValue')}
                                            onChange={(e) =>
                                                updateRule(rule.id, {
                                                    value: e.target.value,
                                                })
                                            }
                                            onKeyDown={(e) => {
                                                if (e.nativeEvent.isComposing) {
                                                    return;
                                                }

                                                if (e.key === 'Enter') {
                                                    e.preventDefault();
                                                    onApply();
                                                    setOpen(false);
                                                }
                                            }}
                                        />
                                    ) : null}
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        className="px-2"
                                        aria-label={t('a11y.removeFilter')}
                                        onClick={() => removeRule(rule.id)}
                                    >
                                        <X className="size-3.5" />
                                    </Button>
                                </div>
                            ))}
                            <div className="flex flex-wrap items-center gap-2 pt-1">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={addRule}
                                >
                                    <Plus className="mr-1 size-3.5" />
                                    {t('collections.items.filters.addRule')}
                                </Button>
                                <Button
                                    type="button"
                                    onClick={() => {
                                        onApply();
                                        setOpen(false);
                                    }}
                                >
                                    {t('collections.items.filters.apply')}
                                </Button>
                            </div>
                        </div>
                    )}
                </div>
            </PopoverContent>
        </Popover>
    );
}
