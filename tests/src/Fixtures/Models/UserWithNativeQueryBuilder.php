<?php

namespace Filament\Tests\Fixtures\Models;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use LogicException;
use Mockery;

class UserWithNativeQueryBuilder extends User
{
    protected $table = 'users';

    public function newEloquentBuilder($query): Builder
    {
        return new class($query) extends Builder
        {
            public function getConnection(): Connection
            {
                return new Connection(null, config: ['driver' => 'custom']);
            }

            public function toBase()
            {
                // Execute against the test database, but do not expose SQL for query inspection.
                $query = Mockery::mock(parent::toBase());
                $query->shouldReceive('toSql')->andThrow(new LogicException('SQL inspection is not supported.'));

                return $query;
            }
        };
    }
}
