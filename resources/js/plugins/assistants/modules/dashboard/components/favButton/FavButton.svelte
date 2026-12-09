<script lang="ts">

    import FavouriteIcon from '$lib/components/ui/icons/iconset/FavouriteIcon.svelte';
    import ButtonWithTooltip from '$lib/components/ui/button/ButtonWithTooltip.svelte';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte';

    const {__} = useTranslator();

    let {
        id,
        isActive = false,
        onchange,
    } = $props <{
        id?: string;
        isActive: boolean;
        onchange?: (value: boolean) => void | Promise<void>;
    }>();

    /** Optimistic flip; rolls back when `onchange` rejects (server refusal). */
    async function onclick(e: MouseEvent) {
        e.preventDefault();
        e.stopPropagation();
        const next = !isActive;
        isActive = next;
        try {
            await onchange?.(next);
        } catch {
            isActive = !next;
        }
    }


</script>

<ButtonWithTooltip
        {id}
        variant="stroke"
        iconLeft={FavouriteIcon}
        tooltip={__('assistants.detail.favourite_aria')}
        aria-pressed={isActive}
        class={isActive ? 'fav-btn--active' : undefined}
        {onclick}
/>

<style>
    :global(.btn.fav-btn--active .btnIcon) {
        fill: currentColor;
    }
</style>
