<!--
  @component markstream-svelte custom component for `html` and `svg` code
  blocks. Registered under their language keys (see Markdown.svelte), so it
  only ever receives those — every other code block keeps using the package's
  own CodeBlockNode, untouched.

  While the message streams in, the node is passed through to the stock code
  block, minus the stock preview toggle: streaming code stays a streaming
  code block, and the package's preview frame would otherwise surface a
  second, differently-styled preview UI that the card replaces once the
  message is final. At that point the block becomes an artifact card that
  shows the raw code like any other code block: the preview stays closed
  until the learner toggles it with the package's own preview button, so
  nothing from the document renders unasked. The learner can copy or download
  the document, open it in a new tab, resize the inline frame or view it
  fullscreen.

  Security: every surface that shows the document — inline frame, fullscreen
  dialog, new-tab page — embeds the same opaque-origin sandbox: `allow-scripts`
  only while the "Scripts in HTML previews" experiment is on, never
  `allow-same-origin`. The new-tab page is written by this app and contains no
  model-written script, only the sandboxed iframe, so the generated document
  never gains this app's origin (a plain blob URL of the code would).
  The two srcdoc frames also get their document anchored at its own address
  (`previewDocument`): a srcdoc document takes its base URL from this page,
  so without it every relative URL in the document pointed at HAWKI itself.
-->
<script lang="ts">
    import type {CodeBlockOptions, SvelteRenderableNode, SvelteRenderContext} from 'markstream-svelte';
    import {CodeBlockNode, useSafeI18n} from 'markstream-svelte';
    import Dialog from '$lib/components/ui/dialog/Dialog.svelte';
    import PlayIcon from '$lib/components/ui/icons/iconset/PlayIcon.svelte';
    import StopIcon from '$lib/components/ui/icons/iconset/StopIcon.svelte';
    import CopyActionButton from '$lib/components/util/markdown/extension/CopyActionButton.svelte';

    const {t} = useSafeI18n();

    interface Props {
        /** The parsed code block node. */
        node: SvelteRenderableNode;
        /** Render context; carries `final` and the code-block configuration. */
        context?: SvelteRenderContext;
        /** Propagated by NodeOutlet for custom code-block components. */
        isDark?: boolean;
        codeBlockOptions?: CodeBlockOptions;
        /** NodeOutlet spreads `context.codeBlockProps` onto custom code-block
         *  components; these are the ones HAWKI configures. */
        showFontSizeButtons?: boolean;
        htmlPreviewAllowScripts?: boolean;
        htmlPreviewSandbox?: string | undefined;
        indexKey?: string | number;
    }

    const {
        node,
        context,
        isDark,
        codeBlockOptions,
        showFontSizeButtons,
        htmlPreviewAllowScripts = false,
        htmlPreviewSandbox,
        indexKey
    }: Props = $props();

    const code = $derived(String((node as {code?: unknown})?.code ?? ''));

    /**
     * The document the preview frames are given: the code, anchored at its own address.
     * An `iframe srcdoc` document takes its base URL from this page, so every relative
     * URL in a preview pointed at HAWKI itself: `#services` loaded the app, and with it
     * the login page, into the frame, and an `<img src="…">` requested app endpoints.
     * With `<base href="about:srcdoc">` fragment links stay in the document and every
     * other relative URL is unresolvable. The element may sit in front of the code: a
     * srcdoc document is never in quirks mode, a doctype further down is ignored, and
     * attributes on a later `<html>` tag are merged onto the root element.
     */
    const previewDocument = $derived(`<base href="about:srcdoc">${code}`);
    const isSvg = $derived(String((node as {language?: unknown})?.language ?? '').trim().toLowerCase().startsWith('svg'));
    const previewTitle = $derived(t(isSvg ? 'artifacts.svgPreviewTitle' : 'artifacts.htmlPreviewTitle'));

    // While the code still streams in (or the block is a diff view), the
    // stock code block keeps its place; the card replaces it once the
    // message is final. Note `diff`/`loading` are booleans on every parsed
    // code block (false, not undefined) — compare for truthiness, not null.
    const streaming = $derived(
        context?.final === false
        || (node as {loading?: boolean})?.loading === true
        || Boolean((node as {diff?: unknown})?.diff)
    );

    // Remount key mirroring NodeOutlet's code-block instance key, so a
    // language change mid-stream restarts the stock editor the same way.
    const passthroughKey = $derived(
        `${String(indexKey ?? 'code-block')}:${String((node as {language?: unknown})?.language ?? '')}:${(node as {diff?: unknown})?.diff ? 'diff' : 'code'}`
    );

    // Same sandbox derivation as markstream's HtmlPreviewFrame: a custom
    // sandbox string wins, otherwise allow-scripts only when scripts are on.
    const sandbox = $derived(htmlPreviewSandbox ?? (htmlPreviewAllowScripts ? 'allow-scripts' : ''));

    // ── Card state ────────────────────────────────────────────────────────

    /** Opt-in: no part of the document renders until the learner asks. */
    let previewOpen = $state(false);
    /** Names the preview toggle's current action: start it, or close it. */
    const previewLabel = $derived(t(previewOpen ? 'common.close' : 'common.preview'));
    /** The source is what a finished block shows, like any other code block. */
    let codeOpen = $state(true);
    let fullscreenOpen = $state(false);
    /** Mounts the fullscreen dialog lazily: Dialog needs the app context at
     *  init (useTranslator), which every mounted instance would demand even
     *  while closed — cards that never go fullscreen never pay for it. */
    let fullscreenEverOpened = $state(false);
    /** Frame height in px once the learner resized it; null = default 16:10 geometry. */
    let frameHeight = $state<number | null>(null);

    const uid = Math.random().toString(36).slice(2, 9);
    const codeRegionId = `artifact-code-${uid}`;

    const MIN_FRAME_PX = 256;
    const MAX_FRAME_VIEWPORT_SHARE = 0.85;

    let frameEl: HTMLIFrameElement | null = $state(null);

    function maxFrameHeight(): number {
        return typeof window === 'undefined'
            ? MIN_FRAME_PX
            : Math.max(MIN_FRAME_PX, Math.round(window.innerHeight * MAX_FRAME_VIEWPORT_SHARE));
    }

    // Inline style wins over the 16:10 base CSS once the learner resized.
    const frameStyle = $derived(
        frameHeight !== null
            ? `height: ${frameHeight}px; aspect-ratio: auto; min-height: 0; max-height: none;`
            : ''
    );

    /** Measured frame height while the default 16:10 geometry applies (before
     *  the learner ever resized); feeds the resize separator's aria-valuenow. */
    let measuredHeight = $state(MIN_FRAME_PX);

    // Measure once per frame mount: while `frameHeight` is null the
    // aspect-ratio geometry owns the height (a later window resize can stale
    // the number — it is advisory feedback for screen readers only).
    $effect(() => {
        if (frameEl) {
            measuredHeight = Math.round(frameEl.getBoundingClientRect().height);
        }
    });

    // ── Download ──────────────────────────────────────────────────────────

    const fileName = $derived.by(() => {
        const title = /<title[^>]*>\s*([^<]*?)\s*<\/title>/i.exec(code)?.[1] ?? '';
        const slug = title.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
        return `${slug || 'document'}.${isSvg ? 'svg' : 'html'}`;
    });

    function download() {
        if (typeof document === 'undefined') return;
        // A download is never navigated, so nothing executes from it.
        const url = URL.createObjectURL(new Blob([code], {type: isSvg ? 'image/svg+xml' : 'text/html'}));
        const anchor = document.createElement('a');
        anchor.href = url;
        anchor.download = fileName;
        anchor.click();
        setTimeout(() => URL.revokeObjectURL(url), 10_000);
    }

    // ── Popout (new tab) ──────────────────────────────────────────────────

    function escapeHtml(value: string): string {
        return value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function popout() {
        if (typeof document === 'undefined') return;
        // The wrapper page below is written by this app and holds no
        // model-written script — only the sandboxed iframe carrying the
        // document. That keeps the generated code in its opaque-origin
        // sandbox, unlike a blob URL of the raw code (same-origin!).
        const documentAttributes = code.replace(/&/g, '&amp;').replace(/"/g, '&quot;');
        const wrapper = `<!doctype html><html><head><meta charset="utf-8"><title>${escapeHtml(previewTitle)}</title>`
            + `<style>html,body{margin:0;height:100%;overflow:hidden}iframe{position:fixed;inset:0;width:100%;height:100%;border:0;background:#fff}</style>`
            + `</head><body><iframe srcdoc="${documentAttributes}" sandbox="${sandbox}" title="${escapeHtml(previewTitle)}"></iframe></body></html>`;
        const url = URL.createObjectURL(new Blob([wrapper], {type: 'text/html'}));
        const anchor = document.createElement('a');
        anchor.href = url;
        anchor.target = '_blank';
        anchor.rel = 'noopener';
        anchor.click();
        setTimeout(() => URL.revokeObjectURL(url), 60_000);
    }

    // ── Inline frame resize ───────────────────────────────────────────────

    let resizeDrag: {startY: number; startHeight: number; max: number} | null = null;

    function startResize(event: PointerEvent) {
        if (event.pointerType === 'mouse' && event.button !== 0) return;
        // Pointer capture keeps the drag events flowing to the handle even
        // while the pointer travels over the iframe (which would otherwise
        // swallow them).
        (event.currentTarget as HTMLElement | null)?.setPointerCapture?.(event.pointerId);
        resizeDrag = {
            startY: event.clientY,
            startHeight: frameEl?.getBoundingClientRect().height || MIN_FRAME_PX,
            max: maxFrameHeight()
        };
    }

    function moveResize(event: PointerEvent) {
        if (!resizeDrag) return;
        frameHeight = Math.min(
            resizeDrag.max,
            Math.max(MIN_FRAME_PX, Math.round(resizeDrag.startHeight + event.clientY - resizeDrag.startY))
        );
    }

    function endResize() {
        resizeDrag = null;
    }

    function resizeKeydown(event: KeyboardEvent) {
        const max = maxFrameHeight();
        const current = frameEl?.offsetHeight ?? MIN_FRAME_PX;
        let next: number;
        switch (event.key) {
            case 'ArrowUp': next = current + 32; break;
            case 'ArrowDown': next = current - 32; break;
            case 'PageUp': next = current + 128; break;
            case 'PageDown': next = current - 128; break;
            case 'Home': next = MIN_FRAME_PX; break;
            case 'End': next = max; break;
            default: return;
        }
        event.preventDefault();
        frameHeight = Math.min(max, Math.max(MIN_FRAME_PX, next));
    }
</script>

{#if streaming}
    {#key passthroughKey}
        <!-- The stock preview button stays hidden here: its HtmlPreviewFrame
             looks different from the artifact card that replaces this block
             once the message is final, so the preview UI would visibly swap
             mid-message. The card opens its own preview instead. -->
        <CodeBlockNode
            {node}
            {context}
            {isDark}
            {codeBlockOptions}
            showPreviewButton={false}
            {showFontSizeButtons}
            {htmlPreviewAllowScripts}
            {htmlPreviewSandbox}
        />
    {/key}
{:else}
    <div class="code-block-container artifact-card">
        <div class="code-block-header artifact-header">
            <span class="code-block-header__label artifact-label">{previewTitle}</span>
            <div class="code-block-header__actions artifact-actions">
                <CopyActionButton source={code}/>
                <button
                    type="button"
                    class="code-action-btn"
                    onclick={download}
                    aria-label={t('common.download')}
                    title={t('common.download')}
                >
                    <svg viewBox="0 0 24 24" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/></g></svg>
                </button>
                <button
                    type="button"
                    class="code-action-btn"
                    onclick={popout}
                    aria-label={t('common.openInTab')}
                    title={t('common.openInTab')}
                >
                    <svg viewBox="0 0 24 24" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" x2="21" y1="14" y2="3"/></g></svg>
                </button>
                <button
                    type="button"
                    class="code-action-btn"
                    onclick={() => {
                        fullscreenEverOpened = true;
                        fullscreenOpen = true;
                    }}
                    aria-label={t('common.fullscreen')}
                    title={t('common.fullscreen')}
                >
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"/></svg>
                </button>
                <!-- The package's own preview button (CodeBlockNode): same
                     class and toggle, only its eye icon is swapped for the
                     app's play/stop pair — play starts the opt-in preview,
                     stop closes it — with the label following the state.
                     Its hover tooltip relies on helpers the package does
                     not export, hence the native title like the
                     neighbouring buttons. -->
                <button
                    type="button"
                    class="code-action-btn"
                    onclick={() => (previewOpen = !previewOpen)}
                    aria-label={previewLabel}
                    title={previewLabel}
                >
                    {#if previewOpen}
                        <StopIcon aria-hidden="true"/>
                    {:else}
                        <PlayIcon aria-hidden="true"/>
                    {/if}
                </button>
                <button
                    type="button"
                    class="code-action-btn"
                    class:source-open={codeOpen}
                    onclick={() => (codeOpen = !codeOpen)}
                    aria-expanded={codeOpen}
                    aria-controls={codeRegionId}
                    aria-label={t('common.source')}
                    title={t('common.source')}
                >
                    <svg viewBox="0 0 24 24" aria-hidden="true" class="chevron"><path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m9 18l6-6l-6-6"/></svg>
                </button>
            </div>
        </div>

        {#if previewOpen}
            <div class="artifact-frame-host">
                <iframe
                    bind:this={frameEl}
                    class="artifact-frame"
                    style={frameStyle}
                    title={previewTitle}
                    srcdoc={previewDocument}
                    {sandbox}
                ></iframe>
                <!-- A resizable separator is focusable by design (ARIA authoring
                     practices: separator + tabindex + arrow keys + value
                     semantics), and its pointer handlers are the resize gesture
                     itself. -->
                <!-- svelte-ignore a11y_no_noninteractive_tabindex -->
                <!-- svelte-ignore a11y_no_noninteractive_element_interactions -->
                <div
                    class="artifact-resize"
                    role="separator"
                    aria-orientation="horizontal"
                    aria-label={t('common.resize')}
                    aria-valuemin={MIN_FRAME_PX}
                    aria-valuemax={maxFrameHeight()}
                    aria-valuenow={Math.round(frameHeight ?? measuredHeight)}
                    tabindex="0"
                    onpointerdown={startResize}
                    onpointermove={moveResize}
                    onpointerup={endResize}
                    onpointercancel={endResize}
                    onkeydown={resizeKeydown}
                ></div>
            </div>
        {/if}

        {#if codeOpen}
            <div class="artifact-code" id={codeRegionId}>
                {#key passthroughKey}
                    <!-- The stock code block, minus its own header chrome: the
                         source view looks exactly like a normal code block in
                         the chat (editor, highlighting, line numbers). -->
                    <CodeBlockNode
                        {node}
                        {context}
                        {isDark}
                        {codeBlockOptions}
                        showHeader={false}
                        {showFontSizeButtons}
                        {htmlPreviewAllowScripts}
                        {htmlPreviewSandbox}
                    />
                {/key}
            </div>
        {/if}
    </div>

    {#if fullscreenEverOpened}
        <Dialog
            open={fullscreenOpen}
            onOpenChange={open => (fullscreenOpen = open)}
            title={previewTitle}
            contentProps={{class: 'artifact-dialog'}}
        >
            {#snippet children()}
                <iframe class="artifact-dialog-frame" title={previewTitle} srcdoc={previewDocument} {sandbox}></iframe>
            {/snippet}
        </Dialog>
    {/if}
{/if}

<style>
    /* Card chrome (outline, header, label, icon buttons) reuses the global
       code-block classes restyled by Markdown.svelte; these rules only cover
       what is specific to the artifact card. */

    .artifact-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--space-2);
    }

    .artifact-actions {
        display: flex;
        align-items: center;
        gap: var(--space-1);
    }

    /* The source-toggle chevron turns with the panel, like the stock collapse
       chevron. The rotation sits on the svg root, which spins around its own
       center — rotating the path instead would swing it around the viewBox
       origin (top-left) and offscreen. Closed points down, open points up. */
    .artifact-actions .chevron {
        rotate: 90deg;
        transition: rotate var(--duration-fast) var(--easing-default);
    }

    .source-open .chevron {
        rotate: -90deg;
    }

    .artifact-frame-host {
        display: flex;
        flex-direction: column;
        margin-top: var(--space-2);
    }

    /* Same geometry budget as the inline HTML preview stopgap in
       Markdown.svelte: 16:10 of the message column, 16rem floor, 70vh cap. */
    .artifact-frame {
        display: block;
        width: 100%;
        height: auto;
        aspect-ratio: 16 / 10;
        min-height: 16rem;
        max-height: 70vh;
        border: none;
        /* Intentionally raw: documents render on a white canvas regardless
           of theme, like a browser page (the dark-mode treatment the stock
           preview gets only recolors its chrome, never the document). The
           fullscreen frame and the popout wrapper paint the same canvas. */
        background: #fff;
    }

    /* The handle's height matches the code-action icon size (14px — the one
       untokenized size on the card; no token exists for it). */
    .artifact-resize {
        display: flex;
        align-items: center;
        justify-content: center;
        height: 0.875rem;
        border-radius: 0 0 var(--corner-md) var(--corner-md);
        color: var(--color-text-muted);
        cursor: row-resize;
        touch-action: none;
    }

    .artifact-resize::after {
        content: '';
        width: var(--space-10);
        height: var(--space-1);
        border-radius: var(--corner-full);
        background: var(--color-border);
        transition: background var(--duration-fast) var(--easing-default);
    }

    .artifact-resize:hover::after,
    .artifact-resize:focus-visible::after {
        background: var(--color-text-muted);
    }

    /* Divides the frame from the source panel. It sits on the pair, not on
       the panel: with the preview closed (the default) the source follows
       the header directly and would double the header's own divider. */
    .artifact-frame-host + .artifact-code {
        border-top: var(--divider);
    }

    /* The stock code block renders headerless inside the source panel; the
       scoped-parent + global-child selector outranks Markdown.svelte's plain
       `div.code-block-container` outline, so the panel reads as one surface
       with the card. The code block keeps its own height cap and scrolling. */
    .artifact-code :global(div.code-block-container) {
        border: none;
        border-radius: 0;
        background: none;
    }

    /* The fullscreen dialog renders through a portal, so its sizing override
       must be global; the two-class selector outranks Dialog's own
       `.dialog-content` rule regardless of CSS order. */
    :global(.dialog-content.artifact-dialog) {
        display: grid;
        grid-template-rows: auto 1fr;
        width: min(90vw, 72rem);
        max-width: 90vw;
        height: min(85dvh, 60rem);
        padding: var(--space-3);
    }

    .artifact-dialog-frame {
        width: 100%;
        height: 100%;
        border: var(--divider);
        border-radius: var(--corner-sm);
        /* Same white document canvas as .artifact-frame. */
        background: #fff;
    }
</style>
