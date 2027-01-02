import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { FILE_TAG_CATALOG_LIMIT, listFileTagsCatalog } from '@/lib/files-api';
import type * as FilesApi from '@/lib/files-api';
import { TagPicker } from './tag-picker';

vi.mock('@/lib/files-api', async (importOriginal) => ({
    ...(await importOriginal<typeof FilesApi>()),
    listFileTagsCatalog: vi.fn(),
}));

// cmdk measures and scrolls its list; jsdom has neither API.
globalThis.ResizeObserver ??= class {
    observe(): void {}
    unobserve(): void {}
    disconnect(): void {}
};

if (!('scrollIntoView' in Element.prototype)) {
    Element.prototype.scrollIntoView = function scrollIntoView(): void {};
}

const catalog = [
    { id: 1, name: 'invoice' },
    { id: 2, name: 'draft' },
];

afterEach(() => {
    cleanup();
});

describe('TagPicker', () => {
    it('creates a new tag from the typed name', async () => {
        const onChange = vi.fn();
        const user = userEvent.setup();
        render(
            <TagPicker
                id="file-tags"
                value={['draft']}
                onChange={onChange}
                catalog={catalog}
            />,
        );

        await user.click(screen.getByRole('combobox'));
        await user.type(
            await screen.findByPlaceholderText('files.tags.placeholder'),
            'contract{Enter}',
        );

        expect(onChange).toHaveBeenLastCalledWith(['draft', 'contract']);
    });

    it('reuses an existing tag and removes a chip', async () => {
        const onChange = vi.fn();
        const user = userEvent.setup();
        render(
            <TagPicker
                value={['draft']}
                onChange={onChange}
                catalog={catalog}
            />,
        );

        await user.click(
            screen.getByRole('button', { name: 'files.tags.remove' }),
        );
        expect(onChange).toHaveBeenLastCalledWith([]);

        await user.click(screen.getByRole('combobox'));
        await user.click(
            await screen.findByRole('option', { name: 'invoice' }),
        );
        expect(onChange).toHaveBeenLastCalledWith(['draft', 'invoice']);
    });

    it('does not create a tag on Enter while IME composition is open', async () => {
        const onChange = vi.fn();
        const user = userEvent.setup();
        render(
            <TagPicker
                value={['draft']}
                onChange={onChange}
                catalog={catalog}
            />,
        );

        await user.click(screen.getByRole('combobox'));
        const input = await screen.findByPlaceholderText(
            'files.tags.placeholder',
        );

        await user.type(input, 'contract');
        fireEvent.keyDown(input, { key: 'Enter', isComposing: true });

        expect(onChange).not.toHaveBeenCalled();
    });

    it('creates a tag on Enter when IME composition is not open', async () => {
        const onChange = vi.fn();
        const user = userEvent.setup();
        render(
            <TagPicker
                value={['draft']}
                onChange={onChange}
                catalog={catalog}
            />,
        );

        await user.click(screen.getByRole('combobox'));
        const input = await screen.findByPlaceholderText(
            'files.tags.placeholder',
        );

        await user.type(input, 'contract');
        fireEvent.keyDown(input, { key: 'Enter' });

        expect(onChange).toHaveBeenLastCalledWith(['draft', 'contract']);
    });

    it('searches the server when the loaded catalog is a full page', async () => {
        vi.mocked(listFileTagsCatalog).mockResolvedValue([
            { id: 999, name: 'zz-late' },
        ]);
        const fullPage = Array.from(
            { length: FILE_TAG_CATALOG_LIMIT },
            (_, index) => ({ id: index + 1, name: `tag-${index}` }),
        );
        const user = userEvent.setup();
        render(<TagPicker value={[]} onChange={vi.fn()} catalog={fullPage} />);

        await user.click(screen.getByRole('combobox'));
        expect(
            await screen.findByText('files.tags.existingCapped'),
        ).toBeTruthy();
        await user.type(
            await screen.findByPlaceholderText('files.tags.placeholder'),
            'late',
        );

        expect(await screen.findByText('zz-late')).toBeTruthy();
        expect(listFileTagsCatalog).toHaveBeenCalledWith({ search: 'late' });
    });
});
