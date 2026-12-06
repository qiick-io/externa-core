import { Check, ChevronsUpDown } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/command';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { cn } from '@/lib/utils';

/** One option in a local searchable Combobox. */
export type ComboboxOption = {
    value: string;
    label: string;
    /** Extra tokens cmdk matches when filtering (aliases, codes). */
    keywords?: string[];
};

export type ComboboxProps = {
    options: readonly ComboboxOption[];
    value: string;
    onValueChange: (value: string) => void;
    placeholder?: string;
    searchPlaceholder?: string;
    emptyText?: string;
    disabled?: boolean;
    className?: string;
    /** Accessible name when the trigger has no visible label association. */
    'aria-label'?: string;
    id?: string;
    /** When false, the list is not filtered by cmdk (caller filters, e.g. server search). */
    shouldFilter?: boolean;
};

/** Field chrome shared with Select and other pickers. */
const FIELD_FOCUS_RING =
    'focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/30';
const FIELD_OPEN_BORDER =
    'aria-expanded:border-ring data-[state=open]:border-ring';

/**
 * Searchable single-choice picker for long or remote-backed option lists
 * (time zones, countries, projects). Built on Popover + Command so Radix stays
 * the only headless library; selected state is a check mark at the end of the
 * row, matching Select. Short fixed lists (about ten options or fewer) use
 * Select instead; multi-choice uses PaginatedMultiSelect.
 */
export function Combobox({
    options,
    value,
    onValueChange,
    placeholder,
    searchPlaceholder,
    emptyText,
    disabled = false,
    className,
    'aria-label': ariaLabel,
    id,
    shouldFilter = true,
}: ComboboxProps) {
    const { t } = useTranslation();
    const [isOpen, setIsOpen] = useState(false);
    const selectedOption = options.find((option) => option.value === value);
    const triggerLabel =
        selectedOption?.label ?? placeholder ?? t('picker.placeholder');

    return (
        <Popover open={isOpen} onOpenChange={setIsOpen}>
            <PopoverTrigger asChild>
                <Button
                    type="button"
                    id={id}
                    variant="outline"
                    role="combobox"
                    aria-expanded={isOpen}
                    aria-label={
                        ariaLabel ?? placeholder ?? t('picker.placeholder')
                    }
                    disabled={disabled}
                    className={cn(
                        'h-control w-full justify-between overflow-hidden font-normal focus-visible:ring-offset-0',
                        FIELD_FOCUS_RING,
                        FIELD_OPEN_BORDER,
                        !selectedOption && 'text-muted-foreground',
                        className,
                    )}
                >
                    <span className="truncate text-left">{triggerLabel}</span>
                    <ChevronsUpDown className="ml-2 size-4 shrink-0 opacity-50" />
                </Button>
            </PopoverTrigger>
            <PopoverContent
                className="w-(--radix-popover-trigger-width) p-0"
                align="start"
            >
                <Command shouldFilter={shouldFilter}>
                    <CommandInput
                        placeholder={searchPlaceholder ?? t('picker.search')}
                        aria-label={t('a11y.search')}
                    />
                    <CommandList>
                        <CommandEmpty>
                            {emptyText ?? t('picker.noResults')}
                        </CommandEmpty>
                        <CommandGroup>
                            {options.map((option) => {
                                const isSelected = option.value === value;

                                return (
                                    <CommandItem
                                        key={option.value}
                                        value={option.value}
                                        keywords={option.keywords}
                                        data-checked={isSelected}
                                        onSelect={() => {
                                            onValueChange(option.value);
                                            setIsOpen(false);
                                        }}
                                    >
                                        <span className="flex-1 truncate">
                                            {option.label}
                                        </span>
                                        <Check
                                            className={cn(
                                                'ml-auto text-primary',
                                                !isSelected && 'opacity-0',
                                            )}
                                        />
                                    </CommandItem>
                                );
                            })}
                        </CommandGroup>
                    </CommandList>
                </Command>
            </PopoverContent>
        </Popover>
    );
}
