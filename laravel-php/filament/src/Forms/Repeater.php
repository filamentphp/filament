<?php

namespace Filament\Laravel\Forms;

use Closure;
use Filament\Laravel\Context;
use Filament\Laravel\Expression;
use Filament\Laravel\Method;
use Filament\Laravel\Persistence;
use Illuminate\Validation\ValidationException;
use LogicException;

class Repeater extends Field
{
    protected bool $hasRecordIdentity = false;

    public function relationship(?string $name = null, ?Persistence $persistence = null): static
    {
        return parent::relationship($name ?? $this->getName(), $persistence);
    }

    public function recordIdentity(bool $condition = true): static
    {
        $this->hasRecordIdentity = $condition;

        return $this;
    }

    public function getItemIdentity(): ?string
    {
        return $this->hasRecordIdentity ? '_record' : parent::getItemIdentity();
    }

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $addLabel = null;

    public function getType(): string
    {
        return 'repeater';
    }

    public function validate(): void
    {
        if ($this->default !== null) {
            throw new LogicException('Repeater defaults are not supported. Use fillUsing() to supply items.');
        }
    }

    public function schema(array | Closure $components): static
    {
        if ($components instanceof Closure) {
            throw new LogicException('A repeater schema must be fixed. Put dynamic components in a section.');
        }

        return parent::schema($components);
    }

    public function getItemSchema(): ?array
    {
        return $this->getSchema();
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function addLabel(string | Expression | Closure | null $label): static
    {
        $this->addLabel = $label;

        return $this;
    }

    public function getDefault(Context $context): mixed
    {
        return $this->fillValue($context, []);
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return Items::keyed($value);
    }

    public function getProps(Context $context): array
    {
        $fallback = 'Add to ' . $this->getValidationAttribute($context);
        $label = $this->addLabel instanceof Expression ? $this->addLabel->orIfBlank($fallback) : $this->addLabel;
        $label = $context->prop('addLabel', $label, $this);

        return [...parent::getProps($context), 'addLabel' => is_string($label) && preg_match('/[^\p{Z}\x{0009}-\x{000D}\x{0085}]/u', $label) ? $label : $fallback, ...($this->getItemIdentity() !== null ? ['duplicable' => false] : [])];
    }

    public function getMethods(): array
    {
        $methods = [];
        foreach (['add', 'delete', 'duplicate', 'reorder'] as $operation) {
            $methods[$operation] = Method::write(function (Context $context, array $arguments) use ($operation): void {
                abort_if($operation === 'duplicate' && $this->getItemIdentity() !== null, 403);
                if (in_array($operation, ['delete', 'duplicate'], true) && ! is_string($arguments['item'] ?? null)) {
                    throw ValidationException::withMessages(['arguments' => 'The arguments are invalid.']);
                }
                if ($operation === 'reorder' && (! is_array($arguments['items'] ?? null) || ! array_is_list($arguments['items']) || count(array_filter($arguments['items'], is_string(...))) !== count($arguments['items']))) {
                    throw ValidationException::withMessages(['arguments' => 'The arguments are invalid.']);
                }

                $items = Items::keyed($context->get($this->getName()));
                if ($operation === 'add' && count($items) < $this->getMaxItems($context)) {
                    $items[Items::newKey($items)] = [];
                } elseif ($operation === 'delete') {
                    unset($items[$arguments['item']]);
                } elseif ($operation === 'duplicate' && array_key_exists($arguments['item'], $items) && count($items) < $this->getMaxItems($context)) {
                    $duplicated = [];
                    $newKey = Items::newKey($items);
                    foreach ($items as $key => $item) {
                        $duplicated[$key] = $item;
                        if ((string) $key === $arguments['item']) {
                            $duplicated[$newKey] = $item;
                        }
                    }
                    $items = $duplicated;
                } elseif ($operation === 'reorder') {
                    $reordered = [];
                    foreach ($arguments['items'] as $key) {
                        if (is_string($key) && array_key_exists($key, $items)) {
                            $reordered[$key] = $items[$key];
                        }
                    }
                    $items = $reordered + $items;
                }
                $context->set($this->getName(), $items);
            });
        }

        return [...parent::getMethods(), ...$methods];
    }
}
