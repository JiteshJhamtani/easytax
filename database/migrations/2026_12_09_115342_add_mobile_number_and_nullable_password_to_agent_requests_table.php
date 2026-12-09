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
        Schema::table('agent_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('agent_requests', 'mobile_number')) {
                $table->string('mobile_number', 20)->nullable()->after('email');
            }

            $table->string('password')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('agent_requests', function (Blueprint $table) {
            if (Schema::hasColumn('agent_requests', 'mobile_number')) {
                $table->dropColumn('mobile_number');
            }

            $table->string('password')->nullable(false)->change();
        });
    }
};
