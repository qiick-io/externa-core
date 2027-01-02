import { Check, ChevronsUpDown, Plus } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { RemovableBadge } from '@/components/removable-badge';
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
import { FILE_TAG_CATALOG_LIMIT, listFileTagsCatalog } from '@/lib/files-api';
import { cn } from '@/lib/utils';
import type { FileTag } from '@/types/files';

type TagPickerProps = {
    value: string[];
    onChange: (tags: string[]) => void;
    catalog: FileTag[];
    disabled?: boolean;
    placeholder?: string;
    id?: string;
};

/**
 * @param catalog - Existing tags.
 * @param typedName - Trimmed name the user typed.
 * @returns The catalog tag with exactly that name, if any.
 */
function findExactCatalogMatch(
    catalog: FileTag[],
    typedName: string,
): FileTag | undefined {
    return catalog.find((tag) => tag.name === typedName);
}

/**
 * Assigns tags to files: the shadcn combobox pattern (Popover + Command) with
 * the chosen tags as removable `Badge` chips above the trigger. Typing a new
 * name offers "Create"; an exact catalog match reuses the existing tag.
 *
 * @param {TagPickerProps} props - Component props.
 * @returns {JSX.Element}
 */
export function TagPicker({
    value,
    onChange,
    catalog,
    disabled = false,
    placeholder,
    id,
}: TagPickerProps) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const resolvedPlaceholder = placeholder ?? t('files.tags.placeholder');
    const trimmedQuery = query.trim();
    // A full page may hide more tags: search the server instead of the loaded page.
    const isCatalogCapped = catalog.length >= FILE_TAG_CATALOG_LIMIT;
    const [searchResults, setSearchResults] = useState<FileTag[] | null>(null);
    const visibleCatalog =
        isCatalogCapped && trimmedQuery !== '' && searchResults !== null
            ? searchResults
            : catalog;
    const exactMatch = trimmedQuery
        ? findExactCatalogMatch(visibleCatalog, trimmedQuery)
        : undefined;

    useEffect(() => {
        if (!isCatalogCapped || trimmedQuery === '') {
            setSearchResults(null);

            return;
        }

        let isCurrent = true;
        const timer = window.setTimeout(() => {
            void listFileTagsCatalog({ search: trimmedQuery })
                .then((tags) => {
                    if (isCurrent) {
                        setSearchResults(tags);
                    }
                })
                .catch(() => {
                    // Keep the loaded page; creating a tag still reuses an existing name.
                });
        }, 300);

        return () => {
            isCurrent = false;
            window.clearTimeout(timer);
        };
    }, [isCatalogCapped, trimmedQuery]);
    const canCreate =
        trimmedQuery !== '' && !exactMatch && !value.includes(trimmedQuery);

    const toggleTagName = (tagName: string): void => {
        if (value.includes(tagName)) {
            onChange(value.filter((entry) => entry !== tagName));

            return;
        }

        onChange([...value, tagName]);
    };

    const createTag = (): void => {
        if (!canCreate) {
            return;
        }

        onChange([...value, trimmedQuery]);
        setQuery('');
    };

    return (
        <div className="space-y-2">
            {value.length > 0 && (
                <div className="flex flex-wrap gap-1">
                    {value.map((tagName) => (
                        <RemovableBadge
                            key={tagName}
                            disabled={disabled}
                            removeLabel={t('files.tags.remove', {
                                name: tagName,
                            })}
                            onRemove={() => toggleTagName(tagName)}
                        >
                            {tagName}
                        </RemovableBadge>
                    ))}
                </div>
            )}

            <Popover open={open} onOpenChange={setOpen}>
                <PopoverTrigger asChild>
                    <Button
                        id={id}
                        type="button"
                        variant="outline"
                        role="combobox"
                        aria-expanded={open}
                        disabled={disabled}
                        className="w-full justify-between font-normal text-muted-foreground"
                    >
                        {resolvedPlaceholder}
                        <ChevronsUpDown
                            className="opacity-50"
                            aria-hidden="true"
                        />
                    </Button>
                </PopoverTrigger>
                <PopoverContent
                    className="w-(--radix-popover-trigger-width) p-0"
                    align="start"
                >
                    <Command>
                        <CommandInput
                            value={query}
                            onValueChange={setQuery}
                            placeholder={resolvedPlaceholder}
                            onKeyDown={(event) => {
                                if (event.nativeEvent.isComposing) {
                                    return;
                                }

                                if (event.key === 'Enter' && canCreate) {
                                    event.preventDefault();
                                    createTag();
                                }
                            }}
                        />
                        <CommandList>
                            <CommandEmpty>
                                {catalog.length === 0
                                    ? t('files.tags.empty')
                                    : t('common.noResults')}
                            </CommandEmpty>
                            {canCreate ? (
                                <CommandGroup forceMount>
                                    <CommandItem
                                        forceMount
                                        value={`create:${trimmedQuery}`}
                                        onSelect={createTag}
                                    >
                                        <Plus aria-hidden="true" />
                                        {t('files.tags.create', {
                                            name: trimmedQuery,
                                        })}
                                    </CommandItem>
                                </CommandGroup>
                            ) : null}
                            {visibleCatalog.length > 0 ? (
                                <CommandGroup
                                    heading={
                                        isCatalogCapped && trimmedQuery === ''
                                            ? t('files.tags.existingCapped', {
                                                  shown: catalog.length,
                                              })
                                            : t('files.tags.existing')
                                    }
                                >
                                    {visibleCatalog.map((tag) => (
                                        <CommandItem
                                            key={tag.id}
                                            value={tag.name}
                                            onSelect={() =>
                                                toggleTagName(tag.name)
                                            }
                                        >
                                            <Check
                                                className={cn(
                                                    value.includes(tag.name)
                                                        ? 'opacity-100'
                                                        : 'opacity-0',
                                                )}
                                                aria-hidden="true"
                                            />
                                            {tag.name}
                                        </CommandItem>
                                    ))}
                                </CommandGroup>
                            ) : null}
                        </CommandList>
                    </Command>
                </PopoverContent>
            </Popover>
        </div>
    );
}
