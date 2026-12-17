<?php

namespace App\Filament;

use App\Models\Project;
use App\Models\ProjectBrief;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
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
                ->subject(static fn (): Project | string => Project::onWriteConnection()->find($shared) ?? Project::class)
                ->hidden(static fn (?Project $subject): bool => $subject === null)
                ->realtime()
                ->schema([Text::make(static fn (Project $subject): string => $subject->name)])] : []),
            Section::make('Your project')
                ->description('Create a project and its tasks. Changes are saved to the database for this browser session.')
                ->schema(static function (Request $request): array {
                    $owner = $request->session()->get('project-owner');

                    if (! is_string($owner)) {
                        $owner = Str::random(40);
                        $request->session()->put('project-owner', $owner);
                    }
                    $mapping = ModelPersistence::make()
                        ->authorizeUsing(static fn (?Project $subject): bool => $subject === null || $subject->owner === $owner)
                        ->value('owner', $owner)
                        ->afterSave(static fn (Project $subject) => $request->session()->put('project-id', $subject->getKey()));
                    $selected = $request->session()->get('project-id');

                    if ($selected === null) {
                        $ids = Project::query()->where('owner', $owner)->limit(2)->pluck('id');
                        abort_if($ids->count() > 1, 404);
                        $selected = $ids->first();
                    }

                    return [Form::make('project')
                        ->subject($selected === null ? Project::class : static fn (): Project => Project::query()->where('owner', $owner)->whereKey($selected)->firstOrFail())
                        ->submitActionLabel('Save project')
                        ->persistence($mapping)
                        ->protectAgainstConflicts()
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
                            Text::make(static fn (?Project $subject): string => $subject === null ? 'No project saved yet.' : 'Editing project ' . $subject->id),
                        ])];
                })]);
    }
}
