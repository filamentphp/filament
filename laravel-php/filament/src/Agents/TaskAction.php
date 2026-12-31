<?php

namespace Filament\Agents;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionApi;
use Filament\Actions\StaleRecord;
use Filament\Collaboration\Audience;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\FormState;
use Filament\Localization;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Subject\SubjectScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * @internal
 *
 * @phpstan-type StoredConfirmation array{action: string, target: string, input: array<string, mixed>, ...}
 * @phpstan-type Confirmation array{action: string, target: string, input: array<string, mixed>, source: array<string, mixed>, version: string, readIdentifier: ?string, proposal: bool}
 */
class TaskAction
{
    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function available(Context $context, Page $page, Model $record, array $names): array
    {
        return array_values(array_filter(array_unique($names), static fn (string $name): bool => self::resolve($context, $page, $record, $name) !== null));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{Action, resource, class-string, ?Schema, ActionApi} | null
     */
    private static function resolve(Context $context, Page $page, Model $record, string $name, array $input = []): ?array
    {
        if (! $page instanceof ResourcePage || ! str_contains($page->getSlug(), '{record}') || ! Context::currentUser()
            || $context->getSubject() !== $record || Audience::recordIdentity($record) === null) {
            return null;
        }

        $resource = $page->getResource();
        $model = $resource->getModel();

        if (! $record instanceof $model || ! in_array($name, $resource->getRegisteredActionNames(), true)
            || ($context->request->route('filamentPanel') !== null && ! Panel::fromRequest($context->request)->hasRegisteredResource($resource))
            || ! $resource->canViewAny() || ! $resource->canView($record)) {
            return null;
        }

        $action = $resource->getAction($name);
        $definition = $action->getTaskDefinition();

        if ($definition === null || $action->isHidden($context) || $action->isDisabled($context)) {
            return null;
        }

        [$handler, $schema] = $definition;
        // Reuse flat field validation and submission transforms, not the HTTP interface's aliases or callbacks.
        $mapping = ActionApi::make();

        try {
            $mapping->prepare($schema, true);
        } catch (LogicException) {
            return null;
        }

        $fields = $context->at(new FormState($input));

        foreach ($schema?->getComponents() ?? [] as $field) {
            if (! $field instanceof Field || $field->hasSubjectBinding() || ! $field->canPreserveValue($fields) || ! $field->isSubmitted($fields)
                || $field->isHidden($fields) || $field->isDisabled($fields) || (method_exists($field, 'isReadOnly') && $field->isReadOnly($fields))) {
                return null;
            }
        }

        return [$action, $resource, $handler, $schema, $mapping];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return Confirmation
     */
    public static function prepare(Context $context, Page $page, Model $record, string $name, array $input): array
    {
        $input = self::namedInput($input);
        [$action, $resource, $handler, $schema, $mapping] = self::resolve($context, $page, $record, $name, $input) ?? abort(403);
        $key = self::key($record);
        $mapped = self::namedInput($mapping->validateInput($context, $action, $record, $schema, $input));
        $approval = $action->getApproval();
        $review = $approval !== null && (! $approval->canRunDirectly($record, $key) || $approval->isRequiredFor($record, $key, $mapped));

        if ($review) {
            $approval->authorizeRequest($record, $key, $mapped);
        }

        $change = [
            'action' => $name,
            'target' => $resource->getRecordTitle($record) . ' #' . $key,
            'input' => $mapped,
            'source' => $input,
            'readIdentifier' => $resource->getReadIdentifier($record),
            // A reviewer applies a proposal, so the task never runs it.
            'proposal' => $review && $approval->isAppliedByReviewer(),
        ];

        // Not every resource configures a read identifier, and a generation alone doesn't change on edits.
        $change['version'] = hash_hmac('sha256', serialize([
            Audience::identity(Context::currentUser() ?? abort(403)), $context->request->route('filamentPanel'), $context->getTenantIdentity(),
            $page->getSlug(), $resource->getSlug(), Audience::recordIdentity($record), $record->getRawOriginal(), $handler, $change,
        ]), Crypt::getKey());

        return $change;
    }

    /** @return array<string, mixed> */
    private static function namedInput(mixed $input): array
    {
        // Confirmation and approval must survive JSON storage without converting objects or losing precision.
        $fields = is_array($input) ? array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY) : [];

        if ($fields !== $input || json_decode(json_encode($fields, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true) !== $fields) {
            throw ValidationException::withMessages(['' => Localization::get('filament-actions::action.validation.unexpected_input')]);
        }

        return $fields;
    }

    /**
     * @param  StoredConfirmation  $confirmation
     * @param  class-string  $agent
     * @param  Closure(): void  $check
     */
    public static function confirm(Context $context, Page $page, Model $record, array $confirmation, string $agent, Closure $check): ?string
    {
        $resource = self::resource($page);
        $key = self::key($record);
        $query = $resource->scopedQuery();

        return $query->getConnection()->transaction(static function () use ($context, $page, $resource, $record, $key, $query, $confirmation, $agent, $check): ?string {
            $fresh = $resource->resolveActionRecord($key, $query, lock: true);
            $confirmation = self::verify($context, $page, $record, $fresh, $confirmation);
            $action = $resource->getAction($confirmation['action']);
            $approval = $action->getApproval();

            if ($approval === null || ($approval->canRunDirectly($fresh, $key) && ! $approval->isRequiredFor($fresh, $key, $confirmation['input']))) {
                return null;
            }

            $check();
            request()->attributes->set('filament.agent', $agent);

            try {
                // A reviewer compares a proposal with the record's current values instead of a read identifier.
                return $action->requestApproval($key, $confirmation['input'], readIdentifier: $confirmation['proposal'] ? null : $confirmation['readIdentifier'])->id;
            } catch (ValidationException $exception) {
                // As when verifying, input the record no longer accepts, such as a proposal it already matches, is stale.
                throw new StaleTaskAction(previous: $exception);
            } finally {
                request()->attributes->remove('filament.agent');
            }
        });
    }

    /** The decision, or for an applied proposal how applying it ended. */
    public static function review(Page $page, string $name, string $approvalId): string
    {
        $resource = self::resource($page);
        throw_unless(in_array($name, $resource->getRegisteredActionNames(), true), StaleTaskAction::class);
        $approval = $resource->getAction($name)->getApproval() ?? abort(404);
        $round = $approval->round($approvalId);
        $rounds = $approval->rounds();
        abort_unless($rounds->isOrigin($round) && $rounds->isRequester($round), 403);
        throw_if($round->superseded_at !== null, StaleTaskAction::class);

        if ($round->decision === 'approved' && $approval->isAppliedByReviewer()) {
            return $round->outcome ?? 'unknown';
        }

        return $round->decision ?? 'pending';
    }

    /**
     * @param  StoredConfirmation  $confirmation
     * @param  Closure(): string  $reserve
     * @param  Closure(): void  $check
     */
    public static function run(Context $context, Page $page, Model $record, array $confirmation, ?string $approvalId, Closure $reserve, Closure $check): string
    {
        $check();
        $confirmation = self::verify($context, $page, $record, $record, $confirmation);
        $action = self::resource($page)->getAction($confirmation['action']);
        $action->checkRecordUsing(static function (Model $fresh) use ($context, $page, $record, $confirmation, $check): void {
            $check();
            self::verify($context, $page, $record, $fresh, $confirmation);
        });

        return $action->attempt(
            self::key($record),
            $confirmation['input'],
            $reserve(),
            $confirmation['readIdentifier'],
            $approvalId === null ? null : $action->findApproval($approvalId),
        )->outcome;
    }

    public static function label(Context $context, Page $page, string $name): string
    {
        $resource = self::resource($page);

        return in_array($name, $resource->getRegisteredActionNames(), true) ? ($resource->getAction($name)->getServerLabel($context) ?? $name) : $name;
    }

    /**
     * @param  StoredConfirmation  $confirmation
     * @return list<array{label: string, value: string}>
     */
    public static function input(Context $context, Page $page, array $confirmation): array
    {
        $resource = self::resource($page);
        $schema = in_array($confirmation['action'], $resource->getRegisteredActionNames(), true) ? ($resource->getAction($confirmation['action'])->getTaskDefinition()[1] ?? null) : null;
        $source = $confirmation['source'] ?? null;
        $fields = $context->at(new FormState(is_array($source) ? $source : []));
        $labels = [];

        foreach ($schema?->getComponents() ?? [] as $field) {
            if ($field instanceof Field) {
                $labels[$field->getName()] = $field->getLabel($fields);
            }
        }

        $input = [];

        foreach ($confirmation['input'] as $name => $value) {
            $input[] = [
                'label' => $labels[$name] ?? $name,
                // Keep the exact JSON for numbers and structures so large integers aren't rounded in the browser.
                'value' => is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
            ];
        }

        return $input;
    }

    public static function outcome(Page $page, string $name, string $requestId): string
    {
        $resource = self::resource($page);
        abort_unless(in_array($name, $resource->getRegisteredActionNames(), true), 404);

        return $resource->getAction($name)->result($requestId)->outcome;
    }

    /**
     * @param  StoredConfirmation  $confirmation
     * @return Confirmation
     */
    private static function verify(Context $context, Page $page, Model $record, Model $fresh, array $confirmation): array
    {
        abort_unless($context->getSubject() === $record && $fresh->is($record), 404);

        if ($context->request->attributes->has('filament.tenant')) {
            Panel::fromRequest($context->request)->getTenantOwnershipForModel($fresh::class, $context->request)?->check($fresh, lock: true);
        }

        $context = $context->withSubjectScope(new SubjectScope($fresh::class, $fresh));
        $source = $confirmation['source'] ?? null;

        if (! is_array($source)) {
            throw new StaleTaskAction;
        }

        try {
            $current = self::prepare($context, $page, $fresh, $confirmation['action'], $source);
        } catch (ValidationException | StaleRecord $exception) {
            throw new StaleTaskAction(previous: $exception);
        }

        foreach ($current as $key => $value) {
            if (! array_key_exists($key, $confirmation) || $confirmation[$key] !== $value) {
                throw new StaleTaskAction;
            }
        }

        return $current;
    }

    private static function resource(Page $page): Resource
    {
        return $page instanceof ResourcePage && str_contains($page->getSlug(), '{record}') ? $page->getResource() : abort(404);
    }

    private static function key(Model $record): int | string
    {
        $key = $record->getKey();

        return is_int($key) || is_string($key) ? $key : abort(404);
    }
}
