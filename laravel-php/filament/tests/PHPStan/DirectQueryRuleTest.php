<?php

namespace Filament\Tests\PHPStan;

use PHPStan\Analyser\Error;
use PHPStan\Testing\RuleTestCase;

/** @extends RuleTestCase<DirectQueryRule> */
class DirectQueryRuleTest extends RuleTestCase
{
    protected function getRule(): DirectQueryRule
    {
        return new DirectQueryRule;
    }

    public function test_only_direct_queries_are_reported(): void
    {
        $fixture = __DIR__ . '/queries.php';
        $errors = $this->gatherAnalyserErrors([$fixture]);
        $lines = file($fixture, FILE_IGNORE_NEW_LINES);
        $start = array_search('{', $lines, true) + 2;
        $end = array_search('}', $lines, true);

        $this->assertSame(range($start, $end), array_map(static fn (Error $error) => $error->getLine(), $errors));
        $this->assertSame(['filament.directQuery'], array_unique(array_map(static fn (Error $error) => $error->getIdentifier(), $errors)));
    }
}
