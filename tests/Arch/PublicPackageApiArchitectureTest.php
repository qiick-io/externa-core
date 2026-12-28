<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

test('application code uses the public Access, MCP OAuth and Settings APIs', function (): void {
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $violations = [];

    foreach (File::allFiles(app_path()) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $nodes = (new NodeTraverser(new NameResolver))->traverse($parser->parse($file->getContents()) ?? []);
        $names = [];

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

        foreach (array_unique($names) as $name) {
            if (! str_starts_with($name, 'Qiick\\Access\\') && ! str_starts_with($name, 'Qiick\\McpOAuth\\')
                && ! str_starts_with($name, 'Qiick\\Settings\\')) {
                continue;
            }

            try {
                $class = new ReflectionClass($name);
            } catch (ReflectionException) {
                // Namespace aliases and non-class names can occur in the same imports.
                continue;
            }

            if (preg_match('/@internal\b/', $class->getDocComment() ?: '') === 1) {
                $violations[] = $file->getRelativePathname().' uses '.$name;
            }
        }
    }

    expect($violations)->toBe([], implode("\n", $violations));
});
