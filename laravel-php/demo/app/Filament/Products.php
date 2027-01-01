<?php

namespace App\Filament;

use App\Models\Product;
use Filament\Actions\Approvals;
use Filament\Context;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Stat;
use Filament\Schemas\Components\Timeline;

class Products extends Page
{
    public function __construct(
        private readonly Resource $products,
    ) {
        parent::__construct('products');
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['md' => 3])->schema([
                Stat::make('Total products', static fn (Context $context): int => $context->getPageTableQuery()->count()),
                Stat::make('Units in stock', static function (Context $context): int {
                    /** @var int | float | numeric-string $stock */
                    $stock = $context->getPageTableQuery()->sum('stock');

                    return (int) $stock;
                }),
                Stat::make('Average price', static function (Context $context): ?float {
                    /** @var int | float | numeric-string | null $price */
                    $price = $context->getPageTableQuery()->avg('price');

                    return ($price === null) ? null : (float) $price;
                })
                    ->money('GBP'),
            ]),
            $this->products->getTable(),
            Section::make(static fn (Product $subject): string => $subject->name)
                ->key('product')
                ->subject(static fn (Context $context): Product => $context->request->has('product')
                    ? $context->newQuery(Product::class)->findOrFail($context->request->integer('product'))
                    : $context->newQuery(Product::class)->where('name', 'Oak desk lamp')->firstOrFail())
                ->description('Staff can request corrections. Price managers can review requests or make corrections directly.')
                ->schema([
                    TextEntry::make('price')->prefix('£'),
                    TextEntry::make('stock')->label('In stock'),
                    $this->products->getAction('correct'),
                    Timeline::make()->sources([Approvals::forRecord($this->products)]),
                ]),
        ]);
    }
}
