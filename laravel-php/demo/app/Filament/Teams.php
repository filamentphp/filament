<?php

namespace App\Filament;

use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\TableColumn;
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
                                        ->table([
                                            TableColumn::make('Member')->markAsRequired(),
                                            TableColumn::make('Role')->markAsRequired(),
                                        ])
                                        ->schema([
                                            TextInput::make('name')->label('Member name')->required()->maxLength(80),
                                            Select::make('role')->required()->default('member')->options(['member' => 'Member', 'lead' => 'Team lead']),
                                        ]),
                                ]),
                            Section::make('Directory preview')
                                ->schema(Schema::make()->fromState()->components([
                                    RepeatableEntry::make('teams')
                                        ->hiddenLabel()
                                        ->grid(2)
                                        ->placeholder('No teams')
                                        ->schema([
                                            TextEntry::make('name')->label('Team')->placeholder('Untitled team'),
                                            RepeatableEntry::make('members')
                                                ->placeholder('No members')
                                                ->table([TableColumn::make('Member'), TableColumn::make('Role')])
                                                ->schema([
                                                    TextEntry::make('name')->label('Member')->placeholder('Unnamed member'),
                                                    TextEntry::make('role')
                                                        ->state(Expression::switch(
                                                            Expression::state('role'),
                                                            cases: [['member', 'Member'], ['lead', 'Team lead']],
                                                            otherwise: null,
                                                        )),
                                                ]),
                                        ]),
                                ])),
                        ]),
                ]),
        ]);
    }
}
