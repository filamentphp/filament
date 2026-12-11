<?php

use Filament\Tests\Rector\Rules\AddUnexposedToLivewireMethodsRector;
use Filament\Tests\Rector\Rules\MovePestTestClassesToEndRector;
use Filament\Tests\Rector\Rules\ScopePestTestHelpersRector;
use Rector\Caching\ValueObject\Storage\MemoryCacheStorage;
use Rector\CodeQuality\Rector\Assign\CombinedAssignRector;
use Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector;
use Rector\CodeQuality\Rector\Expression\InlineIfToExplicitIfRector;
use Rector\CodeQuality\Rector\FuncCall\CompactToVariablesRector;
use Rector\CodeQuality\Rector\FuncCall\InlineIsAInstanceOfRector;
use Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector;
use Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector;
use Rector\CodeQuality\Rector\If_\SimplifyIfReturnBoolRector;
use Rector\CodingStyle\Rector\ArrowFunction\ArrowFunctionDelegatingCallToFirstClassCallableRector;
use Rector\CodingStyle\Rector\Assign\SplitDoubleAssignRector;
use Rector\CodingStyle\Rector\FuncCall\FunctionFirstClassCallableRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Concat\RemoveConcatAutocastRector;
use Rector\DeadCode\Rector\MethodCall\RemoveNullNamedArgOnNullDefaultParamRector;
use Rector\DeadCode\Rector\PropertyProperty\RemoveNullPropertyInitializationRector;
use Rector\DeadCode\Rector\Ternary\TernaryToBooleanOrFalseToBooleanAndRector;
use Rector\EarlyReturn\Rector\If_\ChangeIfElseValueAssignToEarlyReturnRector;
use Rector\EarlyReturn\Rector\If_\RemoveAlwaysElseRector;
use Rector\Php55\Rector\FuncCall\GetCalledClassToStaticClassRector;
use Rector\Php56\Rector\FuncCall\PowToExpRector;
use Rector\Php70\Rector\FuncCall\RandomFunctionRector;
use Rector\Php71\Rector\TryCatch\MultiExceptionCatchRector;
use Rector\Php74\Rector\Assign\NullCoalescingOperatorRector;
use Rector\Php74\Rector\If_\IfToNullCoalescingAssignRector;
use Rector\Php74\Rector\Property\RestoreDefaultNullToNullableTypePropertyRector;
use Rector\Php80\Rector\Catch_\RemoveUnusedVariableInCatchRector;
use Rector\Php80\Rector\FuncCall\ClassOnObjectRector;
use Rector\Php80\Rector\Identical\StrStartsWithRector;
use Rector\Php80\Rector\NotIdentical\StrContainsRector;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;
use Rector\Php84\Rector\Param\ExplicitNullableParamTypeRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrayAnyAllClosureParamTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrayFunctionClosureParamTypeRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayMapRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayReduceRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/docs-assets/app/app',
        __DIR__ . '/docs-assets/app/config',
        __DIR__ . '/docs-assets/app/database',
        __DIR__ . '/docs-assets/app/routes',
        __DIR__ . '/docs-assets/app/tests',
        __DIR__ . '/packages',
        __DIR__ . '/tests',
    ])
    ->withAutoloadPaths([
        __DIR__ . '/tests/src',
        __DIR__ . '/docs-assets/app/app',
    ])
    ->withCache(
        cacheDirectory: __DIR__ . '/.rector.cache',
        // Trait eligibility changes when another component starts using it.
        cacheClass: MemoryCacheStorage::class,
    )
    ->withTypeCoverageLevel(0)
    ->withDeadCodeLevel(0)
    ->withCodeQualityLevel(0)
    ->withRules([
        ScopePestTestHelpersRector::class,
        MovePestTestClassesToEndRector::class,
        CombinedAssignRector::class,
        SimplifyEmptyCheckOnEmptyArrayRector::class,
        InlineIfToExplicitIfRector::class,
        CompactToVariablesRector::class,
        InlineIsAInstanceOfRector::class,
        SimplifyUselessVariableRector::class,
        ExplicitNullableObjectInstanceRector::class,
        SimplifyIfReturnBoolRector::class,
        ArrowFunctionDelegatingCallToFirstClassCallableRector::class,
        SplitDoubleAssignRector::class,
        FunctionFirstClassCallableRector::class,
        RemoveConcatAutocastRector::class,
        RemoveNullNamedArgOnNullDefaultParamRector::class,
        RemoveNullPropertyInitializationRector::class,
        TernaryToBooleanOrFalseToBooleanAndRector::class,
        ChangeIfElseValueAssignToEarlyReturnRector::class,
        RemoveAlwaysElseRector::class,
        GetCalledClassToStaticClassRector::class,
        PowToExpRector::class,
        RandomFunctionRector::class,
        MultiExceptionCatchRector::class,
        NullCoalescingOperatorRector::class,
        IfToNullCoalescingAssignRector::class,
        RestoreDefaultNullToNullableTypePropertyRector::class,
        RemoveUnusedVariableInCatchRector::class,
        ClassOnObjectRector::class,
        StrStartsWithRector::class,
        StrContainsRector::class,
        ReadOnlyPropertyRector::class,
        ExplicitNullableParamTypeRector::class,
        ClosureReturnTypeRector::class,
        AddArrayAnyAllClosureParamTypeRector::class,
        AddArrayFunctionClosureParamTypeRector::class,
        AddClosureParamTypeForArrayMapRector::class,
        AddClosureParamTypeForArrayReduceRector::class,
    ])
    ->withSkip([
        // Kept uninitialized on purpose to test unset properties.
        RestoreDefaultNullToNullableTypePropertyRector::class => [
            __DIR__ . '/tests/src/Schemas/Concerns/InteractsWithSchemasTest.php',
        ],
    ])
    ->withConfiguredRule(AddUnexposedToLivewireMethodsRector::class, [
        'paths' => [__DIR__ . '/packages'],
        'componentPaths' => [
            __DIR__ . '/packages',
            __DIR__ . '/tests/src',
            __DIR__ . '/docs-assets/app/app',
        ],
    ]);
