<?php

namespace Filament\Forms\Components\RichEditor\Actions;

use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Localization;
use Filament\Schemas\Components\Modal;
use Filament\Width;

class GridAction
{
    public static function make(): Modal
    {
        return Modal::make()
            ->heading(static fn (): string => Localization::get('filament-forms::components.rich_editor.actions.grid.modal.heading'))
            ->width(Width::Large)
            ->submitActionLabel(static fn (): string => Localization::get('filament-forms::components.rich_editor.actions.apply.label'))
            ->lazy()
            ->schema(static function (): array {
                $formKey = 'filament-forms::components.rich_editor.actions.grid.modal.form';
                $twoColumns = Expression::state('columns')->is(2);
                $asymmetric = $twoColumns->and(Expression::state('isAsymmetric')->isTrue());

                return [Form::make('grid')->submitActionLabel(null)->columns(2)->schema([
                    Select::make('preset')->label(Localization::get("{$formKey}.preset.label"))->placeholder(Localization::get("{$formKey}.preset.placeholder"))->submitted(false)->live()
                        ->options([
                            'two' => Localization::get("{$formKey}.preset.options.two"),
                            'three' => Localization::get("{$formKey}.preset.options.three"),
                            'four' => Localization::get("{$formKey}.preset.options.four"),
                            'five' => Localization::get("{$formKey}.preset.options.five"),
                            'two_start_third' => Localization::get("{$formKey}.preset.options.two_start_third"),
                            'two_end_third' => Localization::get("{$formKey}.preset.options.two_end_third"),
                            'two_start_fourth' => Localization::get("{$formKey}.preset.options.two_start_fourth"),
                            'two_end_fourth' => Localization::get("{$formKey}.preset.options.two_end_fourth"),
                        ])
                        ->afterStateUpdated(static function (Context $context, mixed $state): void {
                            $preset = match ($state) {
                                'two' => [2, null, null],
                                'three' => [3, null, null],
                                'four' => [4, null, null],
                                'five' => [5, null, null],
                                'two_start_third' => [2, 1, 2],
                                'two_end_third' => [2, 2, 1],
                                'two_start_fourth' => [2, 1, 3],
                                'two_end_fourth' => [2, 3, 1],
                                default => null,
                            };

                            if ($preset === null) {
                                return;
                            }

                            [$columns, $start, $end] = $preset;
                            $context->set('columns', $columns);
                            $context->set('isAsymmetric', $start !== null);
                            $context->set('startSpan', $start);
                            $context->set('endSpan', $end);
                        }),
                    Select::make('fromBreakpoint')->label(Localization::get("{$formKey}.from_breakpoint.label"))->default('lg')->options([
                        'default' => Localization::get("{$formKey}.from_breakpoint.options.default"),
                        'sm' => Localization::get("{$formKey}.from_breakpoint.options.sm"),
                        'md' => Localization::get("{$formKey}.from_breakpoint.options.md"),
                        'lg' => Localization::get("{$formKey}.from_breakpoint.options.lg"),
                        'xl' => Localization::get("{$formKey}.from_breakpoint.options.xl"),
                        '2xl' => Localization::get("{$formKey}.from_breakpoint.options.2xl"),
                    ]),
                    Toggle::make('isAsymmetric')->label(Localization::get("{$formKey}.is_asymmetric.label"))->columnSpanFull()->visible($twoColumns),
                    TextInput::make('columns')->label(Localization::get("{$formKey}.columns.label"))->integer()->minValue(2)->maxValue(12)->default(2)->hidden($asymmetric),
                    TextInput::make('startSpan')->label(Localization::get("{$formKey}.start_span.label"))->integer()->minValue(1)->maxValue(12)->visible($asymmetric),
                    TextInput::make('endSpan')->label(Localization::get("{$formKey}.end_span.label"))->integer()->minValue(1)->maxValue(12)->visible($asymmetric),
                ])];
            })
            ->applyUsing('grid', static fn (array $data): array => [
                'columns' => ($data['isAsymmetric'] ?? false)
                    ? [$data['startSpan'] ?? 1, $data['endSpan'] ?? 1]
                    : array_fill(0, is_int($data['columns'] ?? null) ? $data['columns'] : 2, 1),
                'fromBreakpoint' => $data['fromBreakpoint'] ?? 'lg',
            ]);
    }
}
