import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { CardTableScroll } from '@/components/layout/card-table-scroll';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({
        t: (key: string) =>
            ({
                'a11y.scrollableTable': 'Scrollable table',
            })[key] ?? key,
    }),
}));

afterEach(() => {
    cleanup();
});

describe('CardTableScroll', () => {
    it('keeps sticky header classes on the card scroll box', () => {
        render(
            <CardTableScroll className="max-h-80" label="Collections">
                <table>
                    <thead>
                        <tr>
                            <th>{'Name'}</th>
                        </tr>
                    </thead>
                </table>
            </CardTableScroll>,
        );

        const box = screen.getByRole('table').parentElement;

        expect(box?.getAttribute('data-slot')).toBe('card-table-scroll');
        expect(box?.className).toContain('max-h-80');
        expect(box?.className).toContain('[&_thead]:sticky');
        expect(box?.className).toContain('scroll-pt-10');
    });
});
