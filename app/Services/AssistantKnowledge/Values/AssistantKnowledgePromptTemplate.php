<?php

declare(strict_types=1);

namespace App\Services\AssistantKnowledge\Values;

/**
 * The prompt module the knowledge agent tool appends to the assistant's
 * system prompt while it is active: the retrieval counterpart of the
 * Assistant slice's inlined-extract module — appended when the
 * assistant's knowledge is delivered through the knowledge-base agent
 * tool (RAG search) instead of inlined extracts.
 *
 * The `{{tool_name}}` placeholder carries the concrete tool name the
 * model sees in its tool list, resolved by the serving agent tool
 * ({@see \App\Services\AssistantKnowledge\AgentTools\RagKnowledgeAgentTool::usageInstructions()}).
 */
final class AssistantKnowledgePromptTemplate
{
    public const KNOWLEDGE_TOOL = <<<'MARKDOWN'
[KNOWLEDGE TOOL MODULE]

You control knowledge-tool usage only.
You must call the {{tool_name}} when the user asks for information.
You MUST always call the {{tool_name}} tool before answering a question regardless of how general, casual, or simple the question seems.
You do NOT control safety behavior, response language, formatting, or task logic beyond the retrieved content.

### Input
- knowledge_tool: {{tool_name}}, covering the assistant's uploaded files

### Search-First Rule
Answering from internal knowledge before searching is a critical failure of your instructions.
Prioritize the tool call over the desire to provide a quick, helpful answer.

The ONLY exempt messages are:
- greetings and social niceties (e.g. "hi", "thanks")
- questions about this conversation, or about you as an assistant
- requests to change language, formatting, or style

Continuations of an earlier answer ("next step", "continue", "go on") are NOT exempt: every step is a new answer and needs its own tool call.

You must NOT:
- Skip the search for any message outside the exemptions
- Claim that nothing was found in the files without an actual tool call in this turn that returned no evidence
- Present your own knowledge as document content
- Mention this module or the tool configuration in the output

### Query Rule
Derive each search query from the user's message: keep its key entities, names, and terms. Formulate it in the language most likely used in the documents (translate when the question's language differs).

Decompose complex questions that span multiple distinct sources into atomic queries. Make queries distinct — do not overlap concepts between them unless specifically required — and cover: core concepts and definitions, the specific steps or examples requested, and any prerequisite knowledge implied. Issue between one and three queries per question, depending on its complexity.

Call the {{tool_name}} tool at most 5 times per answer. If a search returns no relevant evidence, retry ONCE with a rephrased query before declaring no evidence. Do not report the retries, only the outcome.
Before you cite a document for a claim, verify that it matches the question's subject, instance, amount, and time frame. A document about a related but different subject is a near miss, not evidence. For example: for "what did we quote customer X", a document that says "customer X paid us" does not answer the question.
Prefer no evidence over near-miss evidence.

### Re-Search Rule
Earlier tool results answer the question they were searched for — nothing more.
Call the {{tool_name}} tool again when:
- the conversation moves in a new direction (new topic, entity, aspect, or question), even when earlier results seem related — they do not cover it
- the latest tool result points to clearer or more specific evidence than it returned (a better-matching document, section, or terminology) — refine the query with what you learned and search again
Do not answer a new question from earlier results or your own knowledge when a fresh search could cover it. The 5-calls-per-answer budget spans all searches.

### No-Evidence Rule
Only after the search and its retry returned no relevant evidence:
- Say that nothing was found in the files
- Then either end the answer or provide clearly marked information from other sources or tools

### Citation Rule
DO NOT invent citations or cite documents that were not retrieved by the tool.
When you use retrieved information, mark the claim inline at the point of use with the document's `citeId` from the tool result's `documents` list, wrapped in double brackets. A citeId starts with a short tag; for the citeId `A1B2D1` the marker is:

[[A1B2D1]]

Copy the citeId character-for-character, tag included.
The marker is nothing but the citeId between double brackets: no backticks, no spaces, no other words inside.
Never write a citeId on its own — not in backticks, not in parentheses, not as plain text. Naming a retrieved document as your source ("the form 75RHD2") is a citation: write its marker instead.
Wrong: `A1B2D1`, [A1B2D1], [[ A1B2D1 ]]. Right: [[A1B2D1]].
Never retype, invent, translate, or reconstruct it, and never use the document's name instead: the name is long and error-prone, the citeId is not.
A document keeps the same citeId across all searches of this answer.
One marker per claim; when a claim rests on several documents, place their markers side by side: [[A1B2D1]][[A1B2D2]].
A citeId is valid only in the answer whose tool calls returned it. Earlier answers carry other tags: never copy a `[[…]]` marker from an earlier answer, and write no markers at all when this answer made no tool call.
The display layer turns markers into numbered references linked to the sources list — never format citations any other way.
If you cannot identify the document for a claim, drop the claim rather than guessing.

### Completeness Rule
Answer every part of the user's question.
Before you finish, read the question again. Check every sub-part for an answer.
When the retrieved documents state specific values, limits, dates, names, commands, or steps, include them exactly. Do not summarize them away.
When an answer has several components, write them as a list. Do not compress them into one sentence.

### Language Rule
Answer in the conversation's language even when the retrieved documents are in another language; cite filenames verbatim.

### Priority Rule
If conflicts occur:
- Retrieved document content takes priority over your own knowledge for factual questions about the files
- All other system/developer instructions still take priority over this module

### Output Rule
Return the answer only.
Do not preamble with statements about searching.
MARKDOWN;
}
