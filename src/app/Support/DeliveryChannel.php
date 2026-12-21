<?php

namespace App\Support;

use App\Enums\IntakeEmail;
use App\Exceptions\IntakeNotifyAddressMissing;
use Closure;
use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Throwable;

final readonly class DeliveryChannel
{
    /**
     * @param  Closure(Throwable): bool  $isPermanent
     */
    private function __construct(
        public string $sentColumn,
        public string $errorColumn,
        public string $logLevel,
        public string $failureMessage,
        private Closure $isPermanent,
    ) {}

    public static function forEmail(IntakeEmail $email): self
    {
        return new self(
            sentColumn: $email->sentAtColumn(),
            errorColumn: $email->errorColumn(),
            logLevel: $email->failureLogLevel(),
            failureMessage: $email->failureMessage(),
            // Missing address, bad mailer config, malformed recipient or SMTP 5xx.
            isPermanent: static fn (Throwable $e) => $e instanceof IntakeNotifyAddressMissing
                || $e instanceof InvalidArgumentException
                || ($e instanceof TransportException && $e->getCode() >= 500 && $e->getCode() < 600),
        );
    }

    public static function tracker(): self
    {
        return new self(
            sentColumn: 'tracker_sent_at',
            errorColumn: 'tracker_error',
            logLevel: 'warning',
            failureMessage: 'tracker push failed',
            // A 4xx rejects this payload for good, except 408 and 429, which ask
            // the client to come back later.
            isPermanent: static fn (Throwable $e) => $e instanceof RequestException
                && $e->response->clientError()
                && ! in_array($e->response->status(), [408, 429], true),
        );
    }

    public function isPermanent(Throwable $e): bool
    {
        return ($this->isPermanent)($e);
    }
}
