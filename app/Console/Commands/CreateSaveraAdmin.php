<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AccountEmail;
use App\Services\AccountService;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * First-admin creation is a console/host step, never a shipped or
 * seeded credential: whoever has shell access to the host creates the
 * first admin here, typing the password at a hidden prompt. Nothing is
 * written to code, config, seeders, or logs. Later admins are created
 * by invitation from the admin account API.
 *
 * Usage: php artisan savera:create-admin --name="..." --email="..."
 * (password is always prompted, never an option — options land in
 * shell history and process listings).
 */
class CreateSaveraAdmin extends Command
{
    protected $signature = 'savera:create-admin {--name=} {--email=}';

    protected $description = 'Create an admin account (first-admin bootstrap; password prompted, never stored in code)';

    public function handle(): int
    {
        $name = trim((string) ($this->option('name') ?: $this->ask('Admin name')));
        $email = AccountEmail::normalize((string) ($this->option('email') ?: $this->ask('Admin email')));
        $password = (string) $this->secret('Admin password (min 10, letters + numbers)');
        $confirmation = (string) $this->secret('Confirm password');

        $validator = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $confirmation],
            [
                'name' => ['required', 'string', 'max:120'],
                'email' => ['required', 'email', 'max:190'],
                'password' => ['required', 'string', 'confirmed', AccountService::passwordRule()],
            ]
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        try {
            AccountEmail::assertAvailable($email);
        } catch (\Illuminate\Validation\ValidationException) {
            $this->error('That email is already registered.');

            return self::FAILURE;
        }

        $user = new User();
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'role' => 'admin',
            'disabled_at' => null,
        ])->save();

        AuditLogger::log(null, 'account.admin_created_console', $user, null,
            ['email' => $user->email, 'role' => 'admin']);

        $this->info("Admin account created for {$user->email} (id {$user->id}).");

        return self::SUCCESS;
    }
}
