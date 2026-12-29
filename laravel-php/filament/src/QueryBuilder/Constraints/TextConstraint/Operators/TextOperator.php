<?php

namespace Filament\QueryBuilder\Constraints\TextConstraint\Operators;

use Filament\Forms\Components\TextInput;
use Filament\Localization;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Validation\ValidationException;

abstract class TextOperator extends Operator
{
    protected const bool ONLY_ADDS_WHERE_CLAUSES = true;

    protected const bool LEADING_WILDCARD = false;

    protected const bool TRAILING_WILDCARD = false;

    protected function setUp(): void
    {
        $this->form([TextInput::make('text')->label(static fn (): string => Localization::get('filament-query-builder::query-builder.operators.text.form.text.label'))->required()->trim()]);
    }

    protected function getDefaultSummary(): string
    {
        if ($this->translationKey === null) {
            return parent::getDefaultSummary() . ' ' . $this->getText();
        }

        return Localization::get($this->translationKey . ($this->isInverse() ? '.summary.inverse' : '.summary.direct'), [
            'attribute' => $this->getConstraint()->getAttributeLabel(),
            'text' => $this->getText(),
        ]);
    }

    public function validatedSettings(array $input): array
    {
        $settings = parent::validatedSettings($input);
        $text = $settings['text'] ?? null;

        if (! is_string($text) || blank($text)) {
            throw ValidationException::withMessages(['text' => Localization::get('filament-query-builder::validation.text.required')]);
        }

        if (str_contains($text, "\0") || (is_string($input['text'] ?? null) && str_contains($input['text'], "\0"))) {
            throw ValidationException::withMessages(['text' => Localization::get('filament-query-builder::validation.text.null_bytes')]);
        }

        if (strlen(static::pattern($text)) > 50_000) {
            throw ValidationException::withMessages(['text' => Localization::get('filament-query-builder::validation.text.pattern_too_long')]);
        }

        return $settings;
    }

    protected function getText(): string
    {
        /** @var string $text */
        $text = $this->settings['text'];

        return $text;
    }

    protected static function pattern(string $text): string
    {
        return (static::LEADING_WILDCARD ? '%' : '') . strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_', '[' => '![']) . (static::TRAILING_WILDCARD ? '%' : '');
    }

    public function apply(Builder $query, string $qualifiedColumn): Builder
    {
        $grammar = $query->getQuery()->getGrammar();
        /** @var literal-string $column Grammar-quoted identifier from the authorized constraint. */
        $column = $grammar->wrap($qualifiedColumn);
        $comparison = $this->isInverse() ? 'not like' : 'like';
        $parameter = '?';

        if ($grammar instanceof PostgresGrammar) {
            $column = "lower({$column}::text)";
            $parameter = 'lower(?)';
        }

        $query->whereRaw("{$column} {$comparison} {$parameter} escape '!'", [static::pattern($this->getText())]);

        return $query;
    }
}
