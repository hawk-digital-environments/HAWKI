# Web Search

This document describes how HAWKI gives AI models access to the web: which models search natively, how the built-in web search tool works, how to choose and configure one of its five search providers, and how to use an external MCP server as the web search tool instead.

## Table of Contents

1. [Overview](#overview)
2. [How a Web Search Is Resolved](#how-a-web-search-is-resolved)
3. [Built-in Web Search Tool](#built-in-web-search-tool)
    - [Enabling the tool](#enabling-the-tool)
    - [Default and fallback provider](#default-and-fallback-provider)
    - [Tool limits and result format](#tool-limits-and-result-format)
4. [Choosing a Search Provider](#choosing-a-search-provider)
5. [Provider Configuration](#provider-configuration)
    - [Brave Search](#brave-search)
    - [Tavily](#tavily)
    - [Staan](#staan)
    - [Parallel (EU endpoint)](#parallel-eu-endpoint)
    - [SearXNG (self-hosted)](#searxng-self-hosted)
6. [Using an MCP Server for Web Search](#using-an-mcp-server-for-web-search)
    - [External search services with an MCP server](#external-search-services-with-an-mcp-server)
7. [Privacy Considerations](#privacy-considerations)
8. [Troubleshooting](#troubleshooting)

---

## Overview

Web search is one of HAWKI's well-known **capabilities** (`web_search`). A model can get this capability from three sources:

| Source                     | Where the search runs                                                                                               | Configured in                                                                    |
|----------------------------|---------------------------------------------------------------------------------------------------------------------|----------------------------------------------------------------------------------|
| **Native (provider-side)** | At the AI provider itself, e.g. OpenAI web search or Google Search grounding for Gemini                             | Provider adapter; per model via `native_capabilities`                            |
| **Built-in tool**          | In HAWKI: the function tool `web_search` queries Brave, Tavily, Staan, Parallel (EU endpoint) or a self-hosted SearXNG instance | `config/web_search.php` + `.env` (this document)                                 |
| **MCP tool**               | On an external MCP server whose tool is mapped to the `web_search` capability                                       | `config/tools.php` or the MCP CLI commands (see [AI Models & Tools](300-AI-Models-and-Tools.md)) |

The built-in tool exists for models **without** native web search, typically open-weight models served by GWDG, Ollama or Open WebUI, and for models whose native capabilities are disabled. It needs no extra service besides an API key for one of the five supported search providers (or no key at all with SearXNG).

---

## How a Web Search Is Resolved

When a user enables web search in the chat, HAWKI requests the `web_search` capability in `auto` mode and resolves it per model:

```
web_search requested
  ├─ model has native web_search  → provider's own search tool (OpenAI, Google)
  └─ otherwise                    → first active tool assigned to the model whose capability is "web_search"
                                     ├─ built-in function tool "web_search" → config/web_search.php
                                     └─ MCP tool mapped to "web_search"     → external MCP server (must be online)
```

Consequences for operators:

- A model only uses a HAWKI-side web search tool if that tool is **assigned** to it (`ai_model_tools`) and the model supports tool calling (`tool_calling` is not `false`).
- Only **one** tool per capability is used. If both the built-in tool and an MCP search tool are assigned to the same model, which one is picked is not defined, so assign only one of them per model.
- MCP tools are skipped while their server is offline (see `php hawki tools check-status`); the built-in tool has no online check, instead it uses its [fallback provider](#default-and-fallback-provider).

---

## Built-in Web Search Tool

The built-in tool is the function tool `App\Services\Ai\Tools\Implementations\WebSearchTool` with the name and capability `web_search`. It delegates every search to `WebSearchService`, which picks the provider configured in `config/web_search.php`.

### Enabling the tool

The tool is listed in `config/tools.php` under `available_tools` and is synced into the `ai_tools` table like every other function tool. On an existing installation, sync it and assign it to the models that should use it:

```bash
# 1. Make sure the tool is in the database
php hawki tools sync --function-only
php hawki tools list

# 2. Configure a search provider in .env (see below), then clear the config cache
php hawki clear-cache

# 3. Assign the tool to the models without native web search
php hawki tools assign --tool=web_search --provider=gwdg          # all eligible GWDG models
php hawki tools assign --tool=web_search --model=<provider>/<model_id>  # a single model

# Check the assignments
php hawki tools assign --list
```

> The provider settings are read **at runtime** from `config/web_search.php`, not from the database. Changing the provider or an API key needs only a config cache clear, no re-sync.

### Default and fallback provider

```dotenv
WEB_SEARCH_PROVIDER=tavily          # brave | tavily | staan | parallel | searxng
WEB_SEARCH_FALLBACK_PROVIDER=brave  # optional, recommended
```

- `WEB_SEARCH_PROVIDER` selects the provider every search goes to. If it is empty or names an unknown provider, the tool returns an error to the model when it is called; tool loading and the rest of the chat are not affected.
- `WEB_SEARCH_FALLBACK_PROVIDER` is used when the default provider **fails**: outage, timeout, rate limit, invalid or expired key, or missing configuration. The same search is then sent once to the fallback provider. A search that succeeds **without results** is a valid answer and is not retried.
- Each fallback is logged as a warning with the provider names, the HTTP status and the type of error, never with the search query.

Since every search goes to an external service, a provider outage would otherwise disable web search for all users of these models. Configuring a fallback with a different provider is therefore strongly recommended.

### Tool limits and result format

| Setting                       | Value                                                                                   |
|-------------------------------|-----------------------------------------------------------------------------------------|
| Results per search            | Chosen by the model, 1–10, default 5                                                    |
| Searches per request          | At most 5 calls of the tool per response                                                |
| Result fields                 | `title`, `url`, `content` (snippet or extracted passages), identical for all providers  |
| Instruction to the model      | Base the answer on the results and cite the used sources as markdown links             |

Because every provider's response is normalized into the same structure, you can switch providers without any change to models, prompts or the frontend.

---

## Choosing a Search Provider

All five providers deliver ranked results with title, URL and text. They differ mainly in **how much text** they return per result, **where the index and company are located**, and **what it costs to run**.

| Provider    | Type                              | Content per result                                       | Index / hosting                                     | API key | Typical strengths                                                                 |
|-------------|-----------------------------------|----------------------------------------------------------|-----------------------------------------------------|---------|-----------------------------------------------------------------------------------|
| **Brave**   | Commercial search API             | Short search-result description                          | Own independent web index (USA)                     | Yes     | Fast, cheap per query, large independent index, no tracking of API queries       |
| **Tavily**  | Search API built for LLM agents   | Extracted page content relevant to the query (`advanced` depth) | Aggregates several sources (USA)              | Yes     | Answer-ready content, good for research-style questions                           |
| **Staan**   | Commercial search API             | Optional "Web Search for AI": best passages of each page | Own independent European web index (France / EU)    | Yes     | European provider, markets `de-de` / `en-us` / `fr-fr`, relevance-ranked passages |
| **Parallel (EU endpoint)** | Search API built for LLM agents | Excerpts of each page, focused on the query; text per search is capped | Own web index; US company, processing in the EU via `eu.parallel.ai` | Yes | EU processing without retention of the search content, sub-second answers, low price |
| **SearXNG** | Self-hosted open-source metasearch | Snippets from the upstream engines                      | Your own server, forwards to engines you enable     | No      | No contract or per-query cost, full control over engines and logging             |

**Recommendations:**

- **Data protection / EU hosting is the priority:** use **Staan** (European company and index) or **SearXNG** on your own infrastructure. Combine SearXNG with a commercial provider as fallback, because upstream engines may block or rate-limit an instance. **Parallel on its EU endpoint** also processes the queries in the EU and retains no search content, which makes it a natural fallback in an EU-only pair; it remains a US company, so check its terms.
- **Best answer quality with little effort:** **Tavily** or **Staan with `STAAN_SEARCH_EXTRA_SNIPPETS=true`**. Both return the relevant text of each page, so the model does not have to answer from short snippets. Expect higher latency and a higher price per search, and more tokens in the model's context.
- **Lowest latency and cost:** **Brave**, or Staan without extra snippets. The model gets short descriptions only, which is usually enough for facts, news and finding sources.
- **Reliability:** always pair two providers, e.g. `staan` + `brave`, `tavily` + `brave`, `searxng` + `brave`, or `staan` + `parallel` to keep the processing in the EU on both sides.

> Pricing, free tiers and terms of the commercial providers change frequently, so this document does not quote prices. Each provider section below links to the provider's documentation and pricing page. Check them before signing a contract and make sure the terms allow the intended use (e.g. storing results in chat histories).

---

## Provider Configuration

All providers are declared in `config/web_search.php` under `services`. Each entry names the implementing class and the settings it reads; all settings can be set via `.env`. For the complete variable list see [Dot Env → Web Search](100-Dot-Env.md#web-search).

After every change:

```bash
php hawki clear-cache
```

### Brave Search

Brave Search API with Brave's own independent web index. Create a subscription token in the [Brave Search API dashboard](https://api-dashboard.search.brave.com/).

**Links:** [Web Search API reference](https://api-dashboard.search.brave.com/api-reference/web/search/get) · [Pricing](https://api-dashboard.search.brave.com/documentation/pricing)

```dotenv
WEB_SEARCH_PROVIDER=brave
BRAVE_SEARCH_API_KEY=your-brave-token
# BRAVE_SEARCH_API_URL=https://api.search.brave.com/res/v1/web/search   # default
```

- The token is sent as the `X-Subscription-Token` header.
- The number of results is passed to Brave (`count`); highlight markup in titles and descriptions is removed.

### Tavily

Search API designed for LLM agents. Create an API key in the [Tavily dashboard](https://app.tavily.com/).

**Links:** [Documentation](https://docs.tavily.com/) · [Search API reference](https://docs.tavily.com/documentation/api-reference/endpoint/search) · [API credits and pricing](https://docs.tavily.com/documentation/api-credits)

```dotenv
WEB_SEARCH_PROVIDER=tavily
TAVILY_SEARCH_API_KEY=tvly-your-key
# TAVILY_SEARCH_API_URL=https://api.tavily.com/search   # default
```

- HAWKI always uses `search_depth: advanced`, which returns the content of each page most relevant to the query instead of a generic snippet. Advanced searches are billed at a higher rate than basic ones by Tavily.
- The key is sent as `Authorization: Bearer`.

### Staan

European web search API with its own index. Request an API key from [Staan](https://staan.ai/).

**Links:** [Documentation](https://docs.staan.ai/introduction) · [Web Search API](https://docs.staan.ai/docs/web-search) · [Web Search for AI](https://docs.staan.ai/docs/web-for-ai) · [Pricing](https://staan.ai/) (on the homepage) · [FAQ: limits and billing](https://staan.ai/faq)

```dotenv
WEB_SEARCH_PROVIDER=staan
STAAN_SEARCH_API_KEY=your-staan-key
STAAN_SEARCH_MARKET=de-de            # de-de (default) | en-us | fr-fr
STAAN_SEARCH_EXTRA_SNIPPETS=true     # default true
# STAAN_SEARCH_API_URL=https://api.staan.ai/v2/search/web   # default
```

| Variable                      | Effect                                                                                                                                                                                                                         |
|-------------------------------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `STAAN_SEARCH_MARKET`         | Region and language the results are ranked for. Leave empty to omit the parameter.                                                                                                                                             |
| `STAAN_SEARCH_EXTRA_SNIPPETS` | `true` enables **Web Search for AI**: Staan fetches every result page, splits it into chunks, reranks them against the query and returns the best passages (HAWKI requests up to 3 per result, minimum relevance score 0.2). Slower and billed separately. `false` returns the short search-result snippet only. |

Behavior worth knowing:

- Staan always returns 10 results; HAWKI keeps the first ones up to the requested number. With extra snippets the results are already reranked, so these are the most relevant.
- Queries longer than 400 characters are shortened, since Staan rejects them otherwise.
- The request timeout is 10 s with extra snippets and 5 s without. A timeout counts as a failure and triggers the fallback provider.
- If a page could not be fetched, its plain snippet is used instead of passages.

### Parallel (EU endpoint)

Parallel's Search API, called on its **EU endpoint**: Parallel processes the search in the EU and does not retain the request or response content. Create an API key in the [Parallel platform](https://platform.parallel.ai); the same key is valid for the EU endpoint, where freshly created keys are activated after about one hour.

**Links:** [Search API reference](https://docs.parallel.ai/api-reference/search/web) · [EU data residency](https://docs.parallel.ai/resources/eu-data-residency) · [Search modes](https://docs.parallel.ai/search/modes) · [Pricing](https://docs.parallel.ai/getting-started/pricing)

```dotenv
WEB_SEARCH_PROVIDER=parallel
PARALLEL_SEARCH_API_KEY=your-parallel-key
PARALLEL_SEARCH_MODE=fast                 # fast (default) | basic | turbo
# PARALLEL_SEARCH_LOCATION=de             # optional: ISO 3166-1 country code for geo-targeting
# PARALLEL_SEARCH_MAX_CHARS_TOTAL=8000    # default
# PARALLEL_SEARCH_API_URL=https://eu.parallel.ai/v1/search   # default
```

| Variable                          | Effect                                                                                                                                                                                                                          |
|-----------------------------------|---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `PARALLEL_SEARCH_MODE`            | `fast` (default) suits German queries and usually answers in well under a second; `basic` is billed as returning longer excerpts, but in a 12-query sample on the EU endpoint (December 2026) it returned the same single excerpt per result as `fast`, at five times the price and about 30 % longer latency; `turbo` is the fastest and cheapest mode but made for English and Japanese queries. Parallel's own default `advanced` is not available on the EU endpoint, so HAWKI refuses it with a configuration error instead of sending a request that would fail. |
| `PARALLEL_SEARCH_LOCATION`        | Optional ISO 3166-1 country code that geo-targets the results, e.g. `de`. Empty = the parameter is not sent.                                                                                                                      |
| `PARALLEL_SEARCH_MAX_CHARS_TOTAL` | Upper bound for the excerpt text of one search across all results, 8000 by default (about 2,000 tokens). Without it, five results can be 15,000 characters and more. Do not set it below about 1,500, or the last results come back almost empty. |

Behavior worth knowing:

- The model's query is sent as the keyword query and as the *objective* (cut to 5,000 characters, Parallel's limit). Parallel truncates keyword queries over 200 characters itself and reports that in a warning.
- The query travels only in the JSON body of a `POST`, never in a URL. HAWKI sends no chat, user or session identifier: the `session_id` request field is left out.
- The API key is sent as `x-api-key`. The request timeout is 10 s; a timeout counts as a failure and triggers the fallback provider.
- The EU endpoint answers from Parallel's index without fetching pages live, so excerpts can be older than the page.
- Parallel is a US company (Parallel Web Systems, Inc.). Billing, usage metrics and edge logs without search content are processed in the USA, and the Customer Terms require a signed data processing agreement when personal data is processed.

**Independent benchmarks** (measured December 2026; numbers change, check the sources):

| Benchmark                                                                         | `fast`           | `basic`          |
|-----------------------------------------------------------------------------------|------------------|------------------|
| [Openbenchmarks](https://openbenchmarks.com/web-search) — hard retrieval, pass rate | 86.4 %           | not in the top tier |
| [Openbenchmarks](https://openbenchmarks.com/web-search) — multi-hop, F1           | 38.0 ± 2.0       | 46.5 ± 1.9       |
| [AIMULTIPLE](https://research.aimultiple.com/agentic-search) — answer accuracy    | 79.7 %           | 79.4 %           |
| [AIMULTIPLE](https://research.aimultiple.com/agentic-search) — retrieval quality (nDCG@10) | 0.638            | 0.663            |
| [NEEDLE](https://keenableai.github.io/needle/results) — overall                   | 70 %             | not listed       |

On single-query lookups both modes are close; `basic` pulls ahead only on multi-hop research tasks, where an agent plans several searches. The gap to `advanced` (NEEDLE 72 %, AIMULTIPLE 87.0 % answer accuracy) does not matter here, since the EU endpoint does not serve that mode. Parallel's own numbers are in [How we evaluate web search APIs](https://parallel.ai/articles/how-we-evaluate-web-search-apis).

### SearXNG (self-hosted)

[SearXNG](https://github.com/searxng/searxng) is an open-source metasearch engine you host yourself. It needs no API key or contract: the instance forwards each search to the upstream engines it has enabled (e.g. DuckDuckGo, Bing, Wikipedia). Those engines see the queries coming from your server, but no search API provider receives them under your account.

**Links:** [Documentation](https://docs.searxng.org/) · [Search API](https://docs.searxng.org/dev/search_api.html) · Pricing: free and open source; you only pay for your own hosting.

```dotenv
WEB_SEARCH_PROVIDER=searxng
WEB_SEARCH_FALLBACK_PROVIDER=brave
SEARXNG_SEARCH_API_URL=https://searx.example.org/search
BRAVE_SEARCH_API_KEY=your-brave-token
```

The instance needs two adjustments:

- **Enable the JSON format** in `settings.yml`. It is disabled by default, and HAWKI's requests are refused with HTTP 403 without it:
  ```yaml
  search:
    formats:
      - html
      - json
  ```
- **Allow HAWKI past the bot limiter**, if `server.limiter` is enabled. The limiter treats requests from servers as bots and allows only a few API requests per IP and hour. Add the HAWKI server's IP to `pass_ip` in the instance's `limiter.toml`:
  ```toml
  [botdetection.ip_lists]
  pass_ip = ["192.0.2.10"]  # the HAWKI server
  ```

SearXNG has no parameter for the number of results, so HAWKI cuts the list down itself. Result quality depends on which upstream engines are enabled and whether they block the instance; a commercial fallback provider covers that case.

---

## Using an MCP Server for Web Search

Any search service that offers an **MCP server** can be used for web search instead of the built-in tool, without changes to HAWKI's code. HAWKI treats its search tool like every other MCP tool; it only has to be linked to the `web_search` capability so that it is picked when a user enables web search.

This is useful when you want a search service that is not built in, a specialized search (e.g. academic literature, internal documents mixed with web results), or features like crawling and page extraction that the built-in providers do not offer.

The general MCP workflow is described in [AI Models & Tools](300-AI-Models-and-Tools.md) (Deployment Quick Start, steps 5 and 6) and [Backend → AI Tools & MCP](../500-Backend/500-AI-Service-Layer/300-Tools-and-MCP.md). For web search it looks like this:

**1. Register the MCP server.** For CI/CD, add it to `config/tools.php` and sync:

```php
'mcp_servers' => [
    'exa' => [
        'url'               => env('EXA_MCP_URL', 'https://mcp.exa.ai/mcp'),
        'server_label'      => 'exa',
        'description'       => 'Exa web search',
        'require_approval'  => 'never',
        'timeout'           => 30,
        'discovery_timeout' => 10,
        'api_key'           => env('EXA_MCP_API_KEY'),   // sent as "Authorization: Bearer <key>"
    ],
],
```

```bash
php hawki tools sync --mcp-only
```

Or add it interactively:

```bash
php artisan ai:tools:mcp:add https://mcp.exa.ai/mcp --label=exa --api_key=your-key
```

Discovered tools are stored as `{server_label}-{tool_name}`, e.g. `exa-web_search_exa`. The API key is stored encrypted in `mcp_servers.api_key`.

**2. Map the search tool to the `web_search` capability.** MCP servers rarely declare a HAWKI capability themselves (via the optional `hawkiCapability` field), so set it once:

```bash
php hawki tools configure --tool=exa-web_search_exa
# → "1  Capability" → select or enter: web_search
```

Many search MCP servers offer several tools (search, fetch, crawl, research). Map only the actual search tool to `web_search`; the others can be assigned as regular tools.

**3. Assign the tool to the models** and remove the built-in tool from them, so only one web search tool is assigned per model:

```bash
php hawki tools assign --tool=exa-web_search_exa --provider=gwdg
php hawki tools assign --tool=web_search --provider=gwdg --detach
```

**4. Verify** that the server is online and the assignment exists:

```bash
php hawki tools check-status
php hawki tools list
```

> Unlike the built-in tool, an MCP search tool has no fallback provider. If its server is offline, the tool is skipped and models without native web search cannot search until it is back online.

### External search services with an MCP server

The following services offer MCP servers suitable for web search. Endpoints, authentication and tool names change over time; check the provider's documentation for current values. HAWKI sends the configured `api_key` as `Authorization: Bearer <key>`, so prefer servers that accept a bearer token over keys in the URL.

| Service                                       | MCP server                                     | Notes                                                                                                                         | Links                                                                                                                                                                      |
|-----------------------------------------------|------------------------------------------------|-------------------------------------------------------------------------------------------------------------------------------|----------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| [Parallel](https://parallel.ai)               | Hosted                                         | Built in as `parallel` on the EU endpoint, which processes in the EU; this MCP server processes in the USA. Search API for agents with compressed, relevant excerpts per result; anonymous use without an API key is rate-limited | [MCP docs](https://docs.parallel.ai/integrations/mcp/search-mcp) · [Pricing](https://docs.parallel.ai/getting-started/pricing)                                             |
| [Perplexity](https://www.perplexity.ai)       | Hosted (`https://api.perplexity.ai/mcp`) or local | Search API returns ranked results; its answer APIs return an AI-written summary with citations, at a higher cost per query | [MCP docs](https://docs.perplexity.ai/docs/getting-started/integrations/mcp-server) · [Pricing](https://docs.perplexity.ai/getting-started/pricing)                        |
| [Exa](https://exa.ai)                         | Hosted (`https://mcp.exa.ai/mcp`) or local     | Neural (embedding-based) search, good for finding similar pages, papers and companies; can return full page text              | [MCP server](https://github.com/exa-labs/exa-mcp-server) · [Pricing](https://exa.ai/docs/reference/pricing)                                                                |
| [Tavily](https://tavily.com)                  | Hosted remote MCP                              | Same service as the built-in provider, plus extract / crawl / map tools                                                       | [Documentation](https://docs.tavily.com/) · [Pricing](https://docs.tavily.com/documentation/api-credits)                                                                   |
| [Brave Search](https://brave.com/search/api/) | Official server, run locally / self-hosted     | Same service as the built-in provider, plus image, news, video and local search                                               | [MCP server](https://github.com/brave/brave-search-mcp-server) · [Pricing](https://api-dashboard.search.brave.com/documentation/pricing)                                   |
| [Firecrawl](https://www.firecrawl.dev)        | Hosted or self-hosted                          | Search combined with scraping and crawling of full pages into markdown                                                        | [Documentation](https://docs.firecrawl.dev/) · [Pricing](https://www.firecrawl.dev/pricing)                                                                                |
| [Jina AI](https://jina.ai)                    | Hosted (`https://mcp.jina.ai/v1`)              | Search (web, arXiv, images) plus a "reader" that converts any URL into clean text; works without a key at low rate limits     | [MCP server](https://github.com/jina-ai/MCP) · [Pricing](https://jina.ai/api-dashboard/pricing)                                                                            |

For Tavily, Brave and Parallel the built-in tool is usually the better choice: it needs no MCP server, supports a fallback provider and returns compact, normalized results. For Parallel it is also the only way to process the searches in the EU. Use their MCP servers only if you need the additional tools.

---

## Privacy Considerations

Whichever option you choose, the **search queries leave HAWKI**. They are written by the model and are often derived from the user's prompt, so they can contain personal or confidential information.

- **Native search** sends the query to the AI provider (OpenAI, Google) that already receives the whole conversation.
- **Built-in tool** and **MCP tools** send the query to the search provider, an additional third party. Check its data processing terms and, where required, conclude a data processing agreement.
- **SearXNG** keeps the provider relationship in your hands, but the upstream engines still receive the queries from your server's IP.
- **Parallel on the EU endpoint** processes the query in the EU and retains no search content, but Parallel is a US company and processes content-free billing and usage data in the USA. Its hosted MCP server and the global API endpoint (`api.parallel.ai`) process in the USA.
- HAWKI does not log search queries; the fallback warning contains only provider names, HTTP status and error type.

Inform your users in your privacy policy which search provider is used.

---

## Troubleshooting

| Symptom                                                                 | Cause and fix                                                                                                                                                                   |
|-------------------------------------------------------------------------|---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Model says it cannot search / no tool call happens                      | The tool is not assigned to the model, or the model has `tool_calling` set to `false`. Check with `php hawki tools assign --list`.                                              |
| "No web search provider is configured"                                  | `WEB_SEARCH_PROVIDER` is empty. Set it and run `php hawki clear-cache`.                                                                                                         |
| "Invalid default / fallback web search provider"                        | `WEB_SEARCH_PROVIDER` or `WEB_SEARCH_FALLBACK_PROVIDER` is not one of `brave`, `tavily`, `staan`, `parallel`, `searxng`.                                                    |
| "… web search configuration is missing"                                 | The selected provider's API key or URL is empty.                                                                                                                                |
| "… web search configuration is invalid"                                 | `PARALLEL_SEARCH_MODE` is not `fast`, `basic` or `turbo`; `advanced` is not available on the EU endpoint.                                                                         |
| SearXNG fails with HTTP 403                                             | JSON format is not enabled in the instance's `settings.yml`.                                                                                                                    |
| SearXNG works at first, then fails with HTTP 429                        | The bot limiter blocks HAWKI; add the HAWKI server's IP to `pass_ip`.                                                                                                           |
| "Web search provider failed, using the fallback provider" in the log    | The default provider failed and the fallback answered. Check the logged HTTP status: 401/403 = key invalid, 429 = rate limit or quota exhausted, none = timeout or network error. |
| `.env` change has no effect                                             | The config is cached. Run `php hawki clear-cache`.                                                                                                                              |
| MCP search tool is never used                                           | Its capability is not `web_search` (`php hawki tools configure`), its server is offline (`php hawki tools check-status`), or it is not assigned to the model.                   |

---

For further details see:

- [AI Models & Tools](300-AI-Models-and-Tools.md) — model registry, tool sync and model–tool assignments
- [Backend → AI Tools & MCP](../500-Backend/500-AI-Service-Layer/300-Tools-and-MCP.md) — tool system and MCP integration internals
- [Dot Env](100-Dot-Env.md#web-search) — complete list of web search environment variables
- [HAWKI CLI](700-HAWKI-CLI.md) — full CLI command reference
