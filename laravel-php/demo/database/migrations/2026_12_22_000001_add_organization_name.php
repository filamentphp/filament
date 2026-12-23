<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', static function (Blueprint $table): void {
            $table->string('name')->nullable();
        });
        DB::table('organizations')->update(['name' => DB::raw('slug')]);
    }

    public function down(): void
    {
        Schema::table('organizations', static function (Blueprint $table): void {
            $table->dropColumn('name');
        });
    }
};
