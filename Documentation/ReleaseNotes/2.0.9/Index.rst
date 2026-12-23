.. include:: ../../Includes.txt


.. _release-notes-2-0-9:

=======================
2.0.9  18 December 2026
=======================

Security patch on the 2.0 line. Hardens Scheduler & CLI command execution,
Brand Context Ajax authorization, Backend Ajax module inheritance, and brand
research redirect handling. MCP open CORS for remote clients remains intentional
and is documented.

Here is the list of features and updates introduced in this release:

.. code-block:: none

   30-11-2026 [SECURITY] Scheduler CLI: allow-list runCommand via isSchedulerCliCommand;
              gate scheduler_cli list/run with Scheduler & CLI tab visibility
   30-11-2026 [SECURITY] Brand Context Ajax: require aiContext tab + brandProfiles modify
   30-11-2026 [SECURITY] AjaxRoutes: inheritAccessFromModule t3af_dashboard (exclude Agent)
   30-11-2026 [SECURITY] BrandContextWebsiteFetcher: disable auto-redirects; re-validate each hop
   30-11-2026 [DOCS] MCP: document open CORS (allowedOrigins *) as intentional for remote clients
   30-11-2026 [TASK] MCP initialize serverInfo.version reports 2.0.9
   02-12-2026 [TASK] typo3/cms-workspaces is now optional; without it MCP and the Agent write to Live
   04-12-2026 [FEATURE] Ask AI Agent: Free T3AI PremiumCatalog upsell
   08-12-2026 [FEATURE] Credits: optional IP lock UI and friendly API errors
   09-12-2026 [FEATURE] Agent: Free upsell hint; single-palette media; Free SEO
              slash commands on send; wrap tool-trace lines
   11-12-2026 [TASK] MCP/UI: hide workspace tools and labels without Workspaces
   18-12-2026 [RELEASE] Patch release version 2.0.9
