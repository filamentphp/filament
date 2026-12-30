<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('filament_approval_rounds', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('scope', 64);
            $table->string('origin')->nullable();
            $table->string('target')->nullable();
            $table->uuid('previous_id')->nullable();
            $table->text('requester');
            $table->text('agent')->nullable();
            $table->longText('snapshot');
            $table->timestamp('requested_at', 6);
            $table->timestamp('superseded_at', 6)->nullable();
            $table->text('reviewer')->nullable();
            $table->string('decision')->nullable();
            $table->timestamp('decided_at', 6)->nullable();
            $table->text('explanation')->nullable();
            $table->string('outcome')->nullable();
            $table->index(['scope', 'target', 'requested_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('filament_approval_rounds');
    }
};
