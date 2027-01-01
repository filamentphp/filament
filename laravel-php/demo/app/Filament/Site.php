<?php

namespace App\Filament;

use Filament\Expression;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Infolists\Components\ColorEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Site extends Page
{
    public function getTitle(): string
    {
        return 'Site settings';
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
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
                            'brand_color' => $request->session()->get('site-settings.brand_color', '#2563eb'),
                        ])
                        ->submitUsing(static function (array $data, Request $request): void {
                            if ($data['site_name'] === 'admin') {
                                throw ValidationException::withMessages(['site_name' => 'Choose a name other than admin.']);
                            }

                            $request->session()->put('site-settings', $data);
                        })
                        ->columns(2)
                        ->schema(Schema::make()->fromState()->components([
                            TextInput::make('site_name')
                                ->required()
                                ->maxLength(80)
                                ->live(onBlur: true)
                                ->helperText('The name your customers see.')
                                ->afterStateUpdated(static function (Get $get, Set $set, mixed $state, mixed $old): void {
                                    if ($get('slug') === Str::slug(is_string($old) ? $old : '')) {
                                        $set('slug', Str::slug(is_string($state) ? $state : ''));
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
                            TextEntry::make('site_name')
                                ->label('Preview')
                                ->placeholder('Your site'),
                            TextEntry::make('contact_method')
                                ->hiddenLabel()
                                ->state(Expression::when(
                                    Expression::state('support_email')->isFilled(),
                                    then: 'Customers can contact you by email.',
                                    otherwise: null,
                                ))
                                ->placeholder(Expression::when(
                                    Expression::state('support_phone')->isFilled(),
                                    then: 'Customers can contact you by phone.',
                                    otherwise: 'Add a phone number so customers can reach you.',
                                )),
                            TextInput::make('support_phone')
                                ->tel()
                                ->label('Support phone')
                                ->required()
                                ->visible(Expression::state('support_email')->isBlank()),
                            ColorPicker::make('brand_color')
                                ->label('Brand color')
                                ->presetColors(['#2563eb' => 'Blue', '#16a34a' => 'Green', '#d97706' => 'Amber', '#dc2626' => 'Red'])
                                ->eyeDropper()
                                ->copyable()
                                ->hexColor(),
                        ])),
                ]),
            Section::make('Brand colors')
                ->description('Select a swatch to copy its color.')
                ->schema(Schema::make()->columns(3)->components([
                    ColorEntry::make('primary')->default('#6366f1')->copyable()->copyMessage('Primary color copied'),
                    ColorEntry::make('accents')->state(['hsl(188 86% 43%)', 'rgb(16, 185, 129)', 'rgba(245, 158, 11, 0.8)'])
                        ->tooltip(static fn (string $state): string => $state)->copyable(),
                    ColorEntry::make('background')->placeholder('Not set'),
                ])),
        ]);
    }
}
