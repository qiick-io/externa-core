<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\App;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\DynamicStaticMethodReturnTypeExtension;
use PHPStan\Type\Type;

/**
 * Keep the resolved service type in the isolated package API scan without booting Laravel's container.
 */
final class AppFacadeReturnTypeExtension implements DynamicStaticMethodReturnTypeExtension
{
    public function getClass(): string
    {
        return App::class;
    }

    public function isStaticMethodSupported(MethodReflection $methodReflection): bool
    {
        return in_array($methodReflection->getName(), ['build', 'get', 'make', 'makeWith'], true);
    }

    public function getTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, Scope $scope): ?Type
    {
        $argument = $methodCall->getArgs()[0] ?? null;
        if ($argument === null || $argument->unpack) {
            return null;
        }

        $type = $scope->getType($argument->value);

        return $type->isClassString()->yes() ? $type->getClassStringObjectType() : null;
    }
}
