<?php

namespace App\Providers;

use Filament\Laravel\Context;
use Filament\Laravel\Expression;
use Filament\Laravel\Forms\Form;
use Filament\Laravel\Forms\Get;
use Filament\Laravel\Forms\Set;
use Filament\Laravel\Forms\TextInput;
use Filament\Laravel\Page;
use Filament\Laravel\Panel;
use Filament\Laravel\Schema\Section;
use Filament\Laravel\Schema\Text;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FilamentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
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
                            ]),
                    ]),
                Page::make('settings')
                    ->title('Settings')
                    ->schema([
                        Section::make('Site settings')
                            ->description('Configuration for your workspace.')
                            ->schema([
                                Form::make('settings')
                                    ->submitLabel('Save settings')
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
                                    ->schema([
                                        TextInput::make('site_name')
                                            ->required()
                                            ->maxLength(80)
                                            ->liveOnBlur()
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
            ])
            ->register();
    }
}
