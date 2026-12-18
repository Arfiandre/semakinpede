<?php

namespace Database\Seeders;

use App\Models\InvitationGuest;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class InvitationGuestSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        foreach (['Rani Pratama', 'Dimas Saputra', 'Ayu Rahma'] as $name) {
            InvitationGuest::query()->firstOrCreate(['slug' => Str::slug($name)], ['name' => $name]);
        }
    }
}
