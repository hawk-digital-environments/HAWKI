# Assistant Versioning & Review — Implementation Context & Plan

> **Branch:** `feature/lernki/assistants` (base commit `fdbbf16c`)
> **Design Source:** `/home/slave/proj/hawk-ixdlab-docs/hawki/ideas/plans/assistant-versioning-and-review/` (commits `ba465877`, `fe78bb9f`)
> **Workflow:** Each stage below is planned in detail right before execution. Before executing a stage, re-read and validate the referenced design documents (including `.example.md` files) against the current codebase, and ensure all listed tests exist or are rewritten and passing.

---

## Core Context & Non-Negotiable Rules

1. **Identity vs. Content split:** `assistants` holds identity (`id`, `handle`, `creator_id`, `organization_id`, `remixed_*`, timestamps). `assistant_versions` holds content rows (`release_state`: `draft` | `approved` | `release`), enforced by unique `(assistant_id, release_state)`. No `live_assistant_version_id` or lock column.
2. **Draft-only editing & live stability:** Draft is the only editable surface. Editing never unpublishes or alters the live `release` row.
3. **Derived draft lock:** Locked iff an `open`/`in_progress` review exists OR an `approved` content row exists (`AssistantRepository::isDraftLocked()`).
4. **Standalone state machine component:** `app/Services/System/StateMachines/` (`@api`, never `final`, zero assistant imports, no external package). Both `AssistantReviewStateMachine` and `AssistantReleaseStateMachine` live in `app/Services/Assistant/StateMachines/`.
5. **Unified async release pipeline:** Both public (after review approval) and private (directly on submission) releases run the same pipeline: create `approved` row → copy files → ingest into `{rag.dataset_prefix}{assistantId}-{versionRowId}` → polling monitor confirms all attachments `ingested`/`skipped` → atomic swap (`delete old release`, `approved → release`, `published_at`, sync rolling `version = max + 1` on draft + release).
6. **Abort semantics (R-1):** Public abort = reviewer `POST /assistant-reviews/{id}/transitions/abort` (`approved → in_progress`, deletes approved row, draft stays locked). Private abort = author/org-admin `POST /assistants/{id}/actions/abort-release` (deletes approved row, unlocks draft). Denial is always two requests (`PATCH message`, then `POST transitions/deny`) and is always appealable (fresh review row).
7. **Deployed data (`origin/lernki/prod`):** Fresh installs use the reworked `2026_08_28_000001_create_assistants.php` (folding 7 stacked migrations). Deployed installs run one guarded, idempotent transform migration (`2026_12_12_100000_migrate_assistants_to_identity_and_content_rows.php`) + `php artisan hawki:assistants:requeue-rag`.
8. **Dependency direction:** `AssistantKnowledge → Assistant`. The Assistant slice never imports RAG or AssistantKnowledge classes.
9. **Authorization:** Do **not** add `authorizable(): false` to assistant schemas. Policy authorization stays active.
10. **Tooling:** Always use `bin/env` (`bin/env artisan ...`, `bin/env test php stan`, `bin/env test php unit`, `bin/env test php feature`, `bin/env test php all`, `bin/env npm run test:assistants`). **Never run `php-cs-fixer`.**
11. **No `DB` facade in services:** Wrap database transactions and `afterCommit` hooks via repository methods (`$repository->transaction(...)` / `$repository->afterCommit(...)`).

---

## Validation Findings & Watchouts (Verified on `feature/lernki/assistants`)

- **Confirmed:** Laravel 13.23, `laravel-json-api/laravel` 5.3, PHP 8.3; all 8 assistant migrations, 13 models, 4 listeners to delete, `RagIngesterInterface` (5 methods, no rename/delete), `IngestAttachmentToRag` (10 s poll, `StoredFileMissing` → `SKIPPED`), and `origin/lernki/prod` deployed state (5 migrations, byte-identical create migration, no `capabilities` column, identical 8 categories & 3 settings).
- **Watchout 1 — Cross-plugin import:** `resources/js/plugins/admin/AdminSidebar.svelte:13` directly imports `currentReview` from `$plugins/assistants/admin/contexts/reviewDetailContext.svelte.js`. Keep compatible or update in lockstep in Phase 1.7.
- **Watchout 2 — Removed seeders:** `AssistantCategorySeeder` and `AssistantSettingSeeder` were already removed on `feature/lernki/assistants` (replaced by `2026_11_25_*` migrations). Share the default category/setting arrays directly between the reworked create migration and the transform migration.
- **Watchout 3 — `ExitDraftDialog.svelte`:** Currently has `'draft'` (deletes whole assistant when `ownsDraftRecord`) and `'changes'` (reverts session edits). Phase 1.7 must cleanly distinguish "draft-only assistant" vs. "draft next to a live release".
- **Watchout 4 — `createEmptyAssistant`:** Lives in `resources/js/plugins/assistants/api/schemas/resources/assistants.schema.ts:372`, not `assistantsClient.ts`.
- **Watchout 5 — MySQL DDL rehearsal (1.8.2):** Run against a local MySQL copy of a `lernki/prod` dump right after Phase 1.1.2/1.1.3 — SQLite tests cannot catch MySQL FK/composite-unique drop ordering.

---

## Implementation Stages

### Stage 1.1 — Schema Rework & Transform Migration
- **Status:** `[x] Complete`
- **Design docs to validate:**
  - `04-01-data-model.md`
  - `04-01-data-model.example.md`
  - `01-01-contracts-and-stability.md`
  - `07-open-questions.md` (P-4, P-10, P-11)
- **Scope:**
  - Rework `database/migrations/2026_08_28_000001_create_assistants.php` (identity slim-down, content rows on `assistant_versions` with unique `(assistant_id, release_state)`, append-only `assistant_reviews`, new `assistant_submission_blocks`, `assistant_review_flags`, `assistant_review_flag_comments`, re-pointed not-null cascading content children, folded share links / `ai_convs.assistant_handle` / default categories & settings). Delete the 7 stacked migrations.
  - Write guarded, idempotent transform migration `database/migrations/2026_12_12_100000_migrate_assistants_to_identity_and_content_rows.php` (backup tables, per-step guards, orphan cleanup, child re-pointing, RAG reset, guarded new tables & default inserts, count assertions, backup cleanup).
  - Rework models in `app/Models/Assistants/` + add `AssistantSubmissionBlock`, `AssistantReviewFlag`, `AssistantReviewFlagComment`.
  - Add `AssistantReleaseState`; rework `AssistantReviewStatus` (`open`, `in_progress`, `approved`, `denied`, `canceled`).
  - Rework `AssistantFactory`, `AssistantSeeder`, `AssistantObserver`; verify `RagToolSeeder`.
- **Tests to create / rewrite:**
  - **New:** Transform migration tests (following `tests/Feature/RegistrationMigrationsTest.php`): fresh-install no-op, deployed-shape catch-up (`lernki/prod` schema + representative rows), orphan cleanup, shared tags/settings composite uniques, `release_note` salvage, review-count guarantee, schema-equivalence check against fresh install, rerun resilience from hand-made intermediate states, second `up()` no-op.
  - **New:** Row-invariant feature test (duplicate `(assistant_id, release_state)` fails loudly; draft + release share rolling `version` between swaps).
- **Verification:** `bin/env artisan migrate:fresh --seed`, migration + row-invariant tests, `bin/env test php stan`, and **early MySQL rehearsal (1.8.2)** on a `lernki/prod` dump if available.

---

### Stage 1.2 — Standalone State Machine Component
- **Status:** `[x] Complete`
- **Design docs to validate:**
  - `04-02-state-machines.md`
  - `04-02-state-machines.example.md`
  - `01-01-contracts-and-stability.md` (`@api`, never `final`, error contract)
  - `07-open-questions.md` (P-1, P-8, R-1)
- **Scope:**
  - Implement `app/Services/System/StateMachines/StateMachineDefinition.php`, `Values/Transition.php`, `Exceptions/IllegalStateTransitionException.php` (zero assistant imports).
  - Declare `app/Services/Assistant/StateMachines/AssistantReviewStateMachine.php` and `AssistantReleaseStateMachine.php` with `throwsOnIllegal` domain exceptions.
- **Tests to create / rewrite:**
  - **New:** `tests/Unit/Services/System/StateMachines/` — every allowed transition, every illegal pair throws the mapped domain exception, `release` toggle is pipeline-internal, default states.
- **Verification:** State machine unit tests + `bin/env test php stan`.

---

### Stage 1.3 — Content Resolution Rework
- **Status:** `[x] Complete`
- **Design docs to validate:**
  - `04-06-content-resolution.md`
  - `01-01-contracts-and-stability.md` (`hawkiExtensions.assistant_handle` / `assistant_version`)
  - `07-open-questions.md` (P-6)
- **Scope:**
  - Rework `AssistantRepository` (`releaseRow`, `draftRow`, `approvedRow`, derived `isDraftLocked`, `maxVersion`, `syncVersion`, release-row visibility matrix).
  - Rework `AssistantRunComposer`, `AssistantPromptComposer`, `AgentTool` contract, `AgentToolRegistry`, and `RagKnowledgeAgentTool` to take `AssistantVersion`.
  - Register `hawkiExtensions.assistant_version`; rework `AssistantChatAgentFactory` (handle → release row; version id → draft row with draft-tier gate; reject both).
  - Rework chat/conversation/room/OpenAI-responses readers (`app/Services/Chat/…`, `AiConvSchema`, `RoomSchema`, `AiConvRepository`).
- **Tests to create / rewrite:**
  - **Rewrite:** `tests/Unit/Services/Assistant/AssistantRunComposerTest.php` (and related chat/composer tests) — live runs compose from release row and never retrieve approved/draft documents; test chat composes from draft row and uses draft dataset; both-keys request rejected with `422`.
- **Verification:** Focused unit/feature tests + `bin/env test php stan`.

---

### Stage 1.4 — Draft Lifecycle & File Copies
- **Status:** `[x] Complete`
- **Design docs to validate:**
  - `04-03-draft-review-and-block-services.md` (Draft lifecycle)
  - `04-04-release-pipeline.md` (File copies)
  - `01-01-contracts-and-stability.md` (`FileStorageService::copy()`)
  - `07-open-questions.md` (P-7, P-9)
- **Scope:**
  - Implement `AssistantDraftRepository` and `AssistantDraftService` (`createEmpty`, `createFromRelease`, `discard`) with transactions and derived-lock assertions.
  - Implement `FileStorageService::copy(StoredFileIdentifier $source, ?string $targetUuid = null): StoredFileIdentifier` on `AbstractFileStorage` (blob + `.meta.json` + `output/`).
  - Implement after-commit `CopyAssistantFilesOnDraftCreation` listener and row-by-row deletion cascade reusing existing attachment-deletion listeners.
- **Tests to create / rewrite:**
  - **New:** `tests/Unit/Services/Assistant/AssistantDraftServiceTest.php` — clones all children incl. starter prompts, resets `rag_*`, replacement cascades, blocked while review pending or approved row exists, discard only for `draft`.
  - **New:** `FileStorageService::copy()` unit test — preserves extension, `.meta.json`, `output/` extracts, supports explicit and generated target UUIDs.
- **Verification:** Draft & storage unit tests + `bin/env test php stan`.

---

### Stage 1.5 — Review Lifecycle, Release Pipeline, Unpublish & User Block
- **Status:** `[x] Complete`
- **Design docs to validate:**
  - `04-03-draft-review-and-block-services.md`
  - `04-04-release-pipeline.md`
  - `04-04-release-pipeline.example.md`
  - `07-open-questions.md` (R-1, P-2, P-3, P-4, P-11)
- **Scope:**
  - Rework `AssistantReviewService` (`open`, `cancel`, `deny`, `approve`, `abort`, `setWarning`) and `AssistantReviewRepository` (append-only; delete `updateOrCreateForAssistant`, `AssistantVersionService`, `AssistantReviewDecisionEntry`/`History`, and the 4 dead listeners).
  - Implement `AssistantReleasePipeline` (`start`, `swap`, `abort`).
  - Implement `App\Services\AssistantKnowledge\Values\RagDatasetId` and switch all 4 derivation sites (`RagIngestionService::ingestAttachment`, `removeAttachment`, `IngestAttachmentToRag::handle`, `RagKnowledgeAgentTool::toolTransferStrings`).
  - Implement `CopyAssistantFilesOnReleaseApproval`, `IngestApprovedFiles`, and `MonitorAssistantReleaseIngestion`.
  - Rework `AssistantService::release`, `remix`, and add `unpublish` and `abortRelease`.
  - Implement `AssistantSubmissionBlockService` + `AssistantSubmissionBlockRepository`.
  - Implement `php artisan hawki:assistants:requeue-rag`.
- **Tests to create / rewrite:**
  - **New / Rewrite:** Unit tests for `AssistantReleasePipeline` (entry, file copies only at entry, `swap()` counter sync draft-4/release-4 → 5, `abort()`, monitor retry/backoff with faked ingester), `AssistantReviewService` (all 5 transitions, `abort` returns to `in_progress` & keeps `reviewer_id` & `422` when no approved row, `deny` requires message & unlocks draft, resubmission is fresh row), `AssistantService` (public vs. private release, private `abortRelease` deflects on approved review, `unpublish` lowers stage only, block rejects create/submit), `AssistantSubmissionBlockService` (block/lift/re-block/`isBlocked`), and `hawki:assistants:requeue-rag`.
- **Verification:** Pipeline/review/service unit tests + `bin/env test php stan`.

---

### Stage 1.6 — JSON:API Surface, Policies, OpenAPI & Client Schema
- **Status:** `[x] Complete` — full PHP suite green (PHPStan, unit 2 779, feature 685), MySQL `migrate:fresh --seed` verified, JS 48/48.
- **Design docs validated:**
  - `04-05-json-api-surface.md` + `04-05-json-api-surface.example.md`
  - `04-06-content-resolution.md` (OpenAPI & client schema)
  - `01-01-contracts-and-stability.md` (no `authorizable(): false`, error contract)
  - `07-open-questions.md` (P-5)
- **Scope delivered:**
  - `assistants` = identity: `handle` (one write while null), computed `draft_locked` / `lock_reason` / `is_favorite`; relationships `draft`, `release`, `pending_release`, `reviews` (+ identity-level ones). Actions kept, plus `actions/unpublish` and `actions/abort-release`; `actions/rollback` removed.
  - `assistant-versions` = content rows (`AssistantVersionsController`: show / store / update / destroy + related + `ai_tools`/`assistant_tags` relationship writes). Draft guard runs in `updating()` → 422.
  - Children (`assistant-avatars`, `assistant-setting-values`, `assistant-user-prompts`) take the relationship **`assistant_version`**.
  - `assistant-reviews`: only `message` writable; decisions via `POST …/transitions/{open|approve|deny|cancel|abort}`.
  - New resource `assistant-submission-blocks` (scoped index, `actions/block`, `actions/unblock`).
  - Policies: `AssistantPolicy`, `AssistantVersionPolicy`, `AssistantReviewPolicy`, `AssistantSubmissionBlockPolicy`, child policies.
  - Domain exceptions map to HTTP: record conditions → 422 (`AssistantUnprocessableException`), block → 403 with the stored reason.
  - OpenAPI / client schema: static tables reworked; client schema gained a `transitions` inventory (review transitions).
  - Tests: `AssistantUpdateTest`, `AssistantReleaseTest`, `AssistantReviewTest`, `AssistantAttachmentTest`, `AssistantIncludeTest` rewritten; new `AssistantDraftTest`, `AssistantVersionPublishTest`, `AssistantUnpublishTest`, `AssistantAbortReleaseTest`, `AssistantWarningTest`, `AssistantSubmissionBlockTest`, `AssistantSeederTest`; `AssistantVersioningTest` (rollback/freeze/version journal) deleted — replaced by the lifecycle suites.
- **Plan gaps filled (plan-level decisions, revisitable):**
  1. Child → row relationship is named `assistant_version` (plan showed only the review precedent).
  2. Computed attributes are snake_case on the wire (`draft_locked`, `lock_reason`), matching every other attribute; the plan spelled them camelCase.
  3. `POST /assistant-versions` on an identity without a release row creates an **empty** draft (the plan only described "clone the release"), so an identity can never become unreachable after its only draft is discarded.
  4. `actions/release` answers with the refetched identity + `meta.review` (public) / `meta.pending_release` (private).
  5. Sending `status` on a review PATCH is an explicit 422 (the field left the schema, so field validation alone would drop it silently).
  6. A blank `warning` normalizes to `null`.
- **Bugs the new tests found and fixed:**
  - `AssistantVersionsController` lacked the `Destroy` / `FetchRelated` / `FetchRelationship` actions (500 on decline and on related GETs); relationship requests validated against the wrong rule set.
  - Discarding a non-draft row answered 403 from the policy — the "draft only" rule is a record condition (422), evaluated after the tier check.
  - A `null` handle cleared an already-set handle (the request rule alone did not catch it). Handles are now immutable on the one seam every write passes: `AssistantObserver::updating()`.
  - Remix copied `ai_tools` across organizations before the organization gate ran.
  - `POST /assistants?include=draft` answered with a stale null `draft` linkage.
  - Nested includes bypassed the privileged tier (`release.assistant_attachments`, `release.assistant_setting_values`, `release.ai_tools`, `release.reviews` readable by any viewer). Sensitive segments below a content row are now authorized against that row, and the index narrows for nested sensitive paths.
  - Blocked users got 403 on unrelated responses (e.g. editing a draft) because the policies **threw** during action-link serialization. Policies now deny (carrying the stored reason); they never throw.
  - Block index scoping looked for the admin's pivot on the blocked user's membership; it now intersects organizations.
  - Two content readers were missed in Stage 1.3: `OpenaiResponseRequest` (model policy) and `StorageProxyController` (file streaming now gated by the row's privileged `view`).
  - Transform migration on SQLite: the `assistants` rebuild cascaded into the freshly filled content rows when foreign keys were enforced; the migration now owns the FK state on SQLite. (MySQL alters in place — unaffected.)
  - `AssistantSeeder` collided with the factory's default release row.
- **Out-of-feature fixes required for the green gateway (all red on the base branch):**
  - `AssistantFactory` routes content attributes into a content row (default: one private release row; `bare()`, `draftOnly()`, `released()`, `withDraft()`).
  - `ClientSchemaTest`: 32 red → the client-schema endpoint throws under PHPUnit because `ServiceLocator` refuses container fallback in tests; the test now enables it for the resolved schemas.
  - OpenAPI tests (10 red): spec generation introspects the upload action's rules, which call the file-converter over HTTP — stubbed (`StubsFileStorageMimeTypes`). `/openapi.json` sits in the authenticated route group (since #502); the stale "is public" test was corrected to the real contract.
  - Five feature classes used `DatabaseTransactions` with `DB_DATABASE=:memory:` forced — every test got a fresh empty database. They use `RefreshDatabase` now.
  - `RegistrationSchema` and `SpaAuthFlowTest` purged the shared `sqlite` connection, discarding the database for every later test → isolated on their own connections.
  - `attachments.ai_conv_msg_id` stored generated column compared `'App\\Models\\AiConvMsg'`: MySQL unescapes it, SQLite does not → backslash-free comparison (`REPLACE(attachable_type, CHAR(92), '')`), identical semantics on both engines.
  - `ChatAgentAssistantPayloadTransformationTest` mocked the obsolete `AiModelRepository::findOneOrFail`; the app resolves through `ModelFinder`.
  - `AssistantVersioningMigrationTest` restores the shared schema in `tearDown()`.
- **Carried into Stage 1.7 (frontend):**
  - Draft id comes from `include=draft` (`data.relationships.draft.data.id`) or the store response.
  - Autosave → `PATCH /assistant-versions/{draftId}` (content + `assistant_tags` / `ai_tools` inline); handle → `PATCH /assistants/{id}` while null.
  - Builder states read `draft_locked` / `lock_reason` (`review_pending` | `release_in_preparation`), `reviews[].status`, and the block resource.
  - Denial = `PATCH {message}` then `POST transitions/deny`; decisions are in the client schema under `resources.assistant-reviews.transitions`.
  - There is **no filter for "draft next to no release"** (`filter[release_stage]=draft` matches nothing by design) — decide in Stage 1.7 whether the drafts page needs one.

---

### Stage 1.7 — Frontend Rework (`resources/js/plugins/assistants/`)
- **Status:** `[ ] Not started`
- **Design docs to validate:**
  - `04-07-frontend.md`
  - `04-05-json-api-surface.md` (wire contract)
  - `04-06-content-resolution.md` (test chat contract)
- **Scope:**
  - Rework clients, wire schemas (including **both** `AssistantReviewWireSchema` exports), and types (`Review.ts`, `Version.ts`, `ReleaseMode.ts`).
  - Rework `BuilderContext.svelte.ts` (draft-row autosave, session start, lock/block states, handle-while-null; delete dead `registerUnloadCleanup`).
  - Build shared publish dialog; rework exit dialog (3 decisions: Decline, Request review, Keep as private); remove entry consent dialog (`layout.svelte`).
  - Rework test chat (`chatStore.svelte.ts`: `hawkiExtensions.assistant_version`, flush autosave before stream, drop raw-fields fallback).
  - Rework publish page (`publish.svelte`, `PublishSummary.svelte`) and delete `versionTimeline/` + `AssistantDetail.svelte` versions block.
  - Rework admin review UI (`ReviewQueue`, `ReviewChanges` — drop rollback, `ReviewDecide`, `reviewDetailContext` — keep `AdminSidebar.svelte:13` compatible, add reviewer abort, unpublish, block management) and dashboard list pages; render release `warning` on store cards, detail page, and chat surface.
  - Update `resources/language/assistants_de_DE.json` and `assistants_en_US.json` (add new keys, delete dead keys).
- **Tests to create / rewrite:**
  - **New / Rewrite (`tests/js/assistants/`):** exit-dialog decisions, shared publish dialog, `testChat.test.ts` (`buildStreamRequestBody`), pipeline status & private abort, `reviewClient.test.ts` (transitions incl. `abort`, drop `rollbackAssistant`), block client, warning rendering.
- **Verification:** `bin/env npm run test:assistants` + manual builder/review smoke walk.

---

### Stage 1.8 — Full Verification (PR Gateway)
- **Status:** `[ ] Not started`
- **Design docs to validate:** `01-goal.md` (14 success criteria), `06-implementation-phases.md` (Phase 1.8)
- **Gateway check (required for clean PR — 100% green, no failing tests):**
  - `bin/env artisan migrate:fresh --seed`
  - `bin/env test php all` (full unit + feature + PHPStan — 0 failures, 0 errors)
  - `bin/env npm run test:assistants` (0 failures)
  - Confirm `01-goal.md` success criteria 1–14 are satisfied.

---

### Deferred: Phase 2 — Review Flags & Comments
- Tables (`assistant_review_flags`, `assistant_review_flag_comments`) ship in Stage 1.1; behavior, endpoints, approval guard, UI, and tests follow after Phase 1 is complete.
