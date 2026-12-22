<?php

// Run: php tests/sync-email-authentication.php [path/to/vendor/autoload.php]
if (! class_exists(Illuminate\Foundation\Application::class)) {
    require $argv[1] ?? dirname(__DIR__).'/vendor/autoload.php';
}
require_once dirname(__DIR__).'/src/DashboardCoreServiceProvider.php';

use Dkvadratu\DashboardCore\DashboardCoreServiceProvider;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Illuminate\Bus\BusServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\NotificationServiceProvider;
use Illuminate\Queue\QueueServiceProvider;

$_ENV['QUEUE_CONNECTION'] = $_SERVER['QUEUE_CONNECTION'] = 'database';
$app = new Application(sys_get_temp_dir());
$app->instance('config', new Repository([
    'database.default' => 'sqlite',
    'database.connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:']],
    'queue.default' => env('QUEUE_CONNECTION'),
    'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default'],
    'queue.connections.sync' => ['driver' => 'sync'],
    'app.locale' => 'en',
]));
$app->instance('events', new Dispatcher($app));
$app->register(DashboardCoreServiceProvider::class);
$app->register(DatabaseServiceProvider::class);
$app->register(BusServiceProvider::class);
$app->register(QueueServiceProvider::class);
$app->register(NotificationServiceProvider::class);

$db = $app['db']->connection();
$db->getSchemaBuilder()->create('jobs', function (Blueprint $table): void {
    $table->id();
    $table->string('queue');
    $table->longText('payload');
    $table->unsignedTinyInteger('attempts');
    $table->unsignedInteger('reserved_at')->nullable();
    $table->unsignedInteger('available_at');
    $table->unsignedInteger('created_at');
});

$mail = new class
{
    public array $sent = [];

    public function send($notifiable, $notification): void
    {
        $this->sent[] = $notification;
    }
};
$app->make(ChannelManager::class)->extend('mail', fn () => $mail);

class TwoFactorMailRecipient
{
    use Notifiable;

    public string $email = 'admin@example.invalid';
}

$user = new TwoFactorMailRecipient;

$provider = EmailAuthentication::make();
$notification = $app->make($provider->getCodeNotification(), ['code' => '123456', 'codeExpiryMinutes' => 5]);
$user->notify($notification);

if ($db->table('jobs')->exists() || $notification->connection !== 'sync') {
    throw new RuntimeException('2FA notification must use sync and leave jobs empty.');
}
if (count($mail->sent) !== 1 || $mail->sent[0]->code !== '123456' || $mail->sent[0]->codeExpiryMinutes !== 5) {
    throw new RuntimeException('2FA code was not delivered immediately to the mail channel.');
}
if ($app['config']->get('queue.default') !== 'database') {
    throw new RuntimeException('The application queue connection was changed.');
}

class OtherQueuedMail extends Notification implements ShouldQueue
{
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}

$user->notify(new OtherQueuedMail);
if ($db->table('jobs')->count() !== 1 || count($mail->sent) !== 1) {
    throw new RuntimeException('The default queue must still write to jobs.');
}

echo "PASS: 2FA mail delivered synchronously with database as the default queue.\n";
