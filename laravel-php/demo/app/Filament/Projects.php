<?php

namespace App\Filament;

use App\Models\Project;
use App\Models\ProjectBrief;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;
use Filament\History;
use Filament\Notifications\Notification;
use Filament\Page;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Timeline;
use Filament\Schemas\TableColumn;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class Projects extends Page
{
    public function getTitle(): string
    {
        return 'Projects';
    }

    public function configureContent(Schema $schema): Schema
    {
        $shared = filter_var(config('app.shared_project'), FILTER_VALIDATE_INT);

        return $schema->components([
            ...($shared ? [Section::make('Shared project')
                ->key('summary')
                ->subject(static fn (): Project | string => Project::onWriteConnection()->where('organization_id', null)->find($shared) ?? Project::class)
                ->hidden(static fn (?Project $subject): bool => $subject === null)
                ->realtime()
                ->schema([Text::make(static fn (Project $subject): string => $subject->name)])] : []),
            Section::make('Your project')
                ->description('Create a project and its tasks. Changes are saved to the database for this browser session.')
                ->schema(static function (Request $request) use ($shared): array {
                    $user = $request->user();

                    if (! $user instanceof User) {
                        abort(403);
                    }

                    $owner = $request->session()->get('project-owner');

                    if (! is_string($owner)) {
                        $owner = Str::random(40);
                        $request->session()->put('project-owner', $owner);
                    }
                    $mapping = ModelPersistence::make()
                        ->authorizeUsing(static fn (?Project $subject): bool => $subject === null || ($subject->organization_id === null && $subject->owner === $owner))
                        ->value('owner', $owner)
                        ->afterSave(static fn (Project $subject) => $request->session()->put('project-id', $subject->getKey()))
                        ->afterCreate(static fn (Project $subject) => Notification::make()
                            ->title('New project')
                            ->icon(Heroicon::OutlinedFolder)
                            ->body("{$subject->name} is ready for its tasks.")
                            ->actions([
                                Action::make('view')
                                    ->url('/admin/projects'),
                            ])
                            ->sendToDatabase($user));
                    $selected = $request->session()->get('project-id');
                    $projects = Project::onWriteConnection()->where('organization_id', null)->where('owner', $owner);

                    if ($selected === null) {
                        $ids = $projects->limit(2)->pluck('id');
                        abort_if($ids->count() > 1, 404);
                        $selected = $ids->first();
                    }

                    return [Form::make('project')
                        ->subject($selected === null ? Project::class : static fn (): Project => $projects->clone()->whereKey($selected)->firstOrFail())
                        ->submitAction(false)
                        ->persistence($mapping)
                        ->protectAgainstConflicts()
                        ->realtime(static fn (?Project $subject): bool => $subject?->getKey() === $shared)
                        ->schema([
                            TextInput::make('name')->label('Project name')->required()->maxLength(100),
                            Repeater::make('tasks')
                                ->relationship()
                                ->orderColumn('position')
                                ->table([TableColumn::make('Task name')->markAsRequired()])
                                ->compact()
                                ->cloneable()
                                ->reorderableWithButtons()
                                ->addActionLabel('Add task')->maxItemsForProcessing(20)->schema([
                                    TextInput::make('name')->label('Task name')->required()->maxLength(100),
                                ]),
                            Section::make('Project brief')
                                ->description('Optional. Clear the summary and save to remove the brief.')
                                ->relationship(
                                    'brief',
                                    persistence: ModelPersistence::make()
                                        ->authorizeUsing(static fn (Operation $operation, ?ProjectBrief $subject): bool => $operation !== Operation::Delete || ! $subject?->is_locked),
                                    condition: Expression::state('brief.summary')->isFilled(),
                                )
                                ->schema([
                                    TextInput::make('summary')->label('Brief summary')->maxLength(255),
                                    Text::make(static fn (?ProjectBrief $subject): string => $subject?->is_locked ? 'This brief is locked against deletion.' : 'Only your project can load or change this brief.'),
                                ]),
                            Text::make(static fn (?Project $subject): string => $subject === null ? 'No project saved yet.' : 'Editing project ' . $subject->id)
                                ->key('savedProject')
                                ->poll('10s'),
                            Text::make(static fn (?Project $subject): string => 'Saved tasks: ' . ($subject?->tasks()->count() ?? 0))
                                ->key('savedTasks')
                                ->poll('10s'),
                            ActionGroup::make('actions')->dropdown(false)->actions([
                                Action::make('save')->label('Save project')->submit(),
                                Action::make('refresh')->label('Refresh')->icon(Heroicon::ArrowPath)->color('gray')
                                    ->hidden(static fn (?Project $subject): bool => $subject === null)
                                    ->refreshForm(),
                            ]),
                            Timeline::make()->sources([History::record(ProjectResource::class)->recoveryAction('rename')->realtime(static fn (Project $record): bool => $record->getKey() === $shared)]),
                        ])];
                })]);
    }
}
