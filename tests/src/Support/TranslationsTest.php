<?php

use Illuminate\Support\Arr;
use Illuminate\Translation\MessageSelector;

it('does not mix alphabets in a word of a translation', function (): void {
    $invalid = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../../packages', FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if (! preg_match('#/resources/lang/([^/]+)/.+\.php$#', $file->getPathname(), $matches)) {
            continue;
        }

        $translations = require $file->getPathname();

        array_walk_recursive($translations, function ($translation) use ($matches, &$invalid): void {
            // :attribute style placeholders and escaped line breaks are not words
            $text = preg_replace('/:[A-Za-z_]+|\\\\[nrt]/', ' ', $translation);

            foreach (preg_split('/[^\p{L}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $alphabets = preg_match('/\p{sc=Latin}/u', $word)
                    + preg_match('/\p{sc=Cyrillic}/u', $word)
                    + preg_match('/\p{sc=Greek}/u', $word);

                if ($alphabets > 1) {
                    $invalid[] = "{$matches[1]}: {$word}";
                }
            }
        });
    }

    expect($invalid)->toBe([]);
});

it('has every plural form of its locale in a translation that is chosen by a count', function (): void {
    $selector = new MessageSelector;
    $invalid = [];

    foreach (glob(__DIR__ . '/../../../packages/*/resources/lang/*/*.php') as $file) {
        $locale = basename(dirname($file));
        $englishFile = dirname($file, 2) . '/en/' . basename($file);

        if (($locale === 'en') || (! file_exists($englishFile))) {
            continue;
        }

        // `trans_choice()` falls back to the first form when the form of a number is missing
        $formsCount = max(array_map(
            fn (int $number): int => $selector->getPluralIndex($locale, $number),
            range(0, 199),
        )) + 1;

        $englishTranslations = Arr::dot(require $englishFile);

        foreach (Arr::dot(require $file) as $key => $translation) {
            if ((! is_string($translation)) || (! str_contains($englishTranslations[$key] ?? '', '|'))) {
                continue;
            }

            // The selection indicator is pluralized in JavaScript, which only uses one form for 1 and another for more
            if ($key === 'selection_indicator.selected_count') {
                continue;
            }

            // Arabic writes 2 as a word, so start at 3
            if (str_contains($englishTranslations[$key], ':count')) {
                foreach (range(3, 199) as $number) {
                    if (! str_contains($selector->choose($translation, $number, $locale), ':count')) {
                        $invalid[] = basename(dirname($file, 4)) . "/{$locale}/" . basename($file, '.php') . ": {$key} ({$number})";

                        break;
                    }
                }
            }

            $forms = explode('|', $translation);

            // A single form is used for every number, and forms with conditions such as `{1}` or `[2,*]` are chosen by them
            if ((count($forms) === 1) || preg_match('/^\s*[\{\[]/', $forms[0])) {
                continue;
            }

            if (count($forms) < $formsCount) {
                $invalid[] = basename(dirname($file, 4)) . "/{$locale}/" . basename($file, '.php') . ": {$key}";
            }
        }
    }

    expect($invalid)->toBe([]);
});
