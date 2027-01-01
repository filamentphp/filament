<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\Tags\HasTags;

/**
 * @property int $id
 * @property string $name
 * @property int | null $organization_id
 * @property string $owner
 * @property string $follow_up
 * @property list<string> | null $labels
 * @property-read ProjectBrief | null $brief
 */
class Project extends Model
{
    use HasTags;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['labels' => 'array'];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /** @return BelongsToMany<ProjectTemplate, $this> */
    public function templates(): BelongsToMany
    {
        return $this->belongsToMany(ProjectTemplate::class);
    }

    /** @return HasOne<ProjectBrief, $this> */
    public function brief(): HasOne
    {
        return $this->hasOne(ProjectBrief::class);
    }
}
