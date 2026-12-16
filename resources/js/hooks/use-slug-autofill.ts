import { useState } from 'react';
import { slugify } from '@/lib/slugify';

type SlugAutofillOptions = {
    /** When false (edit mode), never overwrite the slug from the name. */
    isCreate?: boolean;
    /** Optional max length applied after slugify (trailing hyphens trimmed again). */
    maximumLength?: number;
};

/**
 * Derives a slug from the name on create until the user edits the slug field.
 * Suggestions are always the canonical {@link slugify} result (Laravel `Str::slug`
 * parity). Use {@link slugifyInput} on the slug field while typing, and
 * {@link slugify} again on blur/submit.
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

        let suggestion = slugify(name);

        if (maximumLength !== undefined) {
            suggestion = suggestion.slice(0, maximumLength).replace(/-+$/, '');
        }

        return suggestion;
    }

    return { suggestSlug, setHasEditedSlug };
}
