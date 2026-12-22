<?php

declare(strict_types=1);

namespace App\Services\Assistant\Observers;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantAttachment;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Services\Assistant\Exceptions\AssistantHandleLockedException;
use App\Services\Assistant\Repositories\AssistantOrganizationRepository;
use App\Services\Assistant\Repositories\AssistantRepository;
use Illuminate\Contracts\Auth\Factory as AuthFactory;

/**
 * Populates creator/organization on new assistants and cascades attachment
 * removal on delete. Extracted from the Assistant model so the model stays
 * a pure data descriptor.
 */
class AssistantObserver
{
    public function __construct(
        private readonly AuthFactory $auth,
        private readonly AssistantOrganizationRepository $organizationRepository,
        private readonly AssistantRepository $assistantRepository,
    ) {
    }

    public function creating(Assistant $assistant): void
    {
        if (null !== $assistant->creator_id) {
            return;
        }

        $user = $this->currentUser();

        if (null === $user) {
            return;
        }

        $assistant->creator_id = $user->id;
        $assistant->organization_id ??= $this->organizationRepository->getForUser($user)?->id;
    }

    /**
     * The model-level seam of the handle rule: no write path around the
     * JSON:API guard can move a frozen handle.
     */
    public function updating(Assistant $assistant): void
    {
        if (!$assistant->isDirty('handle')) {
            return;
        }

        $reason = $this->assistantRepository->handleLockReason((int) $assistant->getKey());

        if (null !== $reason) {
            throw AssistantHandleLockedException::forReason($reason);
        }
    }

    public function deleting(Assistant $assistant): void
    {
        // Cascade attachment deletion row by row across all content rows so
        // each AssistantAttachment delete fires its deleting listeners.
        $assistant->assistantVersions()->with('assistantAttachments')->get()
            ->each(static function (AssistantVersion $version): void {
                $version->assistantAttachments->each(
                    static fn (AssistantAttachment $attachment) => $attachment->delete(),
                );
            });
    }

    private function currentUser(): ?User
    {
        $user = $this->auth->guard()->user();

        return $user instanceof User ? $user : null;
    }
}
