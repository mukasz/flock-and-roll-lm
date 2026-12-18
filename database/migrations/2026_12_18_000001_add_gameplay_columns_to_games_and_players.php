<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->string('phase')->default('trade')->after('status');
            $table->unsignedInteger('turn_count')->default(1)->after('phase');
            $table->smallInteger('current_seat')->default(1)->after('turn_count');
            $table->jsonb('state')->nullable()->after('current_seat');
        });

        Schema::table('game_players', function (Blueprint $table) {
            $table->boolean('is_ai')->default(false)->after('seat');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('game_players', function (Blueprint $table) {
            $table->dropColumn('is_ai');
        });

        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn(['phase', 'turn_count', 'current_seat', 'state']);
        });
    }
};
