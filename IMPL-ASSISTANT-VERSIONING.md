# Assistant Versioning & Review — Implementation Context & Plan

> **Branch:** `feature/lernki/assistant-versioning` (base commit `fdbbf16c`)
> **Design Source:** `/home/slave/proj/hawk-ixdlab-docs/hawki/ideas/plans/assistant-versioning-and-review/` (commits `ba465877`, `fe78bb9f`, `3b62e79`)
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
12. **Handles lock at release, not on first write** (revised 2026-12-14, `3b62e79`): writable — repeatable, and `null` when emptied — while the identity has no review `open`/`in_progress`, no `approved` row and no `release` row; from then on every write is `422` with its cause (`review_pending`, `release_in_preparation`, `released`), permanent once a release row exists.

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
  - A `null` handle cleared an already-set handle (the request rule alone did not catch it). Handles were made immutable on the one seam every write passes: `AssistantObserver::updating()` — *superseded by Stage 1.9: the seam stays, the rule is "locks at release"*.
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
- **Status:** `[x] Complete` — `bin/env npm run check` clean (svelte-check + `tsc` app and tests), PHPStan clean (1,097 files), JS 101/101 (from 48), full PHP suite green (PHPStan, unit 2 779, feature 691), MySQL `migrate:fresh --seed` verified.
- **Design docs validated:**
  - `04-07-frontend.md`
  - `04-05-json-api-surface.md` (wire contract)
  - `04-06-content-resolution.md` (test chat contract)
- **Backend additions the frontend needed (small, tested):**
  - Include depth raised to what the builder reads: `AssistantSchema` 3 (`draft.assistant_setting_values.setting`), `AssistantVersionSchema` 2, `AssistantReviewSchema` 3 (`assistant_version.…`).
  - New `filter[is_draft_only]` (`AssistantDraftOnlyFilter` + `AssistantRepository::filterByDraftOnly`): the drafts page's "draft row and no release row", which `filter[release_stage]=draft` cannot express.
  - `filter[review_status]` now follows an identity's **newest** submission (`filterByReviewStatus`): under the append-only history the old "any row" match put a resubmitted assistant under both *Denied* and *Submitted* while its card showed the newest verdict.
  - Tests: `AssistantContentIncludeTest` (builder's draft read, a row's own nested includes, a review with identity + submitted row, the draft-only filter, the store's include set for a plain viewer) and the newest-submission filter test in `AssistantIndexTest`.
- **Scope delivered:**
  - **Types & wire:** one flat domain `Assistant` = identity + row metadata (`draft` / `release` / `pendingRelease`, `draftLocked`, `lockReason`, `reviews` + newest `review`, `warning`); its flat content is the **draft row's** when the draft was included (builder), else the **release row's** (store, detail). `AssistantVersion` (row descriptor, incl. `filesFailed`), `Review` with the new statuses. One canonical `assistant-reviews` schema file replaces the two same-named types; new per-resource files for `assistant-versions` and `assistant-submission-blocks`.
  - **Clients:** content PATCH → `updateAssistantVersion(draftRowId)`; identity PATCH = handle only; `requestAssistantRelease(id, stage, note)` answers with the mapped identity; `createDraft`, `discardDraft`, `setWarning`, `unpublishAssistant`, `abortRelease`, `postReviewTransition` / `cancelReview`, `updateReviewMessage`, block list / block / unblock. Avatars, prompts, settings and uploads address the draft row (`assistant_version`).
  - **Builder session (`BuilderContext.svelte.ts`):** autosave on the draft row; a released assistant gets its missing draft created on `edit()`; lock (`draftLocked` → content column `inert`, no saves, free step navigation); user block read from `assistant-submission-blocks`; `requestRelease(stage, note)`, `abortRelease()`, `cancelSubmission()`, `discardChanges()`; server-owned state taken over after every action and on session restore. Deleted: `registerUnloadCleanup()`, `revertToSessionOrigin()`, `getAssistantReview()`.
  - **Exit:** `builderExit.ts` (pure decision) + `ConfirmBuilderExit.svelte` / `ExitDraftDialog.svelte` — a draft next to a live release is always the three-way decision (decline / request review / keep as private); unreleased assistants keep keep-or-discard; entry consent dialog removed from `layout.svelte`.
  - **Shared `PublishDialog`** (stage + note): builder footer action, the exit dialog's *Request review*, the detail page's publish for unreleased assistants.
  - **Publish page:** row-state status tile (`builderReleaseState.ts`: draft / under review / in preparation / released / denied / withdrawn / blocked), submission timeline, denial message, pipeline state with abort for the author's **private** release, withdraw for an open submission.
  - **Test chat:** the builder addresses `hawkiExtensions.assistant_version` (its draft row) and flushes the autosave before a turn (`beforeSend`); the detail page still addresses the live release by handle.
  - **Dashboard:** detail page (publish via the dialog for unreleased assistants, org-admin unpublish, warning editor on the live release, row-driven review status, version tile from the release row); cards render the release `warning`; drafts page on `is_draft_only`; private and *My submissions* include `reviews`; `versionTimeline/` deleted.
  - **Admin review:** the detail is one **submission** (`/:reviewId`; `currentReview.reviewId`, `plugins/admin/AdminSidebar.svelte` updated in lockstep) read through `review.assistant_version`; decisions are transitions (`submitReviewDecision` = message PATCH then transition; `startReview`; reviewer `abort`); rollback removed; unpublish in the detail header; queue rows are review rows with an in-preparation *withdraw approval*; new `SubmissionBlocks.svelte` (`/blocks`).
  - Translations: 500 keys per language (470 before; 96 dead keys removed, ~80 added), both files identical in key set.
  - Tests (`tests/js/assistants/`, 101): new `assistantsSchema`, `assistantsClient`, `builderContext`, `builderExit`, `builderReleaseState`; rewritten `reviewClient`; extended `testChat`; `fields.test.ts` deleted with `admin/api/fields.ts`.
- **Plan-gap decisions (plan-level, revisitable):**
  1. ~~**Handle is write-once, so it is never autosaved** (committed at explicit points instead).~~ *Superseded by Stage 1.9: upstream relaxed the rule to "locks at release", and the handle rides the autosave again.*
  2. **"Keep as private" on a public release is a demotion:** the private pipeline replaces the live release with a private version of the draft. The design asks for the three decisions always; the dialog copy states the consequence. Flagged for product review (hiding the option for public releases is a one-line change in `ExitDraftDialog.svelte`).
  3. **The detail page offers the publish dialog only for unreleased assistants:** a released one is re-released from the builder, where the exit decision governs its draft.
  4. **Locked builder = inert content column** rather than per-input `disabled` flags (the inputs have no shared read-only mode).
  5. **No field diff / changed-key chips** in the review detail: the `changed_keys` journal is gone; a diff against the live release is phase 2 (review flags).
  6. **Pipeline failure hint** derives from the prepared release's attachments (`pending_release.assistant_attachments` is in the edit includes).
- **Bugs the new tests found and fixed:**
  - `postReviewTransition` validated its answer against a `{data: …}` wrapper, but `RestApi.fetch` hands the schema the already-decoded resource — every transition would have failed on its response.
  - A patch to the test-chat store dropped the autosave flush before a turn.
  - `PublishSummary` still addressed the renamed `publish.status.*` keys.
- **Environment note:** the machine rebooted during this stage; `hawki-redis` (`restart: no`) stayed down and was started with `docker start hawki-redis` for the test gateway. The other stopped HAWKI services (garage, file converter, mailhog) were left as found.

---

### Stage 1.8 — Full Verification (PR Gateway)
- **Status:** `[x] Complete` — `bin/env test php all` green (PHPStan 1 097 files, unit 2 790, feature 704), `bin/env artisan migrate:fresh --seed` green on MySQL, `bin/env npm run test:assistants` 101/101, `bin/env npm run check` clean.
- **Design docs validated:** `01-goal.md` (14 success criteria), `06-implementation-phases.md` (Phase 1.8)
- **Every success criterion, and the test that proves it:**

  | # | Criterion | Proof |
  |---|---|---|
  | 1 | Released assistant stays live while its draft is edited, reviewed, released | `AssistantVersionPublishTest` (edit → deny → approve → swap; store keeps serving V1 until the swap), `AssistantUpdateTest::testEditingTheDraftLeavesTheReleaseRowUntouched` |
  | 2 | Database rejects a second draft / approved / release row | `AssistantRowInvariantTest` (new; also checked once on MySQL: `1062 … assistant_versions_assistant_id_release_state_unique`) |
  | 3 | Editing writes the draft row; release changes only via pipeline or `unpublish` | `AssistantUpdateTest` (`testReleaseRowRejectsContentWrites`, `testEditingTheDraftNeverTouchesReviewRows`), `AssistantWarningTest::testTheReleaseRowTakesNothingBesideTheWarning`, `AssistantUnpublishTest` |
  | 4 | Leaving with a draft next to a live release offers three decisions | `tests/js/assistants/builderExit.test.ts` |
  | 5 | Public submission → `open` review; approval starts the pipeline; swap only after ingestion resolves | `AssistantReleaseTest`, `AssistantReviewTest::testApproveStartsTheReleasePipeline…`, `MonitorAssistantReleaseIngestionTest` (new: waits / swaps / retries) |
  | 6 | Private submission skips review, same pipeline | `AssistantReleaseTest::testPrivateTargetStartsThePipelineWithoutAReview`, `AssistantVersionPublishTest::testAPrivateReleaseRunsTheSamePipeline` |
  | 7 | Denial unlocks the draft, leaves the release untouched; resubmission is a fresh row | `AssistantReviewTest` (`testDenyRequiresAMessageAndUnlocksDraft`, `testEverySubmissionIsAFreshReviewRow`), `AssistantReviewServiceTest::testEveryDenialLeavesResubmissionOpen` |
  | 8 | Abort never ends a submission; denial is the only terminal rejection | `AssistantReviewServiceTest::testAbortReturnsReviewToInProgress…`, `AssistantAbortReleaseTest` |
  | 9 | Org admins block a user with a reason; blocked users keep editing | `AssistantSubmissionBlockTest` |
  | 10 | Test chat composes from the draft row and its dataset | `AssistantChatAgentRowResolutionTest` (new), `RagKnowledgeAgentToolTest` (dataset derives from the row) |
  | 11 | Normal chats resolve the release row only, also during a pending handover | `AssistantChatAgentRowResolutionTest` (new: approved row present, run still composed from the release row) |
  | 12 | Every decision is a transition; a denial is two requests | `AssistantReviewTest`, `reviewClient.test.ts` |
  | 13 | Transform migration carries every deployed assistant; chats keep resolving; no-op on fresh installs | `AssistantVersioningMigrationTest` (now also resolves each migrated assistant by handle) |
  | 14 | Gateway passes | see status |

- **Gaps the walk found and closed (earlier stages had been marked complete on a green suite alone):**
  - **Criteria 2, 10, 11 and half of 5 had no test at all**, although Stages 1.1, 1.3 and 1.5 planned them. No test in the suite even sent `hawkiExtensions.assistant_version`. Added `AssistantRowInvariantTest`, `AssistantChatAgentRowResolutionTest` and `MonitorAssistantReleaseIngestionTest`, and the handle-resolution assertions to the migration test.
  - **Contract deviation fixed:** on the legacy stream path a handle without a release row fell back to a *plain chat* (logged warning), while the contract (`04-06`) and the OpenAI-responses path answer an assistant-not-released error. The stream path now rejects it in validation with `422 'The requested assistant has not been released yet.'`; `HawkiExtensionsRegistry`'s documented rule type now admits the closures Laravel accepts.
  - Stage 1.7's exit/publish/dialog work is unit-tested, not browser-tested (see below).
- **Open — needs a person or a running dev stack:**
  - **Browser smoke walk** of builder → publish → exit decision → review admin (`04-07` lists it beside the JS tests). Not done: after the machine reboot the Vite dev server was not running and `UserSeeder` creates no accounts, so it would have meant starting the dev server and creating throwaway users in the dev database.
  - **"Keep as private" on a public release is a demotion** (Stage 1.7, decision 2) — product decision.

---

### Stage 1.9 — Handle locks at release (upstream revision `3b62e79`) + browser smoke walk
- **Status:** `[x] Complete` — `bin/env test php all` green (PHPStan, unit 2 790, feature 715), `bin/env npm run test:assistants` 114/114, `bin/env npm run check` clean. No schema change, so `migrate:fresh --seed` was not repeated.
- **Design docs validated at `3b62e79`:** `01-01-contracts-and-stability.md`, `04-01-data-model.md`, `04-05-json-api-surface.md` (+ `.example.md`), `04-06-content-resolution.md`, `04-07-frontend.md`, `06-implementation-phases.md`, `07-open-questions.md`.
- **What changed:** the plan originally froze the handle on its first write; upstream now freezes it at release, so a generated handle stays correctable while drafting.
- **Scope delivered:**
  - `AssistantRepository::handleLockReason()` — the one source of the three causes (`draftLockReason()` ?? `released`).
  - Identity PATCH guard (`AssistantController::updating()`): a written handle is `422` with the cause, before validation. `AssistantObserver::updating()` stays the model-level seam for any other write path.
  - `AssistantRequest`: `handle` is `sometimes|nullable|…` on update (repeatable); an emptied handle (`null` *or* `""`) is stored as `null` — never an empty string, which the unique index would read as taken.
  - Frontend: the handle rides the debounced autosave again, as its own identity request beside the draft row's (a refused handle still never blocks the content save); availability probe and `-2…` suffix retry as before; read-only once the identity has a release row; a lock `422` takes the server state over (locks the builder or freezes the field) instead of asking the user to fix it.
- **Deviation from the upstream example:** `Str::make('handle')->readOnly(fn ($model) => $model->release()->exists())` is not available in the installed framework — `readOnly()` closures receive the *request*, and a written read-only field is *silently skipped*, not rejected. Enforcing the rule in the controller guard is the only way to get the promised `422` with a cause; the client schema keeps `handle` writable on PATCH.
- **Tests:** `AssistantUpdateTest` (repeatable while drafting, emptied → `null` incl. a second one, `422` per cause, writable again after denial / abort, frozen after unpublish, the model-level seam), `AssistantShareTest` (an editor's handle write: drafting yes, released no).
- **The browser smoke walk (`04-07` lists it; done with the Playwright MCP against the local stack) found five stage 1.7 defects**, none visible to a type check or the earlier unit tests:
  1. `PublishSummary.svelte` addressed the renamed `publish.status.*` keys — the status tile read "Missing translation".
  2. `PublishDialog.svelte` asked for a non-existent `ui.cancel` — the cancel button read "Missing translation".
  3. `AssistantHandlesStore` still requested the identity-level `assistant_user_prompts` include (400) and, loading lazily from a `$derived`, retried the permanent error in an endless loop — 400+ failed requests on every chat page load.
  4. `ragIngestion.ts` polled the identity-level `assistant_attachments` include (400, retried every 4 s) — on a RAG instance every uploaded file would have stayed "ingesting".
  5. `GET /assistant-submission-blocks?sort=-created_at` answered 400 (no sortable field), and the block's `user` relation ran through the "known users" scope, so an org admin could not resolve whom a blocked user is (`testTheIndexIsPolicyScoped` passed only by suite order).
  - Fixes: the two key references; `release.assistant_user_prompts`; `draft.assistant_attachments`; an on-demand retry after a 30 s pause (no background timer); sortable block timestamps; both block relations unscoped.
  - Guards added so each class stays caught: `translations.test.ts` (every key the plugin passes to the translator exists in both languages, enum families complete), `includes.test.ts` (no identity-level content include at any assistant read; include constants mirrored), `assistantHandlesStore.test.svelte.ts` (a failed load is not retried by the reads that follow), and three backend mirrors of the frontend's include sets in `AssistantContentIncludeTest`.
- **Verified in the browser (two full runs):** draft minted → name/handle autosave (identity + draft-row PATCHes 200) → handle renamed by hand, emptied to `null`, re-derived → model, behaviour, settings, starter prompt (child resources 201 through the row) → publish dialog (private preselected, note) → `actions/release` 200, draft locked `release_in_preparation` → handle PATCH `422 (release_in_preparation)` → pipeline swap → handle PATCH `422 (released)`, draft unlocked → reopened builder: handle read-only with the frozen hint, a draft rename does not move it → exit decision (three options; dismiss stays, decline deletes the draft row) → chat page and @-menu clean.
- **Not verifiable on this dev instance (environment, not code):** knowledge upload (RAG on, but no knowledge tool and no model–tool assignments — the dropzone is disabled for every model by design); the admin block list and review queue tables (`tester` has no organization membership on this database, so the gate correctly denies — both walked in Stage 1.10 after `tester` was made organization admin); the public `review_pending` path with a second account (covered by `AssistantUpdateTest`).
- **Environment findings (for whoever runs this next):**
  - The dev database was 5 migrations behind the branch (migrated from a state without the feature) — applied with `bin/env artisan migrate`; `migrate:fresh --seed` would have removed the `tester` account.
  - No queue worker runs in the dev stack, so a release stays "in preparation" until one does (`bin/env queue`); the walks drained it with a one-off `queue:work --stop-when-empty`.
  - `node_modules` lacked `@tanstack/svelte-table`, `emoji-picker-element` and `@formkit/auto-animate` after the restart (`npm run check` failed on them) — restored with `bin/env npm install`, lockfile untouched.
- **Session-testing suite (`hawki-agent-knowledge/assistant-session-testing`)** brought in line with the build: publish through the dialog (`lib/builder.mjs`), poll `draft.assistant_attachments` (`lib/upload.mjs`), wait for the async swap on the release row (`lib/cleanup.mjs`, `timeouts.releaseSettle`), `scripts/load.mjs`, README. Syntax-checked and its request shapes are the ones verified above; the suite itself was not executed end to end.

---

### Stage 1.10 — Review workflow walk (browser, organization admin)
- **Status:** `[x] Complete` — `bin/env test php all` green (PHPStan no errors, unit 2 790, feature 719), `bin/env npm run test:assistants` 121/121, `bin/env npm run check` 0 errors. No schema change, so `migrate:fresh --seed` was not repeated.
- **Design docs validated:** `04-07-frontend.md` (review admin, lock states, pipeline states, the author's abort rule), `04-03-draft-review-and-block-services.md` (review lifecycle, blocks), `04-05-json-api-surface.md` (review collection).
- **What changed:** nothing in the plan. `tester` is now an admin of organization #1, so the reviewer's pages could be walked with the Playwright MCP. One account covers both roles by the design's ability matrix — an org admin may decide any review of their organization, including their own submission; only `cancel` is creator-only. This closes the two "not verifiable" items of Stage 1.9 (block list, review queue).
- **Defects found by the walk (7) — none visible to the type check or the unit tests:**
  1. **Dead author actions under the lock.** "Einreichung zurückziehen" and "Veröffentlichung stoppen" were rendered inside the `inert` column: visible, never clickable. Fix: `inert` moved from `.content-col` onto a `.page-body` wrapper around the page; the two actions moved to a new `BuilderLockActions.svelte` in the lock banner. The publish page keeps status, history and the public-release hint (the hint was nearly lost with the buttons — it is guarded now).
  2. **The review queue ignored `sort`.** `AssistantReviewCollectionQuery` validated no `sort` parameter, and the framework forwards only validated ones — `sort=-created_at`, `sort=created_at` and an unknown field all returned the same (oldest-first) order, without a 400. The only other `sort` the plugin sends (block index) was already covered.
  3. **Nameless unreleased assistants.** The "Entwürfe" and "Meine Einreichungen" lists and the detail's privileged read loaded release content only, but an unreleased assistant's name lives on its draft row: its card read "Unbekannt" and its detail had no name, description, category or tags. Fix: `ASSISTANT_DRAFT_DISPLAY_INCLUDES` for the two owner lists; the detail's privileged read carries the draft's content when nothing is released, and takes it over.
  4. **Block state not read on intent-opened sessions.** `BuilderContext.init()` read the block after the create / edit / remix branches had returned, so only restored sessions learned of it — a blocked user's publish step showed "Veröffentlicht", and the server's denied action link was the only thing stopping them. Fix: read at the start of every session.
  5. **Bare `@` on a nameless draft's detail.** A consequence of the 1.9 handle rule (no handle until there is a name): the detail rendered `@{handle}` unconditionally. Fix: the handle line only when a handle exists.
  6. **The reviewer's abort reached releases that are not the review's.** The most serious one. An identity has one prepared row, and the queue row, the decision page and the server's `abort()` all read it at the *identity* level. Once a later submission was approved, every earlier approved review of the same assistant was offered "Genehmigung zurückziehen" again, the header of each of its reviews read "Veröffentlichung in Vorbereitung", and the server would have executed it: the old review back to `in_progress`, the newer submission's prepared release dropped — that review left approved with nothing in preparation and no transition out. Fix, one rule — `isPreparedRow(preparedId, rowId)`: the prepared row must be the row the review itself approved (`review.assistant_version_id`). Applied in the queue row (`toQueueRow`), in the detail target (`ReviewTarget.inPreparation`, behind the decision page's abort and the header pill) and as a guard in `AssistantReviewService::abort()` (`422`, `AssistantReleaseNotInPreparationException::forReview`). The backend test was checked against the unguarded code: it answers 200 there.
  7. **Inconsistent confirmation.** The reviewer's abort asked for confirmation on the decision page but fired at once from the queue row. The row now opens the same dialog; cancelling sends nothing.
- **Found by the automated routine (1):**
  8. **The reviewer's read-only steps named a setting by its stored key.** "Einstellungen: Formalität: casual, Antwortstil: concise" — where the author's select had offered "Locker" and "Kurz". `WireSettingValueSchema` declared `setting` as `{id, key}` only, so validation stripped the setting's `ui_options`, and `ReadonlySteps` printed the raw value. Fix: the wire schema keeps `ui_options`; the view resolves the option's label.
- **Automated since — `hawki-agent-knowledge/assistant-session-testing`, `npm run review`:** the whole walk is a scripted run through the UI with 55 named checks in nine chapters (creation and handle rules; private release; review loop; a later submission; unpublish; unreleased views; handle collision; submission block), with the server's answer on every line. Three consecutive runs green against the local stack, ~105 s each, in one-account and two-account mode. It runs as the accounts of `config/review.json`, never leaves the author blocked (a safety net lifts the run's block on failure, interrupt or crash), and what it leaves behind is removed by `npm run cleanup -- --apply --prefix=reviewtest`.
- **Guards:** `builderLock.test.ts` (new: the author's lock actions sit outside the `inert` body and are wired nowhere inside it; the public-release hint stays), `readonlySteps.test.ts` (new: a setting's picker options survive validation; the view names a value by its label), `assistantDetail.test.ts` (new: conditional handle line), `reviewClient.test.ts` (queue row and target: in preparation only for the review whose own row is prepared — its earlier fixture encoded the flawed rule), `builderContext.test.svelte.ts` (`init()` with an edit intent reads the block), `includes.test.ts` + two mirrors in `AssistantContentIncludeTest` (draft display / detail includes), `AssistantReviewTest` (queue sort; abort refused once the review's own release is live).
- **Verified in the browser** (assistant #4 `mcp-review-flow-fixed`, reviews #1–#5):
  - **Submission and withdrawal:** submit organizational → `review_pending` → withdraw from the banner (`transitions/cancel` 200, review `canceled`, handle writable again) → resubmit.
  - **Reviewer:** queue (newest first; the status tabs send `filter[status]`), detail (status, author, requested stage, note, read-only content on all four steps, submission history), begin review (`transitions/open`; the decision cards and the reason field stay disabled before it), deny = `PATCH` note + data-less `transitions/deny`; an empty reason is stopped inline with the field focused.
  - **After denial:** status "Abgelehnt" with the reviewer's text, history entry, draft and handle editable → resubmit.
  - **Approval and reopen:** `PATCH` note + `transitions/approve` → `release_in_preparation`, prepared row `approved/organizational`; the reviewer's abort from the queue row and from the decision page (both confirmed) → back to `in_progress`, prepared row dropped, draft still locked `review_pending`; approve again.
  - **Release:** after the queue drain `release/organizational`, draft unlocked, handle `422 (released)`, listed in the store; org-admin unpublish (confirmed) → same row `release/private`, gone from the store, on "Privat".
  - **Blocks:** block `tester` through the form (`actions/block` 201) → publish step "Einreichung gesperrt" + the reason, no release action; create refused 403 → lift (`actions/unblock` 200) → everything restored.
  - **Author actions under a lock, after the fix:** private release in preparation → "Veröffentlichung stoppen" in the banner (`actions/abort-release` 200, prepared row gone, live release untouched); public release in preparation → no abort, the hint "Diese Veröffentlichung liegt bei den Reviewer*innen; du kannst sie nicht selbst stoppen."
  - **Defect 6 on live data:** with review #5 approved and preparing, the abort on review #4 (already live) answers `422 — The release approved by review 4 is not the one in preparation.` and leaves the prepared row, both reviews and the lock untouched; only #5's row and page offer the abort.
  - Left in the dev database: assistant #4 at `release/organizational v3`, reviews #1 canceled, #2 denied, #3–#5 approved; one lifted block on `tester`; the throwaway draft of the detail check was deleted again.
- **Observations — not changed (pre-existing, shared code, or a product call):**
  - Every 403 toasts the plugin's generic English fallback (`api/errors.ts`, `userMessage`). A blocked user's create attempt therefore reads "Es konnte kein neuer Assistent erstellt werden. You do not have permission to perform this action." although the 403's detail names the block reason; the failed create also leaves the empty builder form open. Shared with every forbidden action in the plugin.
  - `ui.table.page` has no singular ("Seite 1 von 1 (1 Einträge)") — a string of the shared `DataTable`.
  - A private release's status tile reads "Veröffentlicht — Die aktuelle Version ist online" while its card's pill says "Privat"; the design names the state `released` for any live row, the wording is a product call.
  - A historical review whose row is gone (the swap replaces the live row) is listed by handle only — the submitted name no longer exists anywhere.
  - `valueToSlug` (`resources/js/utils/strings.ts`, shared and older than this branch) documents "ü → ue", but strips accents first, so "Prüfungsübersicht" becomes `prufungsubersicht`; its `ä→ae` replacements are dead code. Consistent with the server's slug rule, so handles are stable — only the comment is wrong.
  - A builder whose draft creation is cut short by a navigation toasts "Es konnte kein neuer Assistent erstellt werden. Could not reach the server." for what is an aborted request — seen once in six runs of the routine, which navigates faster than a person.
- **Environment findings:**
  - The container's Node (v25.9) ships a native `sessionStorage`; the JS tests use it implicitly — a test cleanup must not `delete` the global (it did, and took the exit test down with it).
  - The publish dialog navigates to the matching dashboard page after confirming, so the builder has to be reopened to see a lock banner.
  - Approval jobs finish during a one-off `queue:work` only if it is already running when they arrive.
  - The publish tests run the ingestion monitor through `Illuminate\Contracts\Bus\Dispatcher`.


---

### Deferred: Phase 2 — Review Flags & Comments
- Tables (`assistant_review_flags`, `assistant_review_flag_comments`) ship in Stage 1.1; behavior, endpoints, approval guard, UI, and tests follow after Phase 1 is complete.
