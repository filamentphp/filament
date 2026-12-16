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
use Rector\CodingStyle\Rector\Assign\SplitDoubleAssignRector;
use Rector\CodingStyle\Rector\String_\SimplifyQuoteEscapeRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector;
use Rector\DeadCode\Rector\Class_\RemoveParentDelegatingClassMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveReturnTagIncompatibleWithNativeTypeRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodRector;
use Rector\DeadCode\Rector\Concat\RemoveConcatAutocastRector;
use Rector\DeadCode\Rector\FunctionLike\NarrowWideUnionReturnTypeRector;
use Rector\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector;
use Rector\DeadCode\Rector\If_\UnwrapFutureCompatibleIfPhpVersionRector;
use Rector\DeadCode\Rector\MethodCall\RemoveNullArgOnNullDefaultParamRector;
use Rector\DeadCode\Rector\MethodCall\RemoveNullNamedArgOnNullDefaultParamRector;
use Rector\DeadCode\Rector\PropertyProperty\RemoveNullPropertyInitializationRector;
use Rector\DeadCode\Rector\Ternary\TernaryToBooleanOrFalseToBooleanAndRector;
use Rector\EarlyReturn\Rector\If_\ChangeIfElseValueAssignToEarlyReturnRector;
use Rector\EarlyReturn\Rector\If_\RemoveAlwaysElseRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php74\Rector\Closure\ClosureToArrowFunctionRector;
use Rector\Php74\Rector\Property\RestoreDefaultNullToNullableTypePropertyRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php84\Rector\Param\ExplicitNullableParamTypeRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassLike\AddVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\ClassMethod\BoolReturnTypeFromBooleanConstAndStrictReturnsRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictTypedCallRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrayAnyAllClosureParamTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrayFunctionClosureParamTypeRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayMapRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayReduceRector;
use Rector\TypeDeclaration\Rector\StmtsAwareInterface\SafeDeclareStrictTypesRector;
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
        typeDeclarations: true,
        typeDeclarationDocblocks: true,
        privatization: true,
        rectorPreset: true,
    )
    ->withRules([
        ScopePestTestHelpersRector::class,
        MovePestTestClassesToEndRector::class,
        SafeDeclareStrictTypesRector::class,
        CombinedAssignRector::class,
        SimplifyEmptyCheckOnEmptyArrayRector::class,
        InlineIfToExplicitIfRector::class,
        CompactToVariablesRector::class,
        InlineIsAInstanceOfRector::class,
        SimplifyUselessVariableRector::class,
        ExplicitNullableObjectInstanceRector::class,
        SimplifyIfReturnBoolRector::class,
        SplitDoubleAssignRector::class,
        RemoveConcatAutocastRector::class,
        RemoveNullNamedArgOnNullDefaultParamRector::class,
        RemoveNullPropertyInitializationRector::class,
        TernaryToBooleanOrFalseToBooleanAndRector::class,
        ChangeIfElseValueAssignToEarlyReturnRector::class,
        RemoveAlwaysElseRector::class,
        ExplicitNullableParamTypeRector::class,
        ClosureReturnTypeRector::class,
        AddArrayAnyAllClosureParamTypeRector::class,
        AddArrayFunctionClosureParamTypeRector::class,
        AddClosureParamTypeForArrayMapRector::class,
        AddClosureParamTypeForArrayReduceRector::class,
        SimplifyQuoteEscapeRector::class,
    ])
    ->withSkip([
        // Applied only where the type is short and readable, see #21350 and #21368.
        AddArrowFunctionReturnTypeRector::class,
        // Users extend these middleware, a return type would break their overrides.
        AddVoidReturnTypeWhereNoReturnRector::class => [
            __DIR__ . '/packages/panels/src/Http/Middleware/Authenticate.php',
            __DIR__ . '/packages/panels/src/Http/Middleware/AuthenticateSession.php',
        ],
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
        // IDE stubs, never loaded at runtime.
        SafeDeclareStrictTypesRector::class => [
            __DIR__ . '/packages/*/.stubs.php',
        ],
        // Getters in render methods mirror the other affix components, and inline HTML reads `$loop`.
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
        // Test fixtures, kept on purpose to test exposed and inherited methods.
        RemoveUnusedPrivateMethodRector::class => [
            __DIR__ . '/tests/src/Schemas/Components/ExposedMethodsTest.php',
        ],
        RemoveParentDelegatingClassMethodRector::class => [
            __DIR__ . '/tests/src/Support/Attributes/UnexposedTest.php',
        ],
        // The untyped method is a fixture for return-type-based exposure checks.
        ReturnTypeFromStrictTypedCallRector::class => [
            __DIR__ . '/tests/src/Support/Attributes/UnexposedTest.php',
        ],
        // Anonymous extension classes have no usable PHPDoc class name.
        AddReturnDocblockForCommonObjectDenominatorRector::class => [
            __DIR__ . '/tests/src/Forms/Components/RichEditor/RichContentRendererTest.php',
        ],
        // Preserve explicit `null` inputs in regression tests.
        RemoveNullArgOnNullDefaultParamRector::class => [
            __DIR__ . '/tests',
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
