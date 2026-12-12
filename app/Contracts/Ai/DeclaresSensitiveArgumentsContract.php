<?php

declare(strict_types=1);

namespace App\Contracts\Ai;

/**
 * A tool whose arguments include credentials. The tool registry publishes them as
 * `writeOnly` in the input schema, and AiSensitiveToolArgumentService keeps their values
 * out of conversation history, pending approvals and the chat stream.
 */
interface DeclaresSensitiveArgumentsContract
{
    /**
     * @return list<string> declared argument names whose values are secrets
     */
    public function sensitiveArguments(): array;
}
