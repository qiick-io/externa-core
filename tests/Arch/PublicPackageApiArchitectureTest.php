<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPStan\Analyser\FileAnalyser;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Registry as CollectorRegistry;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\Rules\DirectRegistry;
use Symfony\Component\Finder\SplFileInfo;

const PACKAGE_API_NEGATIVE_CONTROL = 'tests/Fixtures/PackageApiNegativeControl.php';

test('Externa uses public qiick package classes, constructors and methods', function (): void {
    $files = array_merge(
        File::allFiles(app_path()),
        File::allFiles(base_path('bootstrap')),
        File::allFiles(config_path()),
        File::allFiles(database_path()),
        File::allFiles(base_path('routes')),
        File::allFiles(base_path('tests')),
    );
    $fixture = base_path(PACKAGE_API_NEGATIVE_CONTROL);

    expect(findInternalPackageApiUses(array_filter(
        $files,
        static fn (SplFileInfo $file): bool => $file->getPathname() !== $fixture,
    )))->toBe([]);
});

test('the package API guard reports internal methods called on public classes', function (): void {
    $fixture = new SplFileInfo(base_path(PACKAGE_API_NEGATIVE_CONTROL), '', basename(PACKAGE_API_NEGATIVE_CONTROL));

    expect(findInternalPackageApiUses([$fixture]))->toEqualCanonicalizing([
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\\Access\\EffectivePermissionResolver::cachedVerdictCount',
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\\Access\\EffectivePermissionResolver::hasEffectiveSuperAdminAssignment',
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\\Access\\EffectivePermissionResolver::isAccountActive',
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\\Oidc\\Services\\SsoLoginAuthorizationService::pullCallbackLogin',
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\Oidc\Services\SsoLoginAuthorizationService::pullSecondFactor',
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\Oidc\Services\SsoLoginAuthorizationService::recordPendingSsoIdentityPromotion',
    ]);
});

/**
 * Scan product sources or a fixture through the same declaration and call checks.
 *
 * @param  array<int, SplFileInfo>  $files
 * @return list<string>
 */
function findInternalPackageApiUses(array $files): array
{
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $internalUses = [];
    $internalMethodNames = [];
    $candidateFiles = [];
    $isMethodCall = static fn (Node $node): bool => ($node instanceof MethodCall
        || $node instanceof NullsafeMethodCall || $node instanceof StaticCall)
        && $node->name instanceof Identifier;

    // Index declarations without loading classes that may depend on optional packages.
    foreach (glob(base_path('vendor/qiick/*/src'), GLOB_ONLYDIR) ?: [] as $sourcePath) {
        foreach (File::allFiles($sourcePath) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $contents = $file->getContents();
            if (! str_contains($contents, '@internal')) {
                continue;
            }

            foreach ($finder->findInstanceOf($parser->parse($contents) ?? [], ClassLike::class) as $class) {
                if (preg_match('/@internal\b/', $class->getDocComment()?->getText() ?? '') === 1) {
                    continue;
                }

                foreach ($class->getMethods() as $method) {
                    if ($method->isPublic() && preg_match('/@internal\b/', $method->getDocComment()?->getText() ?? '') === 1) {
                        $internalMethodNames[strtolower($method->name->toString())] = true;
                    }
                }
            }
        }
    }

    $methodPattern = '/\b(?:'.implode('|', array_keys($internalMethodNames)).')\b/i';

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $contents = $file->getContents();
        $hasPackageReference = stripos($contents, 'Qiick\\') !== false;
        $mayCallInternalMethod = $internalMethodNames !== [] && preg_match($methodPattern, $contents) === 1;
        if (! $hasPackageReference && ! $mayCallInternalMethod) {
            continue;
        }

        $path = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
        $nodes = (new NodeTraverser(new NameResolver))->traverse($parser->parse($contents) ?? []);

        if ($mayCallInternalMethod && $finder->findFirst($nodes, static fn (Node $node): bool => $isMethodCall($node)
            && isset($internalMethodNames[strtolower($node->name->toString())])) !== null) {
            $candidateFiles[] = $file->getPathname();
        }

        if (! $hasPackageReference) {
            continue;
        }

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

    if ($candidateFiles !== []) {
        // Resolve injected, container-resolved and inferred receivers as in the fleet package check.
        $analysis = (new ContainerFactory(base_path()))->create(
            sys_get_temp_dir().'/externa-package-api-phpstan-'.hash('sha256', base_path()),
            [__DIR__.'/package-api-phpstan.neon'],
            $candidateFiles,
            composerAutoloaderProjectPaths: [base_path()],
        );
        $analyser = $analysis->getByType(FileAnalyser::class);
        $analysis->getService('pathRoutingParser')->setAnalysedFiles($candidateFiles);
        $analysedFiles = array_fill_keys($candidateFiles, true);
        $rules = new DirectRegistry([]);
        $collectors = new CollectorRegistry([]);

        foreach ($candidateFiles as $path) {
            $result = $analyser->analyseFile($path, $analysedFiles, $rules, $collectors, static function (Node $node, Scope $scope) use ($isMethodCall, $internalMethodNames, &$internalUses): void {
                if (! $isMethodCall($node) || ! isset($internalMethodNames[strtolower($node->name->toString())])) {
                    return;
                }

                $type = match (true) {
                    $node instanceof StaticCall && $node->class instanceof Name => $scope->resolveTypeByName($node->class),
                    $node instanceof StaticCall => $scope->getType($node->class)->getObjectTypeOrClassStringObjectType(),
                    default => $scope->getType($node->var),
                };

                foreach ($type->getObjectClassReflections() as $class) {
                    if (! $class->hasNativeMethod($node->name->toString())) {
                        continue;
                    }

                    $method = $class->getNativeMethod($node->name->toString());
                    $declaringClass = $method->getDeclaringClass()->getName();
                    if (str_starts_with($declaringClass, 'Qiick\\') && $method->isInternal()->yes()) {
                        $relativePath = substr($scope->getFile(), strlen(base_path()) + 1);
                        $internalUses[] = $relativePath.' uses '.$declaringClass.'::'.$method->getName();
                    }
                }
            });

            expect($result->getErrors())->toBe([]);
        }
    }

    return array_values(array_unique($internalUses));
}
