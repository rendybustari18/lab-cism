<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            return;
        }

        if (config('app.demo_seed_enabled')) {
            $this->call(DemoSeeder::class);
        }

        if (config('app.training_routes_enabled')) {
            $this->call(TrainingSeeder::class);
        }
    }
}