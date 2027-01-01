<?php

namespace App\Filament;

use Filament\Actions\Action;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Get;
use Filament\Forms\SelectOption;
use Filament\Heroicon;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;

class Publishing extends Page
{
    public function getTitle(): string
    {
        return 'Publishing';
    }

    public function configureContent(Schema $schema): Schema
    {
        $people = static function (Request $request): array {
            $reviewers = $request->session()->get('reviewers');

            return is_array($reviewers) ? array_filter($reviewers, is_string(...)) : [1 => 'Ada Lovelace', 2 => 'Alan Turing', 3 => 'Grace Hopper'];
        };

        return $schema->components([
            Section::make('Publication settings')
                ->description('Choose where your publication appears and who reviews it.')
                ->schema([
                    Form::make('publishing')
                        ->submitActionLabel('Save publication')
                        ->fillUsing(static fn (Request $request) => $request->session()->get('publication', [
                            'status' => 'draft', 'visibility' => 'public', 'country' => 'gb', 'city' => 'london', 'reviewer' => '1',
                        ]))
                        ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('publication', $data))
                        ->schema([
                            Select::make('status')
                                ->required()
                                ->options([
                                    SelectOption::make('draft', 'Draft'),
                                    SelectOption::make('review', new HtmlString('<strong>In review</strong> · Awaiting feedback')),
                                    SelectOption::make('published', 'Published')->disabled(),
                                ]),
                            ToggleButtons::make('visibility')
                                ->required()
                                ->inline()
                                ->options(['public' => 'Public', 'unlisted' => 'Unlisted', 'private' => 'Private'])
                                ->colors(['public' => 'success', 'unlisted' => 'warning', 'private' => 'gray'])
                                ->icons(['public' => Heroicon::OutlinedGlobeAlt, 'unlisted' => Heroicon::OutlinedLink, 'private' => Heroicon::OutlinedLockClosed])
                                ->tooltips(['unlisted' => 'Only people with the link can find it.']),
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
                                ->placeholder('Choose topics')
                                ->options(['guides' => 'Guides', 'news' => 'News', 'releases' => 'Releases'])
                                ->disableOptionWhen(static fn (Get $get, string $value): bool => $value === 'releases' && $get('country') === 'fr'),
                            Select::make('reviewer')
                                ->placeholder('Search for a reviewer')
                                ->loadingPlaceholder('Loading reviewers…')
                                ->searchable()
                                ->options(static fn (Request $request, ?string $search): array => $search === null ? [] : array_filter($people($request), static fn (string $name): bool => str_contains(strtolower($name), strtolower($search))))
                                ->getOptionLabelsUsing(static fn (Request $request, array $values): array => Arr::only($people($request), $values))
                                ->manageOptionForm([TextInput::make('name')->required()->maxLength(100)])
                                ->createOptionModalHeading('Add reviewer')
                                ->editOptionModalHeading('Edit reviewer')
                                ->createOptionAction(static fn (Action $action): Action => $action->label('Add reviewer'))
                                ->editOptionAction(static fn (Action $action): Action => $action->label('Edit reviewer'))
                                ->createOptionUsing(static function (Request $request, array $data) use ($people): int {
                                    $reviewers = $people($request);
                                    $reviewers[] = $data['name'];
                                    $request->session()->put('reviewers', $reviewers);

                                    return array_key_last($reviewers);
                                })
                                ->fillEditOptionActionFormUsing(static fn (Request $request, string $value): array => ['name' => $people($request)[$value]])
                                ->updateOptionUsing(static function (Request $request, string $value, array $data) use ($people): void {
                                    $reviewers = $people($request);
                                    $reviewers[$value] = $data['name'];
                                    $request->session()->put('reviewers', $reviewers);
                                }),
                        ]),
                ]),
        ]);
    }
}
