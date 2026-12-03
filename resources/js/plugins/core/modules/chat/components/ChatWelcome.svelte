<!--
  @component Centered empty-state hero shown while a chat has no messages yet.
  Rendered by the new-chat page (`ChatIndex.svelte`) and by an opened
  conversation without messages (`ChatConversation.svelte`). Reserves space for
  the floating composer via the inherited `--composer-dock-height` property set
  on the page element.

  Applies the `chatWelcome` hook: plugins may replace the default hero with a
  section describing the currently addressed participant — e.g. the assistants
  plugin shows the addressed assistant's name, greeting and starter prompts.
-->
<script lang="ts">
    import EyeTracker from '$lib/components/ui/eye-tracker/EyeTracker.svelte';
    import StarterPrompts from '$lib/components/ui/starter-prompts/StarterPrompts.svelte';
    import {useApp} from '$lib/app/hooks/useApp.svelte.js';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';
    import {useConnection} from '$lib/app/hooks/useConnection.svelte.js';
    import type {ComposerContext} from '$plugins/core/modules/chat/components/composer/contexts/ComposerContext.svelte.js';
    import type {ChatConversation} from '$plugins/core/modules/chat/types.js';
    import type {ChatWelcomeSection} from '$plugins/core/modules/chat/hooks/chatWelcomeHooks.js';
    import {textRise} from '$lib/utils/transitions/textRise.js';
    import {motionDuration} from '$lib/utils/transitions/reducedMotion.svelte.js';
    import {EASING_SPRING} from '$lib/utils/transitions/easings.js';
    import {tick} from 'svelte';

    interface Props {
        /** The page's composer; starter prompts pre-fill it. May be null until ready. */
        composer?: ComposerContext | null;
        /** The opened conversation, when the welcome shows inside one. */
        conversation?: ChatConversation | null;
        /** Heading level of the title: h1 on the new-chat page, h2 inside a conversation that already has an h1. */
        headingLevel?: 1 | 2;
    }

    const {composer = null, conversation = null, headingLevel = 1}: Props = $props();
    const app = useApp();
    const {__} = useTranslator();
    const connection = useConnection();
    const userName = $derived(connection.hasUserInfo ? connection.userinfo.name : '');

    /** The hook section with `starterPrompts` normalised to a list. */
    type ResolvedWelcomeSection = ChatWelcomeSection & {starterPrompts: string[]};

    const section = $derived.by((): ResolvedWelcomeSection | null => {
        const resolved: ChatWelcomeSection | null = app.hooks.apply('chatWelcome', null, {
            composer,
            conversation
        });

        if (!resolved) {
            return null;
        }

        return {...resolved, starterPrompts: resolved.starterPrompts ?? []};
    });

    /**
     * What the hero shows, as one value per participant. Rendered through a one-item keyed
     * `{#each}` rather than `{#key}`: an outgoing each-item keeps the value it was rendered
     * with, so the old hero fades out with its own copy instead of the new one.
     */
    const hero = $derived({
        key: section ? `${section.id}:${section.handle ?? section.title}` : 'default',
        icon: section?.icon,
        tint: section?.tint,
        title: section
            ? section.title
            : userName ? __('chat.page.welcomeTitle', {name: userName}) : __('chat.page.welcomeTitleAnonymous'),
        description: section ? (section.description ?? '') : __('chat.page.welcomeDescription'),
        starterPrompts: section?.starterPrompts ?? []
    });
    const leave = {direction: 'out'} as const;

    let stage = $state<HTMLDivElement | null>(null);
    let resize: Animation | null = null;

    // Glide the stage between the old and the new hero's height instead of snapping, so
    // the composer centred below it travels along. Measured before the swap (the current,
    // possibly mid-animation height) and after it (the incoming hero alone). In a layout
    // where the hero fills the panel both heights match and nothing animates.
    $effect.pre(() => {
        const key = hero.key;
        if (!stage) return;
        const from = stage.getBoundingClientRect().height;

        void tick().then(() => {
            const incoming = stage?.querySelector<HTMLElement>(`[data-hero-key="${CSS.escape(key)}"]`);
            if (!stage || !incoming || key !== hero.key) return;
            const to = incoming.getBoundingClientRect().height;
            resize?.cancel();
            resize = null;
            const duration = motionDuration(500);
            if (Math.abs(from - to) < 1 || duration === 0) return;
            resize = stage.animate(
                [{height: `${from}px`}, {height: `${to}px`}],
                {duration, easing: EASING_SPRING}
            );
        });
    });

    /** Suggestions stay off while the composer holds text beyond the addressed handle. */
    const promptsDisabled = $derived(!composer || composer.messageWithoutHandles !== '');

    function selectPrompt(prompt: string) {
        if (!composer) return;
        // One write keeps the handle in the message, so the addressed assistant never drops out.
        composer.message = section?.handle ? `${section.handle} ${prompt}` : prompt;
        composer.focusInput();
    }
</script>

<!-- Keyed on the addressed participant: tagging or swapping an assistant swaps the whole
     hero, the old copy fading out quietly while the new one rises in line by line. Both
     share one grid cell during the hand-off so the layout doesn't jump. Entrances are
     global so the hero also rises in when the welcome first mounts; exits stay local so
     leaving the empty state (first message sent) doesn't hold the old hero on screen. -->
<div class="welcome-stage" bind:this={stage}>
    {#each [hero] as current (current.key)}
        <div class="welcome" data-hero-key={current.key}>
            {#if current.icon}
                <span
                    class="welcome-icon personalized"
                    style:--assistant-tint={current.tint}
                    aria-hidden="true"
                    in:textRise|global={{index: 0}}
                    out:textRise={leave}>
                    <span class="welcome-glyph">{current.icon}</span>
                </span>
            {:else}
                <span class="welcome-eyes" aria-hidden="true" in:textRise|global={{index: 0}} out:textRise={leave}>
                    <EyeTracker shape="Circle" size={64} eyeScale={1.2} follow={50} within=".welcome" />
                </span>
            {/if}
            <svelte:element
                this={`h${headingLevel}`}
                class="title"
                in:textRise|global={{index: 1}}
                out:textRise={leave}>{current.title}</svelte:element>
            <p class:empty={!current.description} in:textRise|global={{index: 2}} out:textRise={leave}>{current.description}</p>
            <div
                class="starter-prompts"
                class:empty={current.starterPrompts.length === 0}
                in:textRise|global={{index: 3}}
                out:textRise={leave}>
                <StarterPrompts
                    prompts={current.starterPrompts}
                    onselect={selectPrompt}
                    disabled={promptsDisabled}
                    aria-label={__('chat.page.starterPrompts')}/>
            </div>
        </div>
    {/each}
</div>

<style>
    /* Items centre instead of stretching so each hero keeps its own height —
       the stage animates between them (a hero that fills via `height: 100%`
       is unaffected). */
    .welcome-stage {
        display: grid;
        height: 100%;
        align-items: center;
    }

    .welcome {
        /* The hero's icon circle and glyph are a matched pair of bespoke sizes —
           no global token fits, so they live here as component-local tokens. */
        --welcome-icon-size: 3.25rem;
        --welcome-glyph-size: 1.6rem;

        grid-area: 1 / 1;
        display: flex;
        height: 100%;
        min-height: 18rem;
        align-items: center;
        justify-content: center;
        padding: var(--space-6);
        padding-bottom: calc(var(--composer-dock-height, 0px) + var(--space-6));
        flex-direction: column;
        text-align: center;
    }

    .welcome-icon {
        display: grid;
        width: var(--welcome-icon-size);
        height: var(--welcome-icon-size);
        margin-bottom: var(--space-5);
        place-items: center;
        border-radius: var(--corner-full);
        background: var(--color-active-surface);
        color: var(--color-active-text);
    }

    .welcome-eyes {
        margin-bottom: var(--space-4);
    }

    /* the tracker's 200px frame is sized for a wall of knobs; here it
       hugs the ball */
    .welcome-eyes :global(.eyt) { width: auto; height: auto; }

    /* A section that brings its own glyph paints the circle in its tint —
       the same treatment an assistant-authored message's circle gets. */
    .welcome-icon.personalized {
        background: color-mix(in oklab, var(--assistant-tint, var(--color-active-surface)) 18%, transparent);
    }

    .welcome-glyph {
        font-size: var(--welcome-glyph-size);
        line-height: 1;
    }

    .title { margin: 0 0 var(--space-2); font-size: var(--font-size-xl); font-weight: var(--font-weight-medium); }
    p { max-width: 40rem; margin: 0; color: var(--color-text-muted); text-wrap: balance; }

    .welcome .empty { display: none; }

    .starter-prompts {
        display: flex;
        max-width: 40rem;
        margin: var(--space-6) 0 0;
        padding: 0;
        flex-wrap: wrap;
        gap: var(--space-2);
        justify-content: center;
        list-style: none;
    }

    .starter-prompt {
        padding: var(--space-2) var(--space-4);
        border: var(--divider);
        border-radius: var(--corner-full);
        background: var(--color-surface-raised);
        color: var(--color-text);
        font-size: var(--font-size-sm);
        cursor: pointer;
        transition: border-color var(--duration-extra-fast) var(--easing-default), background-color var(--duration-extra-fast) var(--easing-default);
    }

    .starter-prompt:hover { border-color: var(--color-interactive); }
    .starter-prompt:focus-visible { outline: 2px solid var(--color-focus-ring); outline-offset: 2px; }
</style>
