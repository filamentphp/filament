<?php

namespace App\Filament;

use Filament\Infolists\Components\ImageEntry;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Section;

class Images extends Page
{
    public function getTitle(): string
    {
        return 'Images';
    }

    public function configureContent(Schema $schema): Schema
    {
        $team = ['ada', 'lin', 'sam', 'noor', 'eli', 'mia'];
        $names = ['ada' => 'Ada Brooks', 'lin' => 'Lin Chen', 'sam' => 'Sam Rivera', 'noor' => 'Noor Haddad', 'eli' => 'Eli Kovacs', 'mia' => 'Mia Okafor'];
        $name = static fn (string $state): string => $names[basename($state, '.svg')] ?? 'Colleague';
        $defaultImage = 'data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 480 270"><rect width="480" height="270" fill="#e5e7eb"/><path d="M190 170l40-50 30 35 20-20 40 35z" fill="#9ca3af"/><circle cx="300" cy="100" r="16" fill="#9ca3af"/></svg>');

        return $schema->components([
            Section::make('Office')
                ->description('A private file, shown through a temporary URL.')
                ->schema(Schema::make()->subject(['photo' => 'offices/london.svg'])->columns(2)->components([
                    ImageEntry::make('photo')
                        ->label('Headquarters')
                        ->disk('images')
                        ->alt('Our London office')
                        ->imageHeight('10rem')
                        ->tooltip('London, opened in 2019'),
                    ImageEntry::make('missing')
                        ->label('Branch office')
                        ->state('offices/paris.svg')
                        ->disk('images')
                        ->alt('No photo of the Paris office yet')
                        ->imageHeight('10rem')
                        ->defaultImageUrl($defaultImage),
                ])),
            Section::make('Team')
                ->description('Avatars stacked with a limit. Hover over or use Tab to check each name.')
                ->schema(Schema::make()->columns(2)->components([
                    ImageEntry::make('lead')
                        ->label('Team lead')
                        ->state('team/ada.svg')
                        ->disk('images')
                        ->alt($name)
                        ->imageSize(40)
                        ->circular(),
                    ImageEntry::make('members')
                        ->state(array_map(static fn (string $person): string => "team/{$person}.svg", $team))
                        ->disk('images')
                        ->alt($name)
                        ->tooltip($name)
                        ->circular()
                        ->stacked()
                        ->limit(4)
                        ->limitedRemainingText()
                        ->limitedRemainingTextTooltip(implode(', ', array_map(static fn (string $person): string => $names[$person], array_slice($team, 4)))),
                ])),
            Section::make('Offices')
                ->schema(Schema::make()->columns(2)->components([
                    ImageEntry::make('gallery')
                        ->state(['offices/london.svg', 'offices/lisbon.svg', 'offices/tokyo.svg'])
                        ->disk('images')
                        ->alt(static fn (string $state): string => 'Our ' . ucfirst(basename($state, '.svg')) . ' office')
                        ->square()
                        ->imageHeight(80)
                        ->limit(2)
                        ->limitedRemainingText(),
                    ImageEntry::make('banner')
                        ->placeholder('No banner uploaded')
                        ->emptyTooltip('Upload a banner from the site settings'),
                ])),
        ]);
    }
}
