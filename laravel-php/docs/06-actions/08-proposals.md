---
title: Proposals
---

## Storing suggested changes

Call `proposals()` on a [shared action](overview#sharing-an-action-across-interfaces) to let people suggest new values for someone else to review and apply. Suggesting stores the changes without running the action or changing the record.

Pass the [attribute](../resources/attributes) cases people may suggest. The action's `schema()` must hold one field for each of them and nothing else.

```php
namespace App\Filament\Resources\Products;

use App\Actions\CorrectProduct;
use App\Models\Product;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Proposals\Operation;
use Filament\Proposals\Proposals;
use Filament\Resources\Resource;

class ProductResource extends Resource
{
    public function getActions(): array
    {
        return [
            Action::make('correct')
                ->schema([
                    TextInput::make('price')
                        ->required()
                        ->prefix('£'),
                    TextInput::make('stock')
                        ->required(),
                ])
                ->proposals(Proposals::make([ProductAttribute::Price, ProductAttribute::Stock])
                    ->authorizeUsing(static fn (User $user, Operation $operation, Product $record): bool => match ($operation) {
                        Operation::Suggest, Operation::View => $user->can('view', $record),
                        Operation::Dismiss, Operation::Apply => $user->can('update', $record),
                    }))
                ->action(CorrectProduct::class),
        ];
    }
}
```

Publish the migration and run it on each database that holds records with proposals:

```bash
php artisan vendor:publish --tag=filament-proposals-migrations
php artisan migrate
```

Proposals follow the record across pages in the same panel, tenant and resource. Keep the model's morph alias, connection name, database name and table stable.

## Authorizing proposals

`authorizeUsing()` is required. Filament calls it with the `$user`, the `$record` and the `Operation`: `Suggest`, `View`, `Dismiss` or `Apply`. You may return a boolean or an `Illuminate\Auth\Access\Response`.

Filament also checks the resource's `viewAny()` and `view()` access for every operation. Suggesting doesn't require permission to run the action. Applying runs the action's handler, so it still [authorizes the write](overview#writing-the-handler).

Suggesting and applying also require permission to view every attribute passed to `Proposals::make()`. Other viewers see only the suggested values of attributes they may view.

You can't combine proposals with `requiresReadIdentifier()`.

## Suggesting changes

Use `suggest()` on the action to place a **Suggest changes** button in a schema whose [subject](../forms/subjects) is the record. It opens a form with the proposal attributes' fields and saved values, and stores only the values the user changed. If someone saves the record while the form is open, Filament asks the user to choose a value before it stores the suggestion, so a suggestion never reverts their save. The copy's key is the action's name followed by `Suggestion`, such as `correctSuggestion`, so the action and its copy can share a schema.

```php
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;

function productDetails(Resource $products): Section
{
    return Section::make('Product')
        ->schema([
            $products->getAction('correct')->suggest(),
        ]);
}
```

After the suggestion is stored, Filament reloads the page. Use `successRedirectUrl()` on the copy to go elsewhere.

## Reviewing proposals

Add `Proposals::forRecord()` to a [timeline](../schemas/timeline) whose subject is the record. Each entry shows who suggested the change, the saved value and the suggested value. When the saved value changed after the suggestion, the entry marks it.

```php
use App\Filament\Resources\Products\ProductResource;
use Filament\Proposals\Proposals;
use Filament\Schemas\Components\Timeline;

Timeline::make()
    ->sources([
        Proposals::forRecord(ProductResource::class),
    ]);
```

**Review and apply** opens the action's form with the suggested values. Other fields show their latest saved values. If someone saved a different value for a suggested field since the suggestion was made, Filament asks the reviewer to choose a value, as in [resolving concurrent edits](../forms/persistence#resolving-concurrent-edits).

Applying runs the action as the reviewer, with the reviewed values, and then reloads the page. **Dismiss** asks for confirmation, then closes the suggestion without changing the record. Each suggestion can be applied or dismissed once.

[Record history](../schemas/record-history) shows an applied suggestion as a change with the source `proposal`, requested by the person who suggested it and performed by the reviewer.
