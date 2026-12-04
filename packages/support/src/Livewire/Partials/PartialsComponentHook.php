<?php

namespace Filament\Support\Livewire\Partials;

use Closure;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\ComponentHook;
use Livewire\Drawer\Utils;
use Livewire\Mechanisms\HandleComponents\ComponentContext;
use Livewire\Mechanisms\HandleComponents\ViewContext;

use function Livewire\store;
use function Livewire\trigger;

class PartialsComponentHook extends ComponentHook
{
    public function shouldSkipRender(): bool
    {
        $this->unmountUnavailableActionsBeforeRender();

        if ($this->shouldForceRender()) {
            return false;
        }

        if (! $this->isLackingPartialRendersToCoverAllCallsAndUpdates()) {
            return true;
        }

        if ($this->shouldRenderMountedActionOnly()) {
            return true;
        }

        if ($this->shouldRenderMountedActionsOnly()) {
            return true;
        }

        return false;
    }

    public function update(): Closure
    {
        $this->storeSet('updatesCount', ($this->storeGet('updatesCount') ?? 0) + 1);

        // Defer setting `isPendingPartialRender` to true until after all `updating` hooks have run,
        // before any `updated` hooks run, and before the actual property is updated. This ensures
        // that multiple partial renders that are recorded from the `updated` hook each have
        // their own `isPendingPartialRender` state.
        return fn () => $this->storeSet('isPendingPartialRender', true);
    }

    public function call(?string $method = null): void
    {
        if (str_starts_with((string) $method, '$')) {
            return;
        }

        $this->storeSet('callsCount', ($this->storeGet('callsCount') ?? 0) + 1);

        $this->storeSet('isPendingPartialRender', true);
    }

    public function isLackingPartialRendersToCoverAllCallsAndUpdates(): bool
    {
        $updatesCount = intval($this->storeGet('updatesCount') ?? 0);
        $callsCount = intval($this->storeGet('callsCount') ?? 0);

        if (($updatesCount + $callsCount) === 0) {
            return true;
        }

        return ($updatesCount + $callsCount) !== intval($this->storeGet('partialRendersCount') ?? 0);
    }

    public function shouldForceRender(): bool
    {
        return store($this->component)->get('forceRender', false);
    }

    protected function unmountUnavailableActionsBeforeRender(): void
    {
        if ($this->storeGet('hasUnmountedUnavailableActionsBeforeRender')) {
            return;
        }

        $this->storeSet('hasUnmountedUnavailableActionsBeforeRender', true);

        if (! method_exists($this->component, 'unmountUnavailableActions')) {
            return;
        }

        $this->component->unmountUnavailableActions();
    }

    public function shouldRenderMountedActionOnly(): bool
    {
        if (! property_exists($this->component, 'mountedActions')) {
            return false;
        }

        $originallyMountedActionIndex = $this->component->getOriginallyMountedActionIndex();

        if (blank($originallyMountedActionIndex)) {
            return false;
        }

        $mountedActionIndex = array_key_last($this->component->mountedActions);

        if (blank($mountedActionIndex)) {
            return false;
        }

        return $originallyMountedActionIndex === $mountedActionIndex;
    }

    public function shouldRenderMountedActionsOnly(bool $whenActionMounted = true): bool
    {
        if (! property_exists($this->component, 'mountedActions')) {
            return false;
        }

        $mountedActionIndex = array_key_last($this->component->mountedActions);

        if ($whenActionMounted && blank($mountedActionIndex)) {
            return false;
        }

        return $this->component->getOriginallyMountedActionIndex() !== $mountedActionIndex;
    }

    public function dehydrate(ComponentContext $context): void
    {
        // Livewire does not consult `shouldSkipRender()` when rendering is skipped, such as after a
        // redirect or a `#[Renderless]` call, but partials are still rendered below.
        $this->unmountUnavailableActionsBeforeRender();

        if ($this->shouldForceRender()) {
            return;
        }

        $partials = [];

        $renderAndQueuePartials = function (Closure $getPartialsUsing) use (&$partials): void {
            foreach ($getPartialsUsing() as $partialName => $view) {
                if (! ($view instanceof View)) {
                    $view = view('filament::anonymous-partial', ['html' => $view]);
                }

                $finish = trigger('render', $this->component, $view, []);

                $revertSharingComponentWithViews = Utils::shareWithViews('__livewire', $this->component);
                $revertSharingLegacyComponentWithViews = Utils::shareWithViews('_instance', $this->component);

                $viewContext = app(ViewContext::class);

                $html = $view->render(function (View $view) use ($viewContext): void {
                    $viewContext->extractFromEnvironment($view->getFactory());
                });

                $revertSharingComponentWithViews();
                $revertSharingLegacyComponentWithViews();

                if (! str_contains($html, "wire:partial=\"{$partialName}\"")) {
                    $html = Utils::insertAttributesIntoHtmlRoot($html, [
                        'wire:partial' => $partialName,
                    ]);
                }

                $replaceHtml = function ($newHtml) use (&$html): void {
                    $html = $newHtml;
                };

                $html = $finish($html, $replaceHtml, $viewContext);

                $partials[$partialName] = $html;
            }
        };

        $isLackingPartialRendersToCoverAllCallsAndUpdates = $this->isLackingPartialRendersToCoverAllCallsAndUpdates();

        if (! $isLackingPartialRendersToCoverAllCallsAndUpdates) {
            $renderAndQueuePartials(function (): array {
                $partials = [];

                foreach ($this->storeGet('partials') ?? [] as $renderPartials) {
                    $partials = [
                        ...$partials,
                        ...$renderPartials(),
                    ];
                }

                return $partials;
            });
        } elseif ($this->shouldRenderMountedActionOnly()) {
            $action = $this->component->getMountedAction();

            if ($action !== null) {
                $renderAndQueuePartials(fn (): array => [
                    "action-modals.{$action->getNestingIndex()}" => $action->renderModal(),
                ]);
            }

        }

        if ($this->shouldRenderMountedActionsOnly(whenActionMounted: $isLackingPartialRendersToCoverAllCallsAndUpdates)) {
            $renderAndQueuePartials(fn (): array => [
                'action-modals' => view('filament-actions::components.modals'),
            ]);
        }

        $discoveredChildren = store($this->component)->get('children', []);

        if (! empty($discoveredChildren)) {
            $previousChildren = store($this->component)->get('previousChildren', []);
            store($this->component)->set('previousChildren', array_merge($previousChildren, $discoveredChildren));
        }

        $context->addEffect('partials', $partials);
    }

    public function skipPartialRender(Component $component): void
    {
        $this->recordPartialRender($component);
    }

    public function forceRender(Component $component, bool $forceRender = true): void
    {
        store($component)->set('forceRender', $forceRender);
    }

    public function renderPartial(Component $component, Closure $renderUsing): void
    {
        store($component)->push('partials', $renderUsing);

        $this->recordPartialRender($component);
    }

    protected function recordPartialRender(Component $component): void
    {
        if (! store($component)->get('isPendingPartialRender')) {
            return;
        }

        store($component)->set('partialRendersCount', (store($component)->get('partialRendersCount') ?? 0) + 1);
        store($component)->set('isPendingPartialRender', false);
    }
}
