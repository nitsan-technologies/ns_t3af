.. include:: ../../Includes.txt


.. _release-notes-2-0-9:

=======================
2.0.9  30 November 2026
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
   30-11-2026 [DOCS] MCP CORS allowedOrigins * documented as intentional for remote MCP
   30-11-2026 [TASK] MCP initialize serverInfo.version reports 2.0.9
   30-11-2026 [RELEASE] Security patch version 2.0.9
   02-12-2026 [TASK] typo3/cms-workspaces is now optional; without it MCP and the Agent write to Live
