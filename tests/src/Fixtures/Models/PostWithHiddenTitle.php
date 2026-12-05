<?php

namespace Filament\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

class PostWithHiddenTitle extends Model
{
    protected $table = 'posts';

    /**
     * @var array<string>
     */
    protected $hidden = ['title'];
}
