<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;

class TabValidationBrowserTest extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    public bool $isCompany = false;

    public string $name = '';

    public string $vatNumber = '';

    public int $submissions = 0;

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([
                Checkbox::make('isCompany')
                    ->extraInputAttributes(['data-testid' => 'is-company']),
                Tabs::make('Details')
                    ->tabs([
                        Tab::make('General')
                            ->schema([
                                TextInput::make('name'),
                            ]),
                        Tab::make('Billing')
                            ->visibleJs(<<<'JS'
                                $get('isCompany')
                                JS)
                            ->schema([
                                TextInput::make('vatNumber')
                                    ->required()
                                    ->extraInputAttributes(['data-testid' => 'vat-number']),
                            ]),
                    ]),
            ])
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->submit('save')
                            ->extraAttributes(['data-testid' => 'save']),
                    ]),
                ]),
            Text::make(fn (): string => 'Submissions: ' . $this->submissions),
        ]);
    }

    public function save(): void
    {
        $this->submissions++;
    }
}
