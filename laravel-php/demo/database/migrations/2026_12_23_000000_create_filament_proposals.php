<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('filament_proposals', static function (Blueprint $table): void {
            $table->id();
            $table->char('scope', 64);
            $table->string('action');
            $table->text('proposer');
            $table->json('original');
            $table->json('changes');
            $table->string('status')->default('open');
            $table->text('decided_by')->nullable();
            $table->dateTime('decided_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->index(['scope', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('filament_proposals');
    }
};
