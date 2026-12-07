<?php

declare(strict_types=1);

namespace App\Mcp\Resources\Concerns;

use App\Data\Api\ApiAccessData;
use App\Enums\ApiKeyScopeEnum;

/** MCP lists a resource and resolves its URI only when the bearer can read it. */
trait RequiresMcpResourceScopeTrait
{
    abstract protected function requiredScope(): ApiKeyScopeEnum;

    public function shouldRegister(): bool
    {
        $access = request()->attributes->get('apiAccess');

        return $access instanceof ApiAccessData && $access->apiKey?->allowsMcpScope($this->requiredScope()) === true;
    }
}
