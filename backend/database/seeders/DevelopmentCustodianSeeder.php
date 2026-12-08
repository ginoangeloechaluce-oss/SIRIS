<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DevelopmentCustodianSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException(
                'Development custodian seeding is only allowed in local or testing environments.'
            );
        }

        $password = env('SIRIS_DEV_CUSTODIAN_PASSWORD');

        if (! is_string($password) || strlen($password) < 12) {
            throw new RuntimeException(
                'Set SIRIS_DEV_CUSTODIAN_PASSWORD to a development password of at least 12 characters.'
            );
        }

        $user = User::firstOrNew([
            'email' => 'custodian@example.test',
        ]);

        if (! $user->exists) {
            $user->name = 'Development Custodian';
            $user->password = Hash::make($password);
            $user->role = 'inventory_custodian';
            $user->is_active = true;
            $user->save();
        }
    }
}
