<?php

namespace Filament\Proposals;

use Closure;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Resources;
use Filament\Resources\Resource;
use Filament\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

class Proposals
{
    protected ?Closure $authorizeUsing = null;

    /** @var array<string, HasAttribute> */
    protected array $attributes = [];

    /** @param list<HasAttribute> $attributes */
    public function __construct(array $attributes)
    {
        foreach ($attributes as $attribute) {
            if (! is_string($attribute->value) || blank($attribute->value) || isset($this->attributes[$attribute->value])) {
                throw new LogicException('Proposals require distinct, named attribute cases.');
            }

            $this->attributes[$attribute->value] = $attribute;
        }

        if ($this->attributes === []) {
            throw new LogicException('Proposals need at least one attribute.');
        }
    }

    /** @param list<HasAttribute> $attributes */
    public static function make(array $attributes): static
    {
        return app(static::class, ['attributes' => $attributes]);
    }

    /** @param Resources\Resource | class-string<Resources\Resource> $resource */
    public static function forRecord(Resource | string $resource): RecordProposals
    {
        return app(RecordProposals::class, ['resource' => $resource]);
    }

    /** @return array<string, HasAttribute> */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    public function authorizeUsing(Closure $callback): static
    {
        $this->authorizeUsing = $callback;

        return $this;
    }

    public function getAuthorizationResponse(Context $context, Operation $operation, Model $record, ?Authenticatable $user = null): Response
    {
        $user ??= Context::currentUser();
        $authorize = $this->authorizeUsing ?? throw new LogicException('Proposals require `authorizeUsing()`.');

        if ($user === null) {
            return Response::deny();
        }

        try {
            $response = $context->evaluate($authorize, parameters: ['user' => $user, 'record' => $record, 'operation' => $operation]);
        } catch (AuthorizationException $exception) {
            return $exception->toResponse();
        }

        return $response instanceof Response ? $response : ($response === true ? Response::allow() : Response::deny());
    }

    /**
     * The fields an action collects for its proposal attributes, keyed by name.
     *
     * @return array<string, Field>
     *
     * @internal
     */
    public function fields(Schema | Closure | null $schema): array
    {
        if (! $schema instanceof Schema) {
            throw new LogicException('An action with proposals needs a fixed `schema()`.');
        }

        if ($this->authorizeUsing === null) {
            throw new LogicException('Proposals require `authorizeUsing()`.');
        }

        $fields = [];

        foreach ($schema->getComponents() as $field) {
            if (! $field instanceof Field || ! isset($this->attributes[$field->getName()]) || isset($fields[$field->getName()])) {
                throw new LogicException('An action with proposals needs one field for each proposal attribute and nothing else.');
            }

            $fields[$field->getName()] = $field;
        }

        if (count($fields) !== count($this->attributes)) {
            throw new LogicException('An action with proposals needs one field for each proposal attribute and nothing else.');
        }

        return $fields;
    }

    /** @internal */
    public function canReadAll(Context $context): bool
    {
        return array_all(array_keys($this->attributes), fn (string $name): bool => $this->canRead($context, $name));
    }

    /** @internal */
    public function canRead(Context $context, string $name): bool
    {
        return $this->attributes[$name]->getAttribute()->getViewAuthorizationResponse($context)->allowed();
    }

    /** @internal */
    public function getLabel(Context $context, string $name): string
    {
        $label = $this->attributes[$name]->getAttribute()->getLabel();
        $label = $label instanceof Expression || $label instanceof Closure ? $context->evaluate($label) : $label;

        return is_string($label) && filled($label) ? $label : Str::headline($name);
    }
}
