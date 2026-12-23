<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** The scheduled activity log purge ran out of time or waited too long: the next run continues. */
final class ActivityPurgeStoppedException extends RuntimeException {}
