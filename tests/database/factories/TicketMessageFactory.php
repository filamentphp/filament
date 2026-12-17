<?php

declare(strict_types=1);

namespace Filament\Tests\Database\Factories;

use Filament\Tests\Fixtures\Models\Ticket;
use Filament\Tests\Fixtures\Models\TicketMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

class TicketMessageFactory extends Factory
{
    protected $model = TicketMessage::class;

    /**
     * @return array<string, Factory<Ticket>>
     */
    public function definition(): array
    {
        return [
            'ticket_id' => Ticket::factory(),
        ];
    }
}
