<?php

namespace App\Filament;

use Filament\Actions\Action;
use Filament\Color;
use Filament\Heroicon;
use Filament\IconSize;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Components\Section;
use Filament\Schemas\HeadingLevel;

class EmptyStates extends Page
{
    public function getTitle(): string
    {
        return 'Empty states';
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            EmptyState::make('No projects yet')
                ->key('projects')
                ->description('Create your first project to start organizing tasks.')
                ->icon(Heroicon::OutlinedFolderOpen)
                ->footer([
                    Action::make('createProject')->icon(Heroicon::Plus)->url('/admin/projects'),
                ]),
            EmptyState::make('No files attached')
                ->key('files')
                ->description('Upload photos or documents from your device.')
                ->icon(Heroicon::OutlinedPhoto)
                ->iconColor(Color::Indigo)
                ->iconSize(IconSize::Medium)
                ->compact()
                ->footer(Action::make('uploadFiles')->link()->url('/admin/file-uploads')),
            Section::make('Activity')->schema([
                EmptyState::make('No recent activity')
                    ->headingLevel(HeadingLevel::H3)
                    ->description('Updates will appear here when someone completes a task.')
                    ->icon(Heroicon::OutlinedClock)
                    ->iconColor(Color::Gray)
                    ->contained(false),
            ]),
        ]);
    }
}
