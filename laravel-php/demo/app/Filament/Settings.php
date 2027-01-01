<?php

namespace App\Filament;

use App\Filament\Forms\Rating;
use App\Models\User;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Presence;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;

class Settings extends Page
{
    private const string CACHE_KEY = 'admin.settings';

    private const array PEOPLE = [
        1 => 'Ada Lovelace',
        2 => 'Alan Turing',
        3 => 'Grace Hopper',
        4 => 'Katherine Johnson',
        5 => 'Linus Torvalds',
        6 => 'Margaret Hamilton',
    ];

    public function getTitle(): string
    {
        return 'Settings';
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Form::make('settings')
                ->fillUsing(static fn () => Cache::get(self::CACHE_KEY, [
                    'site_name' => 'Filament Demo',
                    'keywords' => 'admin,laravel',
                    'support_email' => null,
                    'contact_by' => 'email',
                    'contact' => null,
                    'agency' => null,
                    'agency_contact' => null,
                    'mail_authentication' => 'password',
                ]))
                ->submitUsing(static function (array $data): void {
                    Cache::put(self::CACHE_KEY, $data, now()->addYears(10));
                })
                ->schema([
                    Presence::forPage()->authorizeUsing(static fn (User $participant): bool => $participant->is_admin),
                    Section::make('General')->schema([
                        TextInput::make('site_name')->required()->maxLength(255),
                        TextInput::make('support_email')->email()
                            ->helperText('Customers reply to this address.'),
                        TagsInput::make('keywords')->separator(',')->splitKeys([','])->trim()->reorderable()
                            ->suggestions(['admin', 'dashboard', 'filament', 'laravel', 'php'])
                            ->nestedRecursiveRules(['max:30'])
                            ->helperText('Search engines read these. Press Enter or type a comma to add one.'),
                        Rating::make('satisfaction')
                            ->helperText('A custom field, which the demo app defines.'),
                    ]),
                    Section::make('Contact')->schema([
                        Select::make('contact_by')->options(['email' => 'Email', 'phone' => 'Phone']),
                        TextInput::make('contact')
                            ->label(Expression::when(Expression::state('contact_by')->is('phone'), then: 'Phone number', otherwise: 'Email address'))
                            ->type(Expression::switch(Expression::state('contact_by'), cases: [['phone', 'tel']], otherwise: 'email'))
                            ->required(Expression::state('contact_by')->isFilled()),
                        TextInput::make('agency')->helperText('Fill in to add its contact.'),
                        Section::make('Agency')
                            ->visible(Expression::state('agency')->isFilled())
                            ->schema([TextInput::make('agency_contact')->required()]),
                    ]),
                    Section::make('Location')->schema([
                        Select::make('country')->placeholder('Select a country')
                            ->options(['fr' => 'France', 'gb' => 'United Kingdom', 'us' => 'United States'])
                            ->searchable()->required()->live()
                            ->afterStateUpdated(static fn (Set $set) => $set('city', null)),
                        Select::make('city')->placeholder('Select a city')
                            ->options(static function (Get $get): array {
                                $cities = match ($get('country')) {
                                    'fr' => ['Lyon', 'Marseille', 'Paris'],
                                    'gb' => ['Edinburgh', 'London', 'Manchester'],
                                    'us' => ['Chicago', 'New York', 'San Francisco'],
                                    default => [],
                                };

                                return array_combine($cities, $cities);
                            })
                            ->helperText('The cities change with the country.'),
                    ]),
                    Section::make('Ownership')->schema([
                        Select::make('owner')->placeholder('Search for a person')
                            ->searchable()
                            ->options(static fn (?string $search): array => $search === null ? [] : array_filter(
                                self::PEOPLE,
                                static fn (string $name): bool => str_contains(strtolower($name), strtolower($search)),
                            ))
                            ->getOptionLabelsUsing(static fn (array $values): array => Arr::only(self::PEOPLE, $values)),
                        Select::make('tags')->multiple()->placeholder('Select tags')
                            ->options(['news' => 'News', 'guides' => 'Guides', 'releases' => 'Releases'])
                            ->disableOptionWhen(static fn (Get $get, string $value): bool => $value === 'releases' && $get('country') === 'fr'),
                    ]),
                    Section::make('Team')->schema([
                        Repeater::make('members')->addActionLabel('Add member')->defaultItems(0)->schema([
                            TextInput::make('name')->required(),
                            Select::make('role')->placeholder('Select a role')
                                ->options(['admin' => 'Admin', 'editor' => 'Editor']),
                            Repeater::make('links')->addActionLabel('Add link')->schema([
                                TextInput::make('url')->label('URL')->url()->required(),
                            ]),
                        ]),
                    ]),
                    Section::make('Billing')->key('billing')
                        ->description(static fn (Get $get): string => match ($get('billing_type')) {
                            'company' => 'Billing a company.',
                            'person' => 'Billing a person.',
                            default => 'The fields change with the billing type.',
                        })
                        ->schema(static fn (Get $get): array => [
                            Select::make('billing_type')->placeholder('Select a billing type')
                                ->options(['person' => 'Person', 'company' => 'Company'])->live(),
                            ...match ($get('billing_type')) {
                                'person' => [TextInput::make('billing_name')->label('Full name')->required()],
                                'company' => [
                                    TextInput::make('company_name')->required(),
                                    TextInput::make('vat_number')->label('VAT number'),
                                ],
                                default => [],
                            },
                        ]),
                    Section::make('Mail server')->schema([
                        Select::make('mail_authentication')->label('Authentication')
                            ->options(['password' => 'Password', 'token' => 'API token', 'none' => 'None']),
                        TextInput::make('mail_secret')->label('Secret')
                            ->type(Expression::when(Expression::state('mail_authentication')->is('token'), then: 'text', otherwise: 'password'))
                            ->revealable()
                            ->disabled(Expression::state('mail_authentication')->is('none'))
                            ->submitted(false),
                    ]),
                ]),
        ]);
    }
}
