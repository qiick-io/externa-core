import { router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { apiKeyScopeLabel } from '@/components/api-keys/api-key-list-row';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import apiKeysRoutes from '@/routes/api-keys';

export type LegacyMcpApiKey = { id: number; name: string; scopes: string[] };

/**
 * Confirm turning a migrated 1.5.x MCP-only key into an ordinary key. The key keeps its scopes
 * and MCP access and gains the public API, so the dialog names both before the change.
 */
export function ApiKeyLegacyMcpConvertDialog({
    apiKey,
    onClose,
}: {
    apiKey: LegacyMcpApiKey | null;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const [isConverting, setIsConverting] = useState(false);

    const convert = () => {
        if (apiKey === null || isConverting) {
            return;
        }

        setIsConverting(true);
        router.post(
            apiKeysRoutes.convertLegacyMcp.url(apiKey.id),
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setIsConverting(false);
                    onClose();
                },
            },
        );
    };

    return (
        <AlertDialog
            open={apiKey !== null}
            onOpenChange={(isOpen) => !isOpen && onClose()}
        >
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>
                        {t('settings.apiKeys.legacyMcp.title', {
                            name: apiKey?.name ?? '',
                        })}
                    </AlertDialogTitle>
                    <AlertDialogDescription>
                        {t('settings.apiKeys.legacyMcp.description', {
                            scopes: (apiKey?.scopes ?? [])
                                .map(apiKeyScopeLabel)
                                .join(', '),
                        })}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter className="gap-2 sm:justify-end">
                    <AlertDialogCancel disabled={isConverting}>
                        {t('common.cancel')}
                    </AlertDialogCancel>
                    <AlertDialogAction
                        disabled={isConverting}
                        data-test="api-key-convert-legacy-mcp-confirm"
                        onClick={(event) => {
                            event.preventDefault();
                            convert();
                        }}
                    >
                        {t('settings.apiKeys.legacyMcp.confirm')}
                    </AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
