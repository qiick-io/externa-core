import type { ProjectAppearance } from '@/types/appearance';
import type { Auth } from '@/types/auth';
import type {
    SharedDeployProps,
    SharedProjectSettings,
} from '@/types/project-settings';

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            appVersion: string;
            appBuild: string | null;
            auth: Auth;
            locale: string;
            availableLocales: Record<string, string>;
            sidebarOpen: boolean;
            collectionLocales: string[];
            collectionLocaleMeta: Array<{
                code: string;
                name: string;
                flag: string;
            }>;
            defaultContentLocale: string;
            notifications: {
                unread_count: number;
            };
            notificationSounds: {
                sound_chat_enabled: boolean;
                sound_notifications_enabled: boolean;
            };
            chat: {
                unread_count: number;
                unread_private: number;
                unread_collection: number;
            };
            healthBadge: {
                status: 'ok' | 'warn' | 'fail';
                label: string;
            } | null;
            realtime: {
                enabled: boolean;
                broadcaster: string;
            };
            projectAppearance: ProjectAppearance;
            projectSettings: SharedProjectSettings;
            /** The password policy hint shown under new-password fields. */
            passwordGuidance: string;
            /** The minimum length of that policy, for the strength meter. */
            passwordMinLength: number;
            /** OAuth for remote MCP clients is on: Settings → Connected apps exists. */
            /** Standalone direct / group chats (deprecated in 1.6, removed in 2.0): the /chat hub is in the nav. */
            isStandaloneChatEnabled: boolean;
            deploy: SharedDeployProps;
            [key: string]: unknown;
        };
    }
}
