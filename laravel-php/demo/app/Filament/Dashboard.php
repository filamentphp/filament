<?php

namespace App\Filament;

use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Http\Request;

class Dashboard extends Page
{
    public function getTitle(): string
    {
        return 'Dashboard';
    }

    public function getSchema(): Schema
    {
        return Schema::make()->components([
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
                                ->size(Expression::when(Expression::state('status')->is('published'), then: 'lg', otherwise: 'sm'))
                                ->weight(Expression::when(Expression::state('status')->is('published'), then: 'semibold', otherwise: 'normal'))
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
                    Text::make('Extra small')->size('xs'),
                    Text::make('Small (default)')->size('sm'),
                    Text::make('Medium')->size('md')->weight('medium'),
                    Text::make('Large')->size('lg')->weight('semibold'),
                    Text::make('Extra large')->size('xl')->weight('bold'),
                    Text::make('Awaiting editorial approval before this article is published to all readers.')->color('warning')->badge(),
                ]),
        ]);
    }
}
