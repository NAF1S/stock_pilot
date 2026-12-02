<?php

namespace App\Console\Commands;

use App\Models\MasterAdmin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Create or update the master admin account.
 *
 * The password is never committed to the repository or baked into a release
 * bundle — an operator runs this once after deploy and rotates it the same way.
 */
class ProvisionMasterAdmin extends Command
{
    protected $signature = 'master:provision
        {email? : Master email (defaults to config stockpilot.master_email)}
        {--password= : Password (prompted for when omitted)}
        {--name=Master Admin : Display name}';

    protected $description = 'Create or update the master admin account for the /admin panel';

    public function handle(): int
    {
        $email = (string) ($this->argument('email') ?: config('stockpilot.master_email'));

        $validator = Validator::make(['email' => $email], ['email' => 'required|email']);
        if ($validator->fails()) {
            $this->error('That is not a valid email address: '.$email);

            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?: $this->secret('Master password (min 8 chars)'));

        if (strlen($password) < 8) {
            $this->error('Password must be at least 8 characters.');

            return self::FAILURE;
        }

        $admin = MasterAdmin::updateOrCreate(
            ['email' => $email],
            [
                'name' => (string) $this->option('name'),
                'password' => $password, // hashed by the model cast
                'is_active' => true,
            ],
        );

        $this->info(($admin->wasRecentlyCreated ? 'Created' : 'Updated').' master admin: '.$admin->email);

        if ($email !== config('stockpilot.master_email')) {
            $this->warn('Note: this email is not the configured master email (SP_MASTER_EMAIL), so it cannot sign in.');
        }

        return self::SUCCESS;
    }
}
