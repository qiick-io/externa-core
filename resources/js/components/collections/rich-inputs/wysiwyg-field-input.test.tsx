import Link from '@tiptap/extension-link';
import { useEditor } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import {
    cleanup,
    fireEvent,
    render,
    screen,
    waitFor,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { TooltipProvider } from '@/components/ui/tooltip';
import {
    WysiwygFieldInput,
    WysiwygLinkPopover,
} from '@/components/collections/rich-inputs/wysiwyg-field-input';

// Radix/popover internals measure and observe in jsdom.
globalThis.ResizeObserver ??= class {
    observe(): void {}
    unobserve(): void {}
    disconnect(): void {}
};

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key: string) => key,
    }),
}));

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function LinkPopoverHarness() {
    const editor = useEditor({
        immediatelyRender: false,
        extensions: [
            StarterKit.configure({ link: false }),
            Link.configure({ openOnClick: false }),
        ],
        content: '',
    });

    if (!editor) {
        return null;
    }

    return (
        <TooltipProvider>
            <WysiwygLinkPopover editor={editor} />
        </TooltipProvider>
    );
}

async function openLinkPopover() {
    const user = userEvent.setup();
    const linkButton = await screen.findByRole('button', {
        name: 'richText.link',
    });
    await user.click(linkButton);

    return screen.findByLabelText('richText.linkUrl');
}

describe('WysiwygLinkPopover', () => {
    it('does not apply the link on Enter while IME composition is open', async () => {
        render(<LinkPopoverHarness />);

        const urlInput = await openLinkPopover();
        fireEvent.change(urlInput, {
            target: { value: 'https://example.com' },
        });
        fireEvent.keyDown(urlInput, { key: 'Enter', isComposing: true });

        expect(screen.getByLabelText('richText.linkUrl')).toBeInTheDocument();
    });

    it('applies the link on Enter when IME composition is not open', async () => {
        render(<LinkPopoverHarness />);

        const urlInput = await openLinkPopover();
        fireEvent.change(urlInput, {
            target: { value: 'https://example.com' },
        });
        fireEvent.keyDown(urlInput, { key: 'Enter' });

        await waitFor(() => {
            expect(
                screen.queryByLabelText('richText.linkUrl'),
            ).not.toBeInTheDocument();
        });
    });
});

describe('WysiwygFieldInput', () => {
    it('renders a link without registering duplicate editor extensions', async () => {
        const warn = vi.spyOn(console, 'warn');

        render(
            <WysiwygFieldInput
                id="body"
                name="body"
                locales={['en']}
                defaultValue='<p><a href="https://example.com">Example</a></p>'
                readonly
                placeholder=""
            />,
        );

        const link = await screen.findByRole('link', { name: 'Example' });
        expect(link).toHaveAttribute('href', 'https://example.com');
        expect(link).toHaveAttribute('rel', 'noopener noreferrer');
        expect(link).toHaveAttribute('target', '_blank');
        expect(warn).not.toHaveBeenCalledWith(
            expect.stringContaining('Duplicate extension names'),
        );
    });

    it('never writes the raw stored HTML into the DOM when read-only', async () => {
        // React commits dangerouslySetInnerHTML through this setter; the browser runs inline handlers right then.
        const innerHtmlSetter = vi.spyOn(Element.prototype, 'innerHTML', 'set');

        const { container } = render(
            <WysiwygFieldInput
                id="body"
                name="body"
                locales={['en']}
                defaultValue={
                    '<p>Hello <strong>world</strong></p><img src="x" onerror="alert(1)"><a href="javascript:alert(1)">link</a>'
                }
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
