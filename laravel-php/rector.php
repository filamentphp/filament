<?php

use Rector\Config\RectorConfig;
use Rector\Php71\Rector\FuncCall\RemoveExtraParametersRector;

return RectorConfig::configure()
    ->withPhpSets()
    ->withSkip([
        // Laravel macros accept parameters on their returned closures.
        RemoveExtraParametersRector::class,
    ]);
