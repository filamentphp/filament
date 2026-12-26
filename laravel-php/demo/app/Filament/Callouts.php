<?php

namespace App\Filament;

use Filament\Actions\Action;
use Filament\Color;
use Filament\Expression;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Form;
use Filament\Heroicon;
use Filament\IconSize;
use Filament\Page;
use Filament\Schema;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\HeadingLevel;

class Callouts extends Page
{
    public function getTitle(): string
    {
        return 'Callouts';
    }

    public function configureContent(Schema $schema): Schema
    {
        $reviewed = Expression::state('reviewed')->isTrue();

        return $schema->components([
            Callout::make('Scheduled maintenance')
                ->description('The workspace will be read-only on Sunday from 2 AM to 4 AM.')
                ->info(),
            Callout::make('Your trial ends in 3 days')
                ->key('trial')
                ->description('Upgrade now to keep access to all premium features.')
                ->warning()
                ->actions([
                    Action::make('upgrade')->label('Upgrade to Pro')->button()->url('/admin/billing'),
                    Action::make('comparePlans')->url('/admin/billing'),
                ])
                ->controlActions([
                    Action::make('help')->icon(Heroicon::QuestionMarkCircle)->iconButton()->color(Color::Gray)->url('/admin/contact'),
                ]),
            Callout::make('Pro tip')
                ->description('Press ? to see all keyboard shortcuts.')
                ->color(Color::Indigo)
                ->icon(Heroicon::OutlinedLightBulb)
                ->iconSize(IconSize::Medium),
            Section::make('Publishing')
                ->description('Review the content to update the callouts.')
                ->schema([
                    Form::make('publishing')->submitAction(false)->schema([
                        Checkbox::make('reviewed')->label('Content has been reviewed'),
                        Callout::make(Expression::when($reviewed, then: 'Ready to publish', otherwise: 'Review required'))
                            ->headingLevel(HeadingLevel::H3)
                            ->status(Expression::when($reviewed, then: 'success', otherwise: 'warning')),
                        Callout::make()
                            ->description('Marked as reviewed.')
                            ->success()
                            ->color(null)
                            ->visible($reviewed)
                            ->extraAttributes(['role' => 'status']),
                    ]),
                ]),
        ]);
    }
}
