<?php

namespace App\Filament;

use App\Actions\CorrectProduct;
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
                    TextInput::fromAttribute(ProductAttribute::Price)
                        ->required()
                        ->numeric()
                        ->minValue(0.01)
                        ->prefix('£'),
                    TextInput::fromAttribute(ProductAttribute::Stock)
                        ->required()
                        ->integer()
                        ->minValue(0),
                ])
                ->proposals(Proposals::make([ProductAttribute::Price, ProductAttribute::Stock])
                    ->authorizeUsing(static fn (User $user, Operation $operation): bool => match ($operation) {
                        Operation::Suggest, Operation::View => true,
                        Operation::Dismiss, Operation::Apply => $user->manages_prices,
                    }))
                ->action(CorrectProduct::class),
        ];
    }
}
