<?php

namespace Database\Seeders;

use App\Models\AdminUser;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Validator;

class AdminUserSeeder extends Seeder
{
    /**
     * Creates the first super user from config('auth.bootstrap_admin') (the ADMIN_* values in
     * .env), active and with a verified email. An existing account with that email is left as is.
     */
    public function run(): void
    {
        $credentials = Validator::make(config('auth.bootstrap_admin'), [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'mobile' => ['nullable', 'string', 'max:30'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'max:255'],
        ])->validate();

        $admin = AdminUser::query()->firstOrNew(['email' => $credentials['email']]);
        if ($admin->exists) {
            return;
        }
        $admin->fill([...$credentials, 'status' => true, 'is_super_user' => true]);
        $admin->forceFill(['email_verified_at' => now()])->save();
    }
}
