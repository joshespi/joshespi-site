<?php

namespace App\Models;

use App\Enums\IntakeEmail;
use App\Enums\IntakeStatus;
use App\Exceptions\IntakeNotifyAddressMissing;
use App\Exceptions\PermanentDeliveryFailure;
use App\Mail\IntakeConfirmation;
use App\Mail\IntakeNotification;
use Database\Factories\IntakeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Throwable;

class Intake extends Model
{
    /** @use HasFactory<IntakeFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'email',
        'url',
        'service',
        'budget',
        'timeline',
        'message',
        'details',
        'status',
    ];

    protected $attributes = [
        'status' => 'new',
    ];

    /** What recordAttempt() last threw, so succeeds() can tell it from anything unexpected. */
    private ?Throwable $recordedFailure = null;

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'status' => IntakeStatus::class,
            'notification_sent_at' => 'datetime',
            'confirmation_sent_at' => 'datetime',
            'tracker_sent_at' => 'datetime',
        ];
    }

    public function notes(): HasMany
    {
        return $this->hasMany(IntakeNote::class)->latest('id');
    }

    /**
     * Intakes with an email that never went out. Spam is left out: its
     * confirmation usually bounces forever, and nobody wants it retried.
     * isUndelivered() is the same rule for a single row.
     */
    public function scopeUndelivered(Builder $query): void
    {
        $query->where('status', '!=', IntakeStatus::Spam)
            ->where(function (Builder $q) {
                foreach (IntakeEmail::cases() as $email) {
                    $q->orWhereNull($email->sentAtColumn());
                }
            });
    }

    /** Intakes the tracker has not received. Spam is left out, as in scopeUndelivered(). */
    public function scopeUntracked(Builder $query): void
    {
        $query->where('status', '!=', IntakeStatus::Spam)->whereNull('tracker_sent_at');
    }

    public function isUndelivered(): bool
    {
        return $this->status !== IntakeStatus::Spam
            && collect(IntakeEmail::cases())->contains(fn (IntakeEmail $email) => ! $this->wasSent($email));
    }

    public function sentAt(IntakeEmail $email): ?Carbon
    {
        return $this->{$email->sentAtColumn()};
    }

    public function wasSent(IntakeEmail $email): bool
    {
        return $this->sentAt($email) !== null;
    }

    public function wasTracked(): bool
    {
        return $this->tracker_sent_at !== null;
    }

    public function emailError(IntakeEmail $email): ?string
    {
        return $this->{$email->errorColumn()};
    }

    /** The site URL as a link target, or null when it isn't a plain web URL. */
    public function safeUrl(): ?string
    {
        // Free text from a stranger. Anything but http(s) — javascript: above
        // all — must never reach an href.
        return Str::isUrl($this->url, ['http', 'https']) ? $this->url : null;
    }

    /**
     * Send one of the two emails and record how it went on the row, which is
     * what intake:resend and the admin page work from. A failure is recorded,
     * then rethrown so the queued job can decide on a retry.
     */
    public function deliver(IntakeEmail $email): void
    {
        // A client's receipt bouncing off a typo'd address is routine; my
        // own notification failing means a lead I might not know about.
        $this->recordAttempt(
            sentColumn: $email->sentAtColumn(),
            errorColumn: $email->errorColumn(),
            logLevel: $email === IntakeEmail::Notification ? 'error' : 'warning',
            failureMessage: "{$email->value} email failed",
            send: fn () => match ($email) {
                IntakeEmail::Notification => Mail::to($this->notifyAddress())->send(new IntakeNotification($this)),
                IntakeEmail::Confirmation => Mail::to($this->email)->send(new IntakeConfirmation($this)),
            },
            // No notify address, bad mailer config or a malformed recipient
            // (InvalidArgumentException), or an SMTP 5xx rejection.
            isPermanent: static fn (Throwable $e) => $e instanceof IntakeNotifyAddressMissing
                || $e instanceof InvalidArgumentException
                || ($e instanceof TransportException && $e->getCode() >= 500 && $e->getCode() < 600),
        );
    }

    /**
     * deliver(), but a failure returns false instead of throwing, so a dead
     * relay never becomes an error page. The error is already on the row.
     */
    public function tryDeliver(IntakeEmail $email): bool
    {
        return $this->succeeds(fn () => $this->deliver($email));
    }

    public static function trackerConfigured(): bool
    {
        return filled(config('services.tracker.url')) && filled(config('services.tracker.token'));
    }

    /**
     * The tracker de-duplicates on external_id, so retrying after a lost
     * response is safe. Does nothing when the tracker is not configured; a
     * failure is recorded on the row, then rethrown.
     */
    public function pushToTracker(): void
    {
        if (! self::trackerConfigured()) {
            return;
        }

        $this->recordAttempt(
            sentColumn: 'tracker_sent_at',
            errorColumn: 'tracker_error',
            logLevel: 'warning',
            failureMessage: 'tracker push failed',
            send: fn () => Http::withToken(config('services.tracker.token'))
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout(5)
                ->post(rtrim(config('services.tracker.url'), '/').'/api/v1/intakes', [
                    'external_id' => 'joshespi-site-'.$this->id,
                    'name' => $this->name,
                    'email' => $this->email,
                    'url' => $this->url,
                    'service' => $this->service,
                    'budget' => $this->budget,
                    'timeline' => $this->timeline,
                    'message' => $this->message,
                    'details' => $this->details ?: null,
                ])
                ->throw(),
            // A 4xx rejects this payload for good, except 408 and 429, which ask
            // the client to come back later.
            isPermanent: static fn (Throwable $e) => $e instanceof RequestException
                && $e->response->clientError()
                && ! in_array($e->response->status(), [408, 429], true),
        );
    }

    /**
     * pushToTracker(), but false instead of a throw. Also false when the
     * tracker is not configured.
     */
    public function tryPushToTracker(): bool
    {
        if (! self::trackerConfigured()) {
            return false;
        }

        return $this->succeeds(fn () => $this->pushToTracker());
    }

    /**
     * Run $attempt and report whether it finished without throwing. A delivery
     * failure was already logged and saved on the row by recordAttempt(); any
     * other throwable (the row's own save failing, say) is reported here, so
     * it isn't lost behind a plain false.
     */
    private function succeeds(callable $attempt): bool
    {
        try {
            $attempt();

            return true;
        } catch (Throwable $e) {
            if ($e !== $this->recordedFailure) {
                report($e);
            }

            return false;
        }
    }

    private function recordAttempt(
        string $sentColumn,
        string $errorColumn,
        string $logLevel,
        string $failureMessage,
        callable $send,
        callable $isPermanent,
    ): void {
        try {
            $send();
        } catch (Throwable $e) {
            Log::log($logLevel, "Intake #{$this->id}: {$failureMessage}", ['error' => $e->getMessage()]);
            $this->forceFill([$errorColumn => Str::limit($e->getMessage(), 1000)])->save();

            throw $this->recordedFailure = $isPermanent($e) ? new PermanentDeliveryFailure($e) : $e;
        }

        $this->forceFill([$sentColumn => now(), $errorColumn => null])->save();
    }

    private function notifyAddress(): string
    {
        return config('mail.intake_notify_address') ?: throw new IntakeNotifyAddressMissing;
    }
}
