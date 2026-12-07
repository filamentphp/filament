<?php

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    // Install the repository's npm dependencies and either demo's frontend dependencies first.
    $root = dirname(__DIR__, 3);
    $bundle = json_decode(Process::path($root)->run(['node', '--input-type=module', '-e', <<<'JS'
        import { build } from 'esbuild';
        import { existsSync } from 'node:fs';
        import { resolve } from 'node:path';
        const dependencies = ['go/demo/node_modules', 'rust/demo/node_modules']
            .find(directory => existsSync(`${directory}/@ui-sdk/react`));
        const result = await build({
            entryPoints: ['ui/tests/browser/fixtures/text-input.tsx'],
            outfile: 'text-input.js',
            bundle: true,
            write: false,
            jsx: 'automatic',
            nodePaths: [dependencies],
            alias: {
                react: resolve(dependencies, 'react'),
                'react-dom': resolve(dependencies, 'react-dom'),
            },
            define: { 'process.env.NODE_ENV': '"development"' },
        });
        console.log(JSON.stringify({
            script: result.outputFiles.find(file => file.path.endsWith('.js')).text,
            style: result.outputFiles.find(file => file.path.endsWith('.css')).text,
        }));
        JS])->throw()->output(), associative: true, flags: JSON_THROW_ON_ERROR);

    Route::get('/ui/text-input-test', static fn () => response(
        '<!doctype html><html lang="en"><meta charset="utf-8"><title>Text input test</title>' .
        '<style>' . $bundle['style'] . '</style><body><div id="root"></div><script>' .
        str_replace('</script', '<\/script', $bundle['script']) . '</script></body></html>'
    ));
});

it('preserves uncontrolled and controlled values when `type` or `revealable` changes, and resets to the original defaults', function (): void {
    $page = visit('/ui/text-input-test')
        ->fill('Uncontrolled', 'typed secret')
        ->fill('Initially empty', 'another secret')
        ->fill('Controlled', 'controlled secret');

    foreach (['Change type', 'Change type', 'Change revealable', 'Change revealable'] as $button) {
        $page->click($button)
            ->assertValue('Uncontrolled', 'typed secret')
            ->assertValue('Initially empty', 'another secret')
            ->assertValue('Controlled', 'controlled secret');
    }

    $page->assertSee('typed secret')
        ->click('Reset')
        ->assertValue('Uncontrolled', 'original default')
        ->assertValue('Initially empty', '')
        ->assertValue('Controlled', 'controlled secret')
        ->assertSee('original default')
        ->assertNoAccessibilityIssues();

    visit('/ui/text-input-test')->inDarkMode()->assertNoAccessibilityIssues();
});
