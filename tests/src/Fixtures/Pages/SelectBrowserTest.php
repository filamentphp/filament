<?php

namespace Filament\Tests\Fixtures\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tests\Fixtures\Models\Team;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

class SelectBrowserTest extends Page
{
    protected string $view = 'pages.select-browser-test';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedListBullet;

    protected static ?int $navigationSort = 3;

    public ?array $data = [];

    public bool $isSelectDisabled = false;

    public bool $hasStickyModalReference = false;

    #[Url]
    public bool $fallbackLabels = false;

    #[Url]
    public bool $hasGroupedStaleOptions = false;

    #[Url]
    public bool $hasOptionsQuerySelect = false;

    public bool $hasFallbackLabel = true;

    public bool $hasStaleOptionLabel = true;

    public const FALLBACK_VALUE = '<svg onload="window.fallbackMarker = true"></svg> & literal';

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        if ($this->fallbackLabels) {
            return $form->statePath('data')->schema([
                Select::make('single')->label('Unmatched single')->allowHtml()
                    ->options(['known' => '<b>Known &amp; trusted</b>'])
                    ->default(self::FALLBACK_VALUE)
                    ->extraAttributes(['data-testid' => 'fallback-single']),
                Select::make('multiple')->label('Mixed multiple')->allowHtml()->multiple()
                    ->getOptionLabelsUsing(static fn (array $values): array => [
                        ...(in_array('fetched', $values) ? ['fetched' => '<b>Fetched &amp; trusted</b>'] : ['known' => '<b>Known &amp; trusted</b>']),
                        self::FALLBACK_VALUE => null,
                    ])
                    ->default(['known', self::FALLBACK_VALUE, 42])
                    ->suffixAction(Action::make('loadValues')->label('Load values')->icon(Heroicon::OutlinedArrowPath)
                        ->action(static fn (Select $component) => $component->state(['fetched', self::FALLBACK_VALUE, 42])))
                    ->extraAttributes(['data-testid' => 'fallback-multiple']),
                Select::make('text')->label('Plain text multiple')->multiple()
                    ->options(['known' => '<b>Known &amp; trusted</b>'])
                    ->default(['known', self::FALLBACK_VALUE, 42])
                    ->extraAttributes(['data-testid' => 'fallback-text']),
                Select::make('refreshed')->label('Callback label')->allowHtml()->searchable()
                    ->getOptionLabelUsing(fn (): ?HtmlString => $this->hasFallbackLabel ? new HtmlString('<b>Callback &amp; trusted</b>') : null)
                    ->getSearchResultsUsing(static fn (): array => [])
                    ->default(self::FALLBACK_VALUE)
                    ->suffixAction(Action::make('refreshLabel')->label('Refresh label')->icon(Heroicon::OutlinedArrowPath)->action(function (Select $component): void {
                        $this->hasFallbackLabel = false;
                        $component->refreshSelectedOptionLabel();
                    }))
                    ->extraAttributes(['data-testid' => 'fallback-refreshed']),
                Select::make('stale')->label('Stale option')->allowHtml()->searchable()
                    ->options([
                        ...($this->hasGroupedStaleOptions
                            ? ['Stale group' => ['stale' => '<b>Stale &amp; trusted</b>']]
                            : ['stale' => '<b>Stale &amp; trusted</b>']),
                        'other' => '<b>Other &amp; trusted</b>',
                    ])
                    ->disableOptionWhen(fn (string $value): bool => $this->hasGroupedStaleOptions && ($value === 'stale'))
                    ->dynamicOptions(false)
                    ->getOptionLabelUsing(fn (string $value): ?HtmlString => match ($value) {
                        'stale' => $this->hasStaleOptionLabel ? new HtmlString('<b>Stale &amp; trusted</b>') : null,
                        'other' => new HtmlString('<b>Other &amp; trusted</b>'),
                        default => null,
                    })
                    ->default('stale')
                    ->suffixAction(Action::make('toggleStaleOptionLabel')->label('Toggle label')->icon(Heroicon::OutlinedArrowPath)->action(function (Select $component): void {
                        $this->hasStaleOptionLabel = ! $this->hasStaleOptionLabel;
                        $component->refreshSelectedOptionLabel();
                    }))
                    ->extraAttributes(['data-testid' => 'fallback-stale']),
            ]);
        }

        return $form
            ->schema([
                Select::make('status')
                    ->label('Single Select')
                    ->options([
                        'one' => 'One',
                        'two' => 'Two',
                        'three' => 'Three',
                    ])
                    ->native(false)
                    ->required()
                    ->extraAttributes(['data-testid' => 'single-select']),

                Select::make('multiple_status')
                    ->label('Multiple Select')
                    ->options([
                        'apple' => 'Apple',
                        'banana' => 'Banana',
                        'cherry' => 'Cherry',
                        'date' => 'Date',
                    ])
                    ->multiple()
                    ->extraAttributes(['data-testid' => 'multiple-select']),

                Select::make('searchable_status')
                    ->id('searchable-status')
                    ->label('Searchable Select')
                    ->helperText('Choose the color used for this status.')
                    ->required()
                    ->options([
                        'red' => 'Red',
                        'green' => 'Green',
                        'blue' => 'Blue',
                        'yellow' => 'Yellow',
                        'purple' => 'Purple',
                    ])
                    ->searchable()
                    ->extraAttributes(['data-testid' => 'searchable-select']),

                Select::make('team_id')
                    ->label('Team')
                    ->visible(fn (): bool => $this->hasOptionsQuerySelect)
                    ->optionsQuery(Team::query()->where('slug', 'like', 'public-%'), titleAttribute: 'name')
                    ->searchable(['name', 'slug'])
                    ->extraAttributes(['data-testid' => 'query-select']),

                Select::make('nonsearchable_multiple_status')
                    ->label('Publication channels')
                    ->multiple()
                    ->searchable(false)
                    ->disabled(fn (): bool => $this->isSelectDisabled)
                    ->options([
                        'website' => 'Website',
                        'Social' => [
                            'archived' => 'Archived channel',
                            'newsletter' => 'Newsletter',
                        ],
                        'print' => 'Print',
                        'mobile' => 'Mobile app',
                    ])
                    ->disableOptionWhen(static fn (string $value): bool => $value === 'archived')
                    ->optionsLimit(4)
                    ->extraAttributes(['data-testid' => 'nonsearchable-multiple-select']),

                Select::make('clearable_status')
                    ->label('Clearable Select')
                    ->options([
                        'active' => 'Active',
                        'inactive' => 'Inactive',
                        'pending' => 'Pending',
                    ])
                    ->native(false)
                    ->extraAttributes(['data-testid' => 'clearable-select']),

                Select::make('dynamic_empty_options')
                    ->label('Dynamic Empty Options')
                    ->options(fn (): array => [])
                    ->native(false)
                    ->noOptionsMessage('No options available')
                    ->extraAttributes(['data-testid' => 'dynamic-empty-options-select']),

                Select::make('dynamic_with_options')
                    ->label('Dynamic With Options')
                    ->options(fn (): array => [
                        'option1' => 'Option 1',
                        'option2' => 'Option 2',
                    ])
                    ->native(false)
                    ->noOptionsMessage('No options available')
                    ->extraAttributes(['data-testid' => 'dynamic-with-options-select']),

                Select::make('dynamic_options_and_search_empty')
                    ->label('Dynamic Options And Search Empty')
                    ->options(fn (): array => [])
                    ->getSearchResultsUsing(fn (string $search): array => [])
                    ->getOptionLabelUsing(fn ($value): ?string => null)
                    ->native(false)
                    ->searchable()
                    ->noOptionsMessage('No options available')
                    ->extraAttributes(['data-testid' => 'dynamic-options-and-search-empty-select']),

                Select::make('static_empty_options')
                    ->label('Static Empty Options')
                    ->options([])
                    ->native(false)
                    ->noOptionsMessage('No options available')
                    ->extraAttributes(['data-testid' => 'static-empty-options-select']),

                Select::make('dynamic_options_with_results')
                    ->id('dynamic-select')
                    ->label('Dynamic Options With Results')
                    ->options(fn (): array => [
                        'dynamic1' => 'Dynamic Option 1',
                        'dynamic2' => 'Dynamic Option 2',
                    ])
                    ->getSearchResultsUsing(static fn (string $search): array => ['result1' => 'Search Result 1'])
                    ->getOptionLabelUsing(fn ($value): ?string => match ($value) {
                        'dynamic1' => 'Dynamic Option 1',
                        'dynamic2' => 'Dynamic Option 2',
                        'result1' => 'Search Result 1',
                        default => null,
                    })
                    ->native(false)
                    ->searchable()
                    ->noOptionsMessage('No options available')
                    ->extraAttributes(['data-testid' => 'dynamic-options-with-results-select']),

                Select::make('dynamic_options_with_default')
                    ->label('Dynamic Options With Default')
                    ->options(fn (): array => [
                        'preset1' => 'Preset Option 1',
                        'preset2' => 'Preset Option 2',
                    ])
                    ->default('preset2')
                    ->searchable()
                    ->extraAttributes(['data-testid' => 'dynamic-options-with-default-select']),

                Select::make('multiple_dynamic_options_with_default')
                    ->label('Multiple Dynamic Options With Default')
                    ->options(fn (): array => [
                        'shelf1' => 'Shelf Option 1',
                        'shelf2' => 'Shelf Option 2',
                        'shelf3' => 'Shelf Option 3',
                    ])
                    ->default(['shelf1', 'shelf3'])
                    ->multiple()
                    ->extraAttributes(['data-testid' => 'multiple-dynamic-options-with-default-select']),

                Select::make('clearable_with_placeholder')
                    ->label('Clearable With Placeholder')
                    ->placeholder('Select an option...')
                    ->options([
                        'first' => 'First',
                        'second' => 'Second',
                        'third' => 'Third',
                    ])
                    ->native(false)
                    ->extraAttributes(['data-testid' => 'clearable-with-placeholder-select']),

                Select::make('creatable_status')
                    ->label('Creatable Select')
                    ->placeholder('Select an option...')
                    ->options([
                        'existing' => 'Existing',
                    ])
                    ->native(false)
                    ->createOptionForm([
                        TextInput::make('name')
                            ->autofocus()
                            ->required()
                            ->extraInputAttributes(['data-testid' => 'create-option-name-input']),
                        Select::make('category')
                            ->label('Category')
                            ->searchable()
                            ->options(['news' => 'News', 'guide' => 'Guide'])
                            ->extraAttributes(['data-testid' => 'modal-select']),
                    ])
                    ->createOptionUsing(static fn (array $data): string => $data['name'])
                    ->createOptionAction(static fn (Action $action): Action => $action
                        ->extraAttributes(['data-testid' => 'create-option-action-trigger'])
                        ->extraModalWindowAttributes(['data-testid' => 'create-option-action-modal']))
                    ->extraAttributes(['data-testid' => 'creatable-select']),

                Select::make('native_dynamic_options_context')
                    ->label('Native Dynamic Options Context')
                    ->live()
                    ->options([
                        'first' => 'First context',
                        'second' => 'Second context',
                    ])
                    ->extraInputAttributes(['data-testid' => 'native-dynamic-options-context-select']),

                Select::make('native_dynamic_options_value')
                    ->label('Native Dynamic Options Value')
                    ->options(fn (Get $get): array => match ($get('native_dynamic_options_context')) {
                        'first' => [
                            'first_only' => 'First only',
                        ],
                        'second' => [
                            'second_only' => 'Second only',
                        ],
                        default => [],
                    })
                    ->extraInputAttributes(['data-testid' => 'native-dynamic-options-value-select']),
            ])
            ->statePath('data');
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->makeStickyModalAction('shortStickyModal')
                ->extraModalFooterActions([
                    $this->makeStickyModalAction('nestedStickyModal'),
                ]),
            $this->makeStickyModalAction('longStickyModal', notesCount: 25),
        ];
    }

    protected function makeStickyModalAction(string $name, int $notesCount = 0): Action
    {
        $testId = (string) str($name)->kebab();
        $notes = array_map(
            static fn (int $number): TextInput => TextInput::make("note{$number}"),
            array_slice(range(0, $notesCount), 1),
        );
        $leadingNotesCount = intdiv($notesCount, 2);

        return Action::make($name)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->schema([
                TextInput::make('reference')
                    ->visible(fn (): bool => $this->hasStickyModalReference)
                    ->extraInputAttributes(['data-testid' => "{$testId}-reference"]),
                ...array_slice($notes, 0, $leadingNotesCount),
                Select::make('country')
                    ->options(array_map(static fn (int $number): string => "Country {$number}", range(0, 30)))
                    ->searchable()
                    ->extraAttributes(['data-testid' => "{$testId}-select"]),
                ...array_slice($notes, $leadingNotesCount),
                Group::make([
                    Select::make('region')
                        ->options(array_map(static fn (int $number): string => "Region {$number}", range(0, 30)))
                        ->native(false)
                        ->extraAttributes(['data-testid' => "{$testId}-scrolling-container-select"]),
                ])->extraAttributes(['style' => 'overflow-x: auto']),
            ])
            ->action(static fn () => null)
            ->extraAttributes(['data-testid' => "{$testId}-trigger"])
            ->extraModalWindowAttributes(['data-testid' => $testId]);
    }

    #[On('show-sticky-modal-reference')]
    public function showStickyModalReference(): void
    {
        $this->hasStickyModalReference = true;
    }

    public function save(): void
    {
        $this->form->getState();
    }
}
