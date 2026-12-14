import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vite-plus/test';
import { renderGroupFieldTree } from '@/components/collections/group-field-renderer';
import type { FieldDef } from '@/types';

afterEach(() => {
    cleanup();
});

function field(
    id: number,
    name: string,
    type: string,
    settings: Record<string, unknown> = {},
): FieldDef {
    return {
        id,
        name,
        type,
        settings,
        sort_order: id,
    };
}

describe('renderGroupFieldTree group_detail', () => {
    it('uses one collapsible trigger whose chevron rotates when open', () => {
        const tree = [
            {
                field: field(1, 'details', 'group_detail', {
                    name: { en: 'Details' },
                    start: 'closed',
                }),
                children: [
                    {
                        field: field(2, 'title', 'string', {
                            group: 'details',
                        }),
                        children: [],
                    },
                ],
            },
        ];

        render(
            <>
                {renderGroupFieldTree({
                    tree,
                    locales: ['en'],
                    renderField: (leaf) => <span>{leaf.name}</span>,
                    renderFields: (fields) => (
                        <>
                            {fields.map((leaf) => (
                                <span key={leaf.id}>{leaf.name}</span>
                            ))}
                        </>
                    ),
                    checkHidden: () => false,
                })}
            </>,
        );

        const triggers = screen.getAllByRole('button');

        expect(triggers).toHaveLength(1);
        expect(triggers[0]).toHaveAttribute('aria-expanded', 'false');

        const chevron = triggers[0].querySelector('svg');

        expect(chevron?.getAttribute('class')).toContain(
            'group-data-[state=open]/collapsible-section:rotate-180',
        );

        fireEvent.click(triggers[0]);

        expect(triggers[0]).toHaveAttribute('aria-expanded', 'true');
        expect(triggers[0]).toHaveAttribute('data-state', 'open');
    });
});
