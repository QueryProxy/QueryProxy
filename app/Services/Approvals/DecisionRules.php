<?php

namespace App\Services\Approvals;

use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * The decision rules every approval flow shares (ADR-008, ADR-010), so a query
 * request and a migration run are held to exactly the same ones:
 *
 *  - an approval is an override when the reviewer is not a DBA of the team (an
 *    admin stepping in) or is approving their own request;
 *  - every override needs a non-empty reason of bounded length, whatever the
 *    channel;
 *  - a decision lands only while the subject is still pending: callers claim it
 *    with a conditional UPDATE and report a lost race with alreadyDecided().
 *
 * Stateless on purpose: the services that use it keep their own constructors.
 */
final class DecisionRules
{
    public const MAX_REASON_LENGTH = 1000;

    /**
     * @param  int  $ownerId  the user who filed the request or run
     */
    public static function isOverride(Team $team, int $ownerId, User $reviewer): bool
    {
        return ! $reviewer->isDbaIn($team) || $ownerId === $reviewer->id;
    }

    /**
     * The trimmed reason of an approval. An override without one is refused
     * before anything changes.
     *
     * @throws ValidationException
     */
    public static function approvalReason(bool $isOverride, ?string $reason): string
    {
        $reason = trim((string) $reason);

        if (! $isOverride) {
            return $reason;
        }

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'An override needs a reason.',
            ]);
        }

        return self::assertReasonLength($reason);
    }

    /**
     * The trimmed reason of a rejection, which may be empty but not unbounded.
     *
     * @throws ValidationException
     */
    public static function rejectionReason(?string $reason): string
    {
        return self::assertReasonLength(trim((string) $reason));
    }

    /** What a decision that lost the race to another decision reports. */
    public static function alreadyDecided(string $subject = 'request'): AuthorizationException
    {
        return new AuthorizationException("This {$subject} has already been decided.");
    }

    private static function assertReasonLength(string $reason): string
    {
        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw ValidationException::withMessages([
                'reason' => 'The reason may not be longer than '.self::MAX_REASON_LENGTH.' characters.',
            ]);
        }

        return $reason;
    }
}
