.. include:: ../../Includes.txt


.. _release-notes-2-0-11:

========================
2.0.11  24 December 2026
========================

Security release on the 2.0 line. MCP OAuth authorization now requires
the TYPO3 MFA code when the backend user has an active MFA provider.
Users who must set up MFA cannot authorize an MCP client until that
setup is finished in the TYPO3 backend.

Here is the list of features and updates introduced in this release:

.. code-block:: none

   24-12-2026 [SECURITY] MCP OAuth: require the TYPO3 MFA code after the password
   24-12-2026 [SECURITY] MCP OAuth: refuse users who must set up MFA first
   24-12-2026 [SECURITY] Upgrade wizard revokes OAuth client tokens for MFA users

Upgrade
-------

Run the upgrade wizard **AI Foundation: revoke MCP OAuth tokens for
users with MFA**. It revokes tokens that were issued through registered
OAuth clients. Personal, n8n, Manus, and mcp-remote tokens stay active,
because those are created from a backend session that already passed MFA.
