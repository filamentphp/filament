<?php

namespace Filament\Schemas\Components;

use Filament\Actions\Action;
use Filament\Context;

class InboxItem extends Component
{
    protected string $title;

    /** @var array{type: 'person' | 'group', id: string, label: string, mine: bool} | null */
    protected ?array $assignee = null;

    public static function make(string $key): static
    {
        return app(static::class)->key($key)->title($key);
    }

    public function title(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function assignedTo(string $id, string $label, bool $mine): static
    {
        $this->assignee = ['type' => 'person', 'id' => $id, 'label' => $label, 'mine' => $mine];

        return $this;
    }

    public function assignedToGroup(string $id, string $label, bool $mine): static
    {
        $this->assignee = ['type' => 'group', 'id' => $id, 'label' => $label, 'mine' => $mine];

        return $this;
    }

    /** @param list<Action> $actions */
    public function actions(array $actions): static
    {
        return $this->schema($actions);
    }

    public function getType(): string
    {
        return 'inbox-item';
    }

    public function getProps(Context $context): array
    {
        return ['title' => $this->title, 'assignee' => $this->assignee];
    }
}
