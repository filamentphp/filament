<?php

use Filament\Tests\Rector\Rules\AddUnexposedToLivewireMethodsRector;
use Filament\Tests\Rector\Rules\MovePestTestClassesToEndRector;
use Filament\Tests\Rector\Rules\ScopePestTestHelpersRector;
use Rector\Caching\ValueObject\Storage\MemoryCacheStorage;
use Rector\CodingStyle\Rector\Assign\SplitDoubleAssignRector;
use Rector\CodingStyle\Rector\FuncCall\StrictArraySearchRector;
use Rector\CodingStyle\Rector\FuncCall\VersionCompareFuncCallToConstantRector;
use Rector\CodingStyle\Rector\String_\SimplifyQuoteEscapeRector;
use Rector\CodingStyle\Rector\String_\UseClassKeywordForClassNameResolutionRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector;
use Rector\DeadCode\Rector\Class_\RemoveParentDelegatingClassMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveArgumentFromDefaultParentCallRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveReturnTagIncompatibleWithNativeTypeRector;
use Rector\DeadCode\Rector\FunctionLike\NarrowWideUnionReturnTypeRector;
use Rector\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector;
use Rector\DeadCode\Rector\If_\UnwrapFutureCompatibleIfPhpVersionRector;
use Rector\DeadCode\Rector\MethodCall\RemoveNullArgOnNullDefaultParamRector;
use Rector\DeadCode\Rector\MethodCall\RemoveNullNamedArgOnNullDefaultParamRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php74\Rector\Closure\ClosureToArrowFunctionRector;
use Rector\Php74\Rector\Property\RestoreDefaultNullToNullableTypePropertyRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\BoolReturnTypeFromBooleanConstAndStrictReturnsRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictTypedCallRector;
use Rector\TypeDeclarationDocblocks\Rector\ClassMethod\AddReturnDocblockForCommonObjectDenominatorRector;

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
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        typeDeclarationDocblocks: true,
        privatization: true,
        rectorPreset: true,
    )
    ->withRules([
        ScopePestTestHelpersRector::class,
        MovePestTestClassesToEndRector::class,
        SplitDoubleAssignRector::class,
        SimplifyQuoteEscapeRector::class,
    ])
    ->withSkip([
        // Applied only where the type is short and readable, see #21350 and #21368.
        AddArrowFunctionReturnTypeRector::class,
        // Preserve notification subclasses whose `shouldSend()` override has no native return type.
        BoolReturnTypeFromBooleanConstAndStrictReturnsRector::class => [
            __DIR__ . '/packages/panels/src/Auth/Notifications/Concerns/HasIntendedMailRecipient.php',
        ],
        // Testing macros accept parameters on their returned closures.
        RemoveExtraParametersRector::class,
        // Applied only to a part of the code, see #21363.
        ClosureToArrowFunctionRector::class,
        // Class names in upgrade rules are kept as strings, as old ones no longer exist;
        // the generator test names a class to be generated.
        StringClassNameToClassConstantRector::class => [
            __DIR__ . '/packages/upgrade',
            __DIR__ . '/tests/src/Rector',
            __DIR__ . '/tests/src/Panels/Commands/PanelProviderClassGeneratorTest.php',
        ],
        // Resolved from the container with the `char` argument name.
        ClassPropertyAssignToConstructorPromotionRector::class => [
            __DIR__ . '/packages/forms/src/Components/RichEditor/MentionProvider.php',
        ],
        // Getters in render methods mirror the other affix components.
        RemoveUnusedVariableAssignRector::class,
        // Preserve compatibility checks for supported Laravel versions and projects being upgraded.
        UnwrapFutureCompatibleIfPhpVersionRector::class,
        // Reference-captured values can change after a closure is created.
        NarrowWideUnionReturnTypeRector::class,
        RemoveAlwaysTrueIfConditionRector::class,
        // Larastan's `view-string` is a valid subtype of `string`.
        RemoveReturnTagIncompatibleWithNativeTypeRector::class => [
            __DIR__ . '/packages/support/src/Components/ViewComponent.php',
            __DIR__ . '/packages/actions/src/ActionGroup.php',
        ],
        RemoveParentDelegatingClassMethodRector::class => [
            __DIR__ . '/tests/src/Support/Attributes/UnexposedTest.php',
        ],
        // The untyped method is a fixture for return-type-based exposure checks.
        ReturnTypeFromStrictTypedCallRector::class => [
            __DIR__ . '/tests/src/Support/Attributes/UnexposedTest.php',
        ],
        // Inferred common types can weaken inherited contracts and discard array key types.
        AddReturnDocblockForCommonObjectDenominatorRector::class,
        // Explicit `null` arguments can clarify intent and affect argument-count checks.
        RemoveArgumentFromDefaultParentCallRector::class,
        RemoveNullArgOnNullDefaultParamRector::class,
        RemoveNullNamedArgOnNullDefaultParamRector::class,
        // Class names inside generated code strings read better as they are.
        UseClassKeywordForClassNameResolutionRector::class => [
            __DIR__ . '/packages/upgrade/src/Rector/AddPanelParamToRouteMethodsRector.php',
            __DIR__ . '/packages/upgrade/src/Rector/ReplaceStringPanelParamWithPanelParamRector.php',
        ],
        // Compares values of different types on purpose, e.g. a string state path with int keys.
        StrictArraySearchRector::class => [
            __DIR__ . '/packages/actions/src/Concerns/InteractsWithSelectedRecords.php',
            __DIR__ . '/packages/panels/src/Navigation/NavigationManager.php',
            __DIR__ . '/packages/schemas/src/Components/Concerns/CanBeRepeated.php',
        ],
        // Checks older PHP runtimes outside the version range assumed by static analysis.
        VersionCompareFuncCallToConstantRector::class => [
            __DIR__ . '/packages/upgrade/src/check-compatibility.php',
        ],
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
