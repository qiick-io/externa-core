<?php

declare(strict_types=1);

namespace App\Traits;

use App\Data\Api\ApiAccessData;
use App\Enums\ApiKeyScopeEnum;

/**
 * MCP lists a resource and resolves its URI only when the bearer can read it. A migrated 1.5.x
 * MCP-only key is offered every resource, as 1.5.x did; the handler's own checks then apply.
 */
trait RequiresMcpResourceScopeTrait
{
    abstract protected function requiredScope(): ApiKeyScopeEnum;

    public function shouldRegister(): bool
    {
        $access = request()->attributes->get('apiAccess');

        return $access instanceof ApiAccessData && ($access->apiKey?->isLegacyMcpOnly() === true
            || $access->apiKey?->allowsMcpScope($this->requiredScope()) === true);
    }
}
