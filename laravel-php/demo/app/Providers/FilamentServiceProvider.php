<?php

namespace App\Providers;

use App\Filament\Projects;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\SelectOption;
use Filament\Forms\Set;
use Filament\Page;
use Filament\Panel;
use Filament\Schema\Components\Section;
use Filament\Schema\Components\Text;
use Filament\Schema\HeadingLevel;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FilamentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $people = ['1' => 'Ada Lovelace', '2' => 'Alan Turing', '3' => 'Grace Hopper'];

        Panel::make('admin')
            ->brandName('Acme Admin')
            ->pages([
                Page::make('dashboard')
                    ->title('Dashboard')
                    ->schema([
                        Section::make('Welcome')
                            ->description('Your workspace, built with Laravel PHP.')
                            ->schema([
                                Text::make('Choose a page from the navigation to get started.'),
                                Form::make('styling')->schema([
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
                                        ->size('lg')
                                        ->weight('semibold')
                                        ->badge(Expression::state('status')->is('published'))
                                        ->hidden(Expression::state('status')->is('hidden')),
                                ]),
                            ]),
                    ]),
                Page::make('sections')
                    ->title('Sections')
                    ->schema([
                        Section::make('General')
                            ->description('Your workspace details.')
                            ->schema([Text::make('Standard sections keep their familiar card presentation.')]),
                        Section::make()->schema([Text::make('A headerless card keeps its content without an empty heading or separator.')]),
                        Section::make()->description('Delivery notes')->schema([Text::make('A description can stand on its own.')]),
                        Form::make('billing')
                            ->submitActionLabel('Save billing')
                            ->fillUsing(static fn (Request $request) => $request->session()->get('sections-billing', []))
                            ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('sections-billing', $data))
                            ->schema([
                                Select::make('presentation')->options(['card' => 'Standard card', 'aside' => 'Aside', 'headerless' => 'Headerless'])->default('card'),
                                Section::make('Billing')
                                    ->heading(Expression::when(Expression::state('presentation')->is('headerless'), then: '', otherwise: 'Billing'))
                                    ->description(Expression::when(Expression::state('presentation')->is('headerless'), then: '', otherwise: 'Choose where invoices are sent.'))
                                    ->headingLevel(HeadingLevel::H2)
                                    ->aside(Expression::state('presentation')->is('aside'))
                                    ->schema([
                                        TextInput::make('billing_email')->email()->default('billing@example.com'),
                                        TextInput::make('reference')->default('ACME-2048'),
                                    ]),
                            ]),
                        Section::make('Notifications')
                            ->description('Choose which workspace updates arrive in your inbox, including important billing and security notices.')
                            ->aside(true)
                            ->schema([
                                Text::make('Updates are sent to your notification address.'),
                                Section::make('Delivery')->headingLevel(HeadingLevel::H3)->schema([Text::make('Nested sections keep their own heading semantics.')]),
                            ]),
                    ]),
                Page::make('settings')
                    ->title('Settings')
                    ->schema([
                        Section::make('Site settings')
                            ->description('Configuration for your workspace.')
                            ->schema([
                                Form::make('settings')
                                    ->submitActionLabel('Save settings')
                                    ->fillUsing(static fn (Request $request): array => [
                                        'site_name' => $request->session()->get('site-settings.site_name', 'Acme Studio'),
                                        'slug' => $request->session()->get('site-settings.slug', 'acme-studio'),
                                        'support_email' => $request->session()->get('site-settings.support_email', 'hello@example.com'),
                                        'support_phone' => $request->session()->get('site-settings.support_phone', ''),
                                    ])
                                    ->submitUsing(static function (array $data, Request $request): void {
                                        if ($data['site_name'] === 'admin') {
                                            throw ValidationException::withMessages(['site_name' => 'Choose a name other than admin.']);
                                        }

                                        $request->session()->put('site-settings', $data);
                                    })
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('site_name')
                                            ->required()
                                            ->maxLength(80)
                                            ->live(onBlur: true)
                                            ->helperText('The name your customers see.')
                                            ->afterStateUpdated(static function (Get $get, Set $set, mixed $value, mixed $old): void {
                                                if ($get('slug') === Str::slug(is_string($old) ? $old : '')) {
                                                    $set('slug', Str::slug(is_string($value) ? $value : ''));
                                                }
                                            }),
                                        TextInput::make('slug')
                                            ->label('Site address')
                                            ->required()
                                            ->rules(['regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'])
                                            ->validationMessages(['regex' => 'Use lowercase letters, numbers and single dashes.'])
                                            ->prefix('https://')
                                            ->suffix('.example.com'),
                                        TextInput::make('support_email')
                                            ->email()
                                            ->label('Support email')
                                            ->helperText('Leave empty to use a support phone number.'),
                                        Text::make(static fn (Context $context): string => 'Preview: ' . ($context->getString('site_name') ?: 'Your site')),
                                        Text::make(Expression::when(
                                            Expression::state('support_email')->isFilled(),
                                            then: 'Customers can contact you by email.',
                                            otherwise: 'Add a phone number so customers can reach you.',
                                        )),
                                        TextInput::make('support_phone')
                                            ->tel()
                                            ->label('Support phone')
                                            ->required()
                                            ->visible(Expression::state('support_email')->isBlank()),
                                    ]),
                            ]),
                    ]),
                Page::make('contact')
                    ->title('Contact')
                    ->schema([
                        Form::make('contact')
                            ->submitActionLabel('Save contact')
                            ->fillUsing(static fn (Request $request): array => [
                                'first_name' => $request->session()->get('contact.first_name', 'Ada'),
                                'last_name' => $request->session()->get('contact.last_name', 'Lovelace'),
                                'email' => $request->session()->get('contact.email', 'ada@example.com'),
                            ])
                            ->schema([
                                Section::make('Contact details')
                                    ->description('Who should receive updates about this workspace?')
                                    ->columns(['md' => 2])
                                    ->schema([
                                        TextInput::make('first_name')->required(),
                                        TextInput::make('last_name')->required(),
                                        TextInput::make('email')->email()->required()->columnSpanFull(),
                                    ]),
                            ])
                            ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('contact', $data)),
                    ]),
                Page::make('publishing')
                    ->title('Publishing')
                    ->schema([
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
                                            ->searchOptionsUsing(static fn (string $search): array => array_filter($people, static fn (string $name): bool => str_contains(strtolower($name), strtolower($search))))
                                            ->resolveOptionsUsing(static fn (array $values): array => array_filter(
                                                $people,
                                                static fn (int | string $id): bool => in_array((string) $id, $values, true),
                                                ARRAY_FILTER_USE_KEY,
                                            )),
                                    ]),
                            ]),
                    ]),
                Page::make('billing')
                    ->title('Billing')
                    ->schema([
                        Form::make('billing')
                            ->submitActionLabel('Save billing details')
                            ->fillUsing(static fn (Request $request) => $request->session()->get('billing', [
                                'plan' => 'monthly', 'company' => 'Acme Studio', 'email' => 'accounts@example.com',
                            ]))
                            ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('billing', $data))
                            ->schema([
                                Section::make('Subscription')
                                    ->key('subscription')
                                    ->description('Manage your plan and invoice details.')
                                    ->header([
                                        Text::make(Expression::when(
                                            Expression::state('../plan')->is('annual'),
                                            then: 'Annual plan · £240 per year',
                                            otherwise: 'Monthly plan · £24 per month',
                                        ))
                                            ->key('summary')
                                            ->visible(Expression::state('../plan')->isIn(['monthly', 'annual'])),
                                    ])
                                    ->schema([
                                        Select::make('plan')->options(['monthly' => 'Monthly', 'annual' => 'Annual'])->required(),
                                        TextInput::make('company')->label('Company name')->required(),
                                        TextInput::make('email')->label('Billing email')->email()->required(),
                                    ])
                                    ->footer([
                                        Text::make('Prices exclude tax. Your invoice will show the final total.'),
                                    ]),
                            ]),
                    ]),
                Page::make('teams')
                    ->title('Teams')
                    ->schema([
                        Section::make('Workspace teams')
                            ->description('Organize your teams and the people in each one.')
                            ->schema([
                                Form::make('teams')
                                    ->submitActionLabel('Save teams')
                                    ->fillUsing(static fn (Request $request) => $request->session()->get('workspace-teams', [
                                        'teams' => [
                                            ['name' => 'Engineering', 'members' => [['name' => 'Ada Lovelace', 'role' => 'lead']]],
                                        ],
                                    ]))
                                    ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('workspace-teams', $data))
                                    ->schema([
                                        Repeater::make('teams')
                                            ->addActionLabel('Add team')
                                            ->maxItems(10)
                                            ->schema([
                                                TextInput::make('name')->label('Team name')->required()->maxLength(80),
                                                Repeater::make('members')
                                                    ->addActionLabel('Add member')
                                                    ->maxItems(20)
                                                    ->columns(2)
                                                    ->schema([
                                                        TextInput::make('name')->label('Member name')->required()->maxLength(80),
                                                        Select::make('role')->required()->default('member')->options(['member' => 'Member', 'lead' => 'Team lead']),
                                                    ]),
                                            ]),
                                    ]),
                            ]),
                    ]),
                Projects::class,
            ])
            ->register();
    }
}
