<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    // Model events must stay on: HasUuid sets primary keys in a `creating` hook.

    /**
     * Seed the application's database.
     *
     * Order matters: permissions must exist before users can be assigned roles.
     */
    public function run(): void
    {
        $this->call([
            RoleAndPermissionSeeder::class,
            AdminUserSeeder::class,
            CategorySeeder::class,
        ]);
    }
}
