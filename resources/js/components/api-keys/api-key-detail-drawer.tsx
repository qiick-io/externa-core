import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ApiKeyEffectiveAccess } from '@/components/api-keys/api-key-effective-access';
import {
    apiKeyScopeLabel,
    apiKeyTimestampFormatter,
    ApiKeyStatusBadge,
} from '@/components/api-keys/api-key-list-row';
import type { ApiKeyListRow } from '@/components/api-keys/api-key-list-row';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DrawerBody } from '@/components/ui/drawer';
import {
    Sheet,
    SheetClose,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useReturnFocus } from '@/hooks/use-return-focus';
import { apiKeyStatus } from '@/lib/api-key-scopes';

type ApiKeyDetailDrawerProps = {
    apiKey: ApiKeyListRow | null;
    timeZone: string;
    onClose: () => void;
    onEdit?: () => void;
};

/** Present the key's current access and metadata without exposing its secret again. */
export function ApiKeyDetailDrawer({
    apiKey,
    timeZone,
    onClose,
    onEdit,
}: ApiKeyDetailDrawerProps) {
    const { t, i18n } = useTranslation();
    const returnFocus = useReturnFocus();
    const [openedAt] = useState(() => new Date());

    if (apiKey === null) {
        return null;
    }

    const formatTimestamp = apiKeyTimestampFormatter(i18n.language, timeZone);

    return (
        <Sheet
            open
            onOpenChange={(isOpen) => {
                if (!isOpen) {
                    onClose();
                }
            }}
        >
            <SheetContent
                className="w-full gap-0 sm:max-w-md"
                data-test="api-key-detail-drawer"
                onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                onCloseAutoFocus={returnFocus.onCloseAutoFocus}
            >
                <SheetHeader className="shrink-0 border-b px-6 pt-6 pr-14 pb-5">
                    <SheetTitle className="text-lg wrap-break-word">
                        {apiKey.name}
                    </SheetTitle>
                    <SheetDescription className="sr-only">
                        {t('apiKeys.detail.title')}
                    </SheetDescription>
                    <div>
                        <ApiKeyStatusBadge
                            status={apiKeyStatus(apiKey, openedAt)}
                        />
                    </div>
                </SheetHeader>
                <DrawerBody className="gap-6">
                    <dl className="grid gap-3 text-sm text-muted-foreground sm:grid-cols-2">
                        <div>
                            <dt className="font-medium text-foreground">
                                {t('apiKeys.list.key')}
                            </dt>
                            <dd className="font-mono break-all">
                                {apiKey.key_prefix}…
                            </dd>
                        </div>
                        <div>
                            <dt className="font-medium text-foreground">
                                {t('apiKeys.list.expires')}
                            </dt>
                            <dd>
                                {formatTimestamp(
                                    apiKey.expires_at,
                                    t('apiKeys.list.never'),
                                )}
                            </dd>
                        </div>
                        <div>
                            <dt className="font-medium text-foreground">
                                {t('apiKeys.list.lastUsed')}
                            </dt>
                            <dd>
                                {formatTimestamp(
                                    apiKey.last_used_at,
                                    t('apiKeys.list.neverUsed'),
                                )}
                            </dd>
                        </div>
                    </dl>
                    <section className="space-y-2">
                        <h3 className="text-sm font-medium">
                            {t('apiKeys.list.permissions')}
                        </h3>
                        {apiKey.scopes.length > 0 ? (
                            <div className="flex flex-wrap gap-1">
                                {apiKey.scopes.map((scope) => (
                                    <Badge key={scope} variant="outline">
                                        {apiKeyScopeLabel(scope)}
                                    </Badge>
                                ))}
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                {t('apiKeys.list.noPermissions')}
                            </p>
                        )}
                        {apiKey.effective_access && (
                            <ApiKeyEffectiveAccess
                                summary={apiKey.effective_access}
                            />
                        )}
                    </section>
                </DrawerBody>
                <SheetFooter className="shrink-0 flex-row justify-end border-t px-6">
                    <SheetClose asChild>
                        <Button variant="outline">{t('a11y.close')}</Button>
                    </SheetClose>
                    {onEdit && (
                        <Button onClick={onEdit}>
                            {t('apiKeys.detail.edit')}
                        </Button>
                    )}
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}
