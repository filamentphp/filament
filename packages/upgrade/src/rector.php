<?php

use Composer\InstalledVersions;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor\MentionProvider;
use Filament\Panel;
use Filament\Upgrade\Rector;
use Rector\Config\RectorConfig;
use Rector\Renaming\Rector\MethodCall\RenameMethodRector;
use Rector\Renaming\Rector\Name\RenameClassRector;
use Rector\Renaming\ValueObject\MethodCallRename;

return RectorConfig::configure()
    ->withSkip([
        dirname((new ReflectionClass(InstalledVersions::class))->getFileName(), 2),
    ])
    ->withConfiguredRule(RenameClassRector::class, [
        'Filament\\Actions\\Concerns\\CanBeLabeledFrom' => 'Filament\\Actions\\Concerns\\CanBeLabeledFromBreakpoint',
        'Filament\\Support\\Concerns\\CanBeLazy' => 'Filament\\Support\\Concerns\\CanBeLazyLoaded',
        'Filament\\Tables\\Filters\\Concerns\\HasSchema' => 'Filament\\Tables\\Filters\\Concerns\\HasForm',
        'Filament\\Widgets\\ChartWidget\\Concerns\\HasFiltersSchema' => 'Filament\\Widgets\\ChartWidget\\Concerns\\HasFiltersForm',
    ])
    ->withRules([
        Rector\SimpleMethodChangesRector::class,
    ])
    ->withConfiguredRule(RenameMethodRector::class, [
        new MethodCallRename(Panel::class, 'getResetPasswordRoutePrefix', 'getPasswordResetRoutePrefix'),
        new MethodCallRename(EmailAuthentication::class, 'generateCodesUsing', 'generateCodeUsing'),
        new MethodCallRename(FileUpload::class, 'isSvgEditingConfirmed', 'shouldConfirmSvgEditing'),
        new MethodCallRename(MentionProvider::class, 'getChar', 'getTriggerCharacter'),
    ]);
