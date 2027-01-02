<?php

namespace Filament\SpatieLaravelMediaLibraryPlugin\Tests;

use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * @property int $id
 * @property string $name
 * @property ?string $description
 * @property ?array<string, mixed> $details
 */
class Product extends Model implements HasMedia
{
    use InteractsWithMedia;

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('product-images')->useDisk('public');
        $this->addMediaCollection('manuals')->useFallbackUrl('/manual.png');
        $this->addMediaCollection('avatar')->useDisk('public')->singleFile();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')->width(10)->height(10)->nonQueued();
    }
}
