<?php

declare(strict_types=1);

namespace Qiick\Standards\Conformance\Support;

/**
 * The check cannot tell right from wrong on this database engine (C79: only MySQL and
 * MariaDB tell DATETIME from TIMESTAMP). The suite skips it instead of passing it, so a
 * divergence for it never looks stale on an engine that cannot see the difference.
 */
final class ConformanceCheckNotApplicableException extends \RuntimeException {}
