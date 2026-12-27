<?php

namespace Filament\Tests\PHPStan;

use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilderContract;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\QueriesRelationships;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule as ValidationRule;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/** @implements Rule<CallLike> */
class DirectQueryRule implements Rule
{
    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ((! $node instanceof StaticCall && ! $node instanceof MethodCall) || ! $node->name instanceof Identifier) {
            return [];
        }

        $method = $node->name->toLowerString();
        $receiver = match (true) {
            $node instanceof MethodCall => $scope->getType($node->var),
            $node->class instanceof Name => $scope->resolveTypeByName($node->class),
            default => $scope->getType($node->class)->getObjectTypeOrClassStringObjectType(),
        };
        $is = static fn (string $class): bool => new ObjectType($class)->isSuperTypeOf($receiver)->yes();

        $direct = match (true) {
            str_starts_with($method, 'load') => $is(Model::class) || $is(Collection::class),
            $is(Collection::class) => in_array($method, ['fresh', 'toquery'], true),
            $is(Model::class) => str_starts_with($method, 'newquery') || in_array($method, [
                'query', 'newmodelquery', 'neweloquentbuilder', 'on', 'onwriteconnection', 'all', 'with',
                'fresh', 'refresh', 'refreshforupdate',
                'resolveroutebinding', 'resolvesoftdeletableroutebinding', 'resolvechildroutebinding', 'resolvesoftdeletablechildroutebinding',
                'destroy', 'forcedestroy', 'withtrashed', 'onlytrashed', 'withouttrashed',
            ], true) || (! method_exists(Model::class, $method) && (
                // Eloquent forwards unknown model methods to a fresh builder.
                method_exists(Builder::class, $method) || method_exists(QueryBuilder::class, $method) || str_starts_with($method, 'where')
            )),
            in_array($method, [
                'table', 'query', 'select', 'selectone', 'selectfromwriteconnection', 'selectresultsets', 'scalar', 'cursor',
                'insert', 'update', 'delete', 'statement', 'affectingstatement', 'unprepared',
            ], true) => $is(DB::class) || $is(ConnectionInterface::class) || $is(DatabaseManager::class),
            in_array($method, ['exists', 'unique'], true) => $is(ValidationRule::class),
            in_array($method, ['from', 'fromraw'], true) => $is(QueryBuilderContract::class),
            method_exists(QueriesRelationships::class, $method) || in_array($method, [
                'withoutglobalscope', 'withoutglobalscopes', 'withoutglobalscopesexcept', 'fromquery', 'with', 'withonly',
            ], true) => $is(BuilderContract::class),
            default => false,
        };

        if (! $direct) {
            return [];
        }

        return [RuleErrorBuilder::message('Use Context::newQuery() or an existing scoped query and preserve its tenant scope.')
            ->identifier('filament.directQuery')
            ->line($node->name->getStartLine())
            ->build()];
    }
}
