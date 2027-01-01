<?php

use Rector\CodeQuality\Rector\BooleanNot\SimplifyDeMorganBinaryRector;
use Rector\CodeQuality\Rector\BooleanOr\RepeatedOrEqualToInArrayRector;
use Rector\CodeQuality\Rector\If_\ArrayExplicitBoolCompareRector;
use Rector\CodingStyle\Rector\FuncCall\StrictInArrayRector;
use Rector\CodingStyle\Rector\String_\SimplifyQuoteEscapeRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Concat\RemoveConcatAutocastRector;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureNeverReturnTypeRector;
use Rector\TypeDeclarationDocblocks\Rector\ClassMethod\AddParamArrayDocblockFromDimFetchAccessRector;

return RectorConfig::configure()
    ->withPhpSets()
    ->withConfiguredRule(ClassPropertyAssignToConstructorPromotionRector::class, [
        // Container bindings and named arguments depend on constructor parameter names.
        ClassPropertyAssignToConstructorPromotionRector::RENAME_PROPERTY => false,
    ])
    ->withRules([
        ArrayExplicitBoolCompareRector::class,
        SimplifyDeMorganBinaryRector::class,
        RepeatedOrEqualToInArrayRector::class,
        RemoveConcatAutocastRector::class,
        SimplifyQuoteEscapeRector::class,
        StrictInArrayRector::class,
        AddClosureNeverReturnTypeRector::class,
        AddParamArrayDocblockFromDimFetchAccessRector::class,
    ])
    ->withSkip([
        // Laravel macros accept parameters on their returned closures.
        RemoveExtraParametersRector::class,
    ]);
