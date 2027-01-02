<?php

namespace Filament\Agents;

use Closure;
use Filament\Collaboration\Audience;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Pages\RecordPage;
use Filament\Schemas\ComponentOrigin;
use Filament\Schemas\Tree;
use Filament\Subject\SubjectScope;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Tool;

/** @internal */
class AgentSource
{
    /** @var array<string, array{key: string, kind: string, field: string, label: string, component?: string, editable?: true, changes?: true}> */
    public array $choices = [];

    /** @var list<string> */
    public array $defaults = [];

    /** @var array<string, mixed> */
    public array $values = [];

    /** @var array<string, Tool> */
    public array $tools = [];

    /** @var array<string, View> */
    public array $views;

    /** @var array<string, array<string, array<string, string>>|Closure(): array<string, array<string, string>>> */
    private array $targets = [];

    public string $title;

    /** @var array<string, Authenticatable> */
    public array $participants;

    /** @var array<string, Authenticatable> */
    public array $taskParticipants = [];

    /** @var list<string>|null */
    public ?array $taskActions = null;

    /** @param array{page: string, route: string, record: ?string, query: array<array-key, mixed>} $location */
    private function __construct(
        public Agent $agent,
        public string $key,
        public array $location,
        public Audience $audience,
        public Page $page,
        public ?Model $record,
        bool $task,
    ) {
        $context = $audience->context;
        $this->participants = $agent->getParticipants($audience, $page, $record);
        $this->title = $page->getTitle() . ($record ? ' #' . $this->location['record'] : '');
        $this->views = $agent->getViews($context);

        if ($agent->hasTasks($context)) {
            $this->taskParticipants = $agent->getParticipants($audience, $page, $record, task: true);
            $this->taskActions = $record && ($names = $agent->getTaskActions($context))
                ? TaskAction::available($context, $page, $record, $names)
                : [];
        }

        foreach ($agent->getTools($context) as $name => $tool) {
            $choice = $this->add('tool', (string) $name, value: null);
            $this->tools[$choice] = $tool;

            if ($tool instanceof ResourceTool) {
                $this->choices[$choice] = [...$this->choices[$choice], 'label' => $tool->getLabel(), ...($tool->makesChanges() ? ['changes' => true] : [])];
            }
        }

        $settings = $page->getAgentContext();
        $defaultPage = $settings->getDefaultPage($context);

        foreach ($defaultPage + $settings->getPage($context) as $field => $value) {
            $this->add('page', $field, $value, default: array_key_exists($field, $defaultPage));
        }

        $key = $record?->getKey();

        if ($page instanceof ResourcePage && (is_string($key) || is_int($key))) {
            $defaultRecord = $settings->getDefaultRecord($context);
            $attributes = array_values(array_unique([...$defaultRecord, ...$settings->getRecord($context)]));
            $read = $attributes !== [] ? $page->getResource()->find($key, $attributes) : null;

            foreach ($read->attributes ?? [] as $field => $value) {
                $this->add('record', $field, $value, default: in_array($field, $defaultRecord, true));
            }
        }

        if ($page instanceof ResourcePage && ($keys = $settings->getSelection($context))) {
            $attributes = $settings->getSelectionAttributes($context);
            $resource = $page->getResource();

            foreach ($resource->selectRecords($keys)->targets($resource) as $id => $identifier) {
                $selected = $resource->find($id, $attributes);

                if ($selected && $selected->attributes) {
                    $this->add('selection', '#' . $selected->key . ': ' . implode(', ', array_keys($selected->attributes)), $selected->attributes);
                }
            }
        }

        // Tasks never read live table or draft state. Building that tree could resolve the task inbox again.
        if ($task) {
            return;
        }

        if (($key = $settings->getTable()) !== null) {
            $tree = new Tree($page->getPageSchema(), $context, $context->state);
            $table = $tree->find($key);

            if ($table?->component instanceof Table && ! $table->isHidden($context, $context->state) && ! $table->isDisabled($context, $context->state)) {
                $component = $table->component;
                $choice = $this->add('table', $key, value: null, component: $key, default: $settings->isTableDefault());
                $this->targets[$choice] = fn (): array => $this->tableTargets($key, $component->getControls($table->context($context, $context->state)));
            }
        }

        $defaultDrafts = $settings->getDefaultDrafts($context);
        $drafts = $settings->getDrafts($context);
        $editableDrafts = $settings->getEditableDrafts($context);

        foreach (array_keys($drafts + $defaultDrafts + $editableDrafts) as $key) {
            $fields = [...($drafts[$key] ?? []), ...($defaultDrafts[$key] ?? []), ...($editableDrafts[$key] ?? [])];
            $tree ??= new Tree($page->getPageSchema(), $context, $context->state);
            $form = $tree->find($key);

            if (! $form?->component instanceof Form || $form->isHidden($context, $context->state) || $form->isDisabled($context, $context->state)) {
                continue;
            }

            [$here, $state, $schema] = $form->component->resolveInitialState($context, $key);
            $subject = $here->getSubject();
            $recordIdentity = $subject instanceof Model ? Audience::recordIdentity($subject) : null;
            $subjectKey = $form->component->getSubjectKey($here);

            if (blank($subjectKey) && ($subjectKey !== null || ($subject !== null && ! $recordIdentity))) {
                continue;
            }

            $identity = [$here->getSubjectType(), $recordIdentity, $subjectKey];

            foreach ($schema->fields() as $entry) {
                if (! in_array($entry->path, $fields, true) || $entry->isHidden($here, $state) || $entry->isDisabled($here, $state) || $entry->isCollectionField()) {
                    continue;
                }

                /** @var Field $field */
                $field = $entry->component;
                $fieldContext = $entry->context($here, $state);

                if ($field->getUpload() || ! $field->canPreserveValue($fieldContext) || (($field instanceof TextInput || $field instanceof Textarea) && $field->isReadOnly($fieldContext))) {
                    continue;
                }

                $text = $field instanceof Textarea || ($field instanceof TextInput && ! in_array($field->getInputType($fieldContext), ['integer', 'numeric'], true));
                $choice = $this->add(
                    'draft',
                    $entry->path,
                    value: null,
                    component: $key,
                    identity: $identity,
                    default: in_array($entry->path, $defaultDrafts[$key] ?? [], true),
                    editable: $text && in_array($entry->path, $editableDrafts[$key] ?? [], true),
                );
                $this->choices[$choice]['label'] = $field->getLabel($fieldContext);

                if ($text) {
                    $this->targets[$choice] = ['draft:' . $key . ':' . $entry->path => [
                        'kind' => 'draft', 'choice' => $choice, 'component' => $key, 'field' => $entry->path, 'label' => $this->choices[$choice]['label'],
                    ]];
                }
            }
        }
    }

    /** @return array<string, array<string, string>> */
    public function targets(string $choice): array
    {
        return value($this->targets[$choice] ?? []);
    }

    /**
     * @param  array<string, mixed>  $table
     * @return array<string, array<string, string>>
     */
    private function tableTargets(string $component, array $table): array
    {
        $targets = [];

        $columns = array_filter((array) $table['columns'], static fn (mixed $column): bool => is_array($column) && ($column['sortable'] ?? false));

        foreach ([...$columns, ...(array) ($table['sorts'] ?? [])] as $sort) {
            if (is_array($sort) && is_string($sort['name'] ?? null) && is_string($sort['label'] ?? null)) {
                $targets['sort:' . $component . ':' . $sort['name']] = [
                    'kind' => 'sort', 'component' => $component, 'field' => $sort['name'], 'label' => $sort['label'],
                ];
            }
        }

        foreach (['' => $table['filters']] + (array) ($table['filterForms'] ?? []) as $filter => $fields) {
            if (! is_array($fields) || ! is_string($filter)) {
                continue;
            }

            foreach ($fields as $field) {
                if (! is_array($field) || ! is_object($props = $field['props'] ?? null) || ! is_string($props->name ?? null) || ! is_string($props->label ?? null)) {
                    continue;
                }

                if (($field['hidden'] ?? false) || ($props->disabled ?? false) || ($props->readOnly ?? false)) {
                    continue;
                }

                $supported = match ($field['type'] ?? null) {
                    'text-input' => ! in_array($props->type ?? null, ['password', 'numeric', 'integer'], true),
                    'select' => ! ($props->multiple ?? false) && ! ($props->searchesServer ?? false) && ! ($props->searchesPages ?? false),
                    default => false,
                };

                if (! $supported) {
                    continue;
                }

                $targets['filter:' . $component . ':' . ($filter === '' ? '' : $filter . ':') . $props->name] = [
                    'kind' => 'filter', 'component' => $component, 'field' => $props->name, 'label' => $props->label,
                    ...($filter === '' ? [] : ['filter' => $filter]),
                ];
            }
        }

        return $targets;
    }

    /** @param list<mixed> $identity */
    private function add(string $kind, string $field, mixed $value, ?string $component = null, array $identity = [], bool $default = false, bool $editable = false): string
    {
        $key = hash('sha256', json_encode([$this->key, $kind, $component, $field, $identity], JSON_THROW_ON_ERROR));
        $this->choices[$key] = [
            'key' => $key, 'kind' => $kind, 'field' => $field, 'label' => Str::headline($field),
            ...($component === null ? [] : ['component' => $component]),
            ...($editable ? ['editable' => true] : []),
        ];
        $this->values[$key] = $value;

        if ($default) {
            $this->defaults[] = $key;
        }

        return $key;
    }

    public static function resolve(Context $context, Page $page, bool $task = false): ?self
    {
        $registration = self::registration($context, $page);

        return $registration ? new self(...$registration, task: $task) : null;
    }

    /** @return array{agent: Agent, key: string, location: array{page: string, route: string, record: ?string, query: array<array-key, mixed>}, audience: Audience, page: Page, record: ?Model}|null */
    public static function registration(Context $context, Page $page): ?array
    {
        $panel = Panel::fromRequest($context->request);
        $registration = Agent::forPage($panel, $page);

        if (! $registration || $page->isSimple()) {
            return null;
        }

        $record = null;

        if ($page instanceof ResourcePage && str_contains($page->getSlug(), '{record}')) {
            $resource = $page->getResource();
            $record = $page instanceof RecordPage
                ? $page->getRecord()
                : $resource->resolveActionRecord($context->request->route()?->originalParameter('record') ?? abort(404));
            $resource->authorizeView($record);
            $context = $context->withSubjectScope(new SubjectScope($record::class, $record));
        }

        $agent = $registration['agent'];
        $audience = $agent->getAudience($context);

        if (! $audience?->current()) {
            return null;
        }

        $query = $context->request->query->all();
        unset($query['_filament']);
        $location = ComponentOrigin::capturePage($context) + ['query' => $query];
        $key = hash('sha256', json_encode([
            $location, $registration['level'], $agent->getAgent(), $page instanceof ResourcePage ? $page->getResource()->getModel() : null,
            $record ? Audience::recordIdentity($record) : null,
        ], JSON_THROW_ON_ERROR));

        return ['agent' => $agent, 'key' => $key, 'location' => $location, 'audience' => $audience, 'page' => $page, 'record' => $record];
    }
}
