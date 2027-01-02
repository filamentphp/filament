<?php

use Rector\CodeQuality\Rector\CallLike\AddNameToNullArgumentRector;
use Rector\CodingStyle\Rector\String_\SimplifyQuoteEscapeRector;
use Rector\Config\RectorConfig;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;

return RectorConfig::configure()
    ->withPhpSets()
    ->withConfiguredRule(ClassPropertyAssignToConstructorPromotionRector::class, [
        // Container bindings and named arguments depend on constructor parameter names.
        ClassPropertyAssignToConstructorPromotionRector::RENAME_PROPERTY => false,
    ])
    ->withRules([
        AddNameToNullArgumentRector::class,
        SimplifyQuoteEscapeRector::class,
    ])
    ->withSkip([
        // Laravel macros accept parameters on their returned closures.
        RemoveExtraParametersRector::class,
    ]);
