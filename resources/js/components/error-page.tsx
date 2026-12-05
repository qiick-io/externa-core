import { Link } from '@inertiajs/react';
import { FileQuestion, Lock, ServerCrash, Wrench } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';

const statusIcons = {
    403: Lock,
    404: FileQuestion,
    500: ServerCrash,
    503: Wrench,
};

type ErrorPageProps = {
    status: keyof typeof statusIcons;
    recoveryHref: string;
    isSignedIn: boolean;
    /** An opaque support identifier, when the server logged the incident. */
    requestId?: string;
};

/** Browser error content for either product layout, with a single recovery action. */
export function ErrorPage({
    status,
    recoveryHref,
    isSignedIn,
    requestId,
}: ErrorPageProps) {
    const { t } = useTranslation();
    const Icon = statusIcons[status];
    const title = t(`errors.${status}.title`);

    return (
        <Empty>
            <EmptyHeader>
                <p className="text-sm font-medium text-muted-foreground">
                    {status}
                </p>
                <EmptyMedia
                    variant="icon"
                    className="bg-primary/10 text-primary"
                >
                    <Icon />
                </EmptyMedia>
                <EmptyTitle>
                    <h1>{title}</h1>
                </EmptyTitle>
                <EmptyDescription>
                    {t(`errors.${status}.description`)}
                </EmptyDescription>
                {requestId && (
                    <p className="text-sm text-muted-foreground">
                        {t('errors.requestId', { id: requestId })}
                    </p>
                )}
            </EmptyHeader>
            <EmptyContent>
                <Button asChild>
                    <Link href={recoveryHref}>
                        {t(isSignedIn ? 'errors.dashboard' : 'errors.signIn')}
                    </Link>
                </Button>
            </EmptyContent>
        </Empty>
    );
}
