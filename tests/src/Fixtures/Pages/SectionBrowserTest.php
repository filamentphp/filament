<?php

namespace Filament\Tests\Fixtures\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class SectionBrowserTest extends Page
{
    protected string $view = 'pages.section-browser-test';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static ?int $navigationSort = 14;

    public ?array $data = [];

    public bool $hasAfterHeaderActions = false;

    public function mount(): void
    {
        $this->hasAfterHeaderActions = request()->boolean('after-header');
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Section::make('Personal Information')
                    ->description('Enter your personal details below.')
                    ->when($this->hasAfterHeaderActions, static fn (Section $section): Section => $section
                        ->collapsible()
                        ->afterHeader(Schema::make()->components([
                            Action::make('undo'),
                            Action::make('redo'),
                        ])->extraAttributes(['data-testid' => 'personal-actions'])))
                    ->schema([
                        TextInput::make('first_name')
                            ->label('First Name')
                            ->required(),

                        TextInput::make('last_name')
                            ->label('Last Name')
                            ->required(),

                        TextInput::make('email')
                            ->label('Email Address')
                            ->email(),
                    ]),

                Section::make('Shipping Address')
                    ->contained(false)
                    ->collapsible()
                    ->when($this->hasAfterHeaderActions, static fn (Section $section): Section => $section
                        ->afterHeader(Schema::between([
                            Action::make('edit')->url('#edit'),
                            Action::make('delete')->disabled(),
                        ])->extraAttributes(['data-testid' => 'shipping-actions'])))
                    ->schema([
                        TextInput::make('shipping_address'),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}
