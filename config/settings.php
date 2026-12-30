<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Appearance setting keys (project scope)
    |--------------------------------------------------------------------------
    */

    'appearance' => [
        'keys' => [
            'theme_preset',
            'project_color',
            'project_color_dark',
            'project_logo',
            'project_logo_dark',
            'public_favicon',
            'default_appearance',
        ],
        'defaults' => [
            'theme_preset' => 'ottanio',
            'project_color' => null,
            'project_color_dark' => null,
            'project_logo' => null,
            'project_logo_dark' => null,
            'public_favicon' => null,
            'default_appearance' => 'system',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Project setting keys (project scope)
    |--------------------------------------------------------------------------
    */

    'project' => [
        'keys' => [
            'app_name',
            'name',
            'description',
            'url',
            'default_language',
            'content_locales',
            'default_content_locale',
            'fallback_content_locales',
            'sidebar_modules',
            'password_policy',
            'breach_check',
            'login_max_attempts',
            'registration_enabled',
            'default_user_role',
            'email_verification_required',
            'two_factor_required',
            'allowed_domains',
            'public_api_allowed_origins',
            'allowed_transformations',
            'preset_transformations',
            'report_issue_url',
            'report_bug_url',
            'report_error_url',
            'activity_keep_latest',
            'activity_retention_days',
            'activity_max_rows',
            'webhook_url',
            'webhook_secret',
            'notifier_slack_webhook_url',
            'notifier_telegram_bot_token',
            'notifier_telegram_chat_id',
            'notifier_event_types',
            'deploy_hooks',
            'deploy_on_publish',
            'oidc_enabled',
            'oidc_issuer',
            'oidc_client_id',
            'oidc_client_secret',
            'oidc_button_label',
            'oidc_jit_provisioning',
            'oidc_auto_link',
            'oidc_only',
            'preview_url_default',
            'revision_retention_count',
            'revision_retention_days',
            'files_max_upload_bytes',
            'chat_max_upload_bytes',
        ],
        'defaults' => [
            'app_name' => null,
            'name' => null,
            'description' => null,
            'url' => null,
            'default_language' => 'en',
            // Seed from config/collections.php; project settings become source of truth once saved
            'content_locales' => null,
            'default_content_locale' => null,
            'fallback_content_locales' => null,
            'sidebar_modules' => [
                // ai is pinned first + locked (always on); dashboard is locked but reorderable below
                ['id' => 'ai', 'enabled' => true, 'locked' => true],
                ['id' => 'dashboard', 'enabled' => true, 'locked' => true],
                ['id' => 'files', 'enabled' => true, 'locked' => false],
                ['id' => 'collections', 'enabled' => true, 'locked' => false],
                ['id' => 'chat', 'enabled' => true, 'locked' => false],
                ['id' => 'activity', 'enabled' => true, 'locked' => false],
                ['id' => 'users', 'enabled' => true, 'locked' => false],
                ['id' => 'groups', 'enabled' => true, 'locked' => false],
                ['id' => 'settings', 'enabled' => true, 'locked' => false],
            ],
            // Read as strong (ProjectSecuritySettingsService). Null means never saved, which keeps
            // breach_check off unless a 1.5 install had saved strong, the policy that included it.
            'password_policy' => null,
            // Null until saved; see ProjectSecuritySettingsService::normalize().
            'breach_check' => null,
            'login_max_attempts' => 5,
            // Secure-by-default for fresh installs; existing DB-stored values win (#272).
            'registration_enabled' => false,
            'default_user_role' => null,
            'email_verification_required' => false,
            'two_factor_required' => false,
            'allowed_domains' => [],
            'public_api_allowed_origins' => [],
            'allowed_transformations' => ['thumbnail'],
            // Structured image presets (GD-backed; see FileTransformService)
            'preset_transformations' => [
                [
                    'key' => 'thumbnail',
                    'fit' => 'contain',
                    'width' => 128,
                    'height' => 128,
                    'quality' => 82,
                    'without_enlargement' => true,
                    'format' => 'auto',
                ],
                [
                    'key' => 'small',
                    'fit' => 'contain',
                    'width' => 64,
                    'height' => 64,
                    'quality' => 82,
                    'without_enlargement' => true,
                    'format' => 'auto',
                ],
                [
                    'key' => 'medium',
                    'fit' => 'contain',
                    'width' => 256,
                    'height' => 256,
                    'quality' => 82,
                    'without_enlargement' => true,
                    'format' => 'auto',
                ],
                // Grid / cover previews (~2× typical card CSS size on retina)
                [
                    'key' => 'card',
                    'fit' => 'inside',
                    'width' => 512,
                    'height' => 512,
                    'quality' => 82,
                    'without_enlargement' => true,
                    'format' => 'auto',
                ],
            ],
            'report_issue_url' => null,
            // Fallback for settings nav + Project settings form; empty/null overrides stay empty
            'report_bug_url' => 'https://github.com/qiick-io/externa-core/issues/new?template=bug_report.yml',
            'report_error_url' => null,
            // Activity log retention: the defaults of qiick/laravel-audit.
            'activity_keep_latest' => 10000,
            'activity_retention_days' => 365,
            'activity_max_rows' => null,
            'webhook_url' => null,
            // Stored encrypted via Crypt; never share plaintext on Inertia shared()
            'webhook_secret' => null,
            'notifier_slack_webhook_url' => null,
            'notifier_telegram_bot_token' => null,
            'notifier_telegram_chat_id' => null,
            // null = all selectable domain events (legacy default)
            'notifier_event_types' => null,
            // Named deploy hooks; each URL stored encrypted via Crypt
            'deploy_hooks' => [],
            'deploy_on_publish' => false,
            'oidc_enabled' => false,
            'oidc_issuer' => null,
            'oidc_client_id' => null,
            // Stored encrypted via Crypt; never share plaintext on Inertia shared()/forEdit()
            'oidc_client_secret' => null,
            'oidc_button_label' => null,
            'oidc_jit_provisioning' => false,
            'oidc_auto_link' => false,
            'oidc_only' => false,
            // Live Preview URL template fallback (tokens: {{id}} {{slug}} {{collection}} {{locale}} {{version}} {{token}})
            'preview_url_default' => null,
            // Null = unlimited; collections can override per axis
            'revision_retention_count' => null,
            'revision_retention_days' => null,
            // Null = unlimited (infra PHP/nginx limits still apply to single-request uploads)
            'files_max_upload_bytes' => null,
            // Default chat attachment cap (25 MiB); null still allowed via settings UI for unlimited
            'chat_max_upload_bytes' => 25 * 1024 * 1024,
            // null/empty = config/files.php upload_allowed_mimes (1.3.0 floor)
            'upload_allowed_mimes' => null,
            // null/empty = no extra extension filter (MIME allowlist still applies)
            'upload_allowed_extensions' => null,
            // SVG is XSS-prone when served/inlined; opt-in only (hard floor otherwise)
            'upload_allow_svg' => false,
        ],
        'sidebar_module_ids' => [
            'ai',
            'dashboard',
            'files',
            'collections',
            'chat',
            'activity',
            'users',
            'groups',
            'settings',
        ],
        // Always rendered/stored first; not drag-reorderable in settings UI
        'sidebar_pinned_module_ids' => [
            'ai',
        ],
        'password_policies' => ['strong'],
        'allowed_transformations' => ['thumbnail'],
        // Fits mapped in FileTransformService (GD). Formats limited to what GD can encode.
        'transform_fits' => ['contain', 'cover', 'inside', 'outside'],
        'transform_formats' => ['auto', 'jpeg', 'png', 'webp'],
    ],

];
