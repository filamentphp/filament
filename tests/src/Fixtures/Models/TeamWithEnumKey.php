<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Models;

use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;

class TeamWithEnumKey extends Team
{
    protected $table = 'teams';

    protected $primaryKey = 'company_id';

    public $incrementing = false;

    protected $casts = ['company_id' => IntegerBackedEnum::class];
}
