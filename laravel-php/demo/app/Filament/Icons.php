<?php

namespace App\Filament;

use Filament\Color;
use Filament\Expression;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Form;
use Filament\Heroicon;
use Filament\IconSize;
use Filament\Infolists\Components\IconEntry;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Icon;
use Filament\Schemas\Components\Section;

class Icons extends Page
{
    public function getTitle(): string
    {
        return 'Icons';
    }

    public function configureContent(Schema $schema): Schema
    {
        $approved = Expression::state('approved')->is(true);

        return $schema->components([
            Section::make('Icon sizes')
                ->description('From extra small to double extra large, with medium as the default.')
                ->schema(Schema::start(array_map(
                    static fn (IconSize $size): Icon => Icon::make(Heroicon::Star)->size($size),
                    IconSize::cases(),
                ))),
            Section::make('Release checks')
                ->description('Hover over an icon or use Tab to check the result.')
                ->schema(Schema::start([
                    Icon::make(Heroicon::CheckCircle)->color(Color::Success)->size(IconSize::Large)
                        ->extraAttributes(['aria-label' => 'Tests passed'])->tooltip('All 24 tests passed'),
                    Icon::make(Heroicon::ExclamationTriangle)->color(Color::Warning)->size(IconSize::Large)
                        ->tooltip('Release notes missing'),
                    Icon::make(Heroicon::XCircle)->color(Color::Danger)->size(IconSize::Large)
                        ->tooltip('Deployment blocked'),
                ])),
            Section::make('Order status')
                ->schema(Schema::make()->columns(4)->components([
                    IconEntry::make('paid')->state(true)->boolean(),
                    IconEntry::make('shipped')->state(false)->boolean(),
                    IconEntry::make('delivered')->boolean()->placeholder('Not checked'),
                    IconEntry::make('checks')->state([true, false, true])
                        ->trueIcon(Heroicon::CheckBadge)->falseIcon(Heroicon::Clock)->falseColor(Color::Warning)
                        ->tooltip(static fn (bool $state): string => $state ? 'Passed' : 'Pending'),
                ])),
            Section::make('Review status')
                ->description('Approve the changes to update the icon and its tooltip.')
                ->schema([
                    Form::make('review')->submitAction(false)->schema(Schema::start([
                        Checkbox::make('approved')->label('Approve changes'),
                        Icon::make(Expression::when($approved, then: Heroicon::CheckCircle, otherwise: Heroicon::Clock))
                            ->color(Expression::when($approved, then: Color::Success, otherwise: Color::Indigo))
                            ->size(IconSize::Large)
                            ->tooltip(Expression::when($approved, then: 'Approved', otherwise: 'Awaiting review')),
                    ])),
                ]),
        ]);
    }
}
