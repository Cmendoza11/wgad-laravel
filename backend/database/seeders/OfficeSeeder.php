<?php

namespace Database\Seeders;

use App\Models\Office;
use Illuminate\Database\Seeder;

/**
 * Starter list of colleges and offices. Only runs on an empty table, so names the administrator has
 * corrected under Admin → Offices are never overwritten by a later `db:seed`.
 */
class OfficeSeeder extends Seeder
{
    public function run(): void
    {
        if (Office::query()->exists()) {
            return;
        }

        $offices = [
            ['code' => 'CBM', 'name' => 'College of Business and Management'],
            ['code' => 'CTE', 'name' => 'College of Teacher Education'],
            ['code' => 'CCJE', 'name' => 'College of Criminal Justice Education'],
            ['code' => 'CCS', 'name' => 'College of Computer Studies'],
            ['code' => 'CFAS', 'name' => 'College of Fisheries and Aquatic Sciences'],
            ['code' => 'RDS', 'name' => 'Research and Development Services'],
            ['code' => 'EXT', 'name' => 'Extension and Training Services'],
            ['code' => 'SAS', 'name' => 'Student Affairs and Services'],
            ['code' => 'ADMIN', 'name' => 'Office of the Campus Administrator'],
            ['code' => 'GAD', 'name' => 'Gender and Development Office'],
        ];

        foreach ($offices as $office) {
            Office::create($office + ['is_active' => true]);
        }
    }
}
