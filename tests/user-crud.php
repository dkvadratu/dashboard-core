<?php

namespace Dkvadratu\DashboardCore\Tests;

// Run: php tests/user-crud.php [path/to/vendor/autoload.php]
$loader = require $argv[1] ?? dirname(__DIR__).'/vendor/autoload.php';
$loader->addPsr4('Dkvadratu\\DashboardCore\\', dirname(__DIR__).'/src');

use Closure;
use Dkvadratu\DashboardCore\Console\InstallUserCrudCommand;
use Dkvadratu\DashboardCore\Filament\Resources\Users\UserResource;
use Filament\Facades\Filament;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Gate;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User;
use Illuminate\Hashing\HashServiceProvider;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Translation\TranslationServiceProvider;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\ValidationServiceProvider;
use Livewire\Component;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class CrudTestUser extends User
{
    protected $table = 'users';

    protected $fillable = ['name', 'email', 'password'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'is_admin' => 'boolean'];
    }
}

class CrudDenyUpdatePolicy
{
    public function update(CrudTestUser $actor, CrudTestUser $record): bool
    {
        return false;
    }
}

class CrudTestForm extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public array $data = [];
}

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }

    echo 'PASS: '.$message."\n";
}

function installCrud(Application $app): int
{
    $command = new InstallUserCrudCommand;
    $command->setLaravel($app);

    return $command->run(new ArrayInput([]), new BufferedOutput);
}

function denied(Closure $callback): bool
{
    try {
        $callback();
    } catch (AuthorizationException) {
        return true;
    }

    return false;
}

$directory = sys_get_temp_dir().'/dashboard-user-crud-'.bin2hex(random_bytes(6));
mkdir($directory, 0755, true);
$app = new Application($directory);
$app->instance('config', new Repository([
    'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]],
    'auth' => ['providers' => ['users' => ['model' => CrudTestUser::class]]],
    'hashing' => ['driver' => 'bcrypt', 'bcrypt' => ['rounds' => 4]],
    'app' => ['locale' => 'en'],
]));
$app->instance('events', new Dispatcher($app));
$app->instance('files', new Filesystem);
Facade::setFacadeApplication($app);
$app->register(DatabaseServiceProvider::class);
$app->register(HashServiceProvider::class);
$app->register(TranslationServiceProvider::class);
$app->register(ValidationServiceProvider::class);
$app->boot();
$auth = new class
{
    public ?CrudTestUser $actor = null;

    public function auth(): static
    {
        return $this;
    }

    public function user(): ?CrudTestUser
    {
        return $this->actor;
    }

    public function getCurrentPanel(): null
    {
        return null;
    }

    public function getCurrentOrDefaultPanel(): null
    {
        return null;
    }


    public function isAuthorizationStrict(): bool
    {
        return false;
    }
};
Filament::swap($auth);
$gate = new Gate($app, fn () => $auth->actor);
$app->instance(GateContract::class, $gate);

try {
    $schema = $app['db']->connection()->getSchemaBuilder();
    check(! UserResource::isEnabled(), 'Users CRUD is disabled by default');
    check(installCrud($app) === 1 && ! is_file($directory.'/.dashboard-user-crud-installed'), 'Installer rejects missing migrations without enabling the module');
    $schema->create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->timestamp('email_verified_at')->nullable();
        $table->boolean('is_admin')->default(false);
        $table->rememberToken();
        $table->timestamps();
    });
    check(installCrud($app) === 0 && UserResource::isEnabled(), 'Installer enables the module for existing config without the new key');
    file_put_contents($directory.'/.dashboard-user-crud-installed', 'preserve');
    check(installCrud($app) === 0 && file_get_contents($directory.'/.dashboard-user-crud-installed') === 'preserve', 'Repeated installation preserves existing files');
    $app['config']->set('dashboard.user_crud_enabled', false);
    check(! UserResource::isEnabled(), 'Explicit false overrides the installation marker');
    $app['config']->set('dashboard.user_crud_enabled', true);

    $admin = (new CrudTestUser)->forceFill(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'initial-password', 'is_admin' => true]);
    $admin->save();
    $auth->actor = $admin;
    $formComponent = new CrudTestForm;
    $form = UserResource::form(Schema::make($formComponent)->model(CrudTestUser::class)->operation('create')->statePath('data'));
    $form->fill(['name' => 'Person', 'email' => $admin->email, 'password' => $admin->password]);
    check($formComponent->data['password'] === null, 'Form hydration never exposes an existing password hash');
    $validation = Validator::make(['data' => $formComponent->data], $form->getValidationRules());
    check($validation->fails() && $validation->errors()->has('data.email') && $validation->errors()->has('data.password'), 'Create form rejects duplicate email and missing password');
    $formComponent->data['email'] = 'valid@example.test';
    $formComponent->data['password'] = 'strong-password';
    check(Validator::make(['data' => $formComponent->data], $form->getValidationRules())->passes(), 'Create form accepts a valid new user');
    $editComponent = new CrudTestForm;
    $editForm = UserResource::form(Schema::make($editComponent)->model($admin)->operation('edit')->statePath('data'));
    $editForm->fill(['name' => $admin->name, 'email' => $admin->email, 'is_admin' => true]);
    check(Validator::make(['data' => $editComponent->data], $editForm->getValidationRules())->passes(), 'Edit form permits unchanged email and empty password');
    $user = UserResource::saveUser(['name' => 'Person', 'email' => 'person@example.test', 'password' => 'strong-password', 'email_verified_at' => now(), 'is_mcp_service_account' => true]);
    check(! $user->is_admin && $user->email_verified_at === null && Hash::check('strong-password', $user->password), 'Create hashes the password, defaults to non-admin and ignores extra fields');
    check(UserResource::getEloquentQuery()->count() === 2, 'CRUD works without the optional MCP column');
    $originalPassword = $user->password;
    $user->forceFill(['email_verified_at' => now(), 'remember_token' => 'old-token'])->save();
    UserResource::saveUser(['name' => 'Renamed', 'email' => $user->email, 'password' => '', 'is_admin' => true], $user);
    check($user->fresh()->is_admin && $user->password === $originalPassword && $user->email_verified_at !== null, 'Edit grants guarded admin access and preserves an empty password and unchanged email verification');
    UserResource::saveUser(['email' => 'changed@example.test', 'password' => 'new-password', 'is_admin' => false], $user);
    check(! $user->is_admin && $user->email_verified_at === null && Hash::check('new-password', $user->password) && $user->remember_token !== 'old-token', 'Edit revokes admin access, clears verification for changed email and rotates password and remember token');
    check(! UserResource::canDelete($admin), 'Self-deletion is denied');
    try {
        UserResource::saveUser(['is_admin' => false], $admin);
        throw new RuntimeException('Self-demotion was allowed');
    } catch (ValidationException) {
        check($admin->fresh()->is_admin, 'Self-demotion is rejected on the server');
    }
    $auth->actor = $user;
    check(! UserResource::canViewAny() && denied(fn () => UserResource::saveUser(['name' => 'Forbidden'], $admin)), 'Non-admin cannot list or change users');
    $auth->actor = null;
    check(! UserResource::canViewAny(), 'Guests cannot access Users CRUD');
    $auth->actor = $admin;
    $app['config']->set('dashboard.user_crud_enabled', false);
    check(denied(fn () => UserResource::saveUser(['name' => 'Forbidden'], $user)), 'Disabled module rejects mutations');
    $app['config']->set('dashboard.user_crud_enabled', true);

    $schema->table('users', fn (Blueprint $table) => $table->boolean('is_mcp_service_account')->default(false));
    $service = (new CrudTestUser)->forceFill(['name' => 'MCP', 'email' => 'mcp@example.test', 'password' => 'unused-password', 'is_mcp_service_account' => true]);
    $service->save();
    check(UserResource::getEloquentQuery()->count() === 2, 'MCP service accounts are excluded from the list');
    check(! UserResource::canEdit($service) && ! UserResource::canDelete($service) && denied(fn () => UserResource::saveUser(['is_admin' => true], $service)), 'MCP accounts cannot be edited, promoted or deleted');
    $auth->actor = $service->forceFill(['is_admin' => true]);
    check(! UserResource::canViewAny(), 'MCP actor is denied even with an admin flag');
    $auth->actor = $admin;
    $gate->policy(CrudTestUser::class, CrudDenyUpdatePolicy::class);
    check(denied(fn () => UserResource::saveUser(['name' => 'Forbidden'], $user)), 'Application User policy remains authoritative');
    check(UserResource::canDelete($user), 'Admin can delete another regular user');
    $user->delete();
    check(CrudTestUser::find($user->getKey()) === null, 'User deletion persists');
} finally {
    (new Filesystem)->deleteDirectory($directory);
}
