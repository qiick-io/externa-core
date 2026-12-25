import { render, screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { renderMessageBody } from '@/components/collections/item-chat/item-chat-format';
import { initI18n } from '@/lib/i18n';

it('names the mention of an erased account a deleted user', () => {
    initI18n('en');
    render(<p>{renderMessageBody('Hi @[user:0] and @[user:7]', [])}</p>);

    expect(
        screen.getAllByText(/^@/).map((mention) => mention.textContent),
    ).toEqual(['@Deleted user', '@user 7']);
});
