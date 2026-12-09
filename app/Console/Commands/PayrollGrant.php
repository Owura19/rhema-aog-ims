<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Payroll\PayrollPermissions;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * The only way a user who is not a Super Admin gets the payroll permissions. Run once on the server
 * for the church's payroll officer. Fails (exit 1) if there is no user with that email, or if the
 * permissions have not been created yet (migrate first).
 */
class PayrollGrant extends Command
{
    protected $signature = 'payroll:grant {email : Login email of the user} {--revoke : Take the two payroll permissions away again}';

    protected $description = 'Give (or with --revoke, remove) the payroll and non-staff emoluments permissions to one user';

    public function handle(): int
    {
        $email = trim((string) $this->argument('email'));
        $user = $email === '' ? null : User::whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->first();

        if (! $user) {
            $this->error("No user with the email '{$email}'. Nothing was changed.");

            return self::FAILURE;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $found = Permission::whereIn('name', PayrollPermissions::ALL)->where('guard_name', 'web')->count();
        if ($found !== count(PayrollPermissions::ALL)) {
            $this->error('The payroll permissions do not exist yet. Run "php artisan migrate" first. Nothing was changed.');

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            $user->revokePermissionTo(PayrollPermissions::ALL);
            $this->info("Removed the payroll permissions from {$user->name} ({$user->email}).");
        } else {
            $user->givePermissionTo(PayrollPermissions::ALL);
            $this->info("Gave {$user->name} ({$user->email}) the permissions: " . implode(', ', PayrollPermissions::ALL) . '.');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return self::SUCCESS;
    }
}
