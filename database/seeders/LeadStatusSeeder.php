<?php

namespace Database\Seeders;

use App\Models\LeadStatus;
use App\Support\LeadStatuses;
use Illuminate\Database\Seeder;

class LeadStatusSeeder extends Seeder
{
    public function run(): void
    {
        // Seis situações (D-066).
        $statuses = LeadStatuses::ALL;

        foreach ($statuses as $index => $status) {
            LeadStatus::updateOrCreate(
                ['nome' => $status],
                [
                    'ativo' => true,
                    'ordem' => $index + 1,
                ]
            );
        }
    }
}
