<?php

declare(strict_types=1);

/**
 * Follow PHP application-class references from each checked-in migration. A
 * query-builder migration can still depend on current Eloquent behavior when
 * it delegates to an application service or action.
 *
 * @return array<string, int>
 */
function upgradeApplicationReferences(string $file): array
{
    $references = [];
    $tokens = token_get_all((string) file_get_contents($file));

    foreach ($tokens as $token) {
        if (is_array($token) && in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            $name = ltrim($token[1], '\\');

            if (str_starts_with($name, 'App\\') || str_starts_with($name, 'Database\\Migrations\\Support\\')) {
                $references[$name] ??= $token[2];
            }
        }
    }

    return $references;
}

$repository = $argv[1];
$migrations = glob($repository.'/database/migrations/*.php');
$referencesByFile = [];
$offenders = 0;

foreach ($migrations as $migration) {
    $queue = [[$migration, []]];
    $visited = $findings = [];

    for ($position = 0; $position < count($queue); $position++) {
        [$file, $chain] = $queue[$position];

        if (isset($visited[$file])) {
            continue;
        }

        $visited[$file] = true;
        $referencesByFile[$file] ??= upgradeApplicationReferences($file);

        foreach ($referencesByFile[$file] as $class => $line) {
            $relativeFile = substr($file, strlen($repository) + 1);
            $nextChain = [...$chain, "{$relativeFile}:{$line}"];

            if (str_starts_with($class, 'App\\Models\\')) {
                $findings[$class] ??= implode(' -> ', $nextChain)." -> {$class}";

                continue;
            }

            $dependency = str_starts_with($class, 'App\\')
                ? $repository.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php'
                : $repository.'/database/migrations/support/'.str_replace('\\', '/', substr($class, strlen('Database\\Migrations\\Support\\'))).'.php';

            if (is_file($dependency)) {
                $queue[] = [$dependency, $nextChain];
            }
        }
    }

    if ($findings !== []) {
        $offenders++;
        ksort($findings);

        foreach ($findings as $finding) {
            echo $finding."\n";
        }
    }
}

printf("Scanned %d migrations. %d reference live application models through PHP class names.\n", count($migrations), $offenders);
exit((int) ($offenders > 0));
