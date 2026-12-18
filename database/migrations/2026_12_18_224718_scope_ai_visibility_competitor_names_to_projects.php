<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('ai_visibility_competitors', function (Blueprint $table): void {
            $table->unique(['project_id', 'name'], 'ai_visibility_competitors_project_name_unique');
        });
        DB::statement('CREATE UNIQUE INDEX ai_visibility_competitors_unassigned_name_unique ON ai_visibility_competitors (name) WHERE project_id IS NULL');
        Schema::table('ai_visibility_competitors', function (Blueprint $table): void {
            $table->dropUnique(['name']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ai_visibility_competitors', function (Blueprint $table): void {
            $table->unique('name');
        });
        DB::statement('DROP INDEX ai_visibility_competitors_unassigned_name_unique');
        Schema::table('ai_visibility_competitors', function (Blueprint $table): void {
            $table->dropUnique('ai_visibility_competitors_project_name_unique');
        });
    }
};
