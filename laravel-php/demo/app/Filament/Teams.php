<?php

namespace App\Filament;

use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Filament\Page;
use Filament\Schema;
use Filament\Schema\Components\Action;
use Filament\Schema\Components\Section;
use Filament\Schema\Components\Text;
use Filament\Schema\Modal;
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
                                ->maxItems(10)
                                ->schema([
                                    TextInput::make('name')->label('Team name')->required()->maxLength(80),
                                    $this->members(),
                                ]),
                        ]),
                    Section::make('Schema buttons')->columns(3)->schema([
                        Action::make('reset-teams')->label('Reset demo')
                            ->requiresConfirmation()
                            ->modalHeading('Reset the demo?')
                            ->modalDescription('Discard saved demo teams and reload this page to see the defaults.')
                            ->action(static fn (Request $request) => $request->session()->forget('workspace-teams')),
                        Action::make('view-projects')->link()->url('/admin/projects'),
                        Action::make('open-dashboard')->iconButton()->icon('arrow-right')->url('/admin/dashboard'),
                    ]),
                    Action::make('team-drafts-help')->label('How team drafts work')
                        ->modal(Modal::make()->lazy(false))
                        ->modalHeading('Working with team drafts')
                        ->schema([
                            Text::make('Member editors update only your unsaved team draft. The nested name editor updates only the member editor.'),
                            Text::make('Apply the member changes, then choose Save teams to keep them. Cancel an editor to leave its owner draft unchanged.'),
                        ]),
                ]),
        ]);
    }

    protected function members(): Repeater
    {
        $name = TextInput::make('name')->label('Member name')->required()->maxLength(80);
        $role = Select::make('role')->required()->default('member')->options(['member' => 'Member', 'lead' => 'Team lead']);
        $rename = Action::make('editNameSeparately')
            ->modal(Modal::make()->lazy(false)->footer([Action::make('applyName')->submit(), Action::make('cancel')->close()]))
            ->modalHeading('Edit member name')
            ->fillForm(['name' => Expression::state('name')])
            ->schema([clone $name])
            ->action(static function (array $data, Set $set): void {
                $set('name', $data['name']);
            });
        $editor = Action::make('editMember')
            ->modal(Modal::make()->unsavedChangesAlert()->lazy(false))
            ->slideOver()
            ->modalDescription('Apply changes to this draft, then save the teams form.')
            ->fillForm(['name' => Expression::state('name'), 'role' => Expression::state('role')])
            ->schema([clone $name, clone $role, $rename])
            ->action(static function (array $data, Set $set): void {
                $set('name', $data['name']);
                $set('role', $data['role']);
            });

        return Repeater::make('members')
            ->addActionLabel('Add member')
            ->maxItems(20)
            ->addBetween()
            ->addActionUsing(static fn (Action $action) => $action->icon('plus')->modalHeading('Add a member?'))
            ->addBetweenActionUsing(static fn (Action $action) => $action->label('Insert member')->icon('plus')->modalHeading('Insert a member here?'))
            ->moveUpActionUsing(static fn (Action $action) => $action->iconButton()->icon('arrow-up')->modalHeading('Move this member up?'))
            ->moveDownActionUsing(static fn (Action $action) => $action->iconButton()->icon('arrow-down')->modalHeading('Move this member down?'))
            ->duplicateActionUsing(static fn (Action $action) => $action->icon('copy')->modalHeading('Duplicate this member?'))
            ->deleteActionUsing(static fn (Action $action) => $action
                ->label('Remove')
                ->color('danger')
                ->modal(Modal::make()->lazy(false)->schema([Text::make('Only this member is removed. The rest of your unsaved team draft is kept.')]))
                ->modalHeading('Remove this member?')
                ->modalDescription(Expression::when(
                    Expression::state('role')->is('lead'),
                    then: 'This removes a team lead. Save the form to apply the change.',
                    otherwise: 'Save the form to apply the change.',
                ))
                ->modalCancelActionLabel('Keep member')
                ->modalCancelActionUsing(static fn (Action $action) => $action->link())
                ->modalSubmitActionLabel('Remove member'))
            ->columns(2)
            ->schema([$name, $role, $editor]);
    }
}
