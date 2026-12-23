<?php

namespace App\Filament;

use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Persistence\ModelPersistence;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Container\Attributes\RouteParameter;

class WorkspaceProjects extends Page
{
    public function __construct(
        private readonly Resource $templates,
    ) {
        parent::__construct('projects');
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(static fn (#[RouteParameter] Organization $tenant): string => ucfirst($tenant->slug))
                ->description('Only this organization can see the project and its brief.')
                ->schema([
                    Form::make('project')
                        ->subject(static function (Context $context, #[CurrentUser] User $user): Project | string {
                            $projects = $context->newQuery(Project::class);

                            return $context->request->has('project')
                                ? $projects->where('owner', (string) $user->id)->findOrFail($context->request->integer('project'))
                                : ($projects->first() ?? Project::class);
                        })
                        ->persistence(ModelPersistence::make()
                            ->authorizeUsing(static fn (#[CurrentUser] User $user, ?Project $subject): bool => $subject === null || $subject->owner === (string) $user->id)
                            ->value('owner', static fn (#[CurrentUser] User $user): string => (string) $user->id))
                        ->submitActionLabel('Save project')
                        ->schema([
                            TextInput::make('name')->label('Project name')->required()->maxLength(100),
                            Section::make()->relationship('brief')->contained(false)->schema([
                                TextInput::make('summary')->label('Brief summary')->required()->maxLength(255),
                            ]),
                        ]),
                ]),
            Section::make('Shared templates')
                ->description('These templates are available to every organization.')
                ->schema([Text::make(fn (): string => $this->templates->paginate()->pluck('attributes.name')->implode(' · '))]),
        ]);
    }
}
