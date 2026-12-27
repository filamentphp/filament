<?php

namespace App\Filament;

use App\Actions\CorrectProduct;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\Approval;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;

class ProductResource extends Resource
{
    public function getAttributes(): array
    {
        return [Attribute::fromAttribute(ProductAttribute::Price), Attribute::fromAttribute(ProductAttribute::Stock)];
    }

    public function getActions(): array
    {
        return [
            Action::make('correct')
                ->label('Correct product details')
                ->schema([
                    TextInput::fromAttribute(ProductAttribute::Price)
                        ->label('Price (£)')
                        ->required()
                        ->numeric()
                        ->minValue(0.01),
                    TextInput::fromAttribute(ProductAttribute::Stock)
                        ->required()
                        ->integer()
                        ->minValue(0),
                ])
                ->requiresApproval(
                    Approval::make()
                        ->appliedByReviewer()
                        ->authorizeRequestUsing(static fn (User $user): bool => ! $user->manages_prices)
                        ->authorizeDecisionUsing(static fn (User $user): bool => $user->manages_prices)
                        ->authorizeViewUsing(static fn (): bool => true)
                        ->authorizeDirectRunUsing(static fn (User $user): bool => $user->manages_prices),
                )
                ->action(CorrectProduct::class),
        ];
    }
}
