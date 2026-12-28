<?php

namespace Filament\Forms\Components\RichEditor\Actions;

use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Modal;
use Filament\Width;

class GridAction
{
    public static function make(): Modal
    {
        return Modal::make()->heading('Grid')->width(Width::Large)->submitActionLabel('Apply')->lazy()
            ->schema(static function (): array {
                $twoColumns = Expression::state('columns')->is(2);
                $asymmetric = $twoColumns->and(Expression::state('isAsymmetric')->isTrue());

                return [Form::make('grid')->submitActionLabel(null)->columns(2)->schema([
                    Select::make('preset')->label('Preset')->placeholder('None')->submitted(false)->live()
                        ->options([
                            'two' => 'Two',
                            'three' => 'Three',
                            'four' => 'Four',
                            'five' => 'Five',
                            'two_start_third' => 'Two (Start Third)',
                            'two_end_third' => 'Two (End Third)',
                            'two_start_fourth' => 'Two (Start Fourth)',
                            'two_end_fourth' => 'Two (End Fourth)',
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
                    Select::make('fromBreakpoint')->label('From breakpoint')->default('lg')->options([
                        'default' => 'All',
                        'sm' => 'Small',
                        'md' => 'Medium',
                        'lg' => 'Large',
                        'xl' => 'Extra large',
                        '2xl' => 'Two extra large',
                    ]),
                    Toggle::make('isAsymmetric')->label('Two asymmetric columns')->columnSpanFull()->visible($twoColumns),
                    TextInput::make('columns')->integer()->minValue(2)->maxValue(12)->default(2)->hidden($asymmetric),
                    TextInput::make('startSpan')->integer()->minValue(1)->maxValue(12)->visible($asymmetric),
                    TextInput::make('endSpan')->integer()->minValue(1)->maxValue(12)->visible($asymmetric),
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
