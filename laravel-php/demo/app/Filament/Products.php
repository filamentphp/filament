<?php

namespace App\Filament;

use App\Models\Product;
use Filament\Actions\Approvals;
use Filament\Context;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Section;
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
