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
    it('uses one trigger, wires aria-controls when open, and marks the panel inert when closed', () => {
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
                    renderField: (leaf) => (
                        <input aria-label={leaf.name} defaultValue="" />
                    ),
                    renderFields: (fields) => (
                        <>
                            {fields.map((leaf) => (
                                <input
                                    key={leaf.id}
                                    aria-label={leaf.name}
                                    defaultValue=""
                                />
                            ))}
                        </>
                    ),
                    checkHidden: () => false,
                    renderGroupMenu: () => (
                        <button type="button" aria-label="Field actions" />
                    ),
                })}
            </>,
        );

        const trigger = screen.getByRole('button', { name: 'details' });
        const menu = screen.getByRole('button', { name: 'Field actions' });
        const panel = document.querySelector(
            '[data-layout-group="group_detail"] [inert]',
        );

        expect(screen.getAllByRole('button', { name: 'details' })).toHaveLength(
            1,
        );
        expect(trigger).toHaveAttribute('aria-expanded', 'false');
        expect(trigger).not.toHaveAttribute('aria-controls');
        expect(panel).not.toBeNull();
        expect(menu).toBeEnabled();

        const chevron = trigger.querySelector('svg');

        expect(chevron?.getAttribute('class')).toContain(
            'group-data-[state=open]/collapsible-section:rotate-180',
        );

        fireEvent.click(trigger);

        expect(trigger).toHaveAttribute('aria-expanded', 'true');
        expect(trigger).toHaveAttribute('data-state', 'open');

        const controlsId = trigger.getAttribute('aria-controls');

        expect(controlsId).toBeTruthy();
        expect(document.getElementById(controlsId!)).not.toBeNull();
        expect(document.getElementById(controlsId!)).not.toHaveAttribute(
            'inert',
        );
    });
});
