import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    fetchFreshFilesTrashTotal,
    reloadFilesTrashTotal,
    trashTotalFromPage,
    trashTotalFromPartialResponseProps,
} from './reload-files-trash-total';

const mocks = vi.hoisted(() => ({
    reload: vi.fn(),
    replaceProp: vi.fn(),
    fetch: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    router: {
        reload: mocks.reload,
        replaceProp: mocks.replaceProp,
    },
}));

describe('trashTotalFromPartialResponseProps', () => {
    it('reads a non-negative integer when the key is present', () => {
        expect(trashTotalFromPartialResponseProps({ trashTotal: 3 })).toBe(3);
        expect(trashTotalFromPartialResponseProps({ trashTotal: 0 })).toBe(0);
    });

    it('returns null when the key is missing even if other props exist', () => {
        expect(
            trashTotalFromPartialResponseProps({
                files: { data: [] },
            }),
        ).toBeNull();
        expect(trashTotalFromPartialResponseProps({})).toBeNull();
    });

    it('returns null for invalid values that are present on the response', () => {
        expect(
            trashTotalFromPartialResponseProps({ trashTotal: 1.5 }),
        ).toBeNull();
        expect(
            trashTotalFromPartialResponseProps({ trashTotal: -1 }),
        ).toBeNull();
        expect(
            trashTotalFromPartialResponseProps({ trashTotal: '3' }),
        ).toBeNull();
    });
});

describe('trashTotalFromPage', () => {
    it('delegates to the partial-props parser (merged pages are unsafe alone)', () => {
        expect(
            trashTotalFromPage({
                props: { trashTotal: 3 },
            } as never),
        ).toBe(3);
        expect(trashTotalFromPage({ props: {} } as never)).toBeNull();
    });
});

describe('fetchFreshFilesTrashTotal', () => {
    beforeEach(() => {
        mocks.replaceProp.mockReset();
        mocks.fetch.mockReset();
        vi.stubGlobal('fetch', mocks.fetch);
    });

    it('accepts trashTotal only from the raw partial response body', async () => {
        mocks.fetch.mockResolvedValue({
            ok: true,
            json: async () => ({ props: { trashTotal: 4 } }),
        });

        await expect(
            fetchFreshFilesTrashTotal({
                component: 'admin/files/index',
                url: '/admin/files',
                version: 'v1',
            }),
        ).resolves.toBe(4);

        expect(mocks.replaceProp).toHaveBeenCalledWith('trashTotal', 4);
        expect(mocks.fetch).toHaveBeenCalledWith(
            '/admin/files',
            expect.objectContaining({
                method: 'GET',
                headers: expect.objectContaining({
                    'X-Inertia': 'true',
                    'X-Inertia-Partial-Data': 'trashTotal',
                    'X-Inertia-Partial-Component': 'admin/files/index',
                }),
            }),
        );
    });

    it('fails closed when the partial response omits trashTotal (Inertia merge case)', async () => {
        mocks.fetch.mockResolvedValue({
            ok: true,
            // Server omitted the field; a merged page would still show 9.
            json: async () => ({ props: {} }),
        });

        await expect(
            fetchFreshFilesTrashTotal({
                component: 'admin/files/index',
                url: '/admin/files',
                version: 'v1',
            }),
        ).resolves.toBeNull();

        expect(mocks.replaceProp).not.toHaveBeenCalled();
    });

    it('throws when the partial request fails', async () => {
        mocks.fetch.mockResolvedValue({
            ok: false,
            status: 500,
            json: async () => ({}),
        });

        await expect(
            fetchFreshFilesTrashTotal({
                component: 'admin/files/index',
                url: '/admin/files',
                version: 'v1',
            }),
        ).rejects.toThrow('HTTP 500');
    });
});

describe('reloadFilesTrashTotal', () => {
    beforeEach(() => {
        mocks.reload.mockReset();
    });

    it('reloads only the unfiltered trashTotal Inertia prop', () => {
        const onSuccess = vi.fn();

        reloadFilesTrashTotal({ onSuccess });

        expect(mocks.reload).toHaveBeenCalledWith({
            only: ['trashTotal'],
            onSuccess,
        });
    });
});
