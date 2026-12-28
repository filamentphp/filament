<?php

namespace Filament\Forms\Components\RichEditor\Actions;

use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Modal;
use Filament\Width;

class TextColorAction
{
    public static function make(): Modal
    {
        return Modal::make()->heading('Text color')->width(Width::Large)->submitActionLabel('Apply')->lazy()
            ->schema(static function (Context $context, RichEditor $component): array {
                $options = [];

                foreach ($component->getTextColors($context) as $name => $color) {
                    $options[$name] = $color->getLabel() ?? $name;
                }

                $custom = $component->hasCustomTextColors($context);

                return [Form::make('textColor')->submitActionLabel(null)
                    ->fillUsing(static function (array $arguments) use ($options, $custom): array {
                        $color = $arguments['color'] ?? null;

                        if (! is_string($color) || blank($color)) {
                            return [];
                        }

                        if (isset($options[$color])) {
                            return ['color' => $color];
                        }

                        return $custom ? ['customColor' => $color] : [];
                    })
                    ->schema([
                        Select::make('color')->options($options)->native(false)->visible($options !== []),
                        TextInput::make('customColor')->placeholder('#0ea5e9')->trim()->hexColor()
                            ->visible($custom ? Expression::state('color')->isBlank() : false),
                    ])];
            })
            ->applyUsing('textColor', static fn (array $data): array => ['color' => $data['color'] ?? $data['customColor'] ?? null]);
    }
}
