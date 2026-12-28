<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_rate_cards', function (Blueprint $table) {
            $table->string('slug', 100)->primary();
            $table->unsignedBigInteger('service_id')->nullable()->unique();
            $table->unsignedInteger('revision')->default(0);
            $table->json('draft')->nullable();
            $table->json('published')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('application_rate_snapshots', function (Blueprint $table) {
            $table->unsignedBigInteger('application_id')->primary();
            $table->json('quote');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_rate_snapshots');
        Schema::dropIfExists('service_rate_cards');
    }
};
