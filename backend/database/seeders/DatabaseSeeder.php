<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Production-safe seeders only. Demo data lives in DevelopmentSeeder and refuses to run
     * in production.
     */
    public function run(): void
    {
        $this->call([
            ReferenceDataSeeder::class,
            AccessControlSeeder::class,
        ]);
    }
}
