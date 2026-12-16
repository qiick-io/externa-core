import { useState } from 'react';
import { slugify, slugifyInput } from '@/lib/slugify';

type SlugAutofillOptions = {
    /** When false (edit mode), never overwrite the slug from the name. */
    isCreate?: boolean;
    /** Optional max length applied after slugify (trailing hyphens trimmed again). */
    maximumLength?: number;
};

/**
 * Derives a slug from the name on create until the user edits the slug field.
 * Live suggestions use {@link slugifyInput} so a trailing separator stays while
 * typing; call {@link slugify} on the slug field blur/submit to match Laravel.
 */
export function useSlugAutofill({
    isCreate = true,
    maximumLength,
}: SlugAutofillOptions = {}) {
    const [hasEditedSlug, setHasEditedSlug] = useState(false);

    function suggestSlug(name: string): string | undefined {
        if (!isCreate || hasEditedSlug) {
            return undefined;
        }

        let suggestion = slugifyInput(name);

        if (maximumLength !== undefined) {
            // Finalise at the length ceiling: drop a trailing separator the slice
            // would leave incomplete (same as Laravel storage after Str::slug).
            suggestion = slugify(suggestion)
                .slice(0, maximumLength)
                .replace(/-+$/, '');
        }

        return suggestion;
    }

    return { suggestSlug, setHasEditedSlug };
}
