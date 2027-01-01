<?php

namespace Filament\Forms\Components\RichEditor\Actions;

use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\EditorCommand;
use Filament\Forms\Components\TextInput;
use Filament\Support\Enums\Width;

class LinkAction
{
    public static function make(): Action
    {
        return Action::make('link')
            ->label(__('filament-forms::components.rich_editor.actions.link.label'))
            ->modalHeading(__('filament-forms::components.rich_editor.actions.link.modal.heading'))
            ->modalWidth(Width::Large)
            ->fillForm(static fn (array $arguments): array => [
                'url' => $arguments['url'] ?? null,
                'shouldOpenInNewTab' => $arguments['shouldOpenInNewTab'] ?? false,
            ])
            ->schema([
                TextInput::make('url')
                    ->label(__('filament-forms::components.rich_editor.actions.link.modal.form.url.label'))
                    ->inputMode('url'),
                Checkbox::make('shouldOpenInNewTab')
                    ->label(__('filament-forms::components.rich_editor.actions.link.modal.form.should_open_in_new_tab.label')),
            ])
            ->action(static function (array $arguments, array $data, RichEditor $component): void {
                $isSingleCharacterSelection = ($arguments['editorSelection']['head'] ?? null) === ($arguments['editorSelection']['anchor'] ?? null);

                if (blank($data['url'] ?? null)) {
                    $component->runCommands(
                        [
                            ...($isSingleCharacterSelection ? [EditorCommand::make(
                                'extendMarkRange',
                                arguments: ['link'],
                            )] : []),
                            EditorCommand::make('unsetLink'),
                        ],
                        editorSelection: $arguments['editorSelection'],
                    );

                    return;
                }

                // With nothing selected and the cursor outside an existing link, such as when the
                // action is run from a slash command, there is no text to link, so insert the URL
                // itself and link it. Linking with `setLink()` keeps its check of the URL's protocol,
                // and unsetting the link mark at the cursor stops further typing from extending it.
                $isEmptyTextSelection = (($arguments['editorSelection']['type'] ?? null) === 'text')
                    && filled($arguments['editorSelection']['anchor'] ?? null)
                    && $isSingleCharacterSelection;

                if ($isEmptyTextSelection && blank($arguments['url'] ?? null)) {
                    $from = (int) $arguments['editorSelection']['anchor'];

                    // ProseMirror counts text positions in UTF-16 code units.
                    $to = $from + intdiv(strlen(mb_convert_encoding($data['url'], 'UTF-16LE', 'UTF-8')), 2);

                    $component->runCommands(
                        [
                            EditorCommand::make('insertContent', arguments: [['type' => 'text', 'text' => $data['url']]]),
                            EditorCommand::make('setTextSelection', arguments: [['from' => $from, 'to' => $to]]),
                            EditorCommand::make(
                                'setLink',
                                arguments: [[
                                    'href' => $data['url'],
                                    'target' => $data['shouldOpenInNewTab'] ? '_blank' : null,
                                ]],
                            ),
                            EditorCommand::make('setTextSelection', arguments: [$to]),
                            EditorCommand::make('unsetMark', arguments: ['link']),
                        ],
                        editorSelection: $arguments['editorSelection'],
                    );

                    return;
                }

                $component->runCommands(
                    [
                        ...($isSingleCharacterSelection ? [EditorCommand::make(
                            'extendMarkRange',
                            arguments: ['link'],
                        )] : []),
                        EditorCommand::make(
                            'setLink',
                            arguments: [[
                                'href' => $data['url'],
                                'target' => $data['shouldOpenInNewTab'] ? '_blank' : null,
                            ]],
                        ),
                    ],
                    editorSelection: $arguments['editorSelection'],
                );
            });
    }
}
