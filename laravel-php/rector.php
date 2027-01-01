<?php

use Rector\CodeQuality\Rector\Ternary\SimplifyTautologyTernaryRector;
use Rector\CodingStyle\Rector\String_\SimplifyQuoteEscapeRector;
use Rector\CodingStyle\Rector\String_\UseClassKeywordForClassNameResolutionRector;
use Rector\Config\RectorConfig;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\TypeDeclarationDocblocks\Rector\ClassMethod\AddReturnDocblockForJsonArrayRector;

return RectorConfig::configure()
    ->withPhpSets()
    ->withConfiguredRule(ClassPropertyAssignToConstructorPromotionRector::class, [
        // Container bindings and named arguments depend on constructor parameter names.
        ClassPropertyAssignToConstructorPromotionRector::RENAME_PROPERTY => false,
    ])
    ->withRules([
        SimplifyQuoteEscapeRector::class,
        SimplifyTautologyTernaryRector::class,
        UseClassKeywordForClassNameResolutionRector::class,
        AddReturnDocblockForJsonArrayRector::class,
    ])
    ->withSkip([
        // Laravel macros accept parameters on their returned closures.
        RemoveExtraParametersRector::class,
    ]);
