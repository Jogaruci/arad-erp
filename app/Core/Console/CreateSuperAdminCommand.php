<?php

declare(strict_types=1);

namespace App\Core\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

final class CreateSuperAdminCommand extends Command
{
    protected $signature = 'erp:create-admin {email} {name}';

    protected $description = 'Create a Super Admin account (asks for the password)';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $name = trim((string) $this->argument('name'));
        $password = (string) $this->secret('Password (min. 12 characters)');
        $confirm = (string) $this->secret('Repeat password');

        $validator = Validator::make(
            ['email' => $email, 'name' => $name, 'password' => $password, 'password_confirmation' => $confirm],
            [
                'email' => ['required', 'email', 'unique:users,email'],
                'name' => ['required', 'string', 'max:255'],
                'password' => ['required', 'string', 'min:12', 'confirmed'],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = User::forceCreate([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'email_verified_at' => now(),
            'is_super_admin' => true,
            'is_active' => true,
        ]);

        $this->info("Super Admin #{$user->id} <{$email}> created.");

        return self::SUCCESS;
    }
}
