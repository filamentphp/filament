<?php

namespace App\Filament;

use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Forms\Get;
use Filament\Forms\SelectOption;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Illuminate\Http\Request;

class Publishing extends Page
{
    public function getTitle(): string
    {
        return 'Publishing';
    }

    public function getContent(): Schema
    {
        $people = ['1' => 'Ada Lovelace', '2' => 'Alan Turing', '3' => 'Grace Hopper'];

        return Schema::make()->components([
            Section::make('Publication settings')
                ->description('Choose where your publication appears and who reviews it.')
                ->schema([
                    Form::make('publishing')
                        ->submitActionLabel('Save publication')
                        ->fillUsing(static fn (Request $request) => $request->session()->get('publication', [
                            'status' => 'draft', 'country' => 'gb', 'city' => 'london', 'reviewer' => '1',
                        ]))
                        ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('publication', $data))
                        ->schema([
                            Select::make('status')
                                ->required()
                                ->options([
                                    SelectOption::make('draft', 'Draft'),
                                    SelectOption::make('review', 'In review'),
                                    SelectOption::make('published', 'Published')->disabled(),
                                ]),
                            Select::make('country')
                                ->required()
                                ->live()
                                ->options(['gb' => 'United Kingdom', 'fr' => 'France']),
                            Select::make('city')
                                ->required()
                                ->placeholder('Choose a city')
                                ->options(Expression::when(
                                    Expression::state('country')->is('fr'),
                                    then: [SelectOption::make('paris', 'Paris'), SelectOption::make('lyon', 'Lyon')],
                                    otherwise: [SelectOption::make('london', 'London'), SelectOption::make('edinburgh', 'Edinburgh')],
                                )),
                            Select::make('topics')
                                ->multiple()
                                ->default(['guides'])
                                ->searchable()
                                ->placeholder('Choose topics')
                                ->options(['guides' => 'Guides', 'news' => 'News', 'releases' => 'Releases'])
                                ->disableOptionWhen(static fn (Get $get, string $value): bool => $value === 'releases' && $get('country') === 'fr'),
                            Select::make('reviewer')
                                ->placeholder('Search for a reviewer')
                                ->getSearchResultsUsing(static fn (string $search): array => array_filter($people, static fn (string $name): bool => str_contains(strtolower($name), strtolower($search))))
                                ->getOptionLabelsUsing(static fn (array $values): array => array_filter(
                                    $people,
                                    static fn (int | string $id): bool => in_array((string) $id, $values, true),
                                    ARRAY_FILTER_USE_KEY,
                                )),
                        ]),
                ]),
        ]);
    }
}
