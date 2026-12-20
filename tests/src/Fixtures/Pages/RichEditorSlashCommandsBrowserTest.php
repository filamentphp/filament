<?php

namespace Filament\Tests\Fixtures\Pages;

use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\SlashCommand;
use Filament\Pages\Page;
use Filament\Schemas\Schema;

class RichEditorSlashCommandsBrowserTest extends Page
{
    protected string $view = 'pages.rich-editor-browser-test';

    protected static bool $shouldRegisterNavigation = false;

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                RichEditor::make('content')
                    ->label('Content')
                    ->toolbarButtons([['bold']])
                    ->slashCommands([
                        SlashCommand::make('h2')
                            ->label('Section heading'),
                        'Lists' => ['bulletList'],
                        SlashCommand::make('divider')
                            ->label('Divider line')
                            ->jsHandler('$getEditor()?.chain().focus().setHorizontalRule().run()'),
                    ])
                    ->extraAttributes(['data-testid' => 'slash-commands-rich-editor']),
            ])
            ->statePath('data');
    }
}
