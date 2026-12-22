<?php

declare(strict_types=1);

namespace App\Services\Assistant\Values;

/**
 * The transitions of the review state machine — also the vocabulary of the
 * data-less `POST …/transitions/{transition}` routes and of who may trigger
 * them (reviewers everything but the author's cancel).
 */
enum AssistantReviewTransition: string
{
    /** A reviewer takes an open submission into review. */
    case OPEN = 'open';

    case APPROVE = 'approve';

    case DENY = 'deny';

    /** The author withdraws a submission no reviewer has picked up yet. */
    case CANCEL = 'cancel';

    /** A reviewer takes an approval back while its release is still prepared. */
    case ABORT = 'abort';

    /**
     * The transition names in declaration order: the route constraint's pattern.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
