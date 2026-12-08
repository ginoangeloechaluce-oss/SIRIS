<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class SirisBootstrapAdmin extends Command
{
    protected $signature = 'siris:bootstrap-admin';

    protected $description = 'Create the initial SIRIS system administrator when no users exist';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('This command is available only in the local environment.');

            return self::FAILURE;
        }

        if (User::query()->exists()) {
            $this->error('Bootstrap refused: at least one user already exists.');
            $this->line('No user records were changed.');

            return self::FAILURE;
        }

        $this->info('Create the initial SIRIS System Administrator.');
        $this->warn('Use a unique password of at least 12 characters.');

        $name = trim((string) $this->ask('Administrator name'));
        $email = strtolower(trim((string) $this->ask('Administrator email')));

        $password = (string) $this->secret('Administrator password');
        $passwordConfirmation = (string) $this->secret('Confirm password');

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12', 'same:password_confirmation'],
            'password_confirmation' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        if (! $this->confirm(
            'Create this account with the system_admin role?',
            true
        )) {
            $this->comment('Cancelled. No user was created.');

            return self::SUCCESS;
        }

        try {
            $user = DB::transaction(function () use ($name, $email, $password): User {
                // Recheck inside the transaction before creating the first account.
                if (User::query()->lockForUpdate()->exists()) {
                    throw new \RuntimeException(
                        'Bootstrap refused because a user now exists.'
                    );
                }

                $user = new User();
                $user->name = $name;
                $user->email = $email;
                $user->password = Hash::make($password);
                $user->forceFill([
                    'role' => 'system_admin',
                    'is_active' => true,
                ]);
                $user->save();

                return $user;
            });
        } catch (\Throwable $exception) {
            report($exception);

            $this->error('Administrator creation failed. Check the application logs.');

            return self::FAILURE;
        } finally {
            unset($password, $passwordConfirmation);
        }

        $this->info('Initial administrator created successfully.');
        $this->line('User ID: '.$user->id);
        $this->line('Email: '.$user->email);
        $this->line('Role: '.$user->role);
        $this->line('Active: '.($user->is_active ? 'Yes' : 'No'));
        $this->comment('The password was not displayed.');

        return self::SUCCESS;
    }
}
