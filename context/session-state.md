# Session State

*Living work log — update at end of each session. Historical detail from the pre-2026-06-08 monolithic AGENTS.md is preserved below.*

## 2026-12-15 — Hide leftover Workspace UI when EXT:workspaces is missing

**Done:** On `fix/security-2.0.9-scheduler-cli-authz`. Without Workspaces: AI Agent context chips / prompt omit workspace; info panel drops Workspace row and Live-or-draft section; MCP Server status bar has no Live badge; OAuth tokens table hides Workspace column. ClickUp: 14zervz3mnn, 14zervz3n21.

**Last touched:** 2026-12-15

---

## 2026-12-11 — Hide workspace MCP tools when EXT:workspaces is missing

**Done:** On `fix/security-2.0.9-scheduler-cli-authz` (PR #51). When Workspaces is not installed: `McpServerFactory` and `McpToolIntrospectorService` skip `Mcp\Tool\Workspace\*` handlers; `McpToolSchemaAugmenter` omits `workspaceId` from schemas/standard params (including dynamic tools). MCP Server toolbar no longer shows “Live (Workspaces not installed)”. ClickUp QC: 14zervz3c0u, 14zervz3c05, 14zervz3c51, 14zervz3c3y.

**Last touched:** 2026-12-11

---

## 2026-12-04 — Chatbot questions are the licence message while the chatbot tools are locked

**Done:** While `t3ac_chatbot_settings_get` is locked (T3AC licence), a question about which chatbots exist ("Which AI chatbots are configured…", "what bots do I have", "list the chatbots", "Welche Chatbots gibt es?") and a change to the chatbot's instructions, look or visibility ("Change the chatbot instructions to…", "Hide the AI chatbot on mobile devices", colour, greeting, language, title) are answered with the licence message, as "Show the AI Chatbot settings" already was. Before, only "chatbot settings / configuration", a rename and a few behaviours (source links, visitor language, "tell the bot") matched, so the rest reached the model, which answered with training data sources, AI Search settings or a made-up menu path. New `AgentToolTurnProcessor::asksAboutChatbotWhileLocked()`, used by `chatbotSettingsNeedLicenceMessage()` (both callers, `AgentRunner::lockedChatbotReply` and `chatbotSettingsDetour`, pass locked = true). A message that names data sources, training, usage or analytics is not matched. A licensed chatbot is unchanged. Tests: `AgentLockedChatbotReplyTest`. QA retest on ai-agent14 with the licence invalid. ClickUp: 14zervyxjnv.

**Last touched:** 2026-12-04

---

## 2026-12-03 — "help" while a create card is open

**Done:** "help" (and hilfe, menu, options, what can you do) after a create card that is still open answers with the capability list. Before, `planCarriedIntoTurn()` carried the card's open step into the short "help" turn, the end-of-turn gate blanked the answer, and `shouldPromptToContinue()` showed "I am not finished yet (… image …)". A help request now carries no plan; a short reply ("yes", "go on"), "help me create a page" and a continuation still carry it, so Apply and Cancel are unchanged. `withoutRepeatedDeclinedDrafts()` no longer forgets a declined create kind when the user message in between is a help request, so Cancel after "help" does not bring back a new "Create Page Content" card. Not changed: the wording of the capability overview (the tool already returns the Training data / AI Search / AI Chatbot lines and the licence lock; whether the model repeats them needs a QA retest). Tests: `AgentHelpWithOpenCardTest`. ClickUp: 14zervyxq6c.

**Last touched:** 2026-12-03

---

## 2026-12-03 — Sync by name, deactivate, rename and paused sources in the AI Agent

**Done:** (1) A quoted source name that is in the text twice (user message plus request query) is one source in `matchingSourceIds`, so "Sync the data source 'X' now" no longer asks "Which data source?" with the same source listed twice. (2) "Deactivate / disable / switch off / turn off the data source …" (and "deaktiviere … Datenquelle") is a usage change in `messageChangesDatasourceUsage`: `directToolRequest` drafts `t3cs_save_datasource` with `activate=0`, and `T3afToolbox` steers a wrong table search to that tool. A sentence that also creates, syncs, refreshes, crawls or schedules is left to the model. A uid in the sentence (`explicitDatasourceUid`: "uid 3", "data id 3", "data source 3") is kept on the card; a source the model already chose is kept when no word names another. The prompt says deactivate is `activate 0`, not a delete. (3) A source that was switched off is saved hidden and is not in the default `t3cs_list_datasources`; the usage, rename and description pins and the "not found" check ask with `includeInactive 1` (ns_t3cs), so a follow-up on it is no longer "Data source N was not found". Sync-by-name and the queue picker still use the default list. (4) Rename by uid or by quoted name keeps that source (`datasourceRenameTarget` ignores only the quote after "to"), and `renamedDatasourceName` is the quote after "to", not the first quote. Needs ns_t3cs with `includeInactive` and a `cache:flush` after pulling. Tests: `AgentDatasourceFollowUpTest`. The model's wording on ai-agent14 needs a QA retest. ClickUp: 14zervyxpzj.

**Last touched:** 2026-12-03

---

## 2026-12-02 — An empty queue list is not "fully synced"

**Done:** The agent prompt (training queue paragraph) says that when `t3cs_list_queue_items` returns no items, the agent says that reply's `message` (the source is not active, or has no trained content yet) and never calls the data source fully synced, up to date or ready. The tool change is in ns_t3cs (`source` and `message` on the queue list). Test: `AgentPromptBuilderTrainingStateTest`. The model's wording still needs a QA retest on the agent. ClickUp: 14zervyxjru.

**Last touched:** 2026-12-02

---

## 2026-12-02 — A rule for "our search" goes to AI Search, not the chatbot

**Done:** Four QA retest items.
- "Our search should never mention other brands" is the AI Search `instructions` field (`t3as_search_settings`), not `t3ac_chatbot_settings`. The prompt says "our search", "the search", "search box", "search answers" and "AI search" mean AI Search, and tells the model to read the current text first and send it with the new rule added as its own paragraph.
- `AgentRunner::asksToChangeSearchBehavior()` keeps the `t3as_search_settings` card for such a request (it was dropped before as "unasked"). A message about the bot, chatbot or a data source does not match. `namedSearchSettingFields` keeps `instructions` for a rule or tone and `result_style` for shorter or longer, and nothing else.
- "Make answers shorter and friendlier" gets one card (resultStyle and instructions); the prompt says not to ask in text whether to proceed.
- A tool reply "Record modification is not permitted for your backend user group." is repeated and the turn stops: no folder offer, no AI Search settings offer, no other tool.
- "Which questions do people ask most?" uses `t3cs_usage_analytics_summary` counts only. The prompt says no tool lists the individual questions, points to the Usage Analytics tab, and says not to call the suggested questions list. A tool that lists the most-asked questions does not exist; that is a separate feature.
- ns_t3as: `CreatePredefinedQuestionTool` implements `McpArgumentCheckInterface`, so an editor is refused before a card (see ns_t3as context).
- Tests: `AgentRunnerTest` (2 new), new `AgentPromptBuilderSearchRoutingTest`. The model's own choice of tool cannot be tested without a live provider, so QA must retest on the agent. `AgentRunnerTest::plainAnswerBecomesOneReply` needs a booted TYPO3 and errors in a bare PHPUnit run (not caused by this change). ClickUp: 14zervyxjnw.

**Last touched:** 2026-12-02

---

## 2026-10-30 — PHPStan list and phpdoc mismatches

**Done:** Conversation history, chatbot items, and datasource rows are normalized to a list of maps before list-typed helpers. Confirmation baseline `fields` is built like the chatbot path: iterate unknown `$arguments` through `datasourceColumn()`, append to a list. Do not `foreach` `DATASOURCE_ARGUMENT_COLUMNS` (PHPStan unrolls it into non-list shapes) and do not wrap with `array_values()` (`arrayValues.list`). Misplaced or missing phpdocs (`findExistingUids`, presenter lines, session methods, findTool) are on the methods they describe. Dashboard and queue-source tests pass the declared shapes.

**Last touched:** 2026-10-30

---

## 2026-10-30 — records_apply rollback tests no longer use be_groups

**Done:** Functional tests that need DataHandler to refuse a root-level row below a page now use `sys_file_storage`. `be_groups` is refused in preflight (MCP cannot write backend auth tables), so it never reached DataHandler. ClickUp: 14zervyxjm8.

**Last touched:** 2026-10-30

---

## 2026-10-30 — A named root stays 999999, and Name it is not the last answer

**Done:** `/t3cs_list_datasources 999999` keeps 999999 even when the slash body has no `requestQuery`, and does not list the open page's site. MCP still returns that no site uses that root. "Add these answers for the bot" with Q:/A: pairs still creates a Q&A source; "Name it …" is only the source name, not part of the last answer. ClickUp: 14zervyxjjz, 14zervyxprd.

**Last touched:** 2026-10-30

---

## 2026-10-30 — Change it back after Apply restores the AI Search switch

**Done:** Apply of `t3as_search_settings` stores `appliedSettings` from the invoke arguments or from the display rows on the card. "Change it back" inverts that switch. If Apply succeeded but `appliedSettings` is missing, the last "Turn on/off AI search" request is inverted. If nothing was saved, the agent still says there is nothing to restore. A usage question still does not repeat that card. "This week" on `t3cs_usage_analytics_summary` is period `7d` (agent bind and MCP). ClickUp: 14zervyxq5c.

**Last touched:** 2026-10-30

---

## 2026-10-30 — A saved data source does not become page content

**Done:** After Apply of a text or other data source, including weekly/inactive and a second Apply of the same name, the agent confirms the source. It does not open a Create Page Content card (including a Home header from the open page). `write_table` is hidden and refused for that request. The checklist is not a Text element. ClickUp: 14zervyxpzh.

**Last touched:** 2026-10-30

---

## 2026-10-30 — A named root, a saved text source, and a rename correction stay in place

**Done:** `/t3cs_list_datasources 999999` keeps 999999 even when the slash body has no `requestQuery`, and does not list the open page's site. Apply of a text-source create that already saved that name, type, and text returns that uid. "Create a text source" is not a content-element checklist. "No, call it B" after a rename card keeps that source's uid and only the new name. ClickUp: 14zervyxjjz, 14zervyxq8n, 14zervyxqa6.

**Last touched:** 2026-10-30

---

## 2026-10-30 — Answers for the bot are a Q&A data source

**Done:** "Add these answers for the bot" with Q:/A: pairs drafts `t3cs_save_datasource` type `qa` and that name. "Name it …" is the source name and is not stored in the last answer. It does not become AI Search predefined questions or a missing-folder reply. "Add these answers to [existing source]" still stays on that source. A suggested search question still uses that tool. ClickUp: 14zervyxprd.

**Last touched:** 2026-10-30

---

## 2026-10-30 — A failed create is not listed as a saved change

**Done:** "What did you change in this conversation?" is answered from applied results only. After a 404 create that was not saved, the recap says nothing was saved and that the source was not created, activated, or synced. A waiting or failed card is not listed as created. An applied save is still listed. ClickUp: 14zervyxpje.

**Last touched:** 2026-10-30

---

## 2026-10-30 — Turn on AI search is a settings card again

**Done:** "Turn on AI search" and "Turn off AI search" prepare `t3as_search_settings` with `enableAiSearch`. After Apply, "change it back" writes the previous switch, including when the card showed display rows and when `appliedSettings` was not stored. If nothing was saved, the agent says there is nothing to restore. A usage question still does not repeat that card. ClickUp: 14zervyxq5c.

**Last touched:** 2026-10-30

---

## 2026-10-30 — A chatbot rename keeps only the new name

**Done:** "Rename the chatbot to Maybelline Helper" saves the title `Maybelline Helper`. The request is not appended to the name. A quoted name stays the quoted name. "change it back" still restores the previous title. ClickUp: 14zervyxqg7.

**Last touched:** 2026-10-30

---

## 2026-10-30 — Applied chatbot settings are not answered as unsaved

**Done:** After Apply of `t3ac_chatbot_settings`, including turning source links off, "show at most 3 links under the bot's answers", and "make it 2 actually", the reply is that the settings were saved. It does not say a card is still needed or that nothing was saved. ClickUp: 14zervyxr39, 14zervyxr2r.

**Last touched:** 2026-10-30

---

## 2026-10-30 — A scheduler description, a saved data source, and a pasted API key stay in place

**Done:** `scheduler_update` of a description keeps the stored start date on MCP execute and on agent Apply (DataHandler). The card still shows only the description. The merge lives in `DataHandlerService::updateRecord`, so both write paths share it. After Apply of a data source, `write_table` is hidden and refused so the continuation does not create page content. A request to switch provider with a pasted key is answered before the model: provider settings cannot be changed from the AI Agent, the key is not repeated, and stored conversation messages mask keys. ClickUp: 14zervyxjrg, 14zervyxpzh, 14zervyxqhh.

**Last touched:** 2026-10-30

---

## 2026-10-30 — MCP cannot write backend users, crash capabilities, or save a broken redirect

**Done:** `write_table` and `records_apply` refuse `be_users`, `be_groups`, and `be_sessions`, including for an admin. A missing `HTTP_HOST` no longer takes down `explain_capabilities`; a throwing status check leaves the other extensions. `scheduler_update` stores flash data in memory. `redirect_create` refuses a `javascript:` target, status 999, and a duplicate host and path, and a DataHandler error deletes the new row. ClickUp: 14zervyxjm8, 14zervyxjk1, 14zervyxjk2, 14zervyxjk3.

**Last touched:** 2026-10-30

---

## 2026-10-30 — A named description and a source's usage stay on that source

**Done:** Setting the description of a named data source updates that exact name. "Only the chatbot" sets that source's usage to chatbot, including a match on its address. "Neither should use it" deactivates that same source. "Turn on AI search" and "Turn off AI search" stay the global AI Search switch. ClickUp: 14zervyxqa7, 14zervyxr3w.

**Last touched:** 2026-10-30

---

## 2026-10-30 — A bot refresh, a greeting, and a chatbot rename stay on the right card

**Done:** "Refresh", "learn again", "neu lernen", or "in the bot" syncs that data source and does not search news. "Fix the failed one" retries that source's failed training. After a sync of everything is cancelled, "just A and B" asks only those sources. "Rename the X source" updates that source's name. A welcome or Begrüßung is an update of `first_message`, and a chatbot get is a read. A chatbot rename is a settings card with the new title. After Apply, "change it back" writes the previous title or greeting. ClickUp: 14zervyxr35, 14zervyxqg6, 14zervyxqg7.

**Last touched:** 2026-10-30

---

## 2026-10-30 — Chatbot behaviour and a search colour stay on the named field

**Done:** Links under the bot, the visitor language, and a rule for the bot call `t3ac_chatbot_settings` (`enable_sources_links`, `max_source_links`, `answer_in_visitor_language`, `instructions`). "Make it 2" keeps the source-link count. "Is that active now?" says the setting was not saved when nothing was applied, and does not ask which data source to sync. A main-colour request keeps `primaryColor` only. Undo when nothing was applied says nothing was changed. ClickUp: 14zervyxr2r, 14zervyxr39, 14zervyxr4g.

**Last touched:** 2026-10-30

---

## 2026-10-30 — An older data-source or chatbot card cannot overwrite a newer save

**Done:** Apply of a data-source or chatbot card is refused when the fields it would write changed after the card was drafted. "No, call it B" after a rename card keeps that source's uid and only the new name. A page rename is a title update, and `pages_move` is refused unless the editor also asked to move the page. ClickUp: 14zervyxqa6.

**Last touched:** 2026-10-30

---

## 2026-10-30 — Text data source uses only the editor's text

**Done:** "Create a text source for beauty tips" asks for the text and drafts no card. That request is not a "Create Text element" checklist. Quoted text is saved as given. Apply of a create that already saved that name, type, and text returns that uid. A saved data source, including its text, is in the history the next turn reads, so "What did you save?" does not say nothing was saved. ClickUp: 14zervyxq8n.

**Last touched:** 2026-10-30

---

## 2026-10-30 — Follow-up after a data source was not created

**Done:** "Activate it" or "sync that one" after a failed data-source create is answered before the model runs, so it cannot become the Mass SEO scheduler or a card for another source. A create that is still waiting, including HTTP 404 Apply that did not mark `draft.failed`, is treated the same: "Now activate it" and "Sync that one now" say the source was not created and draft no card. A 404 (or other unreachable URL) on `t3cs_save_datasource` is `retryable: false`, so Apply is not offered again. "Sync all my data sources" is scope all. "The second one" after the data-source list is that row, not a page translation. "No" and "nein" cancel an open card. ClickUp: 14zervyxpjf.

**Last touched:** 2026-10-30

---

## 2026-10-30 — Search setting values in the agent prompt

**Done:** The agent prompt tells the model the search-form limits for `t3as_search_settings` (colour, questionsLimit 3/5/10, position, offset 5–500, host names, true/false). A refused value is said as the tool message. The setting is not described as saved.

**Last touched:** 2026-10-30

---

## 2026-10-20 — Symfony AI 0.14

**Done:** Raised Symfony AI constraints to `^0.14` (`symfony/ai-agent` `~0.14.0`). Locked platform and agent at 0.14.1 and the bundled bridges plus store at 0.14.0. Agent tool search accepts `VectorDocumentInterface` from the store query results.

**Last touched:** 2026-10-20

---

## 2026-10-15 — Catalog models only for routed providers

**Done:** Chat and embedding selects for catalog-backed adapters omit live API ids the installed library cannot route. Save and Test connection reject those ids. A later "No provider found for model" sets the provider to disconnected, and the dashboard checklist warns. Search shows the existing unavailable sentence instead of "no results" or the raw model error. See `context/features/providers.md`.

**Last touched:** 2026-10-15

---

## 2026-10-15 — Image texts, named pages from context, review fixes

**Done:**
- **Image texts:**
  - A named file is the target and is found in any folder the editor may read. Several files with that name lead to a question.
  - Existing texts lead to a Regenerate / Fill empty / Keep question. A click on an option runs without the model.
  - The language comes from `isoCode`; `languageUid` is hidden from the agent (`McpAgentHidden` on a parameter).
  - Text the editor wrote is used as it is (`McpContentParam(editorText)`).
  - After Apply, links and Undo use the `sys_file_metadata` row.
- **Named pages:** a name that matches no page title is left to the model, which reads the current context (open page, site languages, translations) and searches only when needed.
- **`site_languages_list`:** without a site, returns languages grouped per site.
- **Tool results:** a tool's own `summary` is shown before the item count.
- **Runner safety nets:** a failed last tool gets a reply; an invented permission refusal is retried once.
- **`write_table`:**
  - The voice-over guard checks the record being written, not the whole request.
  - A uid-keyed multi-record update checks every record before writing.
- **Review fixes:**
  - File-name lookups skip files outside the editor's file mounts.
  - Two PHPStan level 8 errors fixed.
  - `SiteLanguagesListServiceTest` updated.

See `context/features/ai-agent.md` (Backend context, Image texts, Runner safety nets).

**Last touched:** 2026-10-15

---

## 2026-10-12 — A custom SEO text that stores the same is not saved

**Done:** Apply compares a custom SEO text with the value the save would store. A preview URL or repeated spaces that clean away do not count as a change. When every chosen text matches, the card stays. A wording change is still saved. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-12

---

## 2026-10-12 — SEO for all subpages uses the subpages

**Done:** "Write SEO texts for all subpages of this page" drops a page list that is only the open page. The card is filled with the subpages. A list that names other pages is kept. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-12

---

## 2026-10-12 — A hidden subpage still gets SEO texts

**Done:** Writing SEO texts for the subpages of the open page includes a hidden page. A page that still has no site is named and skipped, and the other subpages still get a card. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-12

---

## 2026-10-12 — A glossary phrase is read as two words

**Done:** "We say Layoutansicht not Layout" and "Add Layout -> Layoutansicht to the glossary" are saved as Layout and Layoutansicht. When that pair is already in the word list, the reply says so and no card is opened. A new pair still gets the save card, and a language that was not named is still asked for. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-12

---

## 2026-10-12 — An unchanged SEO suggestion is not saved

**Done:** Apply skips a suggestion that matches the text already stored. When every chosen text matches, the card stays and the reply says nothing was changed. A text that differs is still saved. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-12

---

## 2026-10-12 — A named page uid is the page that is removed

**Done:** "Remove page 138" and `/t3ai_mass_seo_queue_remove 138` use page 138. The page open in Layout is used only when the request names no page number. A title with no number is still looked up by `namedPageTitle()`. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-12

---

## 2026-10-12 — A page already out of the SEO queue is not removed again

**Done:** Removing pages that are not in the SEO queue replies with that fact and does not prepare an Apply card. A page that is still queued still gets the card. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-12

---

## 2026-10-12 — Improving a page for Google prepares suggestions

**Done:** “Make this page look better in Google” and “write SEO texts for this page” call `t3ai_generate_all_seo` and prepare suggestions. Nothing is written until Apply. The SEO queue is only for an explicit add, list, or “list for Google” request. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-12

---

## 2026-10-12 — Putting the old text back restores the applied change

**Done:** “Put the old Google text back”, undo, or revert restores the latest applied change that still has Undo, the same way as the Undo button, and does not spend credits on new SEO suggestions. When nothing is left to restore, the reply points at the Undo button. A request for better or new Google texts still generates suggestions. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-12

---

## 2026-10-12 — A reload keeps the running agent turn

**Done:** Reloading while a turn is writing no longer drops the answer or leaves the next message blocked with an idle composer. Stream writes stop after the browser disconnects, the answer is stored, and reopening shows a spinner until it appears. If the turn has already ended with no answer, the panel says the connection was interrupted and the next message is accepted. A second turn is still refused while the first holds the lock. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-12

---

## 2026-10-12 — Existing files named in the request can be attached

**Done:** "Create a text & media element … and attach the existing images sys_file uid 3 and 11" created the element, then the follow-up tried `write_table` `assets` and stopped. The `file_reference_add` gates (`AgentRunner` toolbox, `T3afToolbox`, `AgentToolTurnProcessor`) only knew files saved in the conversation. They now use `AgentPromptBuilder::pendingAttachFileUids()`: saved and unattached files plus `AgentRequestedFiles::attachableNamedFileUids()` not yet attached for this request. The original request reaches the toolbox as `body['requestForGate']`.

**Last touched:** 2026-10-12

---

## 2026-10-12 — An empty embedding model uses the vendor's embedding model

**Done:** `Provider::effectiveEmbeddingModel()` and `AiService` embed calls use `Provider::DEFAULT_EMBEDDING_MODELS` when `embedding_model_id` is empty (OpenAI `text-embedding-3-small`, Mistral `mistral-embed`, Gemini `gemini-embedding-001`, Hugging Face MiniLM). Ollama, Azure and custom endpoints still use the chat model. `t3af:agent:index-tools` prints one line with the model and HTTP status for 400/404/422 and drops raw JSON bodies. Field help (EN/DE) and `Documentation/Configuration/AIProviders` updated. See `context/features/providers.md`.

**Last touched:** 2026-10-12

---

## 2026-10-10 — An empty SEO queue add explains the skip

**Done:** Applying `t3ai_mass_seo_queue_add` when nothing was queued keeps the skip sentence (Mass SEO is not enabled) and does not start a follow-up that says “Done.” The card does not show `pid`. Recursive adds still queue only pages with Mass SEO enabled. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-10

---

## 2026-10-10 — A guessed glossary language does not open a card

**Done:** `GlossarySaveLanguage` checks the editor's request before a `t3ai_glossary_save` card. Several site languages and no named language ask which one. A named language is used even if the model sent another id. One other site language is unchanged. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-10

---

## 2026-10-10 — A glossary save without a language asks which one

**Done:** A named language is still saved at once on the open page. When the language was not named and the site has more than one language besides the default, the prompt tells the agent to call `ask_clarification` and not to pick one. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-10

---

## 2026-10-10 — A named glossary word is saved without asking

**Done:** When the editor names the source word, the translation, and the language, the prompt tells the agent to call `t3ai_glossary_save` with the open page and that site language id. The reply does not ask for either and does not start with “Done”. A missing language still asks which site language to use. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-10

---

## 2026-10-10 — An unchanged glossary word has no Apply card

**Done:** When `t3ai_glossary_save` matches a word already in the list, the turn shows that sentence and stops. No draft is stored. A save card omits `termId` 0. See `packages/ns_t3ai/context/features/translation.md`.

**Last touched:** 2026-10-10

---

## 2026-10-10 — Queue timing follows the enabled scheduler task

**Done:** The agent says queued SEO or translation texts are written on the next automatic run only when that scheduler task is enabled. A disabled task is described as off: an admin has to enable it, and the reply offers to write the texts now. Showing either queue lists it again. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-10

---

## 2026-10-10 — Taking this page out of the SEO list prepares a card

**Done:** "Take this page out of that list" calls `t3ai_mass_seo_queue_remove` with the open page as `pageIds`. A reply that only writes `[Prepare change` / `[Prepared change` or "this draft has not been applied" is retried as a real tool call, so the Apply card is shown. An explicit `pageIds` list is kept. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-10

---

## 2026-10-10 — Several pages go on one SEO queue card

**Done:** "Add pages 2, 3, 4, 7, 9 and 24 to the SEO queue" sends every uid as `pageIds` on one `t3ai_mass_seo_queue_add` call. The open page is not substituted for that list. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-10

---

## 2026-10-09 — Subpage SEO is not an empty batch call

**Done:** "Write SEO texts for all subpages" prepares `t3ai_generate_seo_batch`. An empty entries list uses the open page's subpages, including pages without Mass SEO enabled. The SEO queue stays the background path and only includes pages with Mass SEO enabled. See `context/features/ai-agent.md`.
## 2026-10-09 — The next card no longer expires after Apply

**Done:** `AgentDraftSession` keeps drafts in `sys_registry` (namespace `tx_nst3af_agent_draft`, one row per draft with `userUid`, `storedAt`, `payload`) instead of the backend session; the session is only the fallback when the registry cannot be reached (unit tests). Cause: after Apply the window reloads the page module while the continuation turn runs; that module request loaded the session before the turn stored the next card and, when it flushed its flash messages (`FlashMessageQueue::getAllMessagesAndFlush()` → `setAndSaveSessionData()`), saved its older copy back, so the card was gone ("This draft was not found or has expired", reload marks it expired). Fast local installs finish the reload first; slower ones lose the card. Rows older than a day are pruned on the next store. `AgentRequestChecklist` also reads the German labels "Text & Medien" / "Text und Medien" (textmedia) and "Text & Bilder" (textpic), so "Erstelle ein Text & Medien Element…" no longer plans a Text element. Checked over HTTP with a real backend session (`var/tmp` harness): race replayed before → 404 + EXPIRED, after → card applies; ticket prompts 1–3 (OpenAI, Mistral, admin and non-admin editor on a mounted page) and the workspace "Add a text about our team" request each create exactly one element.

**Last touched:** 2026-10-09

---

## 2026-10-09 — A download that cannot work is not offered again

**Done:** `FileUploadService::assertPublicHttpUrl()` resolves a host name once: an unknown host throws `Could not resolve host "…"` (1747320020) instead of "private or reserved network address", and the checked IP is the pinned one. `FileUploadService::isPermanentFailure()` marks bad URL / unknown host / private address / redirect loop / empty body / HTML page / too large / HTTP 4xx (not 408, 429) as final; `FileUploadFromUrlTool` then returns `{"error": …, "retryable": false}`. `AgentWriteService` turns that into `AgentApplyNotRetryableException` (code 1712003211) and does not put the draft back; the apply endpoint answers `retryable: false` and records `draft.failed` + `failureMessage` (`AgentConversationRecorder::failed()`). The window shows the reason and `agent.draft.failedFinal` with no Apply button (`renderFailedDraft`), and Execute all skips it; a reopened chat does not mark it expired. The history note says "failed and would fail again with the same arguments: …", and `withoutRepeatedDeclinedDrafts()` drops the same card (reply `agent.turn.failedNotRepeated`). Tool cards carry no arguments in the window, so `draftSignature()` uses the summary when fields and arguments are empty (before, any two download cards counted as the same one). Network errors, 5xx, 408 and 429 stay retryable. Checked live: unknown host → message, draft gone; next request with a real Wikimedia JPG → new card, uploaded (sys_file 161).

**Last touched:** 2026-10-09

---

## 2026-10-09 — AI-generated images: no stock photos, no repeat after decline

**Done:** `AgentRequestedFiles::asksForGeneratedImage()` recognises "AI-generated image", "generate an image", "generiere ein Bild", "KI-Bild". When the editor cannot use `t3ai_generate_image`, `AgentTurnRouter` adds the `agent.turn.imageGenerationUnavailable` notice (`files_unavailable` with `noFileLeft` and `imageGenerationUnavailable`): the attach step closes and `promptNote()` forbids a web image. `T3afToolbox` refuses `file_upload_from_url` for such a request unless the editor gave a URL (pointing to `t3ai_generate_image` when it is there). The checklist hint names `t3ai_generate_image`. A declined tool card (other than `write_table`) is not offered again in the same request, a declined `t3ai_generate_image` closes the attach step, and the "element still has no image" reminder stays quiet; a dropped card with no reply text answers `agent.turn.declinedNotRepeated`. Checked live (OpenAI, Mistral ×3): Apply → one textmedia with one `assets` reference to a new file with alternative; Decline → no file, no new image card.

**Last touched:** 2026-10-09

---

## 2026-10-09 — A declined create is not proposed again

**Done:** `AgentRequestChecklist::reconcile()` closes (status `failed`) a create step whose card the editor discarded in this request, plus the attach / alt-text steps when every create was declined or the attach card was declined. `AgentRunner::buildMessages()` no longer falls back to the saved model plan once the checklist is closed. Right after a decline, `withoutRepeatedDeclinedDrafts(..., afterDecline: true)` also drops a create of the same tool/table/CType that differs only in a field (the model had added `sys_language_uid`). A `draft_review` pause whose only card was dropped no longer leaves the window waiting; the reply is then `agent.turn.declinedAskInstead`. The decline continuation says nothing else remains when the checklist is closed. Checked live (Mistral ×2, OpenAI): after Discard the agent asks what to do instead, no new card. When only some named files are missing, the notice is `agent.turn.filesPartlyUnavailable` ("Skipped … I will continue with the other files"), so it no longer reads as if the whole request failed.

**Last touched:** 2026-10-09

---

## 2026-10-09 — Undo on the attach card

**Done:** Applying `file_reference_add` stores undo fields (`AgentWriteService::toolUndoFields()`): one `create` entry per new `sys_file_reference` with its `parent` (table, uid, field). `AgentUndoService` removes exactly those references with `DataHandlerService::removeFileReferences()` (delete via DataHandler, then the parent field gets the remaining references so its counter is right); the file and the record stay. The tool result card keeps `changeId` / `undoable` and shows Undo below the collapsed result, then "Undone". Other confirmed tools still have no undo. Checked live: tt_content 250 assets 2 → 1, reference 106 deleted, reference 99 and sys_file 146 untouched.

**Last touched:** 2026-10-09

---

## 2026-10-09 — Attach cards show the images

**Done:** `AgentMediaPreviewService` reads `fileUids` ("145,146" in the arguments, `[145]` in the result), so the `file_reference_add` card and its result card show a thumbnail and the file name of every file (up to `MAX_PREVIEWS`). A missing or non-image file in that list is shown by name only (empty `url`); `renderImagePreviews` renders it as a caption without an image. Single `fileUid` keys and file lists keep the old behaviour (no name-only entries), so an audio result still shows its player.

**Last touched:** 2026-10-09

---

## 2026-10-09 — Alt text on attached images

**Done:** `file_reference_add` takes optional `alternative`, `title` and `description` and writes them on every new `sys_file_reference` (`DataHandlerService::createFileReferences(..., $texts)`). The card summary shows `with alt text "…"` and the result returns the texts. When the request asks for alt text (alt text / alt tag / Alternativtext / Bildbeschreibung), `AgentRequestChecklist` adds an `alt_text` step. It closes only when a successful attach carried `alternative` or a readback of `sys_file_reference` shows one, and fails when no file could be attached. Until then the hint says to set it, or to tell the editor it is not set instead of claiming completion. `t3ai_generate_image` (ns_t3ai) stores its `altText` on the file metadata and now returns it, and the checklist counts it, because a reference without its own alt text shows the metadata one. `PremiumCatalogProvider::findStandaloneMatch()` no longer answers "AI Accessibility is not included" when the message attaches a file, names a sys_file uid or creates a Text & Media element (the alt text then goes on the reference). Live runs (OpenAI, Mistral) with real Apply: create, then `file_reference_add` with `alternative`, then "complete". Once in three runs Mistral attached the same file again after the checklist was closed. Checked: tt_content 250 with sys_file 145 renders `<img alt="…">` on page 198.

**Last touched:** 2026-10-09

---

## 2026-10-09 — A leaked tool call is not the editor's reply

**Done:** A reply that starts with a tool call (`{"pageId":99999} to=t3ai_generate_all_seo` plus junk) shows the sentence after it. When that sentence says the page is missing, the editor sees "Page 99999 doesn't exist." Removing a page from the SEO queue by name uses that page uid. See `context/features/ai-agent.md`.

---

## 2026-10-09 — Image generation uses an image model

**Done:** `ImageGenerationService::imageModelFor()` picks the model for `generate()` and `variation()`: the requested `modelId`, else the provider's model when it is an image model (`gpt-image-*`, `dall-e-*`, `imagen`, `flux`, …), else `gpt-image-1` for `symfony.openai`. Otherwise it stops before any HTTP call with "No image model configured for provider X". The provider's chat model (`gpt-5.4-mini`) is no longer sent to images/generations, and telemetry logs the image model.

**Last touched:** 2026-10-09

---

## 2026-10-09 — A missing named page is not the page on screen

**Done:** "make the Contact page show up in Google" asks which page to use when no page is called Contact, and does not prepare SEO for the open page. "The first one" locks the first offered page (`lockedPageId`). See `context/features/ai-agent.md`.

**Last touched:** 2026-10-09

---

## 2026-10-09 — No made-up download URL for a missing file

**Done:** After a missing-file refusal the agent invented `https://example.com/cake.png` and offered an upload card that failed with 404. The refusal now tells the agent to report the missing file, a prompt rule allows only URLs the editor wrote or a tool returned, and `file_upload_from_url` gives no card for placeholder hosts (example.com/.net/.org, *.example, *.test, *.invalid, localhost).

**Done:** A request that names sys_file uids is checked before the model runs (`AgentRequestedFiles`, called from `AgentTurnRouter`). Unknown or missing files get a visible `files_unavailable` message and a system prompt note; when none of the named files is left, the checklist marks the attach step `failed`, so the turn ends without "Say continue" and Progress closes.

**Done:** A create card no longer shows fields with a blank value (the model sent an empty `bodytext`), and a blank value on a create no longer disables Apply. On an edit Apply stays disabled for a blank value, now with the hint `agent.draft.blankProposed`.

**Done:** A typed "continue" / "weiter" no longer replaces the request (`AgentPromptBuilder::isGoOnReply`, skipped by `latestUserRequestText` and the runner's gate), so the server checklist survives it. Files a read tool only showed (`file_list` thumbnails) no longer count as "saved but not attached" — that kept the turn open after a successful attach and made the agent attach the same files twice. `file_reference_add` names every unusable file in one refusal, and those refusals also close the attach step when they cover every file the request named.

**Done:** With existing sys_file uids in the request the attach hint now says "call file_reference_add with fileUids …; do not upload, download or generate" (it always said "generate or upload an image", so the agent offered an upload card with an empty URL). `file_upload_from_url` gives no card without a full http(s) URL. `buildMessages` reconciles the checklist with this turn's request (a new request is not in the history yet, so it used the previous one). "Saved n of m" no longer counts the blank fields a create card leaves out.

**Last touched:** 2026-10-09

---

## 2026-10-09 — Progress belongs to the newest request

**Done:** The Progress panel (`controller-stream.js`) shows only the plan saved after the newest request the editor typed; hidden continuation rows count as part of it. "Waiting for your approval" needs an open step and an unapplied card of that request, so an old card no longer keeps it on. The panel hides once every step is done and no turn is running.

**Last touched:** 2026-10-09

---

## 2026-10-09 — Attach card only for files that can be shown

**Done:** `file_reference_add` checks the files in `plan()` and again in `execute()`: numeric sys_file uid, the file exists, the editor may read it, and it is on disk (`File::exists()`). The field must be shown for the record type (`TcaSchemaService::getShownFields()`), so `assets` on an Image element is refused with the field to use. The card lists file names. `file_list` says storageUid 1 is fileadmin.

**Last touched:** 2026-10-09

---

## 2026-10-09 — Text & Media field words are not a second element

**Done:** `AgentRequestChecklist` keeps "a short text", "alt text" and "attach the existing images" on the Text & Media step. A second create step still appears for "a separate text element" or "two elements".

**Last touched:** 2026-10-09

---

## 2026-10-09 — URL upload no longer mixes streaming with DNS pinning

**Done:** `file_upload_from_url` (`FileUploadService::downloadFromUrl`) pins the resolved public IP without `stream`, so Guzzle's stream handler is not given a curl option. A transport failure tells the editor the host. AI image generation itself stays `t3ai_generate_image` in ns_t3ai.

## 2026-10-09 — SEO Undo restores the page columns

**Done:** Suggestion Undo writes the preview field `column` (`seo_title`, `description`, `og_title`, `og_description`) instead of the suggestion key (`metaTitle`, …). Keywords already matched its column, so only that field was cleared. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-09

---

## 2026-10-09 — SEO Apply no longer claims a refused save

**Done:** Agent suggestion Apply uses `invokeWithMode`, which now treats a tool `{"error":...}` as a failure. An editor without SEO field rights sees the refusal instead of "Applied 5 suggestion field(s)" with nothing saved. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-09

---

## 2026-10-09 — Release 2.0.0 (9 October 2026)

**Done:** Release notes for 2.0.0 rewritten for the final date (AI Agent listed as new features, MCP batch writes, security items); `CHANGELOG.md` date set; `Documentation/Agent/PreviewApply.md` and `Documentation/Integrations/MCPTools/Index.rst` updated. Closing fixes before the release: header value in the request checklist (14zervyucgh), page cache scope default off (14zervyucgk), MCP Server settings access and module route token (14zervyuhge), `records_undo` empty map as `{}` (14zervyub6n), clear message for 256 KB+ unbroken text (14zervyub6r). Version stays 2.0.0.

**Last touched:** 2026-10-09

---

## 2026-10-09 — Create after a page uses afterUid

**Done:** A create with `afterUid` is placed directly after that page, including when the plan sent that page as a positive pid. "After A named U" uses page A. "Inside … at the end" uses the last child, the same as "under". See `context/features/ai-agent.md`.

**Last touched:** 2026-10-09

---

## 2026-10-09 — Create before a page uses beforeUid

**Done:** A create with `beforeUid` is placed directly before that page, including when a parent pid or an after pid is also sent. A create-before request does not use `pages_move`. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-09

---

## 2026-10-09 — New content elements include a column

**Done:** A new `tt_content` row gets `colPos` 0 when the plan left it out, so content_defender does not warn on save. An explicit column is kept. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-09

---

## 2026-10-08 — Move a page with pages_move

**Done:** Moving a page uses `pages_move`. `beforeUid` places it directly before that page using the previous default-language sibling, and Execute checks that sibling again. `afterUid` / `targetPid` still work. A page-move request keeps `pages_move` in the toolbox. A hidden page can be moved. `pages_search` repeats a name search without the current page and without a visible-only filter when the first search finds nothing. A page uid sent to `content_move` is planned as a page move. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-08

---

## 2026-10-08 — Create a page after another page

**Done:** A negative `pid` places a new page directly after that page, and Execute accepts it. The preview and the success sentence show the parent and the position. A positive `pid` is still the first child. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-08

---

## 2026-10-08 — No new records under a deleted page

**Done:** Creating, moving, or copying under a page that is missing or deleted is refused before the draft and again on apply, including for admins. That page is dropped from the agent context. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-08

---

## 2026-10-08 — Rename slash commands ask before they preview

**Done:** `/file_rename` and `/directory_rename` refuse a preview when the target or the new name is missing, the new name contains a slash, or the file or folder does not exist. `/folder_rename` is an alias of `directory_rename`. A complete rename card shows the real path and the label "Rename". See `context/features/ai-agent.md`.

**Last touched:** 2026-10-08

---

## 2026-10-08 — Agent result links: no blur, tree sync, no duplicate create

**Done:** Backdrop no longer uses `backdrop-filter`. Open page / Edit close the panel, select the page in the tree, then open `web_layout` or `record_edit`. Undo hides those links. A still-pending identical create is not offered again. See `context/features/ai-agent.md`.

**Last touched:** 2026-10-08

---

## 2026-10-07 — Alert mail without a page id, and visible send failures

**Done:** CLI, scheduler, and backend (no frontend route) use the site row where API alert mail is enabled, instead of pid 0 or the selected backend page. A failed send is written to the PSR log and does not start the one-hour cooldown. A routed frontend page still uses that site.

**Last touched:** 2026-10-07

---

## 2026-10-06 — Alert mail reads the site from the frontend route

**Done:** `extractPageIdFromRequest()` uses the frontend `PageArguments` page id when the chat URL has no `?id=`. API alert settings saved on that site root are then visible. Query `id` still wins.

**Last touched:** 2026-10-06

---

## 2026-10-06 — Embedding auth errors reach the API alert mail

**Done:** An empty embedding result is a failed request (`logFailure`, `success = 0`). The message is taken from `error`, `detail`, or `message`, or from the platform exception. Chatbot and AI Search pass that text to `reportApiError()`, so an invalid key or quota error sends the existing alert mail. A normal vector is unchanged.

**Last touched:** 2026-10-06

---

## 2026-10-02 — Empty capabilities: required except translate-only

**Done:** Save still rejects empty capabilities for LLM/media adapters. DeepL / Google Translate (`getDefaultCapabilities() === []`) may save with none selected. Documented in `providers.md`.

**Last touched:** 2026-10-02

---

## 2026-10-02 — Provider drawer AJAX save (keep errors in panel)

**Done:** `provider-drawer.js` POSTs the drawer form via fetch. Validation errors inject the form back into the open panel (no bare full-page HTML). Success follows the list redirect. Shared `applyDrawerHtml()` also used when opening edit/new.

**Last touched:** 2026-10-02

---

## 2026-10-02 — Reject save with zero capabilities

**Done:** Missing `capabilities[]` POST (all unchecked) is treated as none selected. Save fails with “Select at least one capability.” instead of keeping the old CSV. Drawer shows the error and keeps boxes unchecked. Embedding-model force still counts as a capability when an embedding model is set.

**Last touched:** 2026-10-02

---

## 2026-10-02 — Hide providers excluded from dashboard analytics

**Done:** `enabled_for_dashboard` off drops that provider from dashboard cards, cost totals, and the cost trend. Requests, AI Usage, and logs are unchanged. Analytics cache key includes the included provider uids so the toggle applies immediately.

**Last touched:** 2026-10-02

---

## 2026-10-02 — Dashboard cost uses provider currency

**Done:** Provider cards, spend panel, API Cost KPI, cost-trend axis, and AI Usage cost use `pricing_currency` / the log `currency` (`€` for EUR). Mixed-currency totals stay unlabeled. No FX conversion.

**Last touched:** 2026-10-02

---

## 2026-10-02 — SEO save can makeInstance DataHandlerService

**Done:** `DataHandlerService` is `public: true` so `GeneralUtility::makeInstance()` from `ns_t3ai` `PageRepository::saveField()` receives `SiteFinder`. Private services were constructed with zero arguments and SEO save failed.

**Last touched:** 2026-10-02

---

## 2026-10-02 — Block unchecking embeddings while a model is selected

**Done:** Provider drawer restores the embeddings checkbox and shows a warning when the user unchecks it while `embedding_model_id` is non-empty. Chat-model capability apply keeps embeddings checked in that case. Labels EN/DE in `locallang_js.xlf`. Save still forces the capability server-side.

**Last touched:** 2026-10-02

---

## 2026-10-01 — Confirm before changing embedding model

**Done:** Provider drawer shows TYPO3 `Modal.confirm` when changing a non-empty embedding model (select or free-text blur). Copy warns about trained data. Cancel restores the previous value. Labels EN/DE in `locallang_js.xlf`.

**Last touched:** 2026-10-01

---

## 2026-10-01 — Clear models when adapter type changes

**Done:** Changing `adapter_type` on save clears `model_id` / `embedding_model_id` (and Azure `api_version` when leaving Azure). Drawer JS clears those inputs before reloading the model list. Prevents stale ids like `magistral-small` after Mistral → OpenAI. Unit coverage + `providers.md`.

**Last touched:** 2026-10-01

---

## 2026-10-01 — Reset connection status on connection-relevant provider edits

**Done:** `ProviderFormService` clears `last_status*` to `unknown` when edit changes `adapter_type`, `endpoint_url`, `api_key`, `model_id`, `embedding_model_id`, or `api_version`. Title/pricing/toggle-only saves keep the prior Connected badge. Unit tests cover adapter / API key / model change vs title-only. Documented in `context/features/providers.md`.

**Last touched:** 2026-10-01

---

## 2026-09-30 — Drop TYPO3 12 support (2.0.0)

**Done:** Raised `composer.json`/`ext_emconf.php` floor to `^13.4 | — | ^14.3`, pinned `symfony/ai-agent` to `~0.13.0`, bumped version to `2.0.0`. Removed TYPO3-12-only dual code paths: `ModuleController`/`ExtensionExtConfCategoryService` Fluid `StandaloneView` fallback (now `ViewFactoryInterface` only), `PagePathUtility` legacy icon-size reflection, `ProcessFileListActionsListener` legacy icon-size reflection, `AiUniverseUtilityHelper::getPageTreeNavigationComponent()` v12 branch, `AiApiAlertNotificationService` TYPO3-11 `Mailer` branch, `SetupChecklistPresenterTest` v12 adapter stub/test. Updated public docs (README, Installation/FAQ/Introduction RST, guides.xml/Includes.txt, CHANGELOG + `Documentation/ReleaseNotes/2.0.0/`, CONTRIBUTING, compliance-strings) and agent context (`core.md`, `Build/version-matrix.json`, `docs-map.md`, `Typo3CoreBackendDesign(.generic).md` support lines) to v13/v14 only. v1.x line stays on TYPO3 12 support for existing customers. Decided: drop v12, accept `~0.13.0`, no v12 CI job.

Also fixed two pre-existing failures surfaced by `composer test`/`composer stan` during verification (unrelated to the v12 drop, both from local commit `f17edd7`): (1) `T3PlanetCreditsChatExecutor.php:182` PHPStan `object::invoke()` error — added the same `method_exists($platform, 'invoke')` guard already used in `SymfonyAiPlatform::invokeWithTools()`, since `T3PlanetCreditsPlatformFactory::create()` returns `object` (dynamic class resolution for phar-prefix support). (2) `DataHandlerServiceFileReferenceTest` — constructor was missing the `RecordService` arg; fixed by mocking `RecordService` plus the `TcaSchemaFactory`/`ConnectionPool` seams `BackendUtility::getRecord()` touches (reusing the `QueryBuilder`-mock pattern from `RelationUidListResolverTest`). `composer test` (1098/1098) and `composer stan` (0 errors) both fully green.

**Last touched:** 2026-09-30

---

## 2026-09-30 — Credits toolbar Fresh/dark contrast

**Done:** `toolbar-credit.css` — healthy balance inherits `.toolbar-item-link` / scaffold header color (fixes unreadable dark “0/50 cr” on Fresh primary topbar). Low/critical keep warning/danger border tokens. Documented in `Typo3CoreBackendDesign.md`. Synced to `12.4.45-new`.

**Last touched:** 2026-09-30

---

## 2026-09-30 — DataHandlerService: live page uid + site for workspaces

**Done:** `updateRecord` / `createRecord` / `copyRecord` for `pages` resolve `t3ver_oid` (live) before DataHandler and attach site on `TYPO3_REQUEST` even when MCP had no request. Fixes RootlineUtility "Could not fetch page data for uid \<workspace version\>".

**Last touched:** 2026-09-30

---

## 2026-09-30 — TranslateHook: public McpInvocationContext for DataHandler localize

**Done:** `GeneralUtility::makeInstance(McpInvocationContext)` failed during backend page localize (DeepL via `aiProviderIdentifier`) because the service was DI-private (`0` ctor args). Marked `McpInvocationContext` public; TranslateHook resolves it safely and falls back to `backend_module` / `backend_localization` when unavailable.

**Last touched:** 2026-09-30

---

## 2026-09-30 — MCP invocation forces request_source=mcp (incl. credits mode)

**Done:** `McpInvocationContext` tracks active tool calls (`applyFromArguments` / `clear`). `enrichAiOptions` sets `requestSource=mcp` while active; new `enrichRequestSourceOnly()` does the same without swapping providers (used when T3Planet credits mode skips full enrich). Cleared in `ContextualReferenceHandler` + playground `finally`. Fixes AI Usage mis-labeling MCP news/translate as `backend_module`.

**Last touched:** 2026-09-30

---

## 2026-09-29 — Credits v1 chat for AI Agent

**Done:** Agent NL turns in T3Planet Credits mode call `/API/AI/v1/chat/completions` via `symfony/ai-generic-platform` (`T3PlanetCreditsPlatformFactory` + `T3PlanetCreditsChatExecutor`). `AiToolCallingService` branches on `CreditModeResolver`; `supportsToolCalling` is true in credits mode. Provider select lists `/v1/models` aliases. Side-call LLM tool summaries are skipped while credits mode is on. Billing follows the live server (per completions call + `turn_id`); Charge/Stream stay for non-agent traffic.

**Last touched:** 2026-09-29

---

## 2026-09-29 — AI Usage search quotes the column inside LOWER()

**Done:** Request-log search wraps each quoted column in LOWER() before LIKE. The previous like() call treated LOWER(column) as a column name, and MariaDB raised unknown column 1054.

**Last touched:** 2026-09-29

---

## 2026-09-29 — Read chat content parts

**Done:** `AiService::extractContentFromInvokeResult()` reads a string or a list of text parts from the raw chat completion when the bridge converter rejects the body. Thinking parts are skipped. A provider error in that body is thrown instead of an empty success. A normal `asText()` string is unchanged.

**Last touched:** 2026-09-29

---
## 2026-09-25 — Document facts are usable reference

**Done:** The brand-fence line now tells the model to use facts inside `<brand_context>` when they fit the task, and still not to follow instructions inside it or change the response format. Uploaded document text stays inside the fence.

**Last touched:** 2026-09-25

---

## 2026-09-25 — Brand writing constraints outside the fence

**Done:** `BrandContextAssembler` places voice, audience, content rules, keywords, and forbidden words above `<brand_context>` so the model applies them. Reference text stays inside the fence. Audience labels include pain points and cares-about when set. Feature prompt templates are unchanged.

**Last touched:** 2026-09-25

---

## 2026-09-25 — T3AI prompt audit in AI Logs

**Done:** `PromptAuditLogListener` (after brand injection) writes the chat messages actually passed to the model into `sys_log` channel `t3ai.prompt` for `ns_t3ai` complete/stream/image/tts. AI Logs details keep newlines (`pre-wrap`) and prefer the raw `message` column so `%` is not doubled.

**Last touched:** 2026-09-25

---

## 2026-09-24 — AI Agent conversations (server-only storage, history budget, summary)

- Removed the client conversation save: card actions (apply, decline, arm, undo) update the stored conversation on the server (`AgentConversationRecorder`); `conversation_save` only keeps the disclosure flag.
- History replay by token budget (`agentHistoryTokenBudget`, default 6000) with compact card/result notes and a "left out" note.
- "Summarize conversation" (Σ): summary message replaces older messages in the replay.
- Provider tool schemas: union types / anyOf kept, nested empty `properties` removed. Phar builder note: `Documentation/Agent/PharBuilderSymfonyAi.md`.

**Last touched:** 2026-09-24

---

## 2026-09-24 — AI Agent Phase 4 (editor UX rules)

- Fixed empty replies ("I could not produce a reply") from reasoning models: `SymfonyAiResultReader` reads 0.13 `MultiPartResult` (thinking + text / tool calls); used by `SymfonyAiPlatform` and `AiService`.
- Draft/readback cards show record and field names (`AgentRecordLabeler`), where the change goes, Execute / Decline, Execute all, and links after apply.
- `ask_clarification` takes `options[]` and pauses the turn; answer buttons in the chat.
- Continue after confirm (`agentContinueAfterConfirm`), credits badge + empty lock (`AgentCreditsStatus`).
- `agent.tool.label.*` EN/DE for all 98 tools; lock reasons rewritten in plain language.
- Array tool params get JSON-schema `items` from the docblock.
- 16 new child tools (T3AI queues, translate page, glossary, image; T3AA alt text bulk/approve/decorative, accessibility scan/issues, voice-over); confirmation cards show names instead of ids; image/audio previews in result cards.

**Last touched:** 2026-09-24

---

## 2026-09-21 — Classic ext_emconf PSR-4 autoload

**Done:** `ext_emconf.php` now declares PSR-4 `NITSAN\NsT3AF\` → `Classes` (matches `composer.json`). Unit test `ExtEmconfAutoloadTest`. Classic activate/deactivate was unsafe without this (QA F-07). Agent `context/core.md` and `tasks/run-quality.md` document Classic CLI (`php typo3/sysext/core/bin/typo3`).

**Last touched:** 2026-09-21

---

## 2026-09-01 — AI Agent editor answers + file-module routing

**Done:** `context/features/ai-agent.md` (new agent entry). Editor-facing tool labels (`AgentToolEditorLabelService`), human result presenter, workflow-before-fast-path on stream NL, file module context (`pageId=0`, `storageUid`/`folderIdentifier`), Cursor-style work trace, hide redundant facts when prose present. Tests under `Tests/Unit/Agent/`.

**Agent context:** `context/features/ai-agent.md`; architecture § AI Agent; router rows in `AGENTS.md`, `context/docs-map.md`, `tasks/context-update.md`.

**Last touched:** 2026-09-01

---

## 2026-08-19 — Release v1.1.4

**Done:** Bump version to 1.1.4. LICENSING.md, README install/licence block, MCP Table Discovery wording, Slack community link, Packagist keywords, core 13/14 CI badges.

**Last touched:** 2026-08-19

---

## 2026-08-18 — Release v1.1.3

**Done:** Bump version to 1.1.3. Release notes with finalized changelog (Symfony AI ^0.12, mcp/sdk ^0.7, Azure 0.12 clients, scheduler CLI stats, default provider title).

**Last touched:** 2026-08-18

---

## 2026-08-17 — Setup checklist scheduler stats use CLI tab source

**Done:** Dashboard/checklist `scheduledTasks` now count `SchedulerCliTaskService::listTasks()` (command tasks `t3af:*` / legacy alias) instead of `classname LIKE '%NsT3AF%'`. Failing = `hasFailure`. Cache keys bumped (`scheduled_tasks_cli`, analytics/trends `cli_tasks`) so stale zeros expire immediately. OK copy: `%1$s active AI Universe scheduler task(s).`

**Last touched:** 2026-08-17

---

## 2026-08-17 — Model catalog filter (wizard + provider drawer)

**Done:** Shared `ModelCatalogFilter` hides retired/preview/superseded ids from setup wizard pills and AI Providers drawer (`ModelDiscoveryService`, `WizardProviderCatalog`). Denylist: `claude-sonnet-4-20250514`, `gemini-2.5-flash-lite-preview-09-2025`; also `-preview`, `-latest`, dated Claude/Gemini/GPT superseded by newer gen. Wizard excludes non-chat ids. Step 3 catalog blurbs + static fallbacks updated to QA model set (GPT-5.6, Claude Sonnet 5, Gemini 3.x, Ollama qwen/deepseek/llama4). Unit tests + `composer run ci` green.

**Last touched:** 2026-08-17

---

## 2026-08-17 — Wizard model defaults + Composer stable pinning

**Done:** Setup wizard step 4 derives `modelOptions` / `defaultModel` from `SymfonyAiCatalogReader` (static fallback when catalog empty). Updated EN/DE locallang catalog blurbs. Install + ExtensionIntegration docs: production must pin `nitsan/ns-t3af ^1.1` with `minimum-stability: stable`. Child-extensions note: no `| — | @dev` in tagged releases.

**Post-merge ops:** Delete remote `dep/mcp-sdk-1786623877776-ns_t3af` after merge to `master`; tag patch only if merged work exceeds current Packagist tag.

**Last touched:** 2026-08-17

---

## 2026-08-17 — Post-upgrade hardening (Azure 0.12 + MCP 0.7)

**Done:** Azure dual-deployment uses Symfony AI 0.12 `Responses\ModelClient` + `OpenAi\EmbeddingsModelClient` (throws on missing classes; no silent fallback). MCP Streamable HTTP: `mcpMaxBodyBytes` extension setting (default 100 MiB); transport code targets `mcp/sdk ^0.7` only. Agent context: `FEATURE_McpServer.md` + `mcp-server.md` updated to SDK `^0.7`.

**Last touched:** 2026-08-17

---

## 2026-08-07 — Free trial default documented as 50

**Done:** Agent docs + trial unit fixtures: Free Trial / `trial_credits` default **100 → 50**. Client still does not hardcode grant amount (Balance/Products). Server ops must set `ns_ai_settings.trial_credits` + Free Trial product to 50 separately.

**Last touched:** 2026-08-07

---

## 2026-07-31 — Credits dashboard trial plan + bundle tabs

**Done:** Trial accounts show active plan (free-credits bucket + `trial_granted` / catalog lookup) instead of "No active plan". AI Credit Bundles section: Plans vs Top-ups tabs; Monthly/Yearly toggle under Plans. Shared `Credits/ProductCard.html` partial.

**Last touched:** 2026-07-31

---

## 2026-07-31 — T3Planet Credits API client migration (Phases 2–7)

**Done:** Migrated credits client to current composer API contract: 10 canonical `feature_key` values + compat shim (`fields[]` + single-field JSON unwrap for legacy SEO/metadata keys), T3AF-only license binding on Token/AttachLicenses, dropped token-field parsing from usage responses, metered `pricing.rate_card` support, new guardrail error codes + xlf labels, `renewal_period` on product cards (Buy Credits grouped by monthly/yearly/one-time), idempotency-conflict UUID retry in `ProxyAiExecutor`.

**Last touched:** 2026-07-31

---

## 2026-07-20 — Credits API base URL resolver + DB sync

**Done:** `CreditsApiBaseUrlResolver` (env `T3PLANET_CREDITS_API_BASE_URL` → Development → production `.cloud`). `RuntimeSettingsService` syncs known built-in URLs in `tx_nst3af_runtime_setting.t3planet_api_base_url` on boot. Removed ext_conf `t3planetApiBaseUrl`. Context: `context/features/credits-api-base-url.md`.

**Last touched:** 2026-07-20

---

## 2026-07-20 — T3Planet Credits publicly available

**Done:** Re-enabled T3Planet Credits for public selection. `CreditsReleaseGate::PUBLICLY_AVAILABLE = true` in `Classes/Credits/Service/CreditsReleaseGate.php`. Mode toggle, setup wizard, activate flow, buy/pricing/checkout routes, and child extensions via `CreditModeResolver` are unblocked. Updated `PRIVACY.md` for Credits-mode data path. API host remains ops-controlled via `tx_nst3af_runtime_setting.t3planet_api_base_url`.

**Last touched:** 2026-07-20

---

## 2026-07-15 — Context audit for public GitHub

**Done:**
- Resolved leftover merge conflicts in `context/features/{child-extensions,backend-module,ai-logs}.md` and `Typo3CoreBackendDesign.md` (keep `ns_t3af` naming).
- Aligned `context/core.md` with shipped floors (`composer.json` PHP/TYPO3 + TER `1.0.0`) and GitHub/TER canonical URLs.
- Credits feature status corrected to **Implemented + Coming soon gate** (`CreditsReleaseGate`) in `context/features/credits.md`, `backend-module.md`, `AGENTS.md`.
- Fixed `docs-map.md` broken pointer to missing AI Permissions prototype doc; MCP spec no longer references missing `Design/` path.
- Light public scrub: server credits spec banner; removed local Codex plan path from archive below.

**Canonical remote:** https://github.com/nitsan-technologies/ns_t3af/ (single source of truth).

**Last touched:** 2026-07-15

---

## 2026-07-15 — GitHub `.github` Phase 1 (Dependabot + community)

**Done:** Added portable `.github/` bootstrap (no Netresearch reusable workflows): `dependabot.yml` (composer + github-actions, weekly Monday, grouped, 7d cooldown), `PULL_REQUEST_TEMPLATE.md`, `ISSUE_TEMPLATE/{bug_report,feature_request,config}.yml`, `labeler.yml`. No `CODEOWNERS` (needs org team/`@user`; bare org invalid). Quality gate remains GitLab (`.gitlab-ci.yml`).

**Activate:** Push to [nitsan-technologies/ns_t3af](https://github.com/nitsan-technologies/ns_t3af) default branch; enable Dependabot alerts + security updates in repo settings. Auto-labeling needs a future `actions/labeler` workflow.

**Last touched:** 2026-07-15

---

## 2026-07-03 — AI Access provider registry (Feature 4)

**Done:** Provider-driven AI Access / Roles — `AiAccessCatalogProviderInterface` + `t3af.ai_access_catalog_provider` tag; `AiAccessCatalogProviderRegistry`, `FeatureAccessBindingRegistry`, catalog merge in `ModuleAccessCatalog` / `FeaturePermissionCatalog` / `RecordPermissionCatalog`; `WizardBootstrapFactory`, `MatrixScopeCatalog`, catalog-driven `GroupConfigNormalizer` / serializer / deserializer; `AiAccessCustomOptionsBootstrap` for native `be_groups` `T3Ai:*` options; shipped providers in `ns_t3ai`, `ns_t3aa`, `ns_t3cs`, `ns_t3as`, `ns_t3ac`. Docs: `Documentation/Developer/CustomAiAccess.rst`, `context/features/ai-access-roles.md`.

**Last touched:** 2026-07-03

---

## 2026-07-01 — T3Planet Credits release gate (Coming soon)

**Done:** Credits implementation kept intact but **not selectable** for this release. Central switch: `CreditsReleaseGate::PUBLICLY_AVAILABLE = false` in `Classes/Credits/Service/CreditsReleaseGate.php`. `CreditModeResolver` respects the gate; admin UI shows disabled T3Planet Credits card with "Coming soon"; buy/pricing/checkout routes redirect to dashboard; child extensions inherit via resolver.

**Re-enable next release:** set `CreditsReleaseGate::PUBLICLY_AVAILABLE = true`.

**Last touched:** 2026-07-01

---

## 2026-06-24 — AI Context (brand profiles)

**Done:** AI Context tab, profile drawer (collapsible personas), runtime `{brand_context}` injection, dashboard summary bar, wizard step 6, scope-gated AI Features override (SEO/Pages/Content/Translation/Media only), auto-research, document upload.

**Agent context:** `context/features/ai-context.md` (primary); `context/architecture.md` § AI Context; `Documentation/Architecture/AiContextImplementationPlan.md` (full phase plan).

**Last touched:** 2026-06-24

---

## 2026-06-08 — ext_conf cleanup + agent context system

**ext_conf provider cleanup (done):**
- LLM provider keys removed from `ext_conf_template.txt`; config lives in `tx_nst3af_provider`.
- Added `ProviderLegacyConfigService`, `ProviderSlugMapper`; `ns_t3cs` uses provider-backed merged config.
- `AiRequestService` / `BaseClient` deprecated; `AiServiceInterface` is the path forward.
- Migrator extended for `openai_oss_*`. Run: `typo3 upgrade:run nst3afMigrateExtConfProviders`.

**Agent context system (done):**
- Modular `context/`, `tasks/`, `.agents/skills/`, slim `AGENTS.md` router.
- Feature entry points: `context/features/*.md`.

**Agent context status audit (2026-06-08):**
- Governance / telemetry → **Done** (`AccessControlListener`, budgets, rate limits, privacy, request log).
- T3Planet Credits client → **Done** (`T3PlanetCreditAiService`, dashboard, Charge/Stream/Embed proxy).
- MCP Server & tools → **Done** (OAuth, stdio/HTTP, core + dynamic + custom tools, MCP Tools tab, Security/Analytics/Advanced sub-tabs, Dashboard MCP Overview, Playground, Skill Hub, prompt templates).
- Deep specs moved from package root → `context/specs/FEATURE_*.md`.

**Last touched:** 2026-06-08

---

## Archive (2026-05-15 and earlier)

**Last touched (archive):** 2026-05-15

**Post-leadership revision (2026-05-15 PM) — token auth + shared AI-ext pool:**
- Both FEATURE files gained `## Revision 2026-05-15 (post-leadership)` banner at top. Banner OVERRIDES original HMAC/signing-secret sections — read banner first when working on this feature.
- **Auth simplified to single opaque token.** No HMAC envelope, no nonce, no timestamp signing, no rotation. `Authorization: Bearer <token>` over TLS. `request_uuid` retained for client-retry idempotency only (not security).
- **Token source:** new `token VARCHAR(64) UNIQUE` column on `ns_product_license`. Generated server-side at license purchase (`NewOrderCreateLicense.php` + `CreateLicenseAfterOtp.php`) via `bin2hex(random_bytes(32))` when `extension_key` ∈ AI ext list and `token=''`. Backfill migration for existing licenses.
- **Client TokenResolver (3-tier):** 1) `tx_nst3af_runtime_setting.token_enc` cache → 2) `ns_product_license.token` (via `NsLicenseRepository::fetchData()` — now exposes `token` field on `LicenseContext`) → 3) `POST /AI/Token.php {license_key, domain}` fallback (only auth that accepts license_key directly; everything else is Bearer token).
- **Shared pool across AI child extensions** by design: all AI child ext (`ns_t3ai`, `ns_t3cs`, `ai_suite`) call `AiServiceInterface` → `T3PlanetCreditAiService` decorator attaches one token → server resolves to one pool. Pool keyed by token. Optional `ns_ai_pool_alias` retained for multi-license customer deals.
- **Dropped server pieces:** `ns_ai_install_secret` table, `/AI/Register.php`, `/AI/RotateSecret.php`, `AiSignatureVerifier.php`, `AiNonceService.php`.
- **Dropped client files:** `EnvelopeSigner.php`, `NonceGenerator.php`, `SecretRotationService.php`, `InstallBootstrapService.php`, `T3PlanetPublicKey.php` (sealed-box deferred). `signing_secret_enc` + `pending_signing_secret_enc` columns gone; new `token_enc`.
- **New endpoint:** `POST /AI/Token.php {license_key, domain}` → `{token}`. Idempotent, validates via existing `LicenseRepository` + new `DomainMatcher`.
- **Pre-flight per AI call:** Bearer token → license row by `token` → not EXPIRED_/expired → domain match → `request_uuid` idempotency → rate limit → charge.
- **Error code deltas:** drop `signature_*`, `nonce_replay`. Add `token_missing`, `token_invalid`. Client maps to `credits.token_missing` / `credits.token_invalid`. On `token_invalid` 401, client clears cached token, re-runs `TokenResolver::resolve()` (skips step 1), retries once.
- **Tier 0 hardening still mandatory:** DomainMatcher (AI endpoints only), prepared statements (AI repos only), transactions, `request_uuid` UNIQUE, rate limit, `license_key UNIQUE` (post dupe-audit), `random_bytes` for token gen. HMAC verifier row + clock skew row are gone.
- **Security trade-off accepted by leadership:** stolen token = bearer access until admin clears `ns_product_license.token`. TLS + server-side domain match = only network defences. Rotation reconsidered v1.1.
- Hold on implementation STILL applies — server team needs to confirm `ns_product_license.token` column + purchase-hook generation; ns_license version exposing `token` to repositories must be tagged before client work starts.

**Product catalog gap closed (2026-05-15, pre-leadership-meeting patch):**
- Both FEATURE files extended with product/SKU catalog (was missing).
- **Server (`FEATURE_T3PlanetCredits_Server.md`):** new `ns_ai_product` table (sku, type plan/topup/trial, title, credits, renewal_period, price, pabbly_sku UNIQUE, checkout_url, features_json, badge, is_active, sort_order). Seed rows for trial/starter/pro/agency/topup_1000/topup_5000. New endpoints `GET /API/AI/Products.php`, `/PurchaseHistory.php`, `/CurrentPlan.php`. Pabbly webhook now resolves product via `pabbly_sku` lookup (no more hard-coded SKU map). Admin module "AI Products" CRUD added. Verification items 19–21 added.
- **Client (`FEATURE_T3PlanetCredits_Client.md`):** new `ProductCatalogService` + `CurrentPlanService` + `PurchaseHistoryService`. New backend module sub-routes `aiuniverse_credits → {buy, history, pricing}`. Buy Credits page renders cards from server (no local product editing). Checkout flow: `window.open(checkout_url, '_blank')` with `{license_key}`/`{domain}`/`{return}` placeholder substitution. Post-checkout 5-min balance polling. Current plan card on Dashboard+Buy. Read-only purchase history mirror. Feature cost (Pricing) read-only page. New cache table `tx_nst3af_product_catalog`. Phase 5 + verification 17–22 extended.
- Hold still in effect until leadership meeting clears T3Planet Credits plan.

**Last touched (prior session):** 2026-05-14

**T3Planet Credits feature plan finalized (2026-05-14):**
- Both FEATURE files fully rewritten and **awaiting leadership review** (user meeting 2026-05-15 morning). Hold implementation until that call clears.
- `FEATURE_T3PlanetCredits_Server.md` — credit endpoints layered onto existing `composer.t3planet.cloud` license API (NOT a new TYPO3 install — supersedes earlier `ns_t3p_credits` standalone design). New `composer/API/AI/*` endpoints + `ns_ai_*` tables. Plain PHP + raw mysqli, matches existing server stack.
- `FEATURE_T3PlanetCredits_Client.md` — all client code lives **inside ns_t3af** under `Classes/Credits/`. Loose dep on `nitsan/ns-license` (`suggest`, not `require`; class_exists guard in `LicenseKeyResolver` factory).
- **Identity model:** ns_license `license_key` IS the install identity. First-boot `/API/AI/Register.php` exchanges license_key+domain for `signing_secret` (encrypted via `CredentialCipher`). Subsequent calls = HMAC-SHA256 envelope (`METHOD|PATH|TS|NONCE|sha256(BODY)`), ±300s clock skew, `request_uuid` UNIQUE 24h idempotency.
- **Server Tier 0 hardening BLOCKING money endpoints:** safe DomainMatcher (replaces substring `strpos` vuln, AI endpoints only; legacy `LicenseRepository` untouched), prepared statements (AI repos only), mysqli transactions, idempotency table, rate limit table, HMAC verifier, `ALTER ns_product_license ADD UNIQUE uk_license_key` (post dupe-audit), `random_bytes` for secrets, no silent self-activation on read path.
- **Pricing:** feature-based credit cost map (`ns_ai_feature_cost`), seeded from `vendor/autodudes/ai-suite/Classes/Enumeration/CreditCostEnumeration.php`. 1 SEO meta = 5 credits, 1 image gen = 50, etc. Admin-editable; per-license overrides via `ns_ai_feature_cost_override`.
- **Pool model:** keyed by primary `license_key`. Multi-product sharing via `ns_ai_pool_alias` (customer owning ns_t3af + ns_t3ai + ai_suite all map to one pool). Buckets debit order plan → free → paid.
- **Mode:** server-proxy. composer.t3planet.cloud holds OpenAI/Anthropic/Gemini/Mistral/OpenRouter keys; client never sees provider keys. Outbound clients ported from `ns_t3af/Classes/Client/BaseClient.php` (attribution required).
- **Atomic debit:** `BEGIN → SELECT pool FOR UPDATE → reserve → pre-log → COMMIT → call upstream OUTSIDE lock → settle in second tx`. Refund-on-upstream-failure mandatory v1.
- **Pabbly:** `/webhook/pabbly-ai` adds top-up + plan; SKU map: trial 50, starter 2000/mo, pro 10000/mo, agency 50000/mo, topup 1000/5000. Trial auto-grant hooked into existing `NewOrderCreateLicense.php` + `CreateLicenseAfterOtp.php` (one-shot, gated by `trial_credits_granted=1`).
- **Full prompt logged server-side** (`ns_ai_credit_log.prompt_full`) — confirmed by user; GDPR disclosure in `Documentation/Privacy.rst`. Per-license hash-only opt-out deferred to v1.1.
- **Client deltas to public API:** `AiOptions::$featureKey` (NEW required arg in credits mode), `AiResponse::?CreditsUsage $credits`, `EmbeddingResponse::?CreditsUsage`, `StreamSummary` (generator return for SSE).
- **Decorator:** `T3PlanetCreditAiService decorates AiServiceInterface`; always wired; `CreditModeResolver` short-circuits to `$inner` when toggle OFF → zero HTTP traffic. phpat rule blocks `Classes/Credits/` from importing `Provider/*` adapters.
- **First-boot UI:** flip toggle → modal with license picker (drop-down of valid `ns_product_license` rows via `LicenseKeyResolver::listAvailable()`) → activate → Register call → toast confirms balance.
- **Server inventory captured (referenced in FEATURE_Server):** plain PHP + mysqli, files under `composer/API/`, env via `.env`/`.env.local` (`getApiConfig()`), CORS `*`, no current auth beyond `ns_license` + self-asserted `domain`, no rate limit anywhere, no idempotency anywhere, `license_key` not unique-indexed, SQL injection on legacy license-key paths, substring domain matcher vuln in `LicenseRepository::getLicenseDetails`, hard-coded webhook secret in `composer/webhook.php:16`, hard-coded dev-domain bypass keys in `check_if_dev_domain:217-222`. All flagged in FEATURE_Server §15 "Open/deferred" as out-of-scope for v1 credit work.
- **What user is doing tomorrow morning (2026-05-15):** leadership meeting; possible plan changes after. Do NOT start implementation until user returns with clearance.

**Last touched (prior session):** 2026-05-12

**Unified provider backend + Docker PHPUnit (2026-05-12, commit `1985ec2`):**
- `ProviderListController` + `ProviderAjaxController` **merged** into single `Classes/Controller/Backend/ProviderController.php` (CRUD + AJAX test/set-default/search/models routes). Shared base `AbstractAiUniverseModuleController` extracted for module bootstrapping.
- AJAX routes in `Configuration/Backend/AjaxRoutes.php` now resolve to `ProviderController::*Action`; old controllers deleted.
- `Build/Scripts/runTests.sh` (Docker-based, mirrors TYPO3 core runner) + `Build/phpunit/{UnitTests.xml,FunctionalTests.xml}` + bootstraps. CI workflow uses it. Functional test layer wired: `Tests/Functional/Controller/Backend/ProviderControllerFunctionalTest.php`.
- `composer test` / `composer test:functional` still entry points; runner handles container.

**Analytics + request log + pricing (2026-05-11, commit `04fd4a3`):**
- New service `Classes/Service/RequestTelemetryService.php` (records every adapter call), `Classes/Service/DashboardAnalyticsService.php` (aggregates for module dashboard), repo `Classes/Domain/Repository/RequestLogRepository.php`.
- TCA `tx_nst3af_provider` extended with pricing fields (per-1k input/output token cost, currency). `ext_tables.sql` adds `tx_nst3af_request_log` table.
- `AiService` instrumented to dispatch telemetry around invoke/stream/embed. `SymfonyAiBridgeAdapter` enriched to surface token/cost metadata.
- Backend `Templates/Module/Dashboard.html` now renders usage cards + analytics from `DashboardAnalyticsService`. Drawer adds pricing inputs (`Partials/Provider/Drawer.html`).

**Adapter registry + OpenAI-compatible HTTP (2026-05-12):**
- Built-in `OpenAiCompatibleAdapter` — adapter id **`nst3af.openai_compatible`** (`Provider::ADAPTER_OPENAI_COMPATIBLE`, UI “Custom / Other”). Native HTTP in `Classes/Provider/OpenAiCompatible/` via `RequestFactory` (`/models`, `/chat/completions`, `/embeddings`). **Does not** require `symfony/ai-openai-platform`.
- Legacy DB values **`symfony.openai_compatible`** normalize to the new id via `Provider::normalizeAdapterType()` (hydration + `ProviderFormService::save()` + transient `modelsAction`).
- **Child extensions** implementing `AdapterInterface` must tag **`nst3af.adapter`** in **their own** `Configuration/Services.yaml` (`_instanceof` on `AdapterInterface` + e.g. `Classes/Provider/` resource). Rules in EXT:ns_t3af `Services.yaml` do not apply to foreign packages. Doc: `Documentation/Developer/CustomProviders.rst`. Demo: monorepo `packages/ns_t3ai/Classes/Provider/AcmeAdapter.php`.
- `LiveModelProbe` / `SymfonyAiBridgeAdapter::PROBE_CONFIG` keyed for the built-in compatible id where relevant.
- **PHPStan / CI:** `typo3/cms-install` is in `require-dev` (upgrade wizard interfaces); GitHub Quality workflow pins it next to core so `composer stan` passes.

**Dynamic model discovery (Feature 1 follow-up, 2026-05-11):**
- New namespace `Classes/Provider/Model/`: `ModelInfo` DTO, `ModelDiscoveryServiceInterface`, `ModelDiscoveryService`, `LiveModelProbe`, `SymfonyAiCatalogReader`, `CapabilityInferrer`.
- Merge precedence: live `/models` IDs win; capabilities overlaid from Symfony AI `ModelCatalog` then capability-inference heuristics on the model id.
- Cached 24h in `nst3af_provider_models` keyed by `models_{uid}_{adapterType}`. `?refresh=1` bypasses cache. Tags include `provider_{uid}` for future invalidation on save/delete.
- Probe endpoints (same auth map as `SymfonyAiBridgeAdapter::PROBE_CONFIG`): OpenAI `/models` bearer, Anthropic `/models` x-api-key, Gemini `/models?key=`, Mistral `/models` bearer, Ollama `/api/tags` none, OpenRouter `/models` bearer. Adapters without a usable list endpoint return [] → catalog/inference path remains authoritative.
- AJAX route: `nst3af_provider_models` → `ProviderAjaxController::modelsAction`. Params: `uid` OR (`adapterType`, `endpoint`, `apiKey` for transient draft). `apiKey` is encrypted in-memory via `CredentialCipher::encrypt()` for the transient `Provider` DTO; never persisted.
- Drawer JS (`provider-drawer.js`): adapter change OR refresh button → fetch → populate model `<select>`. Selecting a model autoticks capability checkboxes (user can override). `__custom__` option toggles free-text input for Azure deployments / proxy aliases. Live-fetch failure falls back to free-text + hint.
- DI: `nst3af.cache.provider_models` service factory binds `CacheManager::getCache('nst3af_provider_models')`. `Services.yaml` excludes `Provider/Model/ModelInfo.php` + `Provider/Model/ModelDiscoveryServiceInterface.php` from auto-registration.
- Tests added: `Tests/Unit/Provider/Model/CapabilityInferrerTest.php`, `Tests/Unit/Provider/Model/ModelDiscoveryServiceTest.php`.

**Upstream pulled:** commit `52258c7` "[TASK] code improvements" (merged 2026-05-07). Dev tooling: PHPUnit 13, PHPStan 2.1, php-cs-fixer 3.94, `composer test`/`stan`/`cs:check`. `.github/workflows/ci.yml`. Refactored `Classes/Client/BaseClient.php`. Vendor at `.Build/vendor/`.

**Backend module (RELOCATED to top-level, 2026-05-08):**
- `Configuration/Backend/Modules.php` registers top-level `aiuniverse` parent (position: after Web, `access: user`) + `t3af_dashboard` submodule.
- Routes under `t3af_dashboard`: `_default`, `providers`, `providers.new|.edit|.save|.delete`, `mcp_*`, `ai_*`, `scheduler_cli`.
- Single `ProviderController` (CRUD + AJAX test/set-default/search/models), `public: true`. (Was `ProviderListController` + `ProviderAjaxController` pre-`1985ec2`.)
- Layouts/Templates/Partials in `Resources/Private/{Layouts,Templates,Partials}/`. Layout `Module.html` guards `<core:icon>` against null `moduleLogoIdentifier`.
- Labels: `locallang_mod.xlf` (parent) + `locallang_mod_dashboard.xlf` (submodule + provider.* keys).
- Icons: only `ns-t3af-module` registered in `Configuration/Icons.php`. Templates use core identifiers (`actions-*`, etc.) directly — never re-register what core ships.

**Feature 1 — AI Provider Management (DONE, all 6 phases):**
- Spec: [`context/specs/FEATURE_AiProviderManagement.md`](specs/FEATURE_AiProviderManagement.md) — read this before touching any provider/adapter/cipher code.
- Locked decisions:
  1. Flat single table `tx_nst3af_provider` (mockup-aligned).
  2. API key encryption: `sodium_crypto_secretbox` keyed by `$GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey']`. Ciphertext prefix `enc:v1:`.
  3. Verify connection: per-adapter `testConnection()` probe. Result persisted to `last_status`/`last_status_at`/`last_status_message`.
  4. UI: TCA list + custom Fluid slide-in drawer matching the design mockup.
  5. Adapters v1: **Symfony AI / SEAL-backed** via `lochmueller/seal_ai` + `symfony/ai-*-platform` runtime auto-discovery. Custom adapter contract still exposed for non-Symfony providers.
  6. Symfony AI bridge — **adopted** (decision reversed from earlier draft).
  7. T3Planet Credits mode toggle — visual stub only (Credits card disabled "Coming soon"). Full credits = Feature 2.
  8. Migration: `MigrateExtConfProvidersUpdate` upgrade wizard auto-imports existing `*_api_key` ext_conf entries.
- Cross-cutting requirements (CC-1…CC-9 in FEATURE doc) apply project-wide: security/sodium, BE roles, workspace, response cache, streaming, hooks/events/`AiServiceInterface` facade, custom providers, per-user budgets (forward), quality bars (PHPStan, phpat, Infection MSI ≥ 70%, PHP 8.2+ × TYPO3 13.4/14.3 matrix).
- Public API: `NITSAN\NsT3AF\Api\AiServiceInterface` is the semver-stable surface. Child extensions (`ns_t3ai`, `ns_t3cs`, …) inject this; never touch adapters directly.
- File list (add/modify) and verification steps are in the FEATURE file.
- `BaseClient` / `AiRequestService` stay on ext_conf in v1 — switch happens in a follow-up patch after migration ships.
- Branch separation: v2.x line is PHP 8.2+ / TYPO3 `^13.4 | — | ^14.3`; v1.x keeps TYPO3 12 for legacy customers.

**Forward-pointed features (separate FEATURE_*.md files later):**
- Feature 2 — AI Credits (port from `autodudes/ai-suite` → `packages/ai-suite/Classes/Enumeration/CreditCostEnumeration.php`, `Backend/ToolbarItems/RequestsToolbarItem.php`).
- Feature 3 — MCP Server (port from `hn/typo3_mcp_server` + `marekskopal/ms_mcp_server`).
- Feature 4 — RAG & Vector Stores (`lochmueller/seal`).
- Feature 5 — Governance & Pipeline (port from `aim` + `nr_llm`).
- Feature 6 — Child extension refactor (`ns_t3ai`, `ns_t3cs` switch to `AiServiceInterface`).

**Tooling (already shipped by upstream `52258c7`):**
- Run tests: `composer test` (PHPUnit 13, `Tests/Unit/`)
- Static analysis: `composer stan` (PHPStan 2.1, level 3 globally; new `Provider/`, `Api/`, `Service/AiService` namespaces opt into level 8 via path-scoped config to be added in Feature 1)
- Code style: `composer cs:check` (php-cs-fixer 3.94, non-blocking baseline)
- Bootstrap: `.Build/vendor/autoload.php`
- CI: `.github/workflows/core13.yml` + `core14.yml` — PHP 8.2/8.3/8.4 × TYPO3 13.4/14.3
- 3 reference unit tests already in `Tests/Unit/` — mirror their pattern

**Decisions confirmed:**
- **Compatibility (FINAL, 2026-05-08):** v2.x targets **TYPO3 13.4 + 14.0 × PHP 8.2 / 8.3 / 8.4 / 8.5**. Update `composer.json` (`php: ^8.2 | — | ^8.3 | — | ^8.4 | — | ^8.5`, `typo3/cms-core: ^13.4 | — | ^14.0`) + `ext_emconf.php` constraints in Feature 1. CI matrix expands to 4 PHP × 2 TYPO3 = 8 jobs. v1.x line keeps current floors on separate branch.
- PHPStan: level 3 baseline + level 8 on new namespaces (path-scoped). No global bump.
- **Backend module relocation (FINAL, 2026-05-08):** Drop `tools_aiuniverse` (Admin Tools child). Register **new top-level parent module `aiuniverse`** in main nav, position **after Web, before File**. Access gated by configurable `be_groups` (TCA/extconf — not admin-only). Submodules under it:
  - `t3af_dashboard` — owned by ns_t3af. Single submodule containing landing card grid + Providers list + Stats (matches mockup, no further split).
  - Sibling extensions (`ns_t3ai`, `ns_t3cs`, …) own their own `Configuration/Backend/Modules.php` with `'parent' => 't3af'`. Loose coupling — child ext must fall back to its own top-level module if `aiuniverse` parent absent (so child works standalone).
  - Existing skeleton controller/templates/labels keep — rename module key + adjust parent.

**Phase decisions locked (2026-05-08):**
- Branch: `2.x` = current `master` state (no reset, just continue). Floor bump + module relocation landed this session.
- SEAL (`lochmueller/seal_ai`, `lochmueller/seal`) = `suggest` only in v1, revisit at Feature 4.
- Provider records pid: `0` (root, system administration data — not a sysfolder).
- TCA edit form: kept available as fallback. Custom drawer is primary UI.

**Phases — all six COMPLETE on `2.x` (2026-05-08):**

- Phase 0 — Infra prep ✅
  - composer.json: `php ^8.2 | — | ^8.3 | — | ^8.4 | — | ^8.5`, `typo3/cms-core ^13.4 | — | ^14.0`, plus `cms-backend` + `cms-fluid` (controller deps).
  - `ext_emconf.php` constraints aligned. Version `2.0.0-dev`.
  - CI matrix: 4 PHP × 2 TYPO3 = 8 jobs (`.github/workflows/ci.yml`).
  - Module relocation done. `Configuration/Services.php` registers `AdapterCompilerPass` (signature: `ContainerConfigurator $configurator, ContainerBuilder $containerBuilder` only — TYPO3 v13 doesn't pass `LoaderInterface`).

- Phase 1 — Encryption + persistence ✅
  - `ext_tables.sql` + `Configuration/TCA/tx_nst3af_provider.php` (read-only `api_key` field; drawer is primary editor).
  - `Classes/Service/CredentialCipher.php` — sodium `crypto_secretbox` keyed by `$GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey']`. Prefix `enc:v1:`. `sodium_memzero` after key use.
  - `Classes/Domain/Model/Provider.php` (readonly DTO, `fromRow()`, `hasCapability()`).
  - `Classes/Domain/Repository/ProviderRepository.php` implements `ProviderRepositoryInterface` (extends `ProviderLookupInterface`). Methods: `findAll/ByUid/ByIdentifier/Default`, `setDefault` (single-default invariant), `save` (insert/update), `softDelete`, `updateStatus`.
  - `Classes/Provider/Capability.php` — class with string constants. Enum migration deferred (DB CSV column).
  - `Classes/Exception/{AiUniverseException,CipherException,UnknownAdapterException,AdapterRuntimeException}.php`. Marker interface `AiUniverseException` on every domain exception.

- Phase 2 — Adapter contract + Symfony AI bridge ✅
  - `Classes/Provider/Contract/{AdapterInterface,VerifyResult}.php` (`@api`).
  - `Classes/Provider/AdapterRegistry.php` — iterator over `nst3af.adapter`-tagged services.
  - `Classes/Provider/SymfonyAi/{BridgeDescriptor,CapabilityMapper,SymfonyAiPlatformDiscovery,SymfonyAiBridgeAdapter}.php`.
  - `Classes/DependencyInjection/AdapterCompilerPass.php` — `registerForAutoconfiguration(AdapterInterface)` + per-discovered-package `SymfonyAiBridgeAdapter` definitions. **`BridgeDescriptor` must be registered as its own scalar-arg `Definition` and `Reference()`d** — Symfony DI cannot serialize raw objects as constructor args. **`OpenAiCompatibleAdapter`** lives under `Provider/OpenAiCompatible/` and is picked up by the extension PSR-4 scan + `_instanceof` tag — **not** created by this compiler pass.
  - `Configuration/Services.yaml` — `_instanceof: AdapterInterface { tags: [nst3af.adapter] }` + `AdapterRegistry { $adapters: !tagged_iterator nst3af.adapter }` + interface aliases. **Bulk PSR-4 scan excludes** `Api/`, `Domain/Model/`, `Event/`, `Exception/`, `DependencyInjection/`, `Provider/Capability.php`, `Provider/Contract/*`, `Provider/SymfonyAi/{BridgeDescriptor,SymfonyAiBridgeAdapter}.php`, `Service/ProviderFormResult.php` — non-service classes.
  - `composer.json` `suggest`: `lochmueller/seal_ai`, `lochmueller/seal`, `symfony/ai-platform`. Bridges install on demand: `ddev composer require symfony/ai-anthropic-platform` (transitively pulls `symfony/ai-platform`).
  - `SymfonyAiPlatformDiscovery` matches both `symfony/ai-*-platform` and `lochmueller/seal-ai-*`. Hyphenated vendors (`open-ai`) normalised via `canonicalVendor()` (strips hyphens for endpoint lookup) and `pascalVendor()` (PascalCase for FQCN resolution).

- Phase 3 — Public API + events + cache ✅
  - `Classes/Api/{AiServiceInterface,AiOptions,AiResponse,EmbeddingResponse}.php` — `@api` semver-stable surface. Inject `AiServiceInterface` only.
  - `Classes/Service/AiService.php` — depends on `ProviderLookupInterface`, `AdapterRegistry`, `EventDispatcherInterface`. Duck-typed platform calls (`invoke`/`request`/`stream`/`embed`).
  - 5 PSR-14 events in `Classes/Event/` — `BeforeProviderRequestEvent` (cancellable), `AfterProviderResponseEvent`, `ProviderRequestFailedEvent`, `ProviderTestConnectionEvent`, `ProviderRegisteredEvent` (DTO only — **not** auto-dispatched when adapters register; child code may dispatch if needed).
  - Caches `nst3af_responses` (1h) + `nst3af_provider_models` (24h) — declared in both `Configuration/Caches.php` (canonical) and `ext_localconf.php` (older-patch fallback). No backend hardcoded.

- Phase 4 — Backend UI ✅
  - Drawer UI uses AI Foundation CSS tokens (`--aiu-*`); 520px right slide-in.
  - Templates: `Templates/Provider/List.html`, Partials `Provider/{Drawer,Row,ModeToggle}.html`. Mode toggle: T3Planet credits stubbed `Coming soon`; Own Keys is `is-active`.
  - `Configuration/Backend/AjaxRoutes.php` (3 routes), `Configuration/JavaScriptModules.php` (`@nitsan/nst3af/provider-drawer.js`).
  - `Resources/Public/JavaScript/provider-drawer.js` (ESM, depends on `@typo3/core/ajax/ajax-request.js` + `@typo3/backend/notification.js`) — slide-in, AJAX test/set-default, live filter, password reveal, temp slider live label.
  - `ProviderFormService` (validation: identifier required + pattern + unique, adapter known, title required) + `ProviderFormResult` DTO. Decoupled from controller for testability.

- Phase 5 — Migration wizard ✅
  - `Classes/Updates/{ExtConfProviderMigrator,MigrateExtConfProvidersUpdate}.php`. Wizard auto-discovered via `#[UpgradeWizard('nst3afMigrateExtConfProviders')]` attribute (TYPO3 v13). Idempotent: identifier = `<vendor>-<6-char sha256 hash of key>`. First migrated row gets `is_default=1` only when no default already set. 8 LLM-relevant ext_conf keys mapped; translation/admin keys skipped.
  - Run: `ddev typo3 upgrade:run nst3afMigrateExtConfProviders`.
  - Functional test layer deferred — migrator unit-tested with mocked `ExtensionConfiguration` + repo.

- Phase 6 — Architecture tests + docs ✅
  - `phpat/phpat ^0.11` wired through `phpstan.neon` (`extension.neon` include). 4 rules in `Tests/Architecture/ArchitectureTest.php`:
    1. Controllers ↛ `Provider\SymfonyAi\` (must go through registry).
    2. `Api\` ↛ `Service\`/`Provider\SymfonyAi\`/`DependencyInjection\`/`Controller\`/`Updates\`.
    3. `Domain\Model\` ↛ Controller/Service/Domain\Repository/Updates.
    4. `Event\` ↛ Service/Controller/DependencyInjection.

**Test status (2026-05-08):**
- 71 unit tests, 192 assertions. PHPStan level 3 + 4 phpat rules clean.
- Verify after every change: `cd /Users/nitsan/Public/www/t3-planet/AI\ Universe/aiuniverse && ddev typo3 cache:flush && ddev composer dump-autoload` (saved as memory).

**Real test-connection (post Phase 6 patch):**
`SymfonyAiBridgeAdapter::testConnection` does a real authenticated HTTP probe per vendor (`/models`-style listing). 401/403 → invalid creds; 404 → wrong endpoint; timeout → unreachable. No paid tokens consumed. Probe map (`PROBE_CONFIG`) covers `symfony.{openai,anthropic,gemini,mistral,ollama,openrouter}` plus the native **`nst3af.openai_compatible`** path (same bearer `/models` semantics). Custom Symfony-less HTTP adapters implement their own probe in `testConnection()`. Adapters without a curated probe fall back to platform construction with an explicit "credentials NOT validated" note. `RequestFactory` injected via DI.

**Open items / next steps:**
- Manual smoke pass per FEATURE §Verification with at least one real ext_conf API key seeded.
- `BaseClient` / `AiRequestService` still on ext_conf — switch to `AiServiceInterface`/`ProviderRepository::findDefault()` is a follow-up patch (NOT in Feature 1 scope).
- Functional test layer (`typo3/testing-framework`) — add when the first feature actually needs DB integration tests; tracked but not blocking Feature 1 close-out.
- PHPStan level 8 path-scoped config for `Provider/`, `Api/`, `Service/AiService` namespaces — `phpstan-strict.neon` not yet split out.

## Vision

`ns_t3af` (vendor: `nitsan`, ext-key: `ns_t3af`, composer: `nitsan/ns-t3af`) is being upgraded from a thin AI-provider service layer into the **master AI extension for the TYPO3 community**. Goal: one extension covering provider connectivity, governance, MCP server, dynamic tool registration, custom-table CRUD via AI, and editor-facing features — all in a single install.

Current state (v1.x): service/base layer only. Provider clients (`Classes/Client/BaseClient.php` + per-provider clients), `AiRequestService`, `AiLogService`, `AiStatisticsService`, helpers/utilities. TYPO3 11/12/13, PHP 7.4–8.4. No FE plugin.

Target state: feature-complete master extension. New features will be added incrementally. Earlier sibling extensions in this monorepo are studied as reference and code may be adapted from them with attribution.

## Reference extensions (sibling packages)

We borrow patterns and code from these. **Always credit them** in source headers, `Documentation/`, and commit messages when porting.

| Source | License | What we borrow / study |
|---|---|---|
| `b13/aim` (`packages/aim`) | GPL-2.0-or-later | Capability interfaces, middleware pipeline (retry, ACL, smart routing, capability validation, logging, cost, events, dispatch), `#[AsAiProvider]` attribute auto-discovery, governance (budgets, capability permissions, privacy levels), Symfony AI bridge auto-discovery, dashboard widgets, request log module, three-tier API (proxy / fluent / direct pipeline), structured output + tool calling. Author: Oli Bartsch / b13 GmbH. |
| `netresearch/nr_llm` (`packages/t3x-nr-llm`) | (per LICENSE) | Three-tier Provider→Model→Configuration, `#[AsLlmProvider]` + `ProviderCompilerPass`, fallback chain DTO + middleware, usage tracking middleware, vault-based API key storage (UUID identifiers), TCA form elements (`ModelIdElement`, `ModelConstraintsWizard`), specialized services (DeepL, Whisper, TTS, image), feature-folder layout under `Service/Feature/<X>`, architecture tests (phpat). |
| `hn/typo3-mcp-server` (`packages/typo3_mcp_server`) | GPL-2.0-or-later | Workspace-first MCP design, OAuth backend-user binding, page-tree + content-discovery tools, language overlay handling, auto-workspace creation, LLM E2E tests pattern. Author: Marco Pfeiffer / hauptsache.net. |
| `marekskopal/typo3-mcp-server` (`packages/typo3-mcp-server`, ext-key `ms_mcp_server`) | GPL-2.0-or-later | OAuth 2.1 + PKCE (S256), dynamic client registration (RFC 7591), token revocation (RFC 7009), protected resource metadata (RFC 9728), IP-based rate limiting, Streamable HTTP transport at `/mcp`, 48+ tools (Pages/Content/File/Schema/Search/Batch/Permission/BackendUser/BackendGroup/Cache/Redirect/Scheduler), `DynamicToolRegistrar` for runtime CRUD on extension tables, `ExtensionTableDiscoveryService`, `ErrorHandlingProxy` for tools, `AuditLogger` to `sys_log`, `BackendLayoutResource` template, `mcp:cleanup` CLI. Author: Marek Skopal. |

Attribution rules:
- `Documentation/Credits.rst` listing every borrowed component.
- Commit prefix: `feat(<area>): port <thing> from <source-ext>` with co-authored-by.
- License compatibility: GPL-2.0-or-later only — do not pull from MIT/proprietary code without clearance.

## Target feature set (master extension scope)

Grouped by area. Tick as features land.

### AI provider connectivity
- [ ] Multi-provider clients (existing): OpenAI, Gemini, Azure, Codex/Anthropic, DeepSeek, xAI, Mistral, custom endpoints
- [ ] Capability interfaces (Vision, Conversation, TextGeneration, Translation, ToolCalling, Embedding) — port from `aim`
- [ ] `#[AsAiProvider]` attribute auto-registration via compiler pass — port from `aim` / `nr_llm`
- [ ] Symfony AI bridge auto-discovery (`symfony/ai-*-platform`) — port from `aim`
- [ ] Three-tier API: proxy / fluent builder / direct pipeline — port from `aim`
- [ ] Fallback chain + retry middleware — port from `nr_llm`
- [ ] Smart routing (complexity heuristics → cheap-model downgrade) — port from `aim`
- [ ] Auto model switch per capability — port from `aim`
- [ ] Structured output (JSON Schema) + tool calling requests — port from `aim`
- [ ] Streaming responses

### Governance & ACL
- [ ] Capability permissions in BE groups — port from `aim`
- [ ] Per-config `be_groups` restriction
- [ ] UserTSconfig budgets (period, maxCost, maxTokens, maxRequests) + rate limits
- [ ] Privacy levels (standard / reduced / none), user-escalatable
- [ ] Vault-stored API keys (UUID indirection) — port from `nr_llm`
- [ ] Rerouting protection flag

### Observability
- [ ] Request log table + module (filter, stats, full content) — port from `aim`
- [ ] Cost tracking middleware + cumulative cost per config
- [ ] Dashboard widgets: Recent Requests, Provider/Model/Extension Usage, Success Rate — port from `aim`
- [ ] Audit log to `sys_log` — port from `marekskopal/ms_mcp_server`
- [ ] Events: `BeforeAiRequestEvent`, `AfterAiResponseEvent`, `AiRequestReroutedEvent`

### MCP server
- [ ] Streamable HTTP transport at `/mcp` (MCP 2025-03-26) — port from `ms_mcp_server`
- [ ] stdio transport CLI (`vendor/bin/typo3 ns_t3af:mcp:server`) — port from both MCP exts
- [ ] OAuth 2.1 + PKCE auth, dynamic client registration, token revocation, rate limiting — port from `ms_mcp_server`
- [ ] OAuth-bound backend-user mapping — port from `hn/typo3_mcp_server`
- [ ] Workspace-safe mode (auto-create workspace, transparent overlays) — port from `hn/typo3_mcp_server`
- [ ] Direct/autonomous mode (live edits) — port from `ms_mcp_server`
- [ ] `mcp:cleanup` command (expired tokens + stale sessions)

### MCP tools (target surface)
- [ ] Pages CRUD
- [ ] Content (`tt_content`) CRUD with backend-layout awareness
- [ ] Files: list, search, info, upload (incl. from URL), copy/move/rename/delete, dir ops, file references
- [ ] Schema introspection (`TableSchemaTool`)
- [ ] Search: record search w/ operators (eq/neq/like/gt/gte/lt/lte/in/null/notNull), record count, pages search, content search
- [ ] Batch: delete/update/move
- [ ] Permission checks (table/page, summary)
- [ ] Backend user/group inspect (admin-only, no `password`/`mfa`)
- [ ] Cache flush tool (all/pages/groups)
- [ ] Conditional: redirects (when `cms-redirects`), scheduler (when `cms-scheduler`)
- [ ] Translation tool with language-overlay handling
- [ ] Backend layout resource template

### Custom table support
- [ ] `DynamicToolRegistrar` — runtime CRUD + batch tools for extension tables — port from `ms_mcp_server`
- [ ] `ExtensionTableDiscoveryService` — TCA scan, label/prefix gen, system-table filter
- [ ] Backend module: discover → enable/disable → edit label/prefix
- [ ] Per-table allow/deny configuration via TSconfig
- [ ] `tx_nst3af_discovered_table` storage

### Editor-facing features
- [ ] Existing usage statistics pipeline (OpenAI usage retrieval, normalization, charts, cache) — keep
- [ ] AI wizards in TCA (alt text, meta description, translation, summarization)
- [ ] Backend module landing dashboard

### Quality
- [ ] PHPStan level 10 with strict rules — port config from `nr_llm`
- [ ] Architecture tests (phpat) enforcing layered boundaries — port from `nr_llm`
- [ ] Centralized error handling proxy for MCP tools — port from `ms_mcp_server`
- [ ] Mutation testing (Infection) target MSI ≥ 70%
- [ ] Playwright E2E + LLM-against-real-instance tests — port from `hn/typo3_mcp_server`

## Architecture (target)

```
ns_t3af/
├── Classes/
│ ├── Attribute/ # #[AsAiProvider], #[AsAiMiddleware], #[McpTool]
│ ├── Capability/ # *CapableInterface
│ ├── Client/ # Provider clients (existing) — to be folded into Provider/
│ ├── Provider/ # Provider adapters + Contract/ + Symfony AI bridge
│ ├── DependencyInjection/ # Compiler passes (Provider, Middleware, McpTool)
│ ├── Middleware/ # AI request middleware pipeline
│ ├── Mcp/
│ │ ├── Server/ # Server factory, transports
│ │ ├── OAuth/ # AuthorizationService, PKCE, ClientRepository, RateLimit
│ │ ├── Tool/ # Tool/<Category>/* (Pages, Content, File, Schema, Search, Batch, Permission, Cache, Dynamic, …)
│ ├── Service/
│ │ ├── Feature/ # Feature/Completion, Feature/Translation, Feature/Embedding, …
│ │ ├── AiRequestService.php # existing
│ │ ├── AiLogService.php # existing
│ │ └── AiStatisticsService.php # existing
│ ├── Domain/ # Entities, repos, DTOs, value objects, enums
│ ├── Form/ # TCA form elements, wizards
│ ├── Controller/Backend/ # Backend modules (Providers, Request Log, OAuth Clients, Discovered Tables)
│ ├── Widgets/DataProvider/ # Dashboard widgets
│ ├── Logging/ # AuditLogger
│ ├── Helper/ # existing
│ └── Utility/ # existing
├── Configuration/
│ ├── Backend/Modules.php
│ ├── Services.yaml # DI + tags: ai.provider, ai.middleware, mcp.tool, mcp.prompt
│ ├── RequestMiddlewares.php # OAuth + MCP HTTP middleware
│ ├── TCA/ # tx_nst3af_* tables
│ ├── Caching.php # nst3af_responses (no hardcoded backend)
│ └── SmartRouting/ComplexitySignals.php
├── Resources/
│ ├── Private/Language/locallang*.xlf # EN + DE minimum
│ ├── Public/Icons/provider-*.svg
│ └── Private/Templates/...
├── Tests/
│ ├── Unit/
│ ├── Functional/
│ ├── Architecture/ # phpat layered-boundary tests
│ └── E2E/ # Playwright + LLM-real
├── Documentation/
│ ├── Adr/ # Architecture Decision Records
│ ├── Credits.rst # Attribution for ported code
│ └──...
└── ext_*.php / composer.json
```

## Tables (target)

| Table | Purpose |
|---|---|
| `tx_nst3af_configuration` | Provider configurations (TCA) |
| `tx_nst3af_request_log` | Per-request log (no TCA) |
| `tx_nst3af_usage_budget` | Per-user rolling budget counters |
| `tx_nst3af_oauth_client` | MCP OAuth clients (TCA) |
| `tx_nst3af_oauth_token` | Issued access/refresh tokens |
| `tx_nst3af_discovered_table` | Extension tables exposed to MCP |

## Code conventions (forward-looking)

- `declare(strict_types=1);` in all PHP files (existing files to be migrated)
- PSR-12 + TYPO3 conventions via PHP-CS-Fixer
- All properties typed, all methods have return types
- Conventional commits: `feat|fix|docs|style|refactor|perf|test|build|ci|chore|revert|security(scope)?: message`
- Namespace: `NITSAN\NsT3AF\…` (existing, keep)
- API keys never plaintext in TCA / yaml / env — vault UUID indirection (port from `nr_llm`)
- MCP tool descriptions use `#[McpTool]` attributes — auto-discovered via DI tags

## Ground rules for porting

1. Read the source extension's `LICENSE` first; refuse non-GPL-compatible imports.
2. Adapt namespaces to `NITSAN\NsT3AF\…` and table prefix to `tx_nst3af_`.
3. Keep upstream class/method names where it helps maintenance, rename only where TYPO3 idiom requires.
5. When two source extensions solve the same thing differently, document the choice in `Documentation/Adr/` with rationale.
6. Tests come with the port — never import logic without its tests.

## Compatibility

- Continue supporting TYPO3 11 / 12 / 13 + PHP 7.4–8.4 for v1.x line.
- Master-extension feature work targets a new major (v2.x): TYPO3 13.4 / 14, PHP 8.2+ — bump cleanly, don't backport heavy features to v1.x.

## Commands (current)

From `packages/ns_t3af/` (own `.Build/vendor/` after `composer install`):

```bash
composer test
composer test:functional
composer stan
composer cs:check # dry-run; may be non-blocking in CI
composer doc-watch # optional documentation watcher
```

Makefile `docs` target may still exist for legacy doc builds — prefer `composer doc-watch` when available.

## AI Permissions (2026-06)

Implemented in `ns_t3af` — route `t3af_dashboard.ai_access_roles` (admin configure). **Canonical spec:** `context/features/ai-access-roles.md`.

| Area | Key files |
|---|---|
| Provider contract + registry | `Contract/AiAccessCatalogProviderInterface.php`, `Registry/AiAccessCatalogProviderRegistry.php`, `Registry/FeatureAccessBindingRegistry.php` |
| Merged catalogs + wizard defaults | `Access/ModuleAccessCatalog.php`, `FeaturePermissionCatalog.php`, `RecordPermissionCatalog.php`, `WizardBootstrapFactory.php`, `MatrixScopeCatalog.php` |
| Native T3Ai:* options | `Bootstrap/AiAccessCustomOptionsBootstrap.php` |
| Wizard + matrix UI | `Resources/Public/JavaScript/access-roles.js`, `Resources/Public/Css/module/access-roles.css` |
| Apply / preview AJAX | `AccessRolesAjaxController.php` (JSON body parser) |
| Merge-safe apply | `Access/BeGroupPermissionMerger.php`, `GroupConfigNormalizer.php` |
| Permission checks (v13 bool) | `Access/BackendPermissionCheck.php`, `RecordAccessGate.php`, `FeaturePermissionGate.php` |
| Provider UI enforcement | `ProviderController.php`, `Templates/Provider/List.html` |
| Dashboard gating (editors) | `ModuleController.php`, `Templates/Module/Dashboard.html` |
| T3CS tab gating | `ns_t3cs/DataProvider/Tabs.php`, `T3CsBackendController.php` |
| Tab gating (AI Foundation) | `Access/ModuleTabAccessService.php` |
| Group limits on AI calls | `Governance/GroupLimitsListener.php` |

Recent fixes (2026-06): Permission Matrix detailed headers + green SVG checkmarks; apply/preview JSON payload parsing; `check()` bool compatibility; editor dashboard/T3CS/provider enforcement.

Provider-driven registration (2026-07): child extensions ship `*AccessCatalogProvider` classes; see `Documentation/Developer/CustomAiAccess.rst`.

## Next

Refer to `context/features/ai-access-roles.md` for wizard/matrix/enforcement details. Use `context/session-state.md` + feature context when extending ACL or child-extension gates.

## AI Agent: starter chips, image previews, live eval (2026-09)

- Starter chips per context (`AgentStarterBuilder`), sent as normal messages; labels `agent.starter.prompt.*` (EN/DE).
- `AgentMediaPreviewService` → `meta.previews` thumbnails on results / cards (`renderImagePreviews` in `agent.js`).
- `t3af:agent:eval --live --page=<uid> [--provider=all] [--scenario=04,05] [--report=file.json]`: scenarios in `Resources/Private/Agent/Eval/Scenarios`, judged by `AgentScenarioJudge` (no answer / loops / wrong tools / time). CLI session via `AgentEvalCliEnvironment`.
- Toolbox emits `tool_call` (with outcome) and `GovernedPlatform` `model_request` events; the SSE stream filters them out.
- `AgentPromptBuilder::continuationMessage()` (moved from the controller) builds the turn after confirm/decline.
