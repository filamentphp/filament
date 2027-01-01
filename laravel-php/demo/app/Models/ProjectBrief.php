<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $summary
 * @property bool $is_locked
 */
class ProjectBrief extends Model
{
    protected function casts(): array
    {
        return ['is_locked' => 'boolean'];
    }
}
