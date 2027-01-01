<?php

namespace Filament\Forms\Components\RichEditor\Actions;

use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Localization;
use Filament\Schemas\Components\Modal;
use Filament\Width;
use Illuminate\Support\HtmlString;

class TextColorAction
{
    public static function make(): Modal
    {
        return Modal::make()
            ->heading(static fn (): string => Localization::get('filament-forms::components.rich_editor.actions.text_color.modal.heading'))
            ->width(Width::Large)
            ->submitActionLabel(static fn (): string => Localization::get('filament-forms::components.rich_editor.actions.apply.label'))
            ->lazy()
            ->schema(static function (Context $context, RichEditor $component): array {
                $options = [];

                foreach ($component->getTextColors($context) as $name => $color) {
                    $options[$name] = new HtmlString(sprintf(
                        '<span class="fi-fo-rich-editor-text-color-select-option"><span class="color" data-color="%s" style="--color: %s; --dark-color: %s"></span><span>%s</span></span>',
                        e($name),
                        e($color->getColor()),
                        e($color->getDarkColor()),
                        e($color->getLabel() ?? $name),
                    ));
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
                        Select::make('color')->label(Localization::get('filament-forms::components.rich_editor.actions.text_color.modal.form.color.label'))
                            ->options($options)->native(false)->visible($options !== []),
                        ColorPicker::make('customColor')->label(Localization::get('filament-forms::components.rich_editor.actions.text_color.modal.form.custom_color.label'))
                            ->placeholder('#0ea5e9')->trim()->hexColor()
                            ->visible($custom ? Expression::state('color')->isBlank() : false),
                    ])];
            })
            ->applyUsing('textColor', static fn (array $data): array => ['color' => $data['color'] ?? $data['customColor'] ?? null]);
    }
}
