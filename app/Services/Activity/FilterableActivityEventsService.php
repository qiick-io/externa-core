<?php

declare(strict_types=1);

namespace App\Services\Activity;

/**
 * Canonical activity-log event names exposed to admin filters and AI tools.
 */
final class FilterableActivityEventsService
{
    /**
     * @var list<string>
     */
    public const ALL = [
        'created',
        'updated',
        'deleted',
        'restored',
        'login',
        'logout',
        'failed',
        'ai_prompt',
        'ai_response',
        'ai_tool',
        'ai_mutation',
        'settings_updated',
        'chat_message',
        'chat_message_deleted',
        'chat_message_edited',
        'chat_message_pinned',
        'chat_message_unpinned',
        'chat_participants_added',
        'chat_participant_left',
        'permissions_synced',
        'roles_synced',
        'groups_synced',
        'members_synced',
        'collection_permissions_synced',
        'file_permissions_synced',
        'activity_exported',
        'activity_purged',
        'access_assignment_archived',
        'access_assignment_restored',
        'access_group_split',
        'ai_sync_source_repaired',
        'ai_tool_arguments_scrubbed',
        'anonymised',
        'api_key_revoked',
        'api_key_service_owner_imported',
        'api_key_service_owner_confirmed',
        'api_key_ownership_review_completed',
        'api_key_service_principal_replaced',
        'api_key_spatie_fallback_imported',
        'api_key_spatie_fallback_revoked',
        'api_key_unverified_owner_imported',
        'legacy_mcp_only_marked',
        'begin.authenticator_locked',
        'begin.caller_denied',
        'begin.context_denied',
        'begin.method_unavailable',
        'begin.succeeded',
        'begin.throttled',
        'begin.validation_failed',
        'deploy_triggered',
        'email_ownership_verified_by_operator',
        'erasure_completed',
        'identity_confirmation_session_ended',
        'mcp_oauth_disabled',
        'mcp_oauth_enabled',
        'oauth_authorized',
        'oauth_client_blocked',
        'oauth_redirect_host_blocked',
        'oauth_redirect_host_unblocked',
        'oauth_revoked',
        'protected.caller_denied',
        'protected.proof_denied',
        'public_api_cache_flushed',
        'resource_grant_imported',
        'resource_grant_rebound',
        'revoked',
        'second_factors_reset',
        'rotated',
        'sign_in.otp_replay',
        'verify.authenticator_locked',
        'verify.caller_denied',
        'verify.context_denied',
        'verify.expired',
        'verify.otp_replay',
        'verify.replay_or_expiry',
        'verify.session_terminated',
        'verify.succeeded',
        'verify.throttled',
        'verify.validation_failed',
        'webhook_token_rotated',
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return self::ALL;
    }

    public static function isValid(string $event): bool
    {
        return in_array($event, self::ALL, true);
    }
}
