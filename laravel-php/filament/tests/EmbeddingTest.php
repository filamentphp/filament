<?php

use Filament\Actions\Action;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Method;
use Illuminate\Http\Request;

it('resolves the authorized parent again for embedded methods and lazy loads', function (): void {
    $team = 'north';
    $directory = Schema::make('directory')
        ->inputs(['team' => ['required', 'string']])
        ->subject(static function (Request $request) use (&$team): array {
            abort_unless($request->query('team') === $team, 403);

            return ['name' => $team];
        })
        ->components([
            Text::make('Team')->key('summary')->methods([
                'name' => Method::make(static fn (Context $context): string => $context->getSubject()['name']),
            ]),
            Text::make(static fn (Context $context): string => $context->getSubject()['name'])->key('report')->lazyLoaded(),
            Form::make('filters')->schema([
                Select::make('owner')
                    ->searchable()
                    ->options(static fn (?string $search): array => $search === null ? [] : ['1' => $search])
                    ->getOptionLabelsUsing(static fn (): array => []),
            ]),
            Action::make('preview')->action(Method::make(static fn (): never => throw new LogicException('Unexpected action.'))),
        ]);
    Panel::make('admin')->pages([])->embeddableSchemas([$directory])->register();

    $url = '/admin/_schemas/directory?team=north';
    $this->getJson($url)->assertOk()->assertJsonPath('schema.1.lazyLoaded.target', 'component');
    $read = ['component' => 'summary', 'method' => 'name', 'state' => ['team' => 'south']];
    $load = ['component' => 'report', 'method' => 'filament:load'];
    $search = ['component' => 'filters.owner', 'method' => 'search', 'arguments' => ['search' => 'Ada']];
    $this->postJson($url, $search)->assertOk()->assertJsonPath('result.0.label', 'Ada');
    $this->postJson($url, $read)->assertOk()->assertJsonPath('result', 'north');
    $this->postJson($url, $load)->assertOk()->assertJsonPath('result.props.content', 'north');
    $this->postJson($url, ['component' => 'preview', 'method' => 'action'])->assertForbidden();
    $this->postJson($url, [], ['X-Filament-Upload' => 'upload'])->assertForbidden();
    $this->getJson($url)->assertOk();
    $team = 'south';
    $this->postJson($url, $search)->assertForbidden();
    $this->postJson($url, $read)->assertForbidden();
    $this->postJson($url, $load)->assertForbidden();
    $this->getJson($url)->assertForbidden();
});
