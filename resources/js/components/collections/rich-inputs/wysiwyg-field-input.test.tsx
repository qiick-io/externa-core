import { cleanup, render, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';

import { WysiwygFieldInput } from '@/components/collections/rich-inputs/wysiwyg-field-input';

const storedValue =
    '<p>Hello <strong>world</strong></p><img src="x" onerror="alert(1)"><a href="javascript:alert(1)">link</a>';

describe('WysiwygFieldInput', () => {
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
    });

    it('never writes the raw stored HTML into the DOM when read-only', async () => {
        // React commits dangerouslySetInnerHTML through this setter; the browser runs inline handlers right then.
        const innerHtmlSetter = vi.spyOn(Element.prototype, 'innerHTML', 'set');

        const { container } = render(
            <WysiwygFieldInput
                id="body"
                name="body"
                locales={['en']}
                defaultValue={storedValue}
                readonly
                placeholder=""
            />,
        );

        await waitFor(() => {
            expect(container.querySelector('strong')).toHaveTextContent(
                'world',
            );
        });

        const writtenHtml = innerHtmlSetter.mock.calls.map(([html]) =>
            String(html),
        );

        expect(writtenHtml.some((html) => html.includes('onerror'))).toBe(
            false,
        );
        expect(container.querySelector('img')).toBeNull();
        expect(container.querySelector('a[href^="javascript"]')).toBeNull();
    });
});
