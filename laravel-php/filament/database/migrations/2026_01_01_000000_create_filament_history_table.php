<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('filament_history', static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->char('subject', 64);
            $table->string('occurred_at', 27);
            $table->longText('payload');
            $table->index(['subject', 'occurred_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('filament_history');
    }
};
