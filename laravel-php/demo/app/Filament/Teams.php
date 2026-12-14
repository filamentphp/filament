<?php

namespace App\Filament;

use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Illuminate\Http\Request;

class Teams extends Page
{
    public function getTitle(): string
    {
        return 'Teams';
    }

    public function getSchema(): Schema
    {
        return Schema::make()->components([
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
                                ->itemLimit(10)
                                ->schema([
                                    TextInput::make('name')->label('Team name')->required()->maxLength(80),
                                    Repeater::make('members')
                                        ->addActionLabel('Add member')
                                        ->itemLimit(20)
                                        ->columns(2)
                                        ->schema([
                                            TextInput::make('name')->label('Member name')->required()->maxLength(80),
                                            Select::make('role')->required()->default('member')->options(['member' => 'Member', 'lead' => 'Team lead']),
                                        ]),
                                ]),
                        ]),
                ]),
        ]);
    }
}
