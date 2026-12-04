<script lang="ts">
    import ReleaseStageStatus from '$plugins/assistants/modules/builder/components/ReleaseStageStatus.svelte';
    import StatusPill from '$plugins/assistants/components/status/StatusPill.svelte';
    import AssistantBanner from '$plugins/assistants/components/avatarBuilder/AssistantBanner.svelte';
    import type { Assistant } from '$plugins/assistants/types/assistant/Assistant';
    import { ReviewStage } from '$plugins/assistants/types/assistant/ReviewStage';
    import { ReleaseMode } from '$plugins/assistants/types/assistant/ReleaseMode';
    import { reviewPillTone } from '$plugins/assistants/components/status/reviewTones.js';
    import FavButton from '$plugins/assistants/modules/dashboard/components/favButton/FavButton.svelte';
    import { useToastContext } from '$lib/components/ui/toast/ToastContext.svelte.js';
    import { useTranslator } from '$lib/app/hooks/useTranslator.svelte';
    import Avatar from '$lib/components/ui/avatar/Avatar.svelte';
    import OverflowTooltip from '$lib/components/ui/tooltip/OverflowTooltip.svelte';
    import Tooltip from '$lib/components/ui/tooltip/Tooltip.svelte';
    import Clock01Icon from '$lib/components/ui/icons/iconset/Clock01Icon.svelte';
    import { getAvatar } from '$plugins/assistants/api/resources/userAvatarClient';
    import { magnetic } from '$lib/components/ui/magnetic/magnetic.svelte';
    import { assistantRowAppearance } from '$plugins/assistants/utils/assistantRowAppearance';
    import { persistFavourite } from '$plugins/assistants/utils/favouriteToggle';
    import AssistantAvailabilityStatus from '$plugins/assistants/components/status/AssistantAvailabilityStatus.svelte';
    import { assistantUnavailability } from '$plugins/assistants/utils/assistantAvailability';
    import { useStore } from '$lib/app/hooks/useStore.svelte.js';
    import { cssDeclaration } from '$lib/utils/color.js';

    const { __ } = useTranslator();

    let { assistant, onOpen } = $props<{
        assistant: Assistant;
        /** Open the assistant's detail view; receives the card for the morph. */
        onOpen: (card: HTMLElement) => void;
    }>();

    const toast = useToastContext();

    /**
     * An approved review only counts as current while the assistant is
     * public — after falling back to private, it is an outdated record that
     * never takes effect by itself (publishing needs a fresh review).
     */
    const outdatedApproval = $derived(
        assistant.review?.status === ReviewStage.APPROVED
        && (assistant.releaseStage === ReleaseMode.PRIVATE || assistant.releaseStage === ReleaseMode.DRAFT)
    );

    let userAvatarUrl = $state<string | null>(null);
    let card = $state<HTMLElement>();
    $effect(() => {
        const identifier = assistant.creator.avatar;
        if (!identifier) {
            userAvatarUrl = null;
            return;
        }
        // A plain storage path today — no blob/object URL to revoke. If
        // getAvatar ever fetches a blob again, give it an AbortSignal and
        // revoke here (house pattern: builderGuideChat).
        void getAvatar(identifier).then((url) => {
            userAvatarUrl = url;
        });
    });

    /** Persists the favourite toggle: failures surface as a toast and
         FavButton rolls its optimistic flip back (see persistFavourite). */
    const onFavoriteChange = (active: boolean) => persistFavourite(assistant, active, toast, __);

    // The assistant's own color (its gradient's main stop) for the hover outline.
    const assistantColor = $derived(assistantRowAppearance(assistant).colors.to);

    /** The cover's foreground shade; the favourite button sits outside the cover, so it can't inherit it. */
    const coverForeground = $derived(cssDeclaration(assistant.avatar.iconCss, 'color'));

    // A deactivated or offline assistant stays listed (and opens its detail view, where its
    // creator can pick a new model), but is grayed out.
    const aiModelStore = useStore('ai-models');
    const unavailable = $derived(assistantUnavailability(assistant, aiModelStore) !== null);
</script>

<!-- data-assistant-card: the detail modal's closing morph finds its card by it (morphToDetail). -->
<article
    class="assistant-card"
    class:assistant-card--unavailable={unavailable}
    data-assistant-card={assistant.id}
    bind:this={card}
    style:--assistant-color={assistantColor}
    {@attach magnetic()}
>
    <!-- Stretched over the whole card: the card's single primary action, a
         real button in its own right. The favourite sits as a sibling above
         it — interactive elements must never nest. -->
    <button
        class="open"
        onclick={() => card && onOpen(card)}
    >
        <span class="u-sr-only">{__('assistants.card.open_aria', { name: assistant.name })}</span>
    </button>
    <!-- The cover carries the avatar's CSS too, so its foreground shade
         (`color`) is inherited by the title set on the flat background. -->
    <div
        class="cover"
        style={assistant.avatar.iconCss}
    >
        <AssistantBanner assistantAvatar={assistant.avatar} />
        <div class="cover-title">
            <OverflowTooltip
                value={assistant.name}
                truncate="clamp"
                lines={2}
                focusable={false}
            />
        </div>
    </div>
    <div
        class="favourite-btn"
        style:color={coverForeground}
    >
        <FavButton
            isActive={assistant.isFavorite}
            onchange={onFavoriteChange}
        />
    </div>
    <div class="content">
        <div class="info">
            <div class="tags">
                <span class="category">
                    {assistant.category ? __(assistant.category.text) : __('assistants.card.category_unknown')}
                </span>
                {#if assistant.release_stage}
                    <ReleaseStageStatus stage={assistant.releaseStage} />
                {/if}
                <AssistantAvailabilityStatus {assistant} />
                {#if assistant.review}
                    <StatusPill
                        tone={reviewPillTone(assistant.review.status)}
                        label={__(`assistants.review.status.${assistant.review.status}`)}
                    />
                    {#if outdatedApproval}
                        <Tooltip
                            tooltip={__('assistants.review.outdated_hint')}
                            side="top"
                            delayDuration={300}
                            focusable={false}
                            hiddenLabel={__('assistants.review.outdated_hint')}
                        >
                            {#snippet children({ props })}
                                <span class="outdated-icon" {...props}>
                                    <Clock01Icon size="1em" aria-hidden="true" />
                                </span>
                            {/snippet}
                        </Tooltip>
                    {/if}
                {/if}
            </div>
            <div class="description">
                {assistant.description}
            </div>
        </div>
        <div class="footer">
            <div class="creator-info">
                <!-- Decorative (the name sits right beside it): the shared
                     Avatar gains a broken-image fallback for free. -->
                <Avatar
                    src={userAvatarUrl ?? undefined}
                    name={assistant.creator.displayName}
                    label={assistant.creator.displayName}
                    size={28}
                    aria-hidden="true"
                />
                <div class="creator-text">
                    <span class="title">{assistant.creator.displayName}</span>
                    {#if assistant.remixedAssistant}
                        <div class="remix-from">
                            <span>{__('assistants.card.remixed_via')}</span>
                            <span>
                                {assistant.remixedAssistant.name}
                            </span>
                        </div>
                    {/if}
                </div>
            </div>
        </div>
    </div>
</article>

<style>
    .assistant-card {
        position: relative;
        /* Keeps the favourite button's z-index below the page's header fade. */
        isolation: isolate;
        display: flex;
        flex-direction: column;
        /* No height:fit-content — the card fills its grid track so all cards
           in a row share the (clamped, uniform) height. */
        width: 100%;
        /* Fill the grid track; the grid's minmax controls the effective size, so
           the card no longer needs its own min/max width. */
        min-width: 0;
        overflow: hidden;
        border: var(--border);
        /* Concentric with the round 2rem corner controls (favourite, remix):
           their 1rem radius + their --space-2 inset = --corner-lg. */
        border-radius: var(--corner-lg);
        background-color: var(--color-surface-raised);
        /* Position comes from the magnetic attachment's spring, so no
           transform/translate transition here — it would fight it. */
        transition:
            box-shadow var(--duration-fast) var(--easing-spring),
            border-color var(--duration-fast) var(--easing-spring);
    }
    /* The card's primary action, stretched over the whole card. */
    .assistant-card .open {
        position: absolute;
        inset: 0;
        z-index: 0;
        padding: 0;
        border: none;
        border-radius: var(--corner-lg);
        background: transparent;
        cursor: pointer;
    }
    /* Depth: the glyph follows the pointer a little further than the card
       (on top of the card's own pull; --magnet-x/y come from magnetic()). */
    .assistant-card :global(.symbol) {
        translate: calc(var(--magnet-x, 0) * 4px) calc(var(--magnet-y, 0) * 2.5px);
    }
    /* Only the assistant's own visuals recede; its status pill and the controls stay legible. */
    .assistant-card--unavailable .cover {
        filter: grayscale(1);
        opacity: 0.6;
    }
    .assistant-card:hover {
        border-color: var(--assistant-color, var(--color-accent-200));
        box-shadow: var(--elevation-2);
    }

    .cover {
        position: relative;
        /* Purely decorative (banner + title): let clicks fall through to the
           card's stretched `.open` button underneath. */
        pointer-events: none;
        /* Never squeezed: a cropped banner would be shorter than the one the
           detail morph lands on (morphToDetail), and snap at the end. */
        flex-shrink: 0;
        overflow: hidden;
    }
    /* Flat two-tone poster: a sticker-like glyph in the top corner, the name
       set big and heavy in the avatar's foreground shade across the bottom. */
    .cover :global(.banner-container) {
        height: 10.5rem;
        align-items: flex-start;
        justify-content: flex-start;
        padding: var(--space-4);
        box-sizing: border-box;
    }
    /* White sticker disc: every emoji reads on every ground (a grey ➗ on
       ink would vanish). */
    .cover :global(.symbol) {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 3.5rem;
        height: 3.5rem;
        border-radius: var(--corner-full);
        background: oklch(100% 0 0);
        font-size: 1.9rem;
    }
    .cover-title {
        position: absolute;
        right: var(--space-4);
        bottom: var(--space-4);
        left: var(--space-4);
        /* Typography for the OverflowTooltip'd name, consumed through that
           component's custom properties. */
        --overflow-text-font-size: var(--font-size-2xl);
        --overflow-text-font-weight: 700;
        --overflow-text-color: currentColor;
        --overflow-text-line-height: 1;
        letter-spacing: -0.035em;
        text-wrap: balance;
    }
    /* The 2-line clamp clips at the line box, and at this tight leading the
       last line's descenders (g, y) hang below it: extend the clip box with
       padding, cancelled by a negative margin so the layout doesn't move.
       Keep it small: at this leading the third line's cap tops start just
       below the descenders, and a larger extension lets them peek through. */
    .cover-title :global(.overflow-text) {
        padding-bottom: 0.08em;
        margin-bottom: -0.08em;
        /* Hug the text, so the title morph (morphToDetail) scales the words
           rather than a box of empty space beside them. */
        width: fit-content;
    }
    .favourite-btn {
        position: absolute;
        top: var(--space-3);
        right: var(--space-3);
        z-index: 1;
    }
    /* Tinted in the cover's foreground shade, like the detail page's top-bar buttons. */
    .favourite-btn :global(.btn.btn--stroke) {
        --btn-bg: color-mix(in oklch, currentColor 14%, transparent);
        --btn-bg-hover: color-mix(in oklch, currentColor 24%, transparent);
        --btn-color: currentColor;
        border-color: transparent;
    }
    /* Colourless like the cover below it, but at full strength. */
    .assistant-card--unavailable .favourite-btn {
        filter: grayscale(1);
    }

    .tags {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: var(--space-1_5) var(--space-2);
    }
    /* The review pill's outdated marker: matches the pills' icon scale so
       it centres on the tags row. */
    .outdated-icon {
        display: inline-flex;
        align-items: center;
        font-size: var(--font-size-xs);
        color: var(--color-text-muted);
    }
    .category {
        display: inline-flex;
        align-items: center;
        height: 1.375rem;
        padding: 0 var(--space-2);
        border-radius: var(--corner-full);
        background-color: var(--color-surface-light);
        color: var(--color-text-muted);
        font-size: var(--font-size-xxs);
        font-weight: var(--font-weight-medium);
        line-height: 1;
    }

    .content {
        /* Absorb extra height when the stretched card is taller than the
           content, keeping the creator footer pinned to the card's bottom. */
        flex-grow: 1;
        display: flex;
        flex-direction: column;
    }
    .info {
        flex-grow: 1;
        display: flex;
        flex-direction: column;
        row-gap: var(--space-2);
        padding: var(--space-4);
    }
    /* Fixed number of lines before truncating (same pattern as VersionCard)
       so long descriptions can't grow one card taller than its neighbours;
       the full text stays available on the assistant's detail page. */
    .description {
        display: -webkit-box;
        -webkit-box-orient: vertical;
        -webkit-line-clamp: 3;
        line-clamp: 3;
        overflow: hidden;
        font-size: var(--font-size-sm);
        line-height: var(--line-height-normal);
        color: var(--color-text-muted);
    }

    .footer {
        display: flex;
        flex-direction: row;
        gap: var(--space-2);
        height: 3.25rem;
        align-items: center;
        padding: 0 var(--space-4);
    }
    .creator-info {
        display: flex;
        gap: var(--space-2);
        align-items: center;
        font-size: var(--font-size-xs);
        color: var(--color-text-muted);
    }
    .creator-info .remix-from {
        opacity: 0.75;
    }
    .creator-info .creator-text {
        display: flex;
        flex-direction: row;
        gap: 0.25em;
    }
</style>
