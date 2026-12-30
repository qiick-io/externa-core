<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Drops list parameters sent as arrays (`?sort[]=id`), as if they were absent.
 *
 * The pages read them as text, and PHP cannot turn an array into text: without this the page fails
 * with a 500. The list pages already ignore other values they do not know.
 */
final class IgnoreArrayQueryParametersMiddleware
{
    /** @var list<string> */
    private const array TEXT_PARAMETERS = [
        'date', 'date_from', 'date_to', 'direction', 'event', 'format', 'log_name', 'q', 'sort', 'subject_type', 'tab',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        foreach (self::TEXT_PARAMETERS as $parameter) {
            if (is_array($request->query($parameter))) {
                $request->query->remove($parameter);
            }
        }

        return $next($request);
    }
}
