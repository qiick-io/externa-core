import { describe, expect, it, vi } from 'vite-plus/test';
import {
    activateLinkedTabOnSpace,
    connectedAppsTabFromUrl,
} from './connected-apps-tab';

describe('connectedAppsTabFromUrl', () => {
    it('selects clients only for the exact tab query value', () => {
        expect(connectedAppsTabFromUrl('/settings/connected-apps')).toBe(
            'apps',
        );
        expect(
            connectedAppsTabFromUrl('/settings/connected-apps?tab=clients'),
        ).toBe('clients');
        expect(
            connectedAppsTabFromUrl('/settings/connected-apps?tab=clients-old'),
        ).toBe('apps');
        expect(
            connectedAppsTabFromUrl(
                '/settings/connected-apps?tab=clients#panel',
            ),
        ).toBe('clients');
    });
});

describe('activateLinkedTabOnSpace', () => {
    it('clicks the focused link on Space', () => {
        const click = vi.fn();
        const preventDefault = vi.fn();

        activateLinkedTabOnSpace({
            key: ' ',
            preventDefault,
            currentTarget: { click },
        } as never);

        expect(preventDefault).toHaveBeenCalledTimes(1);
        expect(click).toHaveBeenCalledTimes(1);
    });
});
