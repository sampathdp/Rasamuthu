<?php

namespace App\Modules\Identity\Console;

use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Services\PermissionResolver;
use App\Modules\Identity\Enums\UserStatus;
use App\Modules\Identity\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Secure bootstrap of the first super administrator.
 *
 * No password is ever hard-coded: it is either typed interactively (hidden input) or a
 * strong random password is generated and shown exactly once. The account must change
 * its password at first sign-in.
 */
class CreateAdministratorCommand extends Command
{
    protected $signature = 'erp:create-admin
        {--username= : Username (defaults to ERP_ADMIN_USERNAME)}
        {--email= : Email (defaults to ERP_ADMIN_EMAIL)}
        {--name=System Administrator : Display name}
        {--generate-password : Generate a random password instead of prompting}';

    protected $description = 'Create the initial super administrator account';

    public function handle(PermissionResolver $permissionResolver): int
    {
        $role = Role::query()->where('code', Role::SUPER_ADMINISTRATOR)->first();
        if ($role === null) {
            $this->error('Roles are not seeded. Run: php artisan db:seed --class=Database\\Seeders\\AccessControlSeeder');

            return self::FAILURE;
        }

        $username = $this->option('username') ?: config('erp.bootstrap_admin.username') ?: $this->ask('Username');
        $email = $this->option('email') ?: config('erp.bootstrap_admin.email') ?: null;

        if (! is_string($username) || preg_match('/^[A-Za-z0-9_\-]{3,60}$/', $username) !== 1) {
            $this->error('A valid username (3-60 letters, digits, "-" or "_") is required.');

            return self::FAILURE;
        }

        if (User::withTrashed()->where('username', $username)->exists()) {
            $this->error("User [{$username}] already exists.");

            return self::FAILURE;
        }

        $generated = $this->option('generate-password') || ! $this->input->isInteractive();
        $password = $generated ? Str::password(20) : (string) $this->secret('Password (min 12 characters)');

        if (mb_strlen($password) < 12) {
            $this->error('Password must be at least 12 characters.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($username, $email, $password, $role): void {
            $user = new User([
                'name' => (string) $this->option('name'),
                'username' => $username,
                'email' => $email,
                'status' => UserStatus::Active,
            ]);
            $user->forceFill(['password' => $password, 'must_change_password' => true, 'password_changed_at' => now()])->save();
            $user->roles()->attach($role->id);
        });
        $permissionResolver->flush();

        $this->info("Super administrator [{$username}] created. A password change is required at first sign-in.");
        if ($generated) {
            $this->warn('Generated password (shown once, store it securely): '.$password);
        }

        return self::SUCCESS;
    }
}
