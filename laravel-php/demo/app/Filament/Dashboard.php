<?php

namespace App\Filament;

use Filament\Expression;
use Filament\FontWeight;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\TextSize;
use Illuminate\Http\Request;

class Dashboard extends Page
{
    public function getTitle(): string
    {
        return 'Dashboard';
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Welcome')
                ->description('Your workspace, built with Laravel PHP.')
                ->schema([
                    Text::make('Choose a page from the navigation to get started.'),
                ]),
            Section::make('Publication status')
                ->description('Text styling follows form values without a server request.')
                ->schema([
                    Form::make('publication')
                        ->fillUsing(static fn (Request $request) => $request->session()->get('dashboard-publication', []))
                        ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('dashboard-publication', $data))
                        ->schema([
                            Select::make('status')
                                ->default('draft')
                                ->options(['draft' => 'Draft', 'published' => 'Published', 'hidden' => 'Hidden']),
                            Text::make(Expression::when(
                                Expression::state('status')->is('published'),
                                then: 'Ready for readers',
                                otherwise: 'Not published yet',
                            ))
                                ->color(Expression::when(
                                    Expression::state('status')->is('published'),
                                    then: 'success',
                                    otherwise: 'warning',
                                ))
                                ->size(Expression::when(Expression::state('status')->is('published'), then: TextSize::Large, otherwise: TextSize::Small))
                                ->weight(Expression::when(Expression::state('status')->is('published'), then: FontWeight::SemiBold, otherwise: FontWeight::Normal))
                                ->badge(Expression::state('status')->is('published'))
                                ->hidden(Expression::state('status')->is('hidden')),
                        ]),
                ]),
            Section::make('Text presentation')
                ->description('Semantic colors work for ordinary text and passive badges.')
                ->schema([
                    Text::make('Neutral')->badge(),
                    Text::make('Primary')->color('primary')->badge(),
                    Text::make('Published')->color('success')->badge(),
                    Text::make('Information')->color('info')->badge(),
                    Text::make('Needs review')->color('warning')->badge(),
                    Text::make('Changes required')->color('danger')->badge(),
                    Text::make('Extra small')->size(TextSize::ExtraSmall),
                    Text::make('Small (default)')->size(TextSize::Small),
                    Text::make('Medium')->size(TextSize::Medium)->weight(FontWeight::Medium),
                    Text::make('Large')->size(TextSize::Large)->weight(FontWeight::SemiBold),
                    Text::make('Extra large')->size(TextSize::ExtraLarge)->weight(FontWeight::Bold),
                    Text::make('Awaiting editorial approval before this article is published to all readers.')->color('warning')->badge(),
                ]),
        ]);
    }
}
