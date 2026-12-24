<?php

namespace App\Ai\Tools;

use App\Ai\Concerns\ChecksAiPermissionsTrait;
use App\Ai\Concerns\EnforcesAiCollectionPermissionsTrait;
use App\Ai\Concerns\LogsAiToolUseTrait;
use App\Ai\Concerns\RequiresDestructiveApprovalTrait;
use App\Ai\Support\SafeRemoteUrlValidator;
use App\Contracts\Ai\ClassifiesToolActionsContract;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Models\AiSyncSource;
use App\Models\Collection;
use App\Services\Ai\AiToolArgumentAllowlistService;
use App\Services\Api\CollectionPermissionEnforcerService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\QueryException;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * AI tool for configuring and inspecting AI sync sources.
 */
class ManageAiSyncSources implements Approvable, ClassifiesToolActionsContract, Tool
{
    use ChecksAiPermissionsTrait;
    use EnforcesAiCollectionPermissionsTrait;
    use LogsAiToolUseTrait;
    use RequiresDestructiveApprovalTrait;

    /**
     * @return list<string>
     */
    protected function writeActions(): array
    {
        return ['create', 'update', 'enable', 'disable'];
    }

    /**
     * @return list<string>
     */
    protected function destructiveActions(): array
    {
        return ['delete'];
    }

    /**
     * Describe what this tool does for the model.
     */
    public function description(): Stringable|string
    {
        return 'List, create, update, enable, disable, or delete scheduled remote JSON collection sync sources. Sources fetch public URLs; this tool sends and stores no credentials.';
    }

    /**
     * Execute the tool request and return a string result for the model.
     */
    public function handle(Request $request): Stringable|string
    {
        return $this->withAiToolLogging($request, function () use ($request): string {
            if (($refusal = $this->writeActionRefusal($request)) !== null) {
                return $refusal;
            }

            $action = trim((string) $request->string('action'));
            $permission = in_array($action, ['list', 'create'], true)
                ? PermissionEnum::CanCreateCollections
                : PermissionEnum::CanEditCollections;

            if ($error = $this->requirePermission($permission)) {
                return $error;
            }

            try {
                return match ($action) {
                    'list' => $this->listSources(),
                    'create' => $this->createSource($request),
                    'update' => $this->updateSource($request),
                    'enable' => $this->setEnabled($request, true),
                    'disable' => $this->setEnabled($request, false),
                    'delete' => $this->deleteSource($request),
                    default => 'Error: action deve essere list|create|update|enable|disable|delete.',
                };
            } catch (QueryException) {
                // Its message interpolates the bindings, which include a source's full URL.
                return 'Error: The sync source could not be saved. Nothing was changed.';
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->required()->description('list|create|update|enable|disable|delete'),
            'source_id' => $schema->integer(),
            'collection_id' => $schema->integer(),
            'url' => $schema->string()->description('Public JSON/API URL without credentials: no user:password@ and no token or key query parameter'),
            'upsert_key' => $schema->string(),
            'interval_minutes' => $schema->integer()->description('Minimum 1 minute'),
        ];
    }

    private function listSources(): string
    {
        $sources = AiSyncSource::query()
            ->where('user_id', $this->authenticatedUser()?->id)
            ->latest('id')
            ->get()
            ->map($this->sourcePayload(...));

        return json_encode(['sources' => $sources], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    private function createSource(Request $request): string
    {
        $url = trim((string) $request->string('url'));

        if ($error = SafeRemoteUrlValidator::validate($url)) {
            return $error;
        }

        $collection = Collection::query()->find($request->integer('collection_id'));

        if ($collection === null) {
            return 'Error: Collection not found.';
        }

        // Each run checks the rows again as this user, new fields and upserts included.
        if (! app(CollectionPermissionEnforcerService::class)->allowsWithinCollectionGrants(
            $this->aiPermissionRequest(),
            $collection,
            CollectionPermissionActionEnum::Create,
        )) {
            return 'Error: This action is unauthorized for the collection.';
        }

        $source = AiSyncSource::query()->create([
            'user_id' => $this->authenticatedUser()?->id,
            'collection_id' => $collection->id,
            'url' => $url,
            'upsert_key' => trim((string) $request->string('upsert_key')) ?: null,
            'interval_minutes' => max(1, $request->integer('interval_minutes', 60)),
            'enabled' => true,
        ]);

        return $this->sourceJson($source);
    }

    private function updateSource(Request $request): string
    {
        $source = $this->ownedSource($request);

        if (is_string($source)) {
            return $source;
        }

        $attributes = [];

        if ($request->filled('url')) {
            $url = trim((string) $request->string('url'));

            if ($error = SafeRemoteUrlValidator::validate($url)) {
                return $error;
            }

            $attributes['url'] = $url;

            if ($url !== $source->url) {
                // A stored token belongs to the old host; never send it to a URL the assistant chose.
                $attributes['auth_bearer'] = null;
            }
        }

        if ($request->filled('upsert_key')) {
            $attributes['upsert_key'] = trim((string) $request->string('upsert_key')) ?: null;
        }

        if ($request->filled('interval_minutes')) {
            $attributes['interval_minutes'] = max(1, $request->integer('interval_minutes'));
        }

        if ($attributes === []) {
            return 'Error: No fields to update.';
        }

        if (isset($attributes['url'])) {
            // Compare-and-set on the URL read above, written as one statement: a repair or edit
            // in between makes this fail instead of pairing its token with the assistant's URL.
            $isUpdated = AiSyncSource::query()->whereKey($source->getKey())->where('url', $source->url)->update($attributes) === 1;

            if (! $isUpdated) {
                return 'Error: The sync source changed in the meantime. Nothing was changed; read it again.';
            }
        } else {
            $source->update($attributes);
        }

        return $this->sourceJson($source->fresh());
    }

    private function setEnabled(Request $request, bool $enabled): string
    {
        $source = $this->ownedSource($request);

        if (is_string($source)) {
            return $source;
        }

        $source->update(['enabled' => $enabled]);

        return $this->sourceJson($source->fresh());
    }

    private function deleteSource(Request $request): string
    {
        $source = $this->ownedSource($request);

        if (is_string($source)) {
            return $source;
        }

        $source->delete();

        return json_encode(['ok' => true, 'deleted' => $source->id], JSON_PRETTY_PRINT) ?: '{}';
    }

    private function ownedSource(Request $request): AiSyncSource|string
    {
        $source = AiSyncSource::query()
            ->where('user_id', $this->authenticatedUser()?->id)
            ->find($request->integer('source_id'));

        return $source ?? 'Error: Sync source not found.';
    }

    private function sourceJson(AiSyncSource $source): string
    {
        return json_encode([
            'ok' => true,
            'source' => $this->sourcePayload($source),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    /**
     * A source as the model sees it: never its token, and never a URL with credentials (a source
     * saved by an earlier release may hold one); that source is named by id so it can be fixed.
     *
     * @return array<string, mixed>
     */
    private function sourcePayload(AiSyncSource $source): array
    {
        $payload = $source->makeHidden('auth_bearer')->toArray();
        // Results are stored, shown and audited like arguments: scheme, host, port and path only.
        $payload['url'] = app(AiToolArgumentAllowlistService::class)->storedUrl((string) $source->url);

        if (app(AiToolArgumentAllowlistService::class)->hasCredentials((string) $source->url)) {
            $payload['url'] = null;
            $payload['url_hidden'] = 'The URL of source #'.$source->id.' contains credentials, so it is not shown and the source does not run. Set a public URL.';
        }

        return $payload;
    }
}
