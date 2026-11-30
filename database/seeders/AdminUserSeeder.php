<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Orchid\Support\Facades\Dashboard;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = Dashboard::getAllowAllPermission();

        User::query()->where('email', 'admin@ai-tasks.local')->delete();

        $legacy = User::query()->where('email', 'developer@kelnik.ru')->first();
        if ($legacy !== null && ! User::query()->where('email', 'demo@demo.ru')->exists()) {
            $legacy->email = 'demo@demo.ru';
            $legacy->save();
        }

        $user = User::query()->updateOrCreate(
            ['email' => 'demo@demo.ru'],
            [
                'name' => 'Developer',
                'password' => 'demo',
                'permissions' => $permissions,
            ],
        );

        $user->forceFill([
            'permissions' => $permissions,
        ])->save();
    }
}
