<?php

namespace Filament\Tests\Fixtures\Pages;

use BackedEnum;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class FileUploadPasteBrowserTest extends Page
{
    protected string $view = 'pages.file-upload-browser-test';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static ?int $navigationSort = 17;

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('caption')
                    ->label('Caption')
                    ->extraInputAttributes(['data-testid' => 'caption-input']),
                FileUpload::make('attachments')
                    ->label('Attachments')
                    ->extraAttributes(['data-testid' => 'attachments-upload'])
                    ->multiple()
                    ->maxFiles(3),
                FileUpload::make('cover')
                    ->label('Cover')
                    ->imageEditor()
                    ->extraAttributes(['data-testid' => 'cover-upload']),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}
