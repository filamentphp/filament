<?php

namespace App\Filament;

use App\Actions\CorrectProduct;
use App\Models\Product;
use App\Models\User;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Actions\Approval;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ImportAction;
use Filament\Actions\ViewAction;
use Filament\FontWeight;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\SpatieMediaLibraryImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\QueryBuilder\Constraints\BooleanConstraint;
use Filament\QueryBuilder\Constraints\DateConstraint;
use Filament\QueryBuilder\Constraints\NumberConstraint;
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\TernaryFilter;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\Summarizers\Range;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Lang;

class ProductResource extends Resource
{
    public function getAttributes(): array
    {
        return [
            Attribute::make('name'),
            Attribute::fromAttribute(ProductAttribute::Price),
            Attribute::fromAttribute(ProductAttribute::Stock),
            Attribute::make('published_at'),
            Attribute::make('is_featured'),
            ...array_map(Attribute::make(...), SpatieMediaLibraryImageColumn::MEDIA_ATTRIBUTES),
        ];
    }

    public function getRelationships(): array
    {
        return ['media'];
    }

    public function configureForm(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(100),
            TextInput::fromAttribute(ProductAttribute::Price)->label('Price (£)')->required()->numeric()->minValue(0.01),
            TextInput::fromAttribute(ProductAttribute::Stock)->required()->integer()->minValue(0),
            SpatieMediaLibraryFileUpload::make('images')
                ->label('Product images')
                ->collection('product-images')
                ->conversion('thumb')
                ->multiple()
                ->maxFiles(5)
                ->reorderable()
                ->withFileNames()
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                ->panelLayout('grid')
                ->columnSpanFull(),
        ]);
    }

    public function configureInfolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('name'),
            TextEntry::make('price')->money('GBP'),
            TextEntry::make('stock')->label('In stock')->numeric(),
            SpatieMediaLibraryImageEntry::make('images')
                ->label('Product images')
                ->collection('product-images')
                ->imageHeight(160)
                ->columnSpanFull(),
        ]);
    }

    public function configureList(RecordList $list): RecordList
    {
        return $list
            ->summarize('price', Range::make()->money('GBP'))
            ->summarize('stock', Sum::make());
    }

    public function configureTable(Table $table): Table
    {
        return $table->heading('Product inventory')->description('Review prices and stock levels.')->columns([
            SpatieMediaLibraryImageColumn::make('images')->collection('product-images')->conversion('thumb')->square()->stacked()->limit(3),
            TextColumn::make('name')->sortable()->weight(FontWeight::Medium),
            TextColumn::fromAttribute(ProductAttribute::Price)->money('GBP'),
            TextColumn::fromAttribute(ProductAttribute::Stock)->numeric(),
            TextColumn::make('published_at')->label('Publishing date')->formatStateUsing(static fn (?DateTimeInterface $state): ?string => $state?->format('M j, Y')),
            TextColumn::make('is_featured')->label('Featured')->formatStateUsing(static fn (?bool $state): ?string => match ($state) {
                true => 'Yes',
                false => 'No',
                null => null,
            }),
        ])->filters([
            Filter::make('available')->label('In stock')->query(static fn (Builder $query): Builder => $query->where('stock', '>', 0)),
            TernaryFilter::make('is_featured')->label(static fn (): string => Lang::string('Featured')),
            TernaryFilter::make('published')->attribute('published_at')->nullable()->label(static fn (): string => Lang::string('Published')),
            QueryBuilder::make()->constraints([
                TextConstraint::make('name'),
                NumberConstraint::fromAttribute(ProductAttribute::Price),
                NumberConstraint::fromAttribute(ProductAttribute::Stock)->integer(),
                DateConstraint::make('published_at')->label('Publishing date')->nullable(),
                BooleanConstraint::make('is_featured')->label('Featured')->nullable(),
            ]),
        ])->recordActions([
            $this->getAction('view'),
            $this->getAction('edit'),
        ])->headerActions([
            $this->getAction('create'),
            $this->getAction('import'),
            $this->getAction('export'),
        ])->toolbarActions([
            $this->getAction('exportSelected'),
            DeleteBulkAction::make()
                ->authorizeIndividualRecords(static fn (Product $record): bool => $record->stock === 0),
        ]);
    }

    public function getActions(): array
    {
        return [
            CreateAction::make(),
            ViewAction::make(),
            EditAction::make(),
            ImportAction::make()->importer(ProductImporter::class)->authorize(static fn (#[CurrentUser] User $user): bool => $user->manages_prices),
            ExportAction::make()->exporter(ProductExporter::class),
            ExportBulkAction::make()->exporter(ProductExporter::class),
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
