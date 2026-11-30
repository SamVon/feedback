<?php

namespace Database\Seeders;

use App\Application\StaffRoles;
use App\Models\StaffRole;
use Illuminate\Database\Seeder;

class StaffRoleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach (StaffRoles::defaults() as $code => $definition) {
            StaffRole::firstOrCreate(['code' => $code], $definition);
        }
    }
}
