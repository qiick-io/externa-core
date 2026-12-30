import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import { MessageResponse } from '@/components/ai-elements/message-response';

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));

afterEach(cleanup);

it('offers no copy or download of a table, which would write formulas to a file', () => {
    render(
        <MessageResponse>{'| Title |\n| --- |\n| =1+1 |\n'}</MessageResponse>,
    );

    expect(screen.getByRole('table')).toHaveTextContent('=1+1');
    expect(screen.queryByTitle('ai.markdown.copyTable')).toBeNull();
    expect(screen.queryByTitle('ai.markdown.downloadTable')).toBeNull();
    expect(screen.getByTitle('ai.markdown.viewFullscreen')).toBeVisible();
});
