<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\InvitationMailDeliveryStatus as Status;
use App\Enums\UserStatus;
use App\Mail\InvitationMail;
use App\Models\Invitation;
use App\Models\InvitationMailDelivery;
use App\Services\NotificationMailTransport;
use App\Services\NotificationSmtpTemporaryRejection;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

final class SendInvitationMailJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    private const RETRY_EXHAUSTED = 'retry_exhausted';

    public int $tries;

    public int $timeout;

    private string $owner;

    private static array $runningAttempts = [];

    public function __construct(public readonly string $invitationId)
    {
        $this->onConnection('database');
        $this->onQueue('invitation-mail');
        $this->tries = (int) config('notification_delivery.tries');
        $this->timeout = (int) config('notification_delivery.recipient_timeout');
        $this->owner = (string) Str::uuid();
    }

    public function backoff(): array
    {
        return config('notification_delivery.backoff');
    }

    public function handle(NotificationMailTransport $transport): void
    {
        $token = (string) Str::uuid();

        try {
            $claim = $this->claim($token);
        } catch (Throwable) {
            throw new RuntimeException('Could not acquire invitation mail delivery.');
        }

        if (is_int($claim)) {
            $this->releaseAfterLease($claim);

            return;
        }

        if ($claim === Status::Unknown) {
            $this->fail(new RuntimeException('Invitation mail delivery is unknown.'));

            return;
        }

        if ($claim !== Status::Preparing) {
            return;
        }

        self::$runningAttempts[$this->owner] = $token;
        $enteredTransport = false;
        $skipped = false;

        try {
            $invitation = $this->usableInvitation();
            if ($invitation === null) {
                $this->transition($token, Status::Preparing, Status::Skipped);

                return;
            }

            $sent = $transport->sendMailable(new InvitationMail($invitation), function () use ($token, &$enteredTransport, &$skipped): bool {
                $enteredTransport = $this->claimSend($token);
                $skipped = ! $enteredTransport;

                return $enteredTransport;
            });

            if ($skipped) {
                return;
            }

            if (! $sent || ! $this->transition($token, Status::Sending, Status::Sent)) {
                throw new RuntimeException('Invitation mail receipt could not be recorded.');
            }
        } catch (Throwable $failure) {
            $this->handleDeliveryFailure($token, $enteredTransport, $failure);
        } finally {
            unset(self::$runningAttempts[$this->owner]);
        }
    }

    private function claim(string $token): Status|int|null
    {
        return DB::transaction(function () use ($token): Status|int|null {
            $delivery = InvitationMailDelivery::query()->lockForUpdate()->find($this->invitationId);

            if ($delivery === null) {
                return null;
            }

            if (in_array($delivery->status, [Status::Preparing, Status::Sending], true)
                && $delivery->lease_expires_at?->isFuture()) {
                // Keep the original job available for reconciliation when a state update failed.
                return $delivery->job_owner === $this->owner ? $delivery->lease_expires_at->timestamp : null;
            }

            if ($delivery->status === Status::Sending) {
                $delivery->forceFill([
                    'status' => Status::Unknown,
                    'failure_reason' => 'lease_expired_sending',
                    'lease_expires_at' => null,
                ])->save();

                return Status::Unknown;
            }

            $retryableFailure = $delivery->status === Status::Failed && $delivery->failure_reason === self::RETRY_EXHAUSTED
                && $delivery->job_owner === $this->owner;

            if (! $retryableFailure && ! in_array($delivery->status, [Status::Pending, Status::Preparing], true)) {
                return null;
            }

            $delivery->forceFill([
                'status' => Status::Preparing,
                'failure_reason' => null,
                'attempt_token' => $token,
                'job_owner' => $this->owner,
                'lease_expires_at' => $this->leaseExpiration(),
            ])->save();

            return Status::Preparing;
        });
    }

    private function leaseExpiration(): CarbonInterface
    {
        $reservedAt = $this->job instanceof DatabaseJob ? $this->job->getJobRecord()->reserved_at : null;

        return now()->setTimestamp($reservedAt ?? now()->timestamp)
            ->addSeconds((int) config('queue.connections.database.retry_after'));
    }

    private function usableInvitation(): ?Invitation
    {
        $invitation = Invitation::query()->with('user')->find($this->invitationId);

        return $this->canSend($invitation) ? $invitation : null;
    }

    private function claimSend(string $token): bool
    {
        return DB::transaction(function () use ($token): bool {
            // Lock the invitation before changing the delivery state, then commit before handing off to SMTP.
            $invitation = Invitation::query()->with('user')->lockForUpdate()->find($this->invitationId);

            if (! $this->canSend($invitation)) {
                $this->transition($token, Status::Preparing, Status::Skipped);

                return false;
            }

            return $this->transition($token, Status::Preparing, Status::Sending);
        });
    }

    private function canSend(?Invitation $invitation): bool
    {
        return $invitation?->isUsable() && $invitation->user?->status === UserStatus::Invited
            && ! $invitation->user->trashed();
    }

    private function transition(string $token, Status $from, Status $to, ?string $reason = null): bool
    {
        $query = InvitationMailDelivery::query()->whereKey($this->invitationId)
            ->where('attempt_token', $token)->where('status', $from->value);
        $changes = ['status' => $to->value, 'failure_reason' => $reason];

        if ($to === Status::Sending) {
            $query->where('lease_expires_at', '>', now());
        } else {
            $changes['lease_expires_at'] = null;
        }

        if ($to === Status::Sent) {
            $changes['sent_at'] = now();
        }

        return $query->update($changes) === 1;
    }

    private function handleDeliveryFailure(string $token, bool $entered, Throwable $failure): void
    {
        $temporaryRejection = $failure instanceof NotificationSmtpTemporaryRejection;
        $smtpCode = (int) $failure->getCode();
        $retryable = $temporaryRejection || (! $entered && $failure instanceof TransportExceptionInterface
            && ($smtpCode === 0 || ($smtpCode >= 400 && $smtpCode < 500)));
        $from = $entered ? Status::Sending : Status::Preparing;
        $unknown = $entered && ! $temporaryRejection;

        if ($unknown) {
            $to = Status::Unknown;
            $reason = 'delivery_unknown';
        } elseif ($retryable && $this->attempts() < $this->tries) {
            $to = Status::Pending;
            $reason = 'temporary_transport_failure';
        } else {
            $to = Status::Failed;
            $reason = $retryable ? self::RETRY_EXHAUSTED : 'delivery_failed';
        }

        try {
            $updated = $this->transition($token, $from, $to, $reason);
        } catch (Throwable) {
            $this->releaseAfterLease($this->leaseExpiration()->timestamp);

            return;
        }

        if (! $updated) {
            $this->releaseAfterLease($this->leaseExpiration()->timestamp);

            return;
        }

        $safeFailure = new RuntimeException('Invitation mail delivery: '.$reason.'.');

        if ($to === Status::Pending) {
            throw $safeFailure;
        }

        $this->fail($safeFailure);
    }

    private function releaseAfterLease(int $expiresAt): void
    {
        try {
            $this->release(max(1, $expiresAt - now()->timestamp + 1));
        } catch (Throwable) {
            throw new RuntimeException('Could not defer invitation mail delivery reconciliation.');
        }
    }

    public function failed(?Throwable $failure): void
    {
        try {
            $owned = InvitationMailDelivery::query()->whereKey($this->invitationId)->where('job_owner', $this->owner);

            // A later worker can reconcile an expired reservation, but cannot close a live claim.
            $token = self::$runningAttempts[$this->owner] ?? null;
            $expired = clone $owned;
            if ($failure instanceof TimeoutExceededException && $token !== null) {
                $expired->where('attempt_token', $token);
            } else {
                $expired->where('lease_expires_at', '<=', now());
            }

            (clone $expired)->where('status', Status::Sending->value)->update([
                'status' => Status::Unknown->value,
                'failure_reason' => 'lease_expired_sending',
                'lease_expires_at' => null,
            ]);
            (clone $expired)->where('status', Status::Preparing->value)->update([
                'status' => Status::Failed->value,
                'failure_reason' => self::RETRY_EXHAUSTED,
                'lease_expires_at' => null,
            ]);
            InvitationMailDelivery::query()->whereKey($this->invitationId)->where('status', Status::Pending->value)
                ->where(fn ($query) => $query->whereNull('job_owner')->orWhere('job_owner', $this->owner))
                ->update([
                    'status' => Status::Failed->value,
                    'failure_reason' => self::RETRY_EXHAUSTED,
                    'job_owner' => $this->owner,
                ]);
        } catch (Throwable) {
            Log::warning('Could not finalize invitation mail delivery.', ['invitation_id' => $this->invitationId]);
        }
    }
}
