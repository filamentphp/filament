<?php

namespace App\Filament;

use App\Models\Project;
use App\Models\ProjectBrief;
use Filament\Laravel\Expression;
use Filament\Laravel\Forms\Form;
use Filament\Laravel\Forms\Repeater;
use Filament\Laravel\Forms\TextInput;
use Filament\Laravel\Operation;
use Filament\Laravel\Page;
use Filament\Laravel\Persistence;
use Filament\Laravel\Schema\Section;
use Filament\Laravel\Schema\Text;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class Projects extends Page
{
    public function getTitle(): string
    {
        return 'Projects';
    }

    public function getSchema(): array
    {
        return [Section::make('Your project')
            ->description('Create a project and its tasks. Changes are saved to the database for this browser session.')
            ->schema(static function (Request $request): array {
                $owner = $request->session()->get('project-owner');
                if (! is_string($owner)) {
                    $owner = Str::random(40);
                    $request->session()->put('project-owner', $owner);
                }
                $mapping = Persistence::make(Project::class)
                    ->authorizeUsing(static fn (?Project $record): bool => $record === null || $record->owner === $owner)
                    ->value('owner', $owner)
                    ->afterSave(static fn (Project $record) => $request->session()->put('project-id', $record->getKey()));
                $selected = $request->session()->get('project-id');
                if ($selected !== null) {
                    $mapping->recordUsing(static fn (): Project => Project::query()->where('owner', $owner)->whereKey($selected)->firstOrFail());
                }

                return [Form::make('project')->submitLabel('Save project')->persistence($mapping)->schema([
                    TextInput::make('name')->label('Project name')->required()->maxLength(100),
                    Repeater::make('tasks')->relationship()
                        ->addLabel('Add task')->maxItems(20)->schema([
                            TextInput::make('name')->label('Task name')->required()->maxLength(100),
                        ]),
                    Section::make('Project brief')
                        ->description('Optional. Clear the summary and save to remove the brief.')
                        ->relationship('brief', Persistence::make(ProjectBrief::class)
                            ->authorizeUsing(static fn (Operation $operation, ?ProjectBrief $record): bool => $operation !== Operation::Delete || ! $record?->is_locked))
                        ->relationshipCondition(Expression::state('brief.summary')->isFilled())
                        ->schema([
                            TextInput::make('summary')->label('Brief summary')->maxLength(255),
                            Text::make(static fn (?ProjectBrief $record): string => $record?->is_locked ? 'This brief is locked against deletion.' : 'Only your project can load or change this brief.'),
                        ]),
                    Text::make(static fn (?Project $record): string => $record === null ? 'No project saved yet.' : 'Editing project ' . $record->id),
                ])];
            })];
    }
}
