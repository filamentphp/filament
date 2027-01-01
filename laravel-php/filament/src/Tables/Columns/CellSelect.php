<?php

namespace Filament\Tables\Columns;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Select;
use ReflectionFunction;

/**
 * A select column's field, which can look up the chosen labels of a whole page with one call.
 *
 * @internal Never call or override this class. It is not part of the public API and may change in minor and patch releases.
 */
class CellSelect extends Select
{
    /** @var array{list<string>, string} */
    protected array $pageLabels = [[], ''];

    /**
     * Looks up the labels of `$values` with one call, remembered for the request under `$key`, when a cell asks for some of them. No values label each cell on its own.
     *
     * @param  list<string>  $values
     */
    public function pageLabels(array $values, string $key): static
    {
        $this->pageLabels = [$values, $key];

        return $this;
    }

    public function getOptionLabelsUsing(?Closure $callback): static
    {
        return parent::getOptionLabelsUsing($callback === null ? null : function (Context $context, array $values) use ($callback): mixed {
            [$page, $key] = $this->pageLabels;

            // A lookup that may read the row, such as through `$record`, `$subject` or `$ownerRecord`, runs for each cell.
            if (($page === []) || array_any($values, static fn (mixed $value): bool => ! in_array($value, $page, true)) || $this->readsRow($callback)) {
                return $this->evaluate($callback, $context, ['values' => $values]);
            }

            if (! $context->request->attributes->has($key)) {
                $context->request->attributes->set($key, $this->evaluate($callback, $context, ['values' => $page]));
            }

            return $context->request->attributes->get($key);
        });
    }

    /**
     * Whether the label callback, or a relationship callback it runs, accepts anything but the arguments it is given for the whole page.
     */
    protected function readsRow(Closure $callback): bool
    {
        foreach ([
            // A relationship's own lookup reads the row only through the callbacks below.
            [($callback === $this->relationshipOptionLabels) ? null : $callback, ['values']],
            [$this->modifyRelationshipQueryUsing, ['query', 'search']],
            [$this->authorizeOptionUsing, ['record']],
            [$this->getOptionLabelFromRecordUsing, ['record']],
            [$this->relationshipTitleAttribute, []],
        ] as [$source, $given]) {
            if (($source instanceof Closure) && (array_diff(array_column(new ReflectionFunction($source)->getParameters(), 'name'), [...$given, 'component']) !== [])) {
                return true;
            }
        }

        return false;
    }
}
