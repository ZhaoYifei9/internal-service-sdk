<?php

declare(strict_types=1);

namespace Internal\ServiceSdk\DataMid;

use InvalidArgumentException;

/** @internal Shared checks before dispatch and at the raw HTTP boundary. */
final class ReportInput
{
    /** @param mixed $eventId */
    public static function validEventId($eventId): bool
    {
        // Match VARCHAR(64) characters without truncating or normalizing an idempotency key.
        return is_string($eventId) && preg_match('/\A(?!\s)(?!.*\s\z)[^\p{Cc}]{1,64}\z/u', $eventId) === 1;
    }

    /** @param mixed $eventId */
    public static function assertEventId($eventId): void
    {
        if (!self::validEventId($eventId)) {
            throw new InvalidArgumentException('Invalid data-mid event_id');
        }
    }

    /** @param array<int, array<string, mixed>> $events */
    public static function assertBatch(array $events): void
    {
        if ($events === []) {
            throw new InvalidArgumentException('Empty data-mid event batch');
        }

        foreach ($events as $index => $event) {
            if (!is_array($event) || empty($event['phone'])) {
                throw new InvalidArgumentException("Missing phone for batch event at index {$index}");
            }
            self::assertEventId($event['event_id'] ?? null);
        }
    }
}
