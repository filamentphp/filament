<?php

namespace App\Filament;

use App\Models\ProjectTemplate;
use App\Models\User;
use Filament\Collaboration\Discussion;
use Filament\Context;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Timeline;

class Discussions extends Page
{
    public function configureContent(Schema $schema): Schema
    {
        $participate = static fn (User $participant): bool => $participant->is_admin;
        $search = static fn (Context $context, string $search) => $context->newQuery(User::class)
            ->where('is_admin', true)->whereLike('name', "%{$search}%")->orderBy('name')->limit(20)->get();

        return $schema->components([
            Section::make('Project planning')
                ->description('Discuss priorities across all projects.')
                ->schema([
                    Timeline::make()->key('planning')->sources([
                        Discussion::forPage()->authorizeUsing($participate)->mentionableUsersUsing($search),
                    ]),
                ]),
            Section::make(static fn (ProjectTemplate $subject): string => $subject->name)
                ->subject(static fn (Context $context): ProjectTemplate => $context->newQuery(ProjectTemplate::class)
                    ->where('name', 'Product launch')->firstOrFail())
                ->description('Discuss this project template alongside its activity.')
                ->schema([
                    Timeline::make()->key('template')->sources([
                        Discussion::forRecord()->authorizeUsing($participate)->mentionableUsersUsing($search),
                        app(TemplateActivity::class),
                    ]),
                ]),
        ]);
    }
}
