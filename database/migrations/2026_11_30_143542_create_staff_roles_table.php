<?php

use Database\Seeders\StaffRoleSeeder;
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
        Schema::create('staff_roles', function (Blueprint $table) {
            $table->string('code', 80)->primary();
            $table->string('name')->collation('utf8mb4_unicode_ci')->unique();
            $table->json('permissions');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });
        app(StaffRoleSeeder::class)->run();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('staff_roles');
    }
};
