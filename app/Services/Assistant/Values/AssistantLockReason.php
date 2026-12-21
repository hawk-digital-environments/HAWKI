<?php

declare(strict_types=1);

namespace App\Services\Assistant\Values;

/**
 * Why an assistant is read-only right now. The two pipeline reasons freeze
 * the draft row (and with it the handle); a live release freezes the handle
 * for good.
 */
enum AssistantLockReason: string
{
    /** An open or in-progress review sits on the identity. */
    case REVIEW_PENDING = 'review_pending';

    /** An approved content row is going through the release pipeline. */
    case RELEASE_IN_PREPARATION = 'release_in_preparation';

    /** The identity has a live release; its handle never moves again. */
    case RELEASED = 'released';

    public function locksDraft(): bool
    {
        return self::RELEASED !== $this;
    }

    /**
     * The lock hydrated through the identity's or a row's lock counts
     * ({@see \App\Services\Assistant\Repositories\AssistantRepository::draftLockCountConstraints()}):
     * a pending review outranks a release in preparation.
     */
    public static function fromLockCounts(int $openReviewCount, int $approvedRowCount): ?self
    {
        if ($openReviewCount > 0) {
            return self::REVIEW_PENDING;
        }

        return $approvedRowCount > 0 ? self::RELEASE_IN_PREPARATION : null;
    }
}
