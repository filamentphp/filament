<?php

namespace App\Filament;

use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Filament\Heroicon;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Action;
use Filament\Schemas\Components\ActionGroup;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Modal;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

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
                                    $this->members(),
                                ]),
                        ]),
                    $this->shortcuts(),
                    Section::make('Demo controls')->columns(3)->schema([
                        Action::make('reset-teams')->label('Reset demo')
                            ->requiresConfirmation()
                            ->modalHeading('Reset the demo?')
                            ->modalDescription('Discard saved demo teams and reload this page to see the defaults.')
                            ->action(static fn (Request $request) => $request->session()->forget('workspace-teams')),
                        Action::make('view-projects')->link()->url('/admin/projects'),
                        Action::make('open-dashboard')->iconButton()->icon(Heroicon::ArrowRight)->url('/admin/dashboard'),
                    ]),
                    Action::make('team-drafts-help')->label('How team drafts work')
                        ->openFromUrl()
                        ->modal(Modal::make()->lazy(false))
                        ->modalHeading('Working with team drafts')
                        ->schema([
                            Text::make('Member editors update only your unsaved team draft. The nested name editor updates only the member editor.'),
                            Text::make('Apply the member changes, then choose Save teams to keep them. Cancel an editor to leave its owner draft unchanged.'),
                        ]),
                ]),
        ]);
    }

    protected function tools(): ActionGroup
    {
        return ActionGroup::make('tools')->label('Team tools')->schema([
            Action::make('invite')
                ->label('Invite member')
                ->icon(Heroicon::Plus)
                ->openFromUrl()
                ->schema([TextInput::make('email')->label('Email')->email()->required()])
                ->modal(Modal::make()
                    ->heading('Invite member')
                    ->description('Preview an invitation without sending an email.')
                    ->width('lg')
                    ->stickyFooter()
                    ->closeButton()
                    ->eyebrow('Team access')
                    ->submitActionLabel('Invite')
                    ->extraFooterActions([
                        Action::make('another')
                            ->label('Invite and add another')
                            ->submit()
                            ->createAnother(),
                    ]))
                ->action(static function (Action $action, array $data): string {
                    $email = Arr::string($data, 'email');
                    $action->replace('review', ['email' => $email]);

                    return $email;
                })
                ->successNotificationTitle('Invitation prepared'),
            Action::make('review')
                ->trigger(false)
                ->modal(Modal::make()->heading('Invitation preview')->icon(Heroicon::Envelope))
                ->schema(static fn (array $arguments): array => [
                    Text::make(is_string($arguments['email'] ?? null) ? 'Prepared for ' . $arguments['email'] : 'No recipient selected.'),
                ]),
            ActionGroup::make('more')->label('More')->schema([
                Action::make('guide')->label('Team guide')->link()->url('/admin/teams?action=team-drafts-help')->openUrlInNewTab(),
            ]),
        ]);
    }

    protected function shortcuts(): ActionGroup
    {
        return ActionGroup::make('shortcuts')->label('Shortcuts')->buttonGroup()->schema([
            $this->tools(),
            Action::make('help')
                ->label('Help')
                ->outlined()
                ->size('sm')
                ->badge('New')
                ->icon(Heroicon::ArrowRight)
                ->iconPosition('after')
                ->tooltip('View team help')
                ->requiresConfirmation()
                ->modalHeading('View help?')
                ->url('/admin/teams?action=team-drafts-help')->openUrlInNewTab(),
            Action::make('home')->label('Home')->link()->url('/admin/dashboard'),
        ]);
    }

    protected function members(): Repeater
    {
        $name = TextInput::make('name')->label('Member name')->required()->maxLength(80);
        $role = Select::make('role')->required()->default('member')->options(['member' => 'Member', 'lead' => 'Team lead']);
        $rename = Action::make('editNameSeparately')
            ->link()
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
            ->extraModalFooterActions([$rename])
            ->fillForm(['name' => Expression::state('name'), 'role' => Expression::state('role')])
            ->schema([clone $name, clone $role])
            ->action(static function (array $data, Set $set): void {
                $set('name', $data['name']);
                $set('role', $data['role']);
            });

        return Repeater::make('members')
            ->addActionLabel('Add member')
            ->itemLimit(20)
            ->addBetween()
            ->addActionUsing(static fn (Action $action) => $action->icon(Heroicon::Plus)->modalHeading('Add a member?'))
            ->addBetweenActionUsing(static fn (Action $action) => $action->label('Insert member')->icon(Heroicon::Plus)->modalHeading('Insert a member here?'))
            ->moveUpActionUsing(static fn (Action $action) => $action->iconButton()->icon(Heroicon::ArrowUp)->modalHeading('Move this member up?'))
            ->moveDownActionUsing(static fn (Action $action) => $action->iconButton()->icon(Heroicon::ArrowDown)->modalHeading('Move this member down?'))
            ->duplicateActionUsing(static fn (Action $action) => $action->icon(Heroicon::DocumentDuplicate)->modalHeading('Duplicate this member?'))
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
