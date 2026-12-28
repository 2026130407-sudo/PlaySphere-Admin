<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/** Can be run again safely: records that already exist are left as they are. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([RoleSeeder::class, SampleAdminSeeder::class, ArticleSeeder::class]);
    }
}
