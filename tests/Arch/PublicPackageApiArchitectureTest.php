<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

test('Externa uses public qiick package classes and constructors', function (): void {
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $internalUses = [];
    $allowlist = [
        // laravel-oidc: the IdP fake has fixed DNS. This transport test still needs successive DNS answers.
        'tests/Feature/Webhooks/DnsRebindingTest.php uses Qiick\Oidc\Factories\OidcOutboundStackFactory',
        'tests/Feature/Webhooks/DnsRebindingTest.php uses Qiick\Oidc\Services\IdentityProviderHttpService',
    ];

    $files = array_merge(
        File::allFiles(app_path()),
        File::allFiles(config_path()),
        File::allFiles(database_path()),
        File::allFiles(base_path('routes')),
        File::allFiles(base_path('tests')),
    );

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $contents = $file->getContents();
        if (stripos($contents, 'Qiick\\') === false) {
            continue;
        }

        $path = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
        $nodes = (new NodeTraverser(new NameResolver))->traverse($parser->parse($contents) ?? []);
        $names = [];
        $constructors = [];

        // Include unused imports as well as references written with aliases or full names.
        foreach ($finder->findInstanceOf($nodes, Use_::class) as $import) {
            foreach ($import->uses as $item) {
                $names[] = $item->name->toString();
            }
        }

        foreach ($finder->findInstanceOf($nodes, GroupUse::class) as $import) {
            foreach ($import->uses as $item) {
                $names[] = $import->prefix.'\\'.$item->name;
            }
        }

        foreach ($finder->findInstanceOf($nodes, FullyQualified::class) as $name) {
            $names[] = $name->toString();
        }

        foreach ($finder->findInstanceOf($nodes, New_::class) as $construction) {
            if ($construction->class instanceof FullyQualified) {
                $constructors[$construction->class->toString()] = true;
            }
        }

        foreach (array_unique($names) as $name) {
            if (stripos($name, 'Qiick\\') !== 0) {
                continue;
            }

            try {
                $class = new ReflectionClass($name);
            } catch (ReflectionException) {
                // Namespace aliases and non-class names can occur in the same imports.
                continue;
            }

            if (preg_match('/@internal\b/', $class->getDocComment() ?: '') === 1) {
                $internalUses[] = $path.' uses '.$name;
            } elseif (isset($constructors[$name]) && preg_match('/@internal\b/', $class->getConstructor()?->getDocComment() ?: '') === 1) {
                $internalUses[] = $path.' uses '.$name.'::__construct';
            }
        }
    }

    expect($internalUses)->toEqualCanonicalizing($allowlist);
});
