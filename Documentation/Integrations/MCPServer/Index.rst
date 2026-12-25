.. include:: ../../Includes.txt

.. _mcp-server:

==========
MCP Server
==========

Purpose
-------

Connect external AI agents to TYPO3 through the **Model Context Protocol (MCP)**. Tools like **Cursor**, **Claude Desktop**, and **n8n** can read pages, inspect schema, and update records (with permissions).

**Path:** :guilabel:`AI Foundation > MCP Server`

`AI Foundation MCP Server Demo <https://app.supademo.com/embed/cmrbp5q660ej4qmo546ztyk1h?utm_source=link>`__

.. figure:: ../../Images/mcp-server-01.png
   :alt: MCP Server status bar, connection methods, and Remote OAuth setup
   :class: with-border with-shadow

   MCP Server — online status, connection methods, and Remote OAuth endpoint details.

What MCP does
-------------

* Read TYPO3 pages and content
* Inspect database schema
* Create or update records (with permissions)
* Call extension-registered tools (see :ref:`MCP Tools <mcp-tools>`)

Enable MCP
----------

1. Open :guilabel:`AI Foundation > MCP Server > Advanced`.
2. Enable the MCP server checkbox (``enableMcpServer``).
3. Flush caches → status should show **Online**.

The setting is also available in AI Foundation extension settings under the
**MCP Server** group. It is not part of the classic TYPO3
:guilabel:`Admin Tools > Settings > Extension Configuration` form.

Health check
------------

..  code-block:: bash
    :caption: MCP endpoint health check

    curl -sS -o /dev/null -w "%{http_code}" https://your-site.com/mcp
    # Expect: 401 (auth required = good)

..  code-block:: bash
    :caption: OAuth discovery endpoint

    curl -sS https://your-site.com/.well-known/oauth-authorization-server/mcp
    # Expect: JSON 200

Connection methods
------------------

* **Remote OAuth** — Production and Cursor. Uses OAuth 2.1 with PKCE.
* **mcp-remote** — Simple HTTP clients. Uses URL token.
* **Local CLI** — DDEV and local development. Uses backend user and workspace.

.. _mcp-personal-token:

Personal bearer token
---------------------

On :guilabel:`AI Foundation > MCP Server`, the **Bearer Token** row is for
clients other than n8n and Manus. Those two still use :guilabel:`Create n8n Token`
and :guilabel:`Create manus Token` in their setup tabs.

* Opening the module does not create a token.
* Click :guilabel:`Create personal token`. One token is created, and the full
  value is shown once. Copy it before you leave the page.
* A later visit shows only a short preview. :guilabel:`Copy Token` still copies
  the full value in that same browser session. After the session is gone,
  revoke the token and create a new one.

MCP modes
---------

Set the mode in the **MCP Server** top bar (stored as ``mcpMode`` in the
AI Foundation MCP settings).

**Context (AI Generate in the client)** — Default for Cursor, Claude Desktop,
and similar clients.

* The external AI agent generates content outside TYPO3.
* MCP tools apply and save that content into TYPO3 (pages, records, files).
* Use this when the model and reasoning run in the client, and TYPO3 is the
  CMS tool layer.

**Native (AI Generate via TYPO3)** — Server-side generation.

* TYPO3 runs AI generation on the server through your configured
  :ref:`AI Providers <ai-providers>`.
* MCP tools receive instructions and generate or process content inside TYPO3.
* Use this when generation must stay on your instance (provider keys, brand
  context, and governance already configured in AI Foundation).

Some dual-mode content tools change their argument requirements and
descriptions based on the active mode. After switching mode, reconnect or
refresh your MCP client so the tool list updates.

Core tools
----------

AI Foundation ships a large **TYPO3 Core** tool catalog (pages, content, records,
files, workspaces, scheduler, permissions, redirects, cache, and more). Browse
the full list in :guilabel:`AI Foundation > MCP Tools`.

Starter examples for first checks:

* ``table_schema`` — Field metadata for any table
* ``pages_get`` — Read one page
* ``content_list`` — List content on a page
* ``write_table`` — Create, update, or delete records

Child extensions can register additional tools — also visible in the **MCP Tools** tab.

Workspaces
----------

* **0** — Live workspace
* **1+** — Draft workspace

MCP edits respect the active workspace. Test writes in workspace ``1`` before live.

Cursor example (stdio / DDEV)
-----------------------------

.. code-block:: php

   {
     "mcpServers": {
       "typo3": {
         "command": "bash",
         "args": ["-lc", "cd /path/to/project && ddev exec php vendor/bin/typo3 ns_t3af:mcp:serve --no-startup-message -u admin -w 0"]
       }
     }
   }

OAuth redirect URI allow-list
-----------------------------

In :guilabel:`AI Foundation > MCP Server > Advanced`, **Allowed redirect URIs**
(``oauthDefaultRedirectUris``) limits which ``redirect_uri`` values MCP clients
may register and use during authorization.

* **Empty field** — No allow-list is enforced; dynamic registration accepts any
  redirect URI (client records are still validated). Save an empty textarea and
  reload to confirm the field stays empty.
* **One URI per line** — Exact match (for example ``https://claude.ai/oauth/callback``).
* **Prefix rules** — A line ending with ``*`` allows any URI that starts with the
  prefix before ``*``. Examples: ``cursor://*`` (shorthand for legacy ``cursor://``
  URIs plus current Cursor remote OAuth at ``https://www.cursor.com/agents/mcp/oauth/``
  and ``http://localhost:*`` / ``http://127.0.0.1:*``), ``http://127.0.0.1:*`` for
  other desktop clients). Redirect URIs with a ``user@`` userinfo part are always
  rejected (they would otherwise bypass host checks). Broad patterns such as ``https://*``
  are ignored for security.

Default starter lines ship in extension settings (Claude Desktop
``https://claude.ai/api/mcp/auth_callback`` and ``https://claude.com/api/mcp/auth_callback``,
Cursor prefix, local loopback prefixes, n8n). Tighten or extend the list for your environment.

The consent screen shows the redirect host, requested scopes, and the application
name **as supplied by the client** during registration. Use **Deny** without
entering backend credentials when you do not trust the request.

Security
--------

* Use **HTTPS** in production
* Treat URL tokens like passwords
* Limit which backend users can authorize OAuth
* MCP OAuth asks for the TYPO3 MFA code after the password when the
  backend user has an active MFA provider. A user who must set up MFA
  has to finish that setup in the TYPO3 backend first.
* After updating to 2.0.11, run the upgrade wizard
  **AI Foundation: revoke MCP OAuth tokens for users with MFA**.
  Personal, n8n, Manus, and mcp-remote tokens stay active.
* Test in draft workspace before live writes
* Enable :ref:`AI Permissions <ai-permissions>` for multi-user sites
* Schedule ``t3af:mcp:cleanup`` for expired OAuth tokens and stale sessions
  (not created automatically). See :ref:`DPA & GDPR <data-processing-agreement>`.

When to enable MCP
------------------

* Developers use Cursor or Claude Desktop with TYPO3 daily
* Automation workflows via n8n need CMS access
* Staging environment for safe agent testing

When not to enable yet
----------------------

* Production site without HTTPS
* No clear policy for which admins may authorize agents
* Team has not completed :ref:`AI Providers <ai-providers>` setup

.. note::

   * Model Context Protocol: https://modelcontextprotocol.io/
