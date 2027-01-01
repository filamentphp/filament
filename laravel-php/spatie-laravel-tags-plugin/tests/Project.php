<?php

namespace Filament\SpatieLaravelTagsPlugin\Tests;

use Illuminate\Database\Eloquent\Model;
use Spatie\Tags\HasTags;

/**
 * @property int $id
 * @property string $name
 */
class Project extends Model
{
    use HasTags;
}
