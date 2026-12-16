<?php

namespace App\Filament;

use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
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
            Section::make('Recent invoices')
                ->columns(3)
                ->schema(Schema::make()->subject([
                    'invoices' => [['amount' => 89500], ['amount' => 33950]],
                    'reference' => 'INV-2048',
                    'issued_at' => '2026-03-04T00:30:00Z',
                    'services' => ['Hosting', 'Support', 'Storage'],
                ])->components([
                    TextEntry::make('invoice_count')->counts('invoices'),
                    TextEntry::make('total')->sum('invoices', 'amount')->money('EUR', divideBy: 100, locale: 'de-DE')->copyable(),
                    TextEntry::make('issued_at')->label('Last issued')->timezone('America/New_York')->date()->dateTimeTooltip(),
                    TextEntry::make('reference')->label('Latest reference')->copyable()
                        ->formatStateUsing(static fn (string $state): HtmlString => new HtmlString('<strong>' . e($state) . '</strong>')),
                    TextEntry::make('services')->bulleted()->limitList(2)->expandableLimitedList(),
                    TextEntry::make('terms')->state('**Due** in 30 days')->markdown()->copyable(),
                ])),
        ]);
    }
}
