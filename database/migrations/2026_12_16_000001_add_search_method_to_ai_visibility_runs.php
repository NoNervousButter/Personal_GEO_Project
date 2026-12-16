<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_visibility_runs', function (Blueprint $table): void {
            $table->string('search_method', 24)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_visibility_runs', function (Blueprint $table): void {
            $table->dropColumn('search_method');
        });
    }
};
