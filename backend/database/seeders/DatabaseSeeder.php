<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Office;
use App\Models\Question;
use App\Models\User;
use App\Services\Gad\QuestionSync;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Colleges/offices, default accounts (same logins as the legacy system) and the question bank from the Excel template.
     * Change these passwords after the first login.
     */
    public function run(QuestionSync $sync): void
    {
        $this->call(OfficeSeeder::class);
        $gadOffice = Office::where('code', 'GAD')->value('id');
        $firstCollege = Office::orderBy('id')->value('id');

        $accounts = [
            ['name' => 'Administrator', 'email' => 'admin@wgad.gov.ph', 'password' => 'WgadAdmin2024!', 'role' => Role::Admin, 'office_id' => $gadOffice],
            ['name' => 'GAD Scorer', 'email' => 'scorer@wgad.gov.ph', 'password' => 'WgadScorer2024!', 'role' => Role::Scorer, 'office_id' => $gadOffice],
            ['name' => 'Sample Proponent', 'email' => 'sender@wgad.gov.ph', 'password' => 'WgadSender2024!', 'role' => Role::Sender, 'office_id' => $firstCollege],
        ];

        foreach ($accounts as $account) {
            $user = User::firstOrNew(['email' => $account['email']]);
            if (! $user->exists) {
                $user->forceFill($account + ['is_active' => true, 'email_verified_at' => now(), 'privacy_consented_at' => now()])->save();
            }
        }

        // Only on a fresh database: re-reading the template would overwrite checklist edits made under Admin → GAD Checklist
        // (that page has its own "Reload from Excel template" button for when it is wanted).
        if (Question::query()->exists()) {
            $this->command?->info('Checklist already loaded; left unchanged.');

            return;
        }

        $count = $sync->sync();
        $this->command?->info("Loaded {$count} checklist items from the Excel template.");
    }
}
