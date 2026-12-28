<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('specialist_reviews', function (Blueprint $table) {
            $table->unsignedBigInteger('application_id')->primary();
            $table->unsignedBigInteger('owner_id')->index();
            $table->unsignedBigInteger('next_agent_id')->nullable()->index();
            $table->string('status', 16);
            $table->unsignedInteger('revision')->default(0);
            $table->json('offer')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('specialist_reviews');
    }
};
