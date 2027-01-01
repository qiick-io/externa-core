<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * Keeps database diagnostics out of logs even when a domain error wraps the failure.
 *
 * @see https://github.com/qiick-io/app-ui/blob/a173c6d3a974dde08573181e6f2618e0f53638b7/standards/templates/product/app/Services/PersonalDataDatabaseErrorService.php
 */
final class PersonalDataDatabaseErrorService
{
    /** Return false after logging to stop Laravel from also reporting the original exception. */
    public function report(Throwable $exception): ?false
    {
        $context = $this->context($exception);

        if ($context === null) {
            return null;
        }

        Log::error('Database operation failed.', $context);

        return false;
    }

    /** @return array{exception_class: class-string<PDOException>, exception_code: int|string|null}|null */
    public function context(Throwable $exception): ?array
    {
        while (! $exception instanceof PDOException) {
            $exception = $exception->getPrevious();

            if ($exception === null) {
                return null;
            }
        }

        $code = $exception->getCode();

        return [
            'exception_class' => $exception::class,
            'exception_code' => is_int($code) || (is_string($code) && preg_match('/\A[A-Z0-9]{5}\z/D', $code) === 1) ? $code : null,
        ];
    }
}
