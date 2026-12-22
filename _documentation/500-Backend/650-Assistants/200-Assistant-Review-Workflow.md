---
sidebar_position: 2
---

# Assistant Review Workflow

Public visibility of an assistant is an editorial decision. This page describes the workflow that enforces it: an assistant's content lives in rows of which only the **draft** is editable, a submission locks that draft until it is decided, and content goes live through one asynchronous release pipeline — after an organization admin's approval for a public stage, directly for the private one.

| Collaborator | Responsibility |
|---|---|
| `App\Services\Assistant\AssistantService` | The identity's release actions: `release()`, `unpublish()`, `abortRelease()` |
| `App\Services\Assistant\AssistantReviewService` | The review transitions and their side effects |
| `App\Services\Assistant\AssistantReleasePipeline` | `start()`, `swap()`, `abort()` — the approved row's way to becoming the release row |
| `App\Services\Assistant\AssistantDraftService` | Creating and discarding drafts, the derived draft lock, the row-state guard every content write shares |
| `App\Services\AssistantKnowledge\Jobs\MonitorAssistantReleaseIngestion` | The pipeline's completion signal: swaps once every file of the approved row is ingested |
| `App\Services\Assistant\AssistantSubmissionBlockService` | Blocking and unblocking users |

## The row model

The `assistants` table holds the **identity**: handle, creator, organization, shares. Its content lives in `assistant_versions`, one row per state:

| Column | Meaning |
|---|---|
| `release_state` | `draft` (editable), `approved` (in the pipeline), `release` (live) |
| `release_stage` | How far the row is visible: `draft` on the draft row, then `private`, `organizational`, `federated` |
| `version` | Rolling counter; a swap sets it to `max + 1` on the draft and the release row |
| `release_note` | The author's note, stored on the draft at submission and shown to the reviewers |
| `published_at` | Set when the row goes live |
| `warning` | The author's warning, shown to everyone who uses the assistant |
| content | `name`, prompts and descriptions, model and sampling parameters, capabilities, category |

A unique index on `(assistant_id, release_state)` allows at most one draft, one approved and one release row per assistant; a duplicate insert fails loudly. The children of a row — setting values, starter prompts, avatar, tags, tools, knowledge files — belong to that row and are cloned with it.

Which row takes which write:

- **Draft**: its content and children, by the draft-edit tier (the creator, an admin of the assistant's organization, or a sharee with the edit grant).
- **Approved**: nothing. What the reviewer approved is what goes live.
- **Release**: `warning` only, by the author or an organization admin — no review round. Every other write to a live release answers 422.

## The draft lock

The lock is derived, never stored. `AssistantRepository::draftLockReason()` answers:

- `review_pending` — an `open` or `in_progress` review sits on the assistant.
- `release_in_preparation` — an approved row exists.

Every draft write path calls `AssistantDraftService::assertDraftUnlocked()` first, and every write to a row's children goes through `assertChildrenWritable()`, which also refuses non-draft rows. A refused write answers 422 naming the reason. The identity exposes the same state as `draft_locked` and `lock_reason`.

The **handle** has one lock more. It is writable while the assistant drafts — by the creator or an edit-granted sharee; the identity `PATCH` carries nothing else — and refused with `review_pending`, `release_in_preparation` or `released`. From the first release row on, whatever its stage, the handle never changes: chats and links address the assistant by it.

## Life of a submission

```mermaid
sequenceDiagram
    participant C as Creator
    participant A as AssistantService
    participant D as Draft row
    participant R as Review row
    participant P as Release pipeline
    participant Ad as Org admin

    C->>A: edits content
    A->>D: only the draft row is written
    C->>A: POST actions/release (stage, note)
    A->>D: release_note
    alt public target (organizational, federated)
        A->>R: status = open, requested stage recorded
        Note over D,R: the draft is locked while the review is open or in progress
        Ad->>R: transitions/open, then approve or deny
        opt denied
            R->>D: unlocked, the live release is untouched
        end
        opt approved
            R->>P: start with the submitted row
            P->>P: files copied and ingested
            P->>D: swap, then unlocked
        end
    else private target
        A->>P: start with the draft row, no review
        P->>P: the same pipeline
        P->>D: swap, then unlocked
    end
```

`AssistantService::release()` validates in this order and stops at the first failure: the author is not blocked (403 with the stored reason), the draft is unlocked (422), a draft row exists (422), and a private target does not sit under a live public release (422, see [Stage rules](#stage-rules)). Then it stores the note on the draft and branches:

- **Public target** creates the review row: `status = open`, `requested_release_stage`, `submitted_at`, and `assistant_version_id` pointing at the draft row. The live release is not touched.
- **Private target** calls `AssistantReleasePipeline::start()` directly. No review row exists.

The response refetches the identity and names the outcome in `meta`: `review` for a public target, `pending_release` for a private one.

## Stage rules

- **Going public is a review.** A target of `organizational` or `federated` always opens a review, whatever the assistant's current stage. There is no way around the approval.
- **A private target never replaces a public release.** It is accepted only while the assistant has no release row or a private one. Under a live `organizational` or `federated` release it answers 422 (`AssistantReleaseDemotionException`): the private version would take the assistant out of the store, and that is unpublish's job. The option returns once the release is unpublished. *This is an interim rule; whether an author may keep a private version next to a public one is an open product question.*
- **Unpublish is the only demotion.** `POST /assistants/{id}/actions/unpublish` — an admin of the assistant's organization — lowers the live release row's stage to `private`. The row, its content, the draft and every review stay as they are; the optional note travels with the event. The assistant leaves the store and stays usable for its author, the organization's admins and its sharees. Without a release row the action answers 422.
- **Published releases are never removed.** The only removal is `DELETE /assistants/{id}` by the creator: the whole assistant, with its content rows, stored files and knowledge-base documents.

A denial never changes a stage either: the live release keeps serving while the author reworks the draft.

## The review row

Every submission is one `assistant_reviews` row. History is append-only, so a resubmission is a new row. Besides the status a row carries the requested stage, the submission and review timestamps, the reviewer, the row that was submitted, and the reviewer's `message`.

Decisions are transitions — `POST /assistant-reviews/{id}/transitions/{transition}`, run by `AssistantReviewStateMachine` — by the admins of the assistant's organization. An illegal transition answers 422, an unknown name 404:

| Transition | From → to | Who | Effect |
|---|---|---|---|
| `open` | `open` → `in_progress` | organization admin | records the reviewer |
| `approve` | `in_progress` → `approved` | organization admin | starts the pipeline from the submitted row at the requested stage; the review now points at the approved row |
| `deny` | `in_progress` → `denied` | organization admin | requires a `message` (422 without); unlocks the draft, the live release is untouched |
| `cancel` | `open` → `canceled` | the author | withdraws the submission; unlocks the draft |
| `abort` | `approved` → `in_progress` | organization admin | retracts an approval whose release is not live yet: deletes the approved row, the draft stays locked |

`message` is the only writable field of a review (`PATCH /assistant-reviews/{id}`), and only while it is `in_progress`.

The `abort` is the reviewer's way to take back an approval. It works only while the approved row in preparation is the one this review approved; once the release is live, a prepared row belongs to a later submission and is not this review's to take back (422). The author has no public abort — a stuck public pipeline is the organization admin's to stop. Abort never ends a submission: denial is the only rejection, and it is appealable.

`GET /assistant-reviews` lists the signed-in user's own submissions, those of the organizations they administer, and those of assistants shared with them under the edit grant. `GET /assistant-reviews/actions/permissions` answers whether the user may decide reviews at all (an admin of at least one organization). It drives UI visibility only; the per-review policy remains the boundary.

## The release pipeline

Both paths run the same pipeline, `AssistantReleasePipeline`:

1. **`start()`** clones the submitted row into the **approved** row — content, target stage and note — and its children. After commit, `CopyAssistantFilesOnReleaseApproval` copies the knowledge files: the release gets copies, the draft keeps its originals.
2. **Ingestion.** `IngestApprovedFiles` starts `MonitorAssistantReleaseIngestion`, which looks at every file of the approved row every ten seconds. Once each is ingested or skipped, it runs the swap. A failed file is queued again with a growing delay (30 seconds up to 15 minutes), so a fixed server-side problem recovers on its own. The job has no attempt limit — the approved row's existence bounds it, and abort is the human way out. With `HAWKI_RAG_ENABLED` off the monitor waits only for the file copies.
3. **`swap()`** runs in one transaction: the old release row is deleted (cascade), the approved row becomes the release row, `published_at` is set, and `version` moves to `max + 1` on the draft and the release row. Until this moment every chat serves the old release.

**`abort()`** is the private path's stop: `POST /assistants/{id}/actions/abort-release`, by the author or an organization admin, deletes the approved row, which unlocks the draft. Without an approved row it answers 422, and so it does when an approved review gates the release — that is the reviewer's `abort` transition instead.

## Drafts next to a release

A swap leaves the draft row in place next to the new release row, so the author can keep editing; an edit never reaches the live release.

- `DELETE /assistant-versions/{draftId}` discards a draft. Only draft rows, only while unlocked — otherwise 422.
- `POST /assistant-versions`, naming the identity in its `assistant` relationship, creates the next draft: a copy of the release row (files included) when one exists, an empty one otherwise. An existing unlocked draft is replaced.

## Chats and conversations

Ordinary chats and the OpenAI-compatible responses endpoint address an assistant by its handle and always resolve its **release** row. An assistant without one is not chattable yet (422, "The requested assistant has not been released yet."), and conversations bind the handle the same way. The builder's test chat addresses the draft row by id (`assistant_version`) instead, so the creator talks to what they are editing.

## Remix

`POST /assistants/{id}/actions/remix` needs `allow_remix` on the live release row and visibility of the assistant. It creates a new identity whose draft is cloned from the release row; knowledge files are not remixed.

## Submission blocks

An organization admin can block a user from creating assistants and submitting releases. Each user belongs to exactly one organization, so the admin of that organization sets and lifts the block:

- `POST /assistant-submission-blocks/actions/block` with `userId` and a `reason` sets or re-activates the block; `actions/unblock` lifts it. The row stays as the audit trail with `lifted_at` set; nothing to lift answers 204.
- A blocked user's `actions/release` and assistant creation answer 403 with the stored reason. Editing existing drafts stays possible.
- `GET /assistant-submission-blocks` shows a user their own block, and an organization admin the blocks of the users they administer.

## Events

Every event is dispatched after its transaction commits.

| Event | Dispatched when |
|---|---|
| `AssistantReviewSubmittedEvent` | a public target opened a review |
| `AssistantReviewOpenedEvent`, `AssistantReviewApprovedEvent`, `AssistantReviewDeniedEvent`, `AssistantReviewCanceledEvent` | the matching transition |
| `AssistantReleasePipelineStartedEvent` | the approved row exists — copies the files and starts the ingestion monitor |
| `AssistantReleasePublishedEvent` | the swap made the approved row live |
| `AssistantReleaseAbortedEvent` | an abort deleted the approved row |
| `AssistantReleaseStageChangedEvent` | unpublish lowered a stage; carries the old stage, the new one and the note |
| `AssistantDraftCreatedEvent`, `AssistantDraftDiscardedEvent` | a draft was created or discarded; creation copies the release row's files |
| `AssistantSubmissionBlockedEvent`, `AssistantSubmissionUnblockedEvent` | a block was set or lifted |

## Endpoint surface

All under `/api/hawki/v1`.

| Endpoint | Purpose |
|---|---|
| `POST /assistants/{id}/actions/release` | Creator. `release_stage` (`private`, `organizational`, `federated`) and an optional `note` of at most 2000 characters. Public target → review row; private target → pipeline start |
| `POST /assistants/{id}/actions/unpublish` | Organization admin. Lowers the live release to `private` — the only demotion |
| `POST /assistants/{id}/actions/abort-release` | Author or organization admin. Stops a private release in preparation |
| `POST /assistant-versions` | Creates the identity's draft |
| `PATCH /assistant-versions/{id}` | Draft content; on a live release `warning` only |
| `DELETE /assistant-versions/{draftId}` | Discards a draft |
| `PATCH /assistant-reviews/{id}` | The reviewer's `message`, while `in_progress` |
| `POST /assistant-reviews/{id}/transitions/{transition}` | `open`, `approve`, `deny`, `cancel`, `abort` |
| `GET /assistant-reviews?filter[status]=…` | The review queue, scoped to the signed-in user |
| `GET /assistant-reviews/actions/permissions` | Whether the user may decide reviews at all |
| `POST /assistant-submission-blocks/actions/block`, `POST /assistant-submission-blocks/actions/unblock` | Sets and lifts a user's block |
