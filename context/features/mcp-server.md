# Feature — MCP Server & Tools

**Status:** Done 
**Deep spec:** [`FEATURE_McpServer.md`](../specs/FEATURE_McpServer.md) 
**User docs:** `Documentation/McpServer/Index.rst`, `Documentation/McpServer/Tools.rst`, `Documentation/Developer/CustomMcpTools.rst`

---

## What it does

- **Transports:** Streamable HTTP at `{basePath}` (OAuth 2.1 + PKCE), mcp-remote URL tokens (`/mcp/r/{token}`), stdio CLI (`nst3af:mcp:serve` / `vendor/bin/typo3 mcp:server`).
- **OAuth:** client registration, authorization code + PKCE, token revocation, rate limiting.
- **Workspace pinning:** each token has `workspace_id` (default `0` = live); `BackendUserBootstrap` applies it.
- **Core tools:** `table_schema`, `pages_get`, `content_list`, `write_table` (create/update/delete via DataHandler). `write_table` and `records_apply` refuse `be_users`, `be_groups`, and `be_sessions`, including for an admin. Rollback functional tests use `sys_file_storage` on a page as the DataHandler refuse, not `be_groups`. `explain_capabilities` continues when one extension's status check fails. `scheduler_update` keeps flash data in memory because MCP has no login session. A description-only DataHandler write (agent Apply) keeps the stored start date. `redirect_create` refuses a `javascript:` target, a status other than 301/302/303/307/308, and a duplicate host and path; a DataHandler error deletes the new row.
- **Dynamic tools:** per discovered extension table — 9 tools each (list, get, CRUD, move, batch) via `NsT3afDynamicToolRegistrar`.
- **Custom tools:** any extension via `McpToolHandlerInterface` + `#[McpTool]` + `mcp.tool` DI tag.
- **Backend:** MCP Server tab (connections, OAuth paths, advanced settings) + MCP Tools tab (extension catalog).
- **Audit:** `Classes/Mcp/Logging/AuditLogger.php` → `sys_log`.
- **Cleanup:** `mcp:cleanup` CLI for expired tokens/sessions.

---

## Key paths

| Area | Path |
|---|---|
| MCP root | `Classes/Mcp/` |
| Server factory | `Classes/Mcp/Server/McpServerFactory.php` |
| HTTP middleware | `Classes/Mcp/Middleware/McpServerMiddleware.php`, `OAuthMiddleware.php` |
| OAuth | `Classes/Mcp/OAuth/` |
| Core tools | `Classes/Mcp/Tool/{Schema,Pages,Content,Record}/` |
| Dynamic registrar | `Classes/Mcp/Tool/Dynamic/NsT3afDynamicToolRegistrar.php` |
| Tool catalog UI | `Classes/Mcp/Service/McpToolsRegistryService.php`, `McpToolsController.php` |
| Backend server UI | `Classes/Mcp/Controller/Backend/McpServerController.php` |
| CLI | `Classes/Mcp/Command/McpServeCommand.php`, `CleanupCommand.php` |
| ext_conf | `ext_conf_template.txt` **MCP Server** category |

---

## Tables

- `tx_nst3af_oauth_client`, `tx_nst3af_oauth_token`, `tx_nst3af_oauth_code`
- `tx_nst3af_mcp_session`, `tx_nst3af_oauth_rate_limit`
- `tx_nst3af_discovered_table` (dynamic tool discovery)

---

## ext_conf keys (Extension Configuration — not provider table)

- `mcpBasePath`, `enableMcpServer`, `requireAuth`
- `mcpMaxBodyBytes` — max Streamable HTTP POST body size in bytes (default 100 MiB; SDK floor 4 MiB)
- OAuth lifetimes, rate limits, `oauthDefaultClientId`, redirect URIs (`oauthDefaultRedirectUris`: one per line; empty = no allow-list; trailing `*` = prefix, e.g. `cursor://*`, `http://127.0.0.1:*`). Advanced MCP settings save globally (`mergeGlobal`) and read via `getAllIgnorePid` so empty clears persist.

**SDK:** `mcp/sdk ^0.9` (Composer require; no 0.5–0.8 compatibility path in transport code). `ProtocolVersionMiddleware` is not on the custom HTTP stack; the SDK applies it to handshake-era requests only. DNS rebinding allows any `Origin` (`allowedOrigins: ['*']`) **by design** so remote MCP clients (Cursor, n8n, browser-based tools) can connect cross-origin; this matches `Access-Control-Allow-Origin`. The host allow-list still rejects a bad `Host`. Do not tighten Origins unless remote MCP is intentionally disabled for an install.

---

## Custom MCP tools (child extensions)

Implement `McpToolHandlerInterface`, annotate with `#[McpTool]`, tag `mcp.tool` + `public: true` in **child** `Services.yaml`.

Examples: `ns_t3ai` tools, `ns_t3aa` `GenerateFileMetadataTool`.

Access (2.0.0): the 11 settings actions of `McpServerController` (status, connections, mode, advanced settings, scopes, IP allowlist add/remove/toggle, mTLS, analytics export, health ping) return 403 unless the user is admin, or has `t3af_dashboard` and the MCP Server tab visible (`denyUnlessCanManageMcpServer()`, `ModuleTabAccessService`). `ModuleController::mcpServerAction` stops before building tokens for a user without the tab. Per-user token and workspace actions are unchanged. `cache_clear` scope `pages` needs `options.clearCache.pages = 1` for non-admins (`CacheService::denialReason()`).

`records_apply` / `records_undo`: an empty `map` is `{}`; a text value with an unbroken run over 256 KB gets a clear message when DataHandler throws (`RecordsApplyService::unbrokenRunHint()`, TYPO3 `EmailSoftReferenceParser` fails past pcre.backtrack_limit). After a **transaction-broken** partial write, `written` is **false** unless created/updated uids are verified in the database. `beginTransaction` retries on deadlock/lock-wait timeouts before surfacing the error.

**Workspace:** `workspace_stage_set` updates a version row via DataHandler `version → setStage` (not a direct SQL patch). Invalid or unknown stage ids for that workspace are refused before the cmd runs; success requires `t3ver_stage` to match in the DB.

---

## Do / Don't

**Do:** Call `table_schema` before `write_table` or dynamic create/update tools.

**Do:** Use `ErrorHandlingProxy` — tools should not wrap everything in try/catch.

**Do:** Merge required validator fields that are not on the agent card in `DataHandlerService::updateRecord` (MCP execute and agent Apply both write there).

**Don't:** Install `marekskopal/typo3-mcp-server` or `hn/typo3-mcp-server` alongside (Composer conflicts).

---

## Verification

- `Documentation/McpServer/Testing.rst`
- Unit tests: `Tests/Unit/Mcp/`
- Backend → AI Foundation → MCP Server + MCP Tools tabs load without errors
