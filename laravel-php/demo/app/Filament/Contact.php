<?php

namespace App\Filament;

use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Section;
use Illuminate\Http\Request;

class Contact extends Page
{
    public function getTitle(): string
    {
        return 'Contact';
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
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
                        ->schema([
                            Flex::make([
                                TextInput::make('first_name')->required(),
                                TextInput::make('last_name')->required()->grow(false),
                            ])->from('md'),
                            TextInput::make('email')->email()->required(),
                        ]),
                ])
                ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('contact', $data)),
        ]);
    }
}
