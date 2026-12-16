<?php

namespace App\Filament;

use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;

class Billing extends Page
{
    public function getTitle(): string
    {
        return 'Billing';
    }

    public function getContent(): Schema
    {
        return Schema::make()->components([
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
                        ->afterHeader([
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
                            Text::make(new HtmlString('<strong>Prices exclude tax.</strong> Check your <a href="/admin/contact">contact details</a> before ordering.')),
                        ]),
                ]),
        ]);
    }
}
