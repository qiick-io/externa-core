<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Ai\Concerns\EnforcesAiCollectionPermissionsTrait;
use App\Ai\Concerns\EnforcesAiFileAccessTrait;
use App\Ai\Support\AiActivityLogger;
use App\Ai\Tools\ManageCollectionItems;
use App\Ai\Tools\ManageCollections;
use App\Ai\Tools\ManageFiles;
use App\Ai\Tools\QueryCollectionItems;
use App\Ai\Tools\SearchSimilarCollectionItems;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FilePermissionActionEnum;
use App\Mcp\Adapters\RegistryMcpToolAdapter;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\User;
use App\Services\Ai\AiToolArgumentAllowlistService;
use App\Traits\ValidatesMcpArgumentsTrait;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Ai\Contracts\Tool as LaravelAiTool;
use Laravel\Ai\Tools\Request as AiToolRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * Thin MCP tool → shared AI registry / AppAssistant tools (AuthZ + audit, surface=mcp).
 *
 * Multi-action Manage* tools are registered as Destructive in the shared catalog, so
 * read-only MCP wrappers invoke them directly (still inside the tool's permission
 * checks) when {@see usesExecutor()} is false. Write wrappers use the executor so
 * approval + write gates apply.
 */
trait DelegatesToRegistryMcpToolTrait
{
    use EnforcesAiCollectionPermissionsTrait;
    use EnforcesAiFileAccessTrait;
    use ValidatesMcpArgumentsTrait;

    /**
     * Registry / AppAssistant tool class basename (e.g. QueryCollectionItems).
     */
    abstract protected function registryToolName(): string;

    /**
     * Map MCP arguments onto the underlying tool's input shape.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function mapArguments(array $arguments): array
    {
        return $arguments;
    }

    /**
     * Whether this MCP tool may appear when AI_MCP_WRITE_ENABLED is off.
     */
    protected function isWriteTool(): bool
    {
        return false;
    }

    /**
     * When true, route through {@see RegistryMcpToolAdapter} (write gate + approval).
     * Read wrappers over Manage* tools set this to false.
     */
    protected function usesExecutor(): bool
    {
        return $this->isWriteTool();
    }

    public function shouldRegister(): bool
    {
        $apiKey = $this->aiRequestApiAccess()?->apiKey;
        $isWriteEnabled = (bool) config('ai.tools.write_enabled', true) && (bool) config('ai.mcp.write_enabled', true);

        // 1.5.x offered every read tool, and write tools with mcp:write; each tool's resource check then refused.
        if ($apiKey?->isLegacyMcpOnly() === true) {
            return ! $this->isWriteTool()
                || ($isWriteEnabled && in_array(ApiKeyScopeEnum::LEGACY_MCP_WRITE, $apiKey->scopes ?? [], true));
        }

        return $apiKey?->allowsMcpScope($this->requiredScope()) === true
            && (! $this->isWriteTool() || $isWriteEnabled);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! $this->shouldRegister()) {
            return Response::error('The key cannot use this tool on that resource.');
        }

        $this->validateArgumentTypes($request);

        $actor = auth()->user();
        $actor = $actor instanceof Authenticatable ? $actor : null;
        $arguments = $this->mapArguments($request->all());

        if ($this->usesExecutor()) {
            if ($error = $this->requestScopedWriteError($arguments)) {
                return Response::error($error);
            }

            return $this->handleViaExecutor($arguments, $actor);
        }

        return $this->handleViaDirectTool($arguments, $actor);
    }

    private function requiredScope(): ApiKeyScopeEnum
    {
        return match ([$this->registryToolName() === 'ManageFiles', $this->isWriteTool()]) {
            [true, true] => ApiKeyScopeEnum::FilesWrite,
            [true, false] => ApiKeyScopeEnum::FilesRead,
            [false, true] => ApiKeyScopeEnum::CollectionsWrite,
            [false, false] => ApiKeyScopeEnum::CollectionsRead,
        };
    }

    /**
     * Authorize an API-key write against the key's scope before the executor runs it or parks it
     * for approval: collection Update/Create + item_filter, or file Update (role ACL,
     * `collection_slugs`, scopes, owner ceiling). Session callers return null; the
     * tool re-checks their permissions when it runs.
     *
     * The approved call runs again under the same key (`pending_tool_calls.api_key_id`,
     * rebuilt by `AiToolExecutorService::approveAndExecute()`), so its scopes apply twice:
     * here before it is parked, and when it runs.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function requestScopedWriteError(array $arguments): ?string
    {
        if ($this->aiRequestApiAccess() === null) {
            return null;
        }

        if ($this->registryToolName() === 'ManageFiles') {
            return $this->guardAiFileAction(FilePermissionActionEnum::Update);
        }

        // Schema tools: ManageCollections checks the key's scope, role and collection list
        // itself, for every schema change, before it writes anything.
        if ($this->registryToolName() === 'ManageCollections') {
            return null;
        }

        if (isset($arguments['item_id'])) {
            $item = CollectionItem::query()->with('collection')->find((int) $arguments['item_id']);
            $collection = $item?->collection;

            if ($item === null || $collection === null) {
                return 'Error: Item not found.';
            }

            return $this->guardAiCollectionAction($collection, CollectionPermissionActionEnum::Update)
                ?? $this->guardAiItemWritable($collection, $item);
        }

        $collection = Collection::query()->find((int) ($arguments['collection_id'] ?? 0));

        if ($collection === null) {
            return 'Error: Collection not found.';
        }

        return $this->guardAiCollectionAction($collection, CollectionPermissionActionEnum::Create);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function handleViaExecutor(array $arguments, ?Authenticatable $actor): Response|ResponseFactory
    {
        $payload = app(RegistryMcpToolAdapter::class)->callTool(
            $this->registryToolName(),
            $arguments,
            $actor,
        );

        $text = $payload['content'][0]['text'] ?? ($payload['isError'] ? 'Tool call failed.' : 'OK');

        // A tool refuses with an `Error:` string, which the executor reports as a run that
        // finished; MCP clients must see it as an error, as on the direct path below.
        if ($payload['isError'] || (is_string($text) && str_starts_with($text, 'Error:'))) {
            return Response::error(is_string($text) ? $text : 'Tool call failed.');
        }

        $structured = $payload['structuredContent'] ?? null;

        if (is_array($structured) && $structured !== []) {
            return Response::structured($structured);
        }

        return Response::text(is_string($text) ? $text : (json_encode($text) ?: ''));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function handleViaDirectTool(array $arguments, ?Authenticatable $actor): Response|ResponseFactory
    {
        $tool = $this->resolveLaravelAiTool();
        $result = (string) $tool->handle(new AiToolRequest($arguments));
        $failed = str_starts_with($result, 'Error:');

        if ($actor instanceof User) {
            AiActivityLogger::toolDecision(
                actor: $actor,
                tool: $this->name(),
                arguments: app(AiToolArgumentAllowlistService::class)->arguments($this->registryToolName(), $arguments),
                decision: $failed ? 'denied' : 'executed',
                status: $failed ? 'denied' : 'ok',
                surface: 'mcp',
                result: $result,
            );
        }

        if ($failed) {
            return Response::error($result);
        }

        return Response::text($result);
    }

    private function resolveLaravelAiTool(): LaravelAiTool
    {
        $class = match ($this->registryToolName()) {
            'ManageCollections' => ManageCollections::class,
            'ManageCollectionItems' => ManageCollectionItems::class,
            'ManageFiles' => ManageFiles::class,
            'QueryCollectionItems' => QueryCollectionItems::class,
            'SearchSimilarCollectionItems' => SearchSimilarCollectionItems::class,
            default => throw new \RuntimeException('Unknown registry tool ['.$this->registryToolName().'].'),
        };

        $tool = app($class);

        if (! $tool instanceof LaravelAiTool) {
            throw new \RuntimeException('Resolved tool is not a laravel/ai Tool.');
        }

        return $tool;
    }
}
