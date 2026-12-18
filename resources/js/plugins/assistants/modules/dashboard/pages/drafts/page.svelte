<script lang="ts">
    import AssistantBrowser from '$plugins/assistants/modules/dashboard/components/assistantBrowser/AssistantBrowser.svelte';
    import { readBrowserUrlState } from '$plugins/assistants/modules/dashboard/components/assistantBrowser/browserUrlState.js';
    import { useApp } from '$lib/app/hooks/useApp.svelte.js';
    import { useTranslator } from '$lib/app/hooks/useTranslator.svelte.js';
    import { useToastContext } from '$lib/components/ui/toast/ToastContext.svelte.js';
    import { createAssistantListContext } from '$plugins/assistants/modules/dashboard/contexts/AssistantListContext.svelte.js';
    import { ASSISTANT_DRAFT_DISPLAY_INCLUDES } from '$plugins/assistants/api/resources/assistantsClient.js';
    import { assistantOptionsStore } from '$plugins/assistants/stores/AssistantOptionsStore.svelte';
    import Page from '$lib/components/ui/page/Page.svelte';
    import DashboardHeader from '$plugins/assistants/components/breadcrumb/DashboardHeader.svelte';

    /**
     * The kernel's route renderer instantiates page components without passing
     * any props (see core's ChatIndex.svelte), so this interface is intentionally
     * empty.
     */
    interface Props {}

    const {}: Props = $props();

    const { __ } = useTranslator();
    assistantOptionsStore.load();
    // This page owns the list: it is created here, published to the subtree
    // (AssistantBrowser picks it up via useAssistantListContext), and released
    // when the page unmounts.
    // Own, never-released assistants. Their review history rides along: a
    // submission that was denied shows its verdict on the card.
    // An unreleased assistant's content lives on its draft row: the cards read it from there.
    const list = createAssistantListContext(useApp(), useToastContext(), ['reviews', ...ASSISTANT_DRAFT_DISPLAY_INCLUDES]);

    // Search text and category filters are event-driven: the search bar and
    // category bar report commits via callbacks, and each handler applies the
    // (page-specific) filter to the list. Seeding from the URL happens before
    // the single initial request below.
    const initial = readBrowserUrlState();
    let searchQuery = $state(initial.query);
    let activeFilters = $state(initial.categories);

    function applyFilter() {
        list.setFilter({
            name: searchQuery,
            assistant_category: [...activeFilters],
            is_draft_only: true,
            // Drafts others shared with me live on the "shared" page instead.
            is_creator: true
        });
    }

    function handleSearchChange(query: string) {
        searchQuery = query;
        applyFilter();
    }

    function handleFilterChange(filters: Set<string>) {
        activeFilters = filters;
        applyFilter();
    }

    applyFilter();
</script>

<Page>
    {#snippet header()}
        <DashboardHeader title={__('assistants.drafts.title')} />
    {/snippet}
    <div class="page-content">
        <AssistantBrowser
            {searchQuery}
            {activeFilters}
            onSearchChange={handleSearchChange}
            onFilterChange={handleFilterChange}
            emptyTitle={__('assistants.drafts.empty_title')}
            emptyDescription={__('assistants.drafts.empty_description')}
        />
    </div>
</Page>

<style>
    .page-content {
        display: flex;
        flex-direction: column;
        gap: var(--space-5);
        max-width: 80rem;
        width: 100%;
        margin: 0 auto;
        padding: var(--space-6);
    }
</style>
