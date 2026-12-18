<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Notifications\BusinessNotificationMail;
use Closure;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Markdown;
use Illuminate\Mail\SentMessage;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage as TransportReceipt;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

class NotificationMailTransport
{
    /** @param Closure(): bool $beforeSend */
    public function send(User $recipient, BusinessNotificationMail $notification, Closure $beforeSend): bool
    {
        $mailer = $this->withBeforeSend($beforeSend);

        $factory = new class($mailer) implements MailFactory
        {
            public function __construct(private readonly Mailer $mailer) {}

            public function mailer($name = null): Mailer
            {
                return $this->mailer;
            }
        };

        return (new MailChannel($factory, app(Markdown::class)))->send($recipient, $notification) instanceof SentMessage;
    }

    /** @param Closure(): bool $beforeSend */
    public function sendMailable(Mailable $mail, Closure $beforeSend): bool
    {
        return $mail->send($this->withBeforeSend($beforeSend)) instanceof SentMessage;
    }

    /** @param Closure(): bool $beforeSend */
    private function withBeforeSend(Closure $beforeSend): Mailer
    {
        $name = config('mail.default');
        $driver = config('mail.mailers.'.$name.'.transport');
        $smtp = $driver === 'smtp';
        if (! in_array($driver, ['smtp', 'array'], true)) {
            throw new RuntimeException('Unsupported notification mail transport.');
        }
        $mailer = clone Mail::mailer();
        $delegate = $mailer->getSymfonyTransport();
        if (($smtp && ! $delegate instanceof EsmtpTransport) || (! $smtp && ! $delegate instanceof ArrayTransport)) {
            throw new RuntimeException('Unsupported notification mail transport.');
        }
        if ($smtp) {
            $config = (new ConfigurationUrlParser)->parseConfiguration(config('mail.mailers.'.$name));
            $tls = ($config['scheme'] ?? null) === 'smtps'
                || (! isset($config['scheme']) && ($config['encryption'] ?? null) === 'tls' && (int) ($config['port'] ?? 0) === 465);
            $delegate = new class($config['host'], (int) ($config['port'] ?? 0), $tls ? true : null) extends EsmtpTransport
            {
                public function executeCommand(string $command, array $codes): string
                {
                    if (! str_starts_with($command, 'MAIL FROM:') && ! str_starts_with($command, 'RCPT TO:')
                        && ! in_array($command, ["DATA\r\n", "\r\n.\r\n"], true)) {
                        return parent::executeCommand($command, $codes);
                    }

                    $stream = $this->getStream();
                    $stream->write($command);
                    $response = '';
                    $code = null;
                    do {
                        // The socket stream reads through transport-level fragmentation up to the line ending.
                        $line = $stream->readLine();
                        if (! preg_match('/\A([2-5][0-9]{2})(?:([- ])[^\r\n]*)?\r\n\z/', $line, $parts)
                            || ($code !== null && $code !== (int) $parts[1])) {
                            throw new TransportException('Incomplete or invalid SMTP response.');
                        }

                        $code = (int) $parts[1];
                        $response .= $line;
                    } while (($parts[2] ?? '') === '-');

                    if ($code >= 400 && $code < 500) {
                        throw new NotificationSmtpTemporaryRejection;
                    }
                    if (! in_array($code, $codes, true)) {
                        throw new TransportException('Unexpected SMTP transaction response.', $code);
                    }

                    return $response;
                }
            };
            $delegate->setUsername($config['username'] ?? '');
            $delegate->setPassword($config['password'] ?? '');
            $stream = $delegate->getStream();
            $stream->setTimeout(config('notification_delivery.smtp_timeout'));
            if (isset($config['local_domain'])) {
                $delegate->setLocalDomain($config['local_domain']);
            }
            if (isset($config['source_ip'])) {
                $stream->setSourceIp($config['source_ip']);
            }
            $options = $stream->getStreamOptions();
            if (isset($config['verify_peer']) && $config['verify_peer'] !== '' && ! filter_var($config['verify_peer'], FILTER_VALIDATE_BOOL)) {
                $options['ssl']['verify_peer'] = false;
                $options['ssl']['verify_peer_name'] = false;
            }
            if (isset($config['peer_fingerprint'])) {
                $options['ssl']['peer_fingerprint'] = $config['peer_fingerprint'];
            }
            $stream->setStreamOptions($options);
        }

        $mailer->setSymfonyTransport(new class($delegate, $beforeSend, $smtp) implements TransportInterface
        {
            public function __construct(
                private readonly TransportInterface $delegate,
                private readonly Closure $beforeSend,
                private readonly bool $smtp,
            ) {}

            public function send(RawMessage $message, ?Envelope $envelope = null): ?TransportReceipt
            {
                if ($this->smtp && $this->delegate instanceof EsmtpTransport) {
                    // Connection and handshake failures here precede any message handoff.
                    $this->delegate->start();
                }

                return ($this->beforeSend)() ? $this->delegate->send($message, $envelope) : null;
            }

            public function __toString(): string
            {
                return (string) $this->delegate;
            }
        });

        return $mailer;
    }
}
