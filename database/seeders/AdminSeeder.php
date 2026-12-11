<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $password = config('app.admin_password');

        if (! $password) {
            $this->command?->warn('ADMIN_PASSWORD belum diset. AdminSeeder dilewati.');

            return;
        }

        User::updateOrCreate(
            ['email' => 'admin@pib.com'],
            [
                'name' => 'Super Admin',
                'password' => Hash::make($password),
                'role' => 'admin',
            ]
        );
    }
}
