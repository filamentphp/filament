<?php

namespace Filament\Tests\Fixtures\Pages;

use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\SlashCommand;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Forms\RichEditor\MinimalControlsCalloutBlock;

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
                    ->customBlocks([MinimalControlsCalloutBlock::class])
                    ->slashCommands([
                        SlashCommand::make('h2')
                            ->label('Section heading'),
                        'Lists' => ['bulletList'],
                        'link',
                        MinimalControlsCalloutBlock::class,
                        SlashCommand::make('divider')
                            ->label('Divider line')
                            ->jsHandler('$getEditor()?.chain().focus().setHorizontalRule().run()'),
                    ])
                    ->extraAttributes(['data-testid' => 'slash-commands-rich-editor']),
            ])
            ->statePath('data');
    }
}
