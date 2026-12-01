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
        Schema::table('transaction_contexts', function (Blueprint $table) {
            $table->string('transaction_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('transaction_contexts')->whereNull('transaction_id')->exists()) {
            throw new RuntimeException('Cannot make transaction_id required while null transaction IDs exist.');
        }
        Schema::table('transaction_contexts', function (Blueprint $table) {
            $table->string('transaction_id')->nullable(false)->change();
        });
    }
};
