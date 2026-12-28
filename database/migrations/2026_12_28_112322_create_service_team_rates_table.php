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
        Schema::create('service_team_rates', function (Blueprint $table) {
            $table->foreignId('parent_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('target_id')->constrained('users')->cascadeOnDelete();
            $table->string('slug', 100);
            $table->string('tier', 64);
            $table->unsignedInteger('version');
            $table->unsignedBigInteger('fee_paise');
            $table->unsignedBigInteger('commission_paise');
            $table->primary(['parent_id', 'target_id', 'slug', 'tier']);
            $table->foreign('slug')->references('slug')->on('service_rate_cards')->cascadeOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('service_team_rates');
    }
};
