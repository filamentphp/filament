<?php

use Filament\Context;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Timeline;
use Filament\Schemas\Contracts\TimelineSource;
use Filament\Schemas\Method;
use Filament\Schemas\TimelinePage;

class ProjectUpdates implements TimelineSource
{
    public function __construct(
        private readonly string $key,
    ) {}

    public function getKey(): string
    {
        return $this->key;
    }

    public function getType(): string
    {
        return 'text';
    }

    public function getMethods(): array
    {
        return [
            'read' => Method::make(fn (): string => $this->key),
            'post' => Method::write(static fn (): string => 'posted'),
        ];
    }

    public function getPage(Context $context, ?string $cursor, ?string $focus): ?TimelinePage
    {
        return new TimelinePage([]);
    }
}

it('rejects ambiguous timeline source keys', function (string $key): void {
    Panel::make('admin')->pages([Page::make('projects')->content([
        Timeline::make()->sources([new ProjectUpdates('team'), new ProjectUpdates($key)]),
    ])])->register();
})->with(['', ' ', 'team:internal', 'team'])->throws(LogicException::class, 'Timeline sources need unique, nonempty keys without colons.');

it('routes only the current sources and blocks writes on a disabled `Timeline`', function (): void {
    Panel::make('admin')->pages([Page::make('projects')->content([
        Timeline::make()->key('feed')->disabled()
            ->sources([new ProjectUpdates('old')])
            ->sources([new ProjectUpdates('team')]),
    ])])->register();

    $this->postJson('/admin/projects', ['component' => 'feed', 'method' => 'team:read'])->assertOk()->assertJsonPath('result', 'team');
    $this->postJson('/admin/projects', ['component' => 'feed', 'method' => 'team:post'])->assertForbidden();
    $this->postJson('/admin/projects', ['component' => 'feed', 'method' => 'old:read'])->assertNotFound();
});
