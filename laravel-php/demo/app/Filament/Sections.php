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
use Filament\Schemas\HeadingLevel;
use Illuminate\Http\Request;

class Sections extends Page
{
    public function getTitle(): string
    {
        return 'Sections';
    }

    public function getSchema(): Schema
    {
        return Schema::make()->components([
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
        ]);
    }
}
