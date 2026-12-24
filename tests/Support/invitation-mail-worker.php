<?php

declare(strict_types=1);

use App\Models\Invitation;
use App\Services\InvitationMailEnqueue;
use App\Services\InvitationTokenService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\CreatesApplication;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = (new class
{
    use CreatesApplication;
})->createApplication();

if (DB::selectOne('SELECT DATABASE() AS name')->name !== 'testing' || config('mail.default') !== 'array') {
    exit(98);
}

[$script, $mode, $id, $smtpPort] = $argv;
$kernel = $app->make(Kernel::class);

if ($mode === 'recover' || $mode === 'enqueue') {
    DB::connection()->beforeExecuting(static function (string $query): void {
        if (str_contains($query, 'invitation_mail_deliveries') && str_ends_with($query, 'for update')) {
            echo "READY\n";
        }
    });

    if ($mode === 'recover') {
        exit($kernel->call('invitations:enqueue-pending', ['--id' => $id]));
    }

    $queued = false;
    DB::transaction(static function () use ($id, &$queued): void {
        DB::afterCommit(static function () use ($id, &$queued): void {
            $queued = app(InvitationMailEnqueue::class)->enqueue($id);
        });
    });
    exit((int) ! $queued);
}

if ((int) $smtpPort !== 0) {
    config(['mail.default' => 'smtp', 'mail.mailers.smtp' => [
        'transport' => 'smtp', 'host' => '127.0.0.1', 'port' => (int) $smtpPort,
    ]]);
}

$pause = static function (string $stage): void {
    echo $stage."\n";
    flush();
    sleep(30);
};

if ($mode === 'preparing') {
    $app['events']->listen(MessageSending::class, static fn () => $pause('PREPARING'));
}
if ($mode === 'before-send-claim') {
    DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($id): void {
        if ((str_contains($sql, 'from `invitations`') && str_ends_with($sql, 'for update') && in_array($id, $bindings, true))
            || (str_starts_with($sql, 'update `invitation_mail_deliveries`') && in_array('sending', $bindings, true))) {
            echo "CLAIM\n";
            flush();
            fgets(STDIN);
        }
    });
}
if ($mode === 'sending' || $mode === 'after-send-claim') {
    DB::listen(static function (QueryExecuted $query) use ($mode, $pause): void {
        if (str_starts_with($query->sql, 'update `invitation_mail_deliveries`') && in_array('sending', $query->bindings, true)) {
            DB::afterCommit(static function () use ($mode, $pause): void {
                if ($mode === 'sending') {
                    $pause('SENDING');

                    return;
                }

                echo "SENDING\n";
                flush();
                fgets(STDIN);
            });
        }
    });
}
if ($mode === 'accepted') {
    $app['events']->listen(MessageSent::class, static fn () => $pause('ACCEPTED'));
}

$exitCode = $kernel->call('queue:work', [
    'connection' => 'database',
    '--queue' => 'invitation-mail',
    '--tries' => 4,
    '--timeout' => 60,
    '--stop-when-empty' => true,
    '--sleep' => 0,
]);

if ((int) $smtpPort === 0) {
    $messages = Mail::mailer()->getSymfonyTransport()->messages();
    $matches = false;
    if ($id !== '' && $messages->count() === 1) {
        $invitation = Invitation::query()->findOrFail($id);
        $message = $messages->sole()->getOriginalMessage();
        $tokens = app(InvitationTokenService::class);
        $url = $tokens->generateUrl($invitation);
        $request = Request::create($url);
        $matches = $tokens->verify($request, $invitation)
            && (int) $request->query('expires') === $invitation->expires_at->timestamp
            && $message->getTo()[0]->getAddress() === $invitation->email
            && $message->getSubject() === 'Certify LMS への招待'
            && str_contains(html_entity_decode($message->getHtmlBody()), $url)
            && str_contains($message->getTextBody(), 'アカウントを作成する')
            && str_contains($message->getTextBody(), 'リンクの有効期限');
    }

    echo json_encode(['messages' => $messages->count(), 'matches' => $matches], JSON_THROW_ON_ERROR)."\n";
}
exit($exitCode);
