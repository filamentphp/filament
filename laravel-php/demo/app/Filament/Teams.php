<?php

namespace App\Filament;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Filament\Heroicon;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Button;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\TableColumn;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class Teams extends Page
{
    public function getTitle(): string
    {
        return 'Teams';
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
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
                                ->collapsible()
                                ->cloneable()
                                ->maxItemsForProcessing(10)
                                ->schema([
                                    TextInput::make('name')->label('Team name')->required()->maxLength(80),
                                    $this->members(),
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
                    $this->shortcuts(),
                    Section::make('Demo controls')->columns(3)->schema([
                        Action::make('reset-teams')->label('Reset demo')
                            ->requiresConfirmation()
                            ->modal(static fn (Modal $modal) => $modal
                                ->heading('Reset the demo?')
                                ->description('Discard saved demo teams and reload this page to see the defaults.'))
                            ->action(static fn (Request $request) => $request->session()->forget('workspace-teams')),
                        Action::make('view-projects')->link()->url('/admin/projects'),
                        Action::make('open-dashboard')->iconButton()->icon(Heroicon::ArrowRight)->url('/admin/dashboard'),
                    ]),
                    Action::make('team-drafts-help')->label('How team drafts work')
                        ->openFromUrl()
                        ->modal(Modal::make()->heading('Working with team drafts')->lazy(false))
                        ->schema([
                            Text::make('Member editors update only your unsaved team draft. The nested name editor updates only the member editor.'),
                            Text::make('Apply the member changes, then choose Save teams to keep them. Cancel an editor to leave its owner draft unchanged.'),
                        ]),
                ]),
        ]);
    }

    protected function tools(): ActionGroup
    {
        return ActionGroup::make('tools')->label('Team tools')->button()->actions([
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
                            ->arguments(['repeat' => true])
                            ->resetFormAfterSubmit(),
                    ]))
                ->action(static function (Action $action, array $data, array $arguments): string {
                    $email = Arr::string($data, 'email');

                    if (($arguments['repeat'] ?? false) !== true) {
                        $action->replace('review', ['email' => $email]);
                    }

                    return $email;
                })
                ->successNotificationTitle('Invitation prepared'),
            Action::make('review')
                ->hiddenTrigger()
                ->modal(Modal::make()->heading('Invitation preview')->icon(Heroicon::Envelope))
                ->schema(static fn (array $arguments): array => [
                    Text::make(is_string($arguments['email'] ?? null) ? 'Prepared for ' . $arguments['email'] : 'No recipient selected.'),
                ]),
            ActionGroup::make('more')->label('More')->actions([
                Action::make('guide')->label('Team guide')->link()->url('/admin/teams?action=team-drafts-help')->openUrlInNewTab(),
            ]),
        ]);
    }

    protected function shortcuts(): ActionGroup
    {
        return ActionGroup::make('shortcuts')->label('Shortcuts')->buttonGroup()->actions([
            $this->tools(),
            Action::make('help')
                ->label('Help')
                ->icon(Heroicon::ArrowRight)
                ->trigger(Button::make()->outlined()->size('sm')->badge('New')->iconPosition('after')->tooltip('View team help'))
                ->modal(Modal::make()->heading('View help?'))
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
            ->modal(Modal::make()
                ->heading('Edit member name')
                ->lazy(false)
                ->footerActions([
                    Action::make('applyName')->submit(),
                    Action::make('cancel')->close(),
                ]))
            ->fillForm(['name' => Expression::state('name')])
            ->schema([clone $name])
            ->action(static function (array $data, Set $set): void {
                $set('name', $data['name']);
            });
        $editor = Action::make('editMember')
            ->modal(Modal::make()
                ->slideOver()
                ->description('Apply changes to this draft, then save the teams form.')
                ->unsavedChangesAlert()
                ->lazy(false)
                ->extraFooterActions([$rename]))
            ->fillForm(['name' => Expression::state('name'), 'role' => Expression::state('role')])
            ->schema([clone $name, clone $role])
            ->action(static function (array $data, Set $set): void {
                $set('name', $data['name']);
                $set('role', $data['role']);
            });

        return Repeater::make('members')
            ->addActionLabel('Add member')
            ->addBetween()
            ->cloneable()
            ->reorderableWithButtons()
            ->maxItemsForProcessing(20)
            ->addAction(static fn (Action $action) => $action->icon(Heroicon::Plus))
            ->addBetweenAction(static fn (Action $action) => $action
                ->label('Insert member')
                ->icon(Heroicon::Plus))
            ->moveUpAction(static fn (Action $action) => $action
                ->iconButton()
                ->icon(Heroicon::ArrowUp))
            ->moveDownAction(static fn (Action $action) => $action
                ->iconButton()
                ->icon(Heroicon::ArrowDown))
            ->cloneAction(static fn (Action $action) => $action->icon(Heroicon::DocumentDuplicate))
            ->deleteAction(static fn (Action $action) => $action
                ->label('Remove')
                ->color('danger')
                ->modal(Modal::make()
                    ->heading('Remove this member?')
                    ->description(Expression::when(
                        Expression::state('role')->is('lead'),
                        then: 'This removes a team lead. Save the form to apply the change.',
                        otherwise: 'Save the form to apply the change.',
                    ))
                    ->lazy(false)
                    ->schema([Text::make('Only this member is removed. The rest of your unsaved team draft is kept.')])
                    ->cancelActionLabel('Keep member')
                    ->cancelAction(static fn (Action $action) => $action->link())
                    ->submitActionLabel('Remove member')))
            ->table([
                TableColumn::make('Member')->markAsRequired(),
                TableColumn::make('Role')->markAsRequired(),
                TableColumn::make('Edit'),
            ])
            ->schema([$name, $role, $editor]);
    }
}
