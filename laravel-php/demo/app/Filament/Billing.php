<?php

namespace App\Filament;

use Filament\Actions\Action;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TextInput\Mask;
use Filament\Forms\Set;
use Filament\Heroicon;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Modal;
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

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Form::make('billing')
                ->submitActionLabel('Save billing details')
                ->fillUsing(static fn (Request $request) => $request->session()->get('billing', [
                    'plan' => 'monthly', 'company' => 'Acme Studio', 'email' => 'accounts@example.com',
                ]))
                ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('billing', $data))
                ->schema([
                    Section::make('Subscription')
                        ->key('subscription')
                        ->id('subscription')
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
                            Select::make('plan')
                                ->id('billing-plan')
                                ->options(['monthly' => 'Monthly', 'annual' => 'Annual'])
                                ->prefixIcon(Heroicon::OutlinedCalendarDays, isInline: true)
                                ->required(),
                            TextInput::make('company')
                                ->label('Company name')
                                ->hint('Legal name')
                                ->hintIcon(Heroicon::OutlinedInformationCircle, 'Use the name on your tax records.')
                                ->required(),
                            TextInput::make('email')
                                ->id('billing-email')
                                ->label('Billing email')
                                ->email()
                                ->required()
                                ->prefixIcon(Heroicon::OutlinedEnvelope, isInline: true)
                                ->prefixIconColor('primary')
                                ->suffixAction(Action::make('editRecipient')
                                    ->icon(Heroicon::Pencil)
                                    ->modal(Modal::make()->heading('Edit recipient')->lazy(false)->submitActionLabel('Apply'))
                                    ->fillForm(['email' => Expression::state('email')])
                                    ->schema([TextInput::make('email')->label('Recipient email')->email()->required()])
                                    ->action(static function (array $data, Set $set): void {
                                        $set('email', $data['email']);
                                    }))
                                ->hintAction(Action::make('help')
                                    ->label('Who gets invoices?')
                                    ->modal(Modal::make()->heading('Invoice delivery')->lazy(false))
                                    ->schema([Text::make('Only the billing email receives invoices. Changing it does not change your sign-in email.')]))
                                ->extraAttributes(['data-contact' => 'billing'])
                                ->extraFieldWrapperAttributes(['data-field' => 'recipient'])
                                ->extraInputAttributes(['aria-describedby' => 'invoice-note'])
                                ->helperText('Use an address your accounts team can access.')
                                ->belowContent(Schema::between([
                                    Text::make('Invoices arrive by email.')->id('invoice-note'),
                                    Text::make('Annual billing')->visible(Expression::state('plan')->is('annual')),
                                ])),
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
            Form::make('invoices')
                ->submitActionLabel('Save invoice settings')
                ->fillUsing(static fn (Request $request) => $request->session()->get('invoices', []))
                ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('invoices', $data))
                ->schema([
                    Section::make('Invoice settings')->columns(3)->schema([
                        TextInput::make('symbol')->label('Currency symbol')->length(1),
                        TextInput::make('limit')->label('Spending limit')->numeric()->mask(Mask::money())->stripCharacters(['$', ','])->trim()->minValue(0),
                        TextInput::make('phone')->label('Billing phone')->tel()->stripCharacters([' ', '-'])
                            ->telRegex('/^\+?[0-9]{8,15}$/D')->validationMessages(['regex' => 'Enter 8 to 15 digits.']),
                        TextInput::make('card_number')->label('Card number')->mask(Mask::make('cardNumber'))->stripCharacters(' ')->minLength(15)->maxLength(16),
                        Repeater::make('references')->columnSpanFull()->addActionLabel('Add reference')->schema([
                            TextInput::make('code')->stripCharacters('-')->trim()->distinct()
                                ->validationMessages(['distinct' => 'Use a different reference.']),
                        ]),
                    ]),
                ]),
        ]);
    }
}
