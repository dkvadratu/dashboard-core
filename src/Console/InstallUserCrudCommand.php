<?php

namespace Dkvadratu\DashboardCore\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;

class InstallUserCrudCommand extends Command
{
    protected $signature = 'dashboard:install-user-crud';

    protected $description = 'Enable the optional Users CRUD screen in the dashboard';

    public function handle(): int
    {
        $marker = base_path('.dashboard-user-crud-installed');

        if (File::exists($marker)) {
            $this->info('Users CRUD already installed. Run php artisan optimize:clear if the menu is missing.');

            return self::SUCCESS;
        }

        $model = config('auth.providers.users.model');

        if (! is_string($model) || ! is_subclass_of($model, Model::class)) {
            $this->error('Configure auth.providers.users.model before installing Users CRUD.');

            return self::FAILURE;
        }

        $user = new $model;

        if (! $user->getConnection()->getSchemaBuilder()->hasColumns($user->getTable(), [
            'name', 'email', 'password', 'email_verified_at', 'is_admin',
        ])) {
            $this->error('Users CRUD requires name, email, password, email_verified_at and is_admin columns. Run the dashboard migrations first. No files changed.');

            return self::FAILURE;
        }

        if (File::put($marker, "1\n") === false) {
            $this->error('Could not write '.$marker);

            return self::FAILURE;
        }

        $this->info('Users CRUD installed. Run php artisan optimize:clear, then open System → Users.');
        $this->info('Commit .dashboard-user-crud-installed. If dashboard.user_crud_enabled is explicitly false, set it to true.');

        return self::SUCCESS;
    }
}
