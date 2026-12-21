<script lang="ts">
    import { onMount } from "svelte";
    import { assistantOptionsStore } from "$plugins/assistants/stores/AssistantOptionsStore.svelte.js";
    // `aiModelStore`/`aiToolsStore` loading was already broken before this change
    // (unresolvable `$lib/stores/AiModelsStore.svelte.js` / `AiToolsStore.svelte.js`
    // imports — those stores are registered centrally in core.plugin.ts's store
    // registrar instead, see AiModelStore.loadData()/AiToolStore). Left as a TODO
    // rather than guessed at: out of scope for the builder-context conversion.
    import {createBuilderContext} from "$plugins/assistants/modules/builder/contexts/BuilderContext.svelte.js";
    import {useToastContext} from '$lib/components/ui/toast/ToastContext.svelte.js';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';
    import BuilderStepFooter from "$plugins/assistants/modules/builder/components/BuilderStepFooter.svelte";
    import BuilderLockActions from "$plugins/assistants/modules/builder/components/BuilderLockActions.svelte";
    import ConfirmBuilderExit from "$plugins/assistants/modules/builder/components/ConfirmBuilderExit.svelte";
    import Alert from '$lib/components/ui/alert/Alert.svelte';
    import Button from '$lib/components/ui/button/Button.svelte';
    import SquareLock02Icon from '$lib/components/ui/icons/iconset/SquareLock02Icon.svelte';
    import {breakpointsQueries} from '$lib/components/util/breakpoints/breakpoints.js';
    import BuilderTestPanel from "$plugins/assistants/modules/builder/components/BuilderTestPanel.svelte";
    import {DraftLockReason} from "$plugins/assistants/types/assistant/DraftLockReason";

    let { children } = $props();

    const { __ } = useTranslator();
    // This layout owns the builder session: it is created here, published to
    // the subtree (every `/advance/*` page and shared builder component picks
    // it up via useBuilderContext), and released when the layout unmounts.
    const builder = createBuilderContext(useToastContext(), __);

    /**
     * The session states that replace the editable content or frame it.
     *
     * Editing a released assistant needs no consent any more — a save only
     * ever touches the draft row, the live version stays untouched until a
     * release swaps it — so the entry dialog is gone; its counterpart on the
     * way out, the exit decision, is `ConfirmBuilderExit`.
     *
     * - **no draft yet**: the identity has no draft row (creating one failed)
     *   — a button retries; nothing editable is shown, since there is
     *   nothing to save to.
     * - **locked**: a review is pending or a release is being prepared. The
     *   page body stays readable but is `inert` — the server would reject
     *   every save, so the builder offers none — while the lock banner above
     *   it keeps the actions the author may still take (`BuilderLockActions`).
     */
    const noDraft = $derived(!!builder.draft.id && !builder.draftRowId && !builder.draftCreating);

    // The test chat floats over every step (docked as a column on wide
    // viewports). Open by default, except on small screens where it would
    // cover the whole builder — there it starts as the chat button.
    let testOpen = $state(!window.matchMedia(breakpointsQueries.bpMdAndSmaller).matches);

    onMount(() => {
        assistantOptionsStore.load();
        builder.init();
    });
</script>



<div class="wrapper-grid" class:test-open={testOpen}>
    <div class="content-col">
        {#if builder.draftLocked}
            <div class="session-state">
                <Alert
                    tone="info"
                    icon={SquareLock02Icon}
                    title={__(builder.lockReason === DraftLockReason.RELEASE_IN_PREPARATION
                        ? 'assistants.builder.state.locked_pipeline_title'
                        : 'assistants.builder.state.locked_review_title')}
                    description={__(builder.lockReason === DraftLockReason.RELEASE_IN_PREPARATION
                        ? 'assistants.builder.state.locked_pipeline_description'
                        : 'assistants.builder.state.locked_review_description')}
                />
                <BuilderLockActions />
            </div>
        {/if}

        {#if noDraft}
            <div class="page-content session-state">
                <Alert
                    tone="warning"
                    title={__('assistants.builder.state.no_draft_title')}
                />
                <div>
                    <Button variant="fill" onclick={() => void builder.createDraftFromRelease()}>
                        {__('assistants.builder.state.no_draft_cta')}
                    </Button>
                </div>
            </div>
        {:else}
            <div class="page-body" inert={builder.draftLocked || undefined}>
                {@render children()}
            </div>
        {/if}
    </div>
    <BuilderStepFooter />
    <BuilderTestPanel bind:open={testOpen} />
    <!-- Draft keep/discard decision when leaving the builder: registers its
         own router navigation guard and dialog for exactly as long as this
         layout (and therefore the builder session) is mounted. -->
    <ConfirmBuilderExit />
</div>


<style>
    /* Fills the global AppLayout content area (not the viewport). Section
       navigation lives in the main sidebar (drill-down) and help now lives in
       the shared app-layout aside, so this only holds the page content. */
    .wrapper-grid {
        position: relative;
        width: 100%;
        height: 100%;
        /* Clip + constrain so this shell is a fixed viewport: the content column
           is the only scroll region. Without this, tall content also scrolls the
           parent AppContent, giving two stacked scrollbars. `minmax(0, 1fr)`
           gives the row a definite height so the inner `overflow-y: auto`
           actually kicks in. */
        min-height: 0;
        display: grid;
        box-sizing: border-box;
        grid-template-columns: minmax(0, 1fr);
        grid-template-rows: minmax(0, 1fr);
        grid-template-areas: 'main';
        overflow: hidden;
        --test-panel-w: 26rem;
        --test-fab-inset: var(--space-4);
    }

    /* While the test chat is collapsed its launcher sits in the bottom-right
       corner, on the step footer's row: the footer keeps its actions clear
       of it (launcher inset + 2.5rem launcher + gap). */
    .wrapper-grid:not(.test-open) {
        --step-footer-end-reserve: calc(var(--test-fab-inset) + 2.5rem + var(--space-3));
    }

    /* Wide viewports: the open test chat docks as a right-hand column. The
       track opens in step with the panel's morph (BuilderTestPanel), so the
       content makes room while the button grows into the column. */
    @media (--bp-xl) {
        .wrapper-grid {
            grid-template-columns: minmax(0, 1fr) 0rem;
            grid-template-areas: 'main .';
            transition: grid-template-columns 360ms cubic-bezier(0.3, 0, 0.2, 1) 30ms;
        }

        .wrapper-grid.test-open {
            grid-template-columns: minmax(0, 1fr) var(--test-panel-w);
            transition: grid-template-columns 480ms cubic-bezier(0.3, 0, 0.2, 1);
        }
    }

    @media (--bp-xl) and (prefers-reduced-motion: reduce) {
        .wrapper-grid, .wrapper-grid.test-open {
            transition: none;
        }
    }

    /* Sole scroll region of the builder. `min-height: 0` lets it shrink inside
       the grid row so its own `overflow-y` engages instead of overflowing the
       shell (and the parent AppContent). */
    .content-col {
        grid-area: main;
        height: 100%;
        box-sizing: border-box;
        /* Room to scroll the last content out from under the step footer. */
        padding-bottom: 8rem;
        min-height: 0;
        min-width: 0;
        overflow-y: auto;
        scrollbar-width: none;
    }

    .wrapper-grid {
        /* The section pages' content column width — one source of truth for
           the column (see :global(.page-content)). */
        --builder-content-w: 48rem;
    }

    .content-col :global(textarea) {
        scrollbar-width: none;
    }

    /* A session state sits in the content column's own measure, with the
       same gutter as the section pages. */
    .session-state {
        box-sizing: border-box;
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        gap: var(--space-3);
        max-width: var(--builder-content-w);
        margin: 0 auto;
        padding: var(--space-8) var(--space-8) 0;
    }

    /* The page itself: inert while the draft is locked. Its height is the
       column's, so the section pages keep filling (and then scrolling) it. */
    .page-body {
        height: 100%;
    }

    .content-col::-webkit-scrollbar,
    .content-col :global(textarea::-webkit-scrollbar) {
        display: none;
    }

    /* The step footer floats over the bottom of the content column. */
    .wrapper-grid > :global(.step-footer) {
        grid-area: main;
        align-self: end;
        z-index: 1;
    }

    /* Mobile: the floating nav toggle overlays the content top.
       Scroll-away padding keeps at-rest content below it while letting it
       scroll up under the SidebarContent fade overlay. */
    @media (--bp-md-and-smaller) {
        .content-col {
            padding-top: calc(var(--space-2_5) + var(--nav-row-h));
        }
    }

    /* Everything below styles the builder SUBTREE (section pages and shared
       builder components rendered inside `.wrapper-grid`), so the selectors
       are :global under the shell. Plain unlayered component styles — the
       app's default styling system; element defaults (button/label/hr, body
       text) live in the base layer, and the `.u-label`/`.u-text-muted`
       utilities cover class-based labels and muted text. The form controls
       themselves (input / textarea / select) are self-contained primitives
       (Input.svelte, Textarea.svelte, Select.svelte) with their own scoped
       styles. */

    /* Field layout -------------------------------------------------------- */
    /* Field container: label/error header stacked above the control;
       consumers use it directly (KnowledgeBases, ReleaseStage, …). */
    .wrapper-grid :global(.input-container) {
        position: relative;
        display: flex;
        gap: var(--space-2);
    }

    .wrapper-grid :global(.input-container.renderBlock) {
        flex-direction: column;
    }

    .wrapper-grid :global(.input-container.renderInline) {
        flex-direction: row;
        align-items: center;
    }

    .wrapper-grid :global(.field-header) {
        display: flex;
        flex-direction: row;
        align-items: center;
        gap: var(--space-2);
        flex-wrap: wrap;
    }

    /* Section page body --------------------------------------------------- */
    .wrapper-grid :global(.page-wrapper) {
        min-height: 100%;
    }

    .wrapper-grid :global(.page-content) {
        display: flex;
        flex-direction: column;
        gap: var(--space-6);
        max-width: var(--builder-content-w);
        margin: 0 auto;
        padding: var(--space-8);
    }

    .wrapper-grid :global(.page-header) {
        display: flex;
        flex-direction: column;
        gap: var(--space-1);
        margin-bottom: var(--space-2);
    }

    .wrapper-grid :global(.page-header .page-title) {
        margin: 0;
        font-size: var(--font-size-lg);
        font-weight: var(--font-weight-medium);
        letter-spacing: -0.01em;
        color: var(--color-text);
    }

    .wrapper-grid :global(.page-header .page-description) {
        margin: 0;
        font-size: var(--font-size-sm);
        color: var(--color-text-muted);
    }

    .wrapper-grid :global(.grid-2) {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: var(--space-6) var(--space-4);
    }
</style>
