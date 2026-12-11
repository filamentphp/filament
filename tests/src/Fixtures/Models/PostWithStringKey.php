<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Models;

class PostWithStringKey extends Post
{
    protected $table = 'posts';

    protected $primaryKey = 'title';

    protected $keyType = 'string';

    public $incrementing = false;
}
