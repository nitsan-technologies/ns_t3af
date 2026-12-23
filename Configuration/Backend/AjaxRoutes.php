<?php

declare(strict_types=1);

/*
 * This file is part of the "AI Foundation for TYPO3" (ns_t3af) extension.
 *
 * (c) T3Planet / NITSAN Technologies <support@t3planet.de>
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License, either version 2 of the
 * License, or (at your option) any later version.
 *
 * For the full copyright and license information, please read the LICENSE
 * file that was distributed with this source code.
 */

use NITSAN\NsT3AF\Agent\Controller\AgentAjaxController;
use NITSAN\NsT3AF\Controller\Backend\AccessRolesAjaxController;
use NITSAN\NsT3AF\Controller\Backend\BrandContextAjaxController;
use NITSAN\NsT3AF\Controller\Backend\CreditModeController;
use NITSAN\NsT3AF\Controller\Backend\FeatureSettingsController;
use NITSAN\NsT3AF\Controller\Backend\ProviderController;
use NITSAN\NsT3AF\Controller\Backend\WizardController;
use NITSAN\NsT3AF\Mcp\Controller\Backend\McpServerController;
use NITSAN\NsT3AF\Mcp\Controller\Backend\McpToolsController;

/**
 * Backend AJAX routes for the provider list view.
 *
 * Each entry registers a JSON endpoint reachable via TYPO3's standard backend
 * AJAX dispatcher (`@typo3/core/ajax/ajax-request`). Session + CSRF protection
 * come from the dispatcher; the controller methods only deal with the payload.
 */
return [
    'nst3af_provider_test' => [
        'path' => '/nst3af/provider/test',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => ProviderController::class . '::testAction',
    ],
    'nst3af_provider_set_default' => [
        'path' => '/nst3af/provider/set-default',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => ProviderController::class . '::setDefaultAction',
    ],
    'nst3af_provider_search' => [
        'path' => '/nst3af/provider/search',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => ProviderController::class . '::searchAction',
    ],
    'nst3af_provider_models' => [
        'path' => '/nst3af/provider/models',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => ProviderController::class . '::modelsAction',
    ],
    'nst3af_provider_import_sources' => [
        'path' => '/nst3af/provider/import-sources',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => ProviderController::class . '::importSourcesAction',
    ],
    'nst3af_provider_import_execute' => [
        'path' => '/nst3af/provider/import-execute',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => ProviderController::class . '::importExecuteAction',
        'methods' => ['POST'],
    ],
    'nst3af_wizard_finalize' => [
        'path' => '/nst3af/wizard/finalize',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => WizardController::class . '::finalizeAction',
        'methods' => ['POST'],
    ],
    'nst3af_wizard_ensure_provider' => [
        'path' => '/nst3af/wizard/ensure-provider',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => WizardController::class . '::ensureProviderAction',
        'methods' => ['POST'],
    ],
    'nst3af_wizard_progress' => [
        'path' => '/nst3af/wizard/progress',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => WizardController::class . '::progressAction',
        'methods' => ['POST'],
    ],
    'nst3af_credits_status' => [
        'path' => '/nst3af/credits/status',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::statusAction',
    ],
    'nst3af_credits_toggle' => [
        'path' => '/nst3af/credits/toggle',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::toggleAction',
        'methods' => ['POST'],
    ],
    'nst3af_credits_save_license' => [
        'path' => '/nst3af/credits/save-license',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::saveLicenseAction',
        'methods' => ['POST'],
    ],
    'nst3af_credits_activate' => [
        'path' => '/nst3af/credits/activate',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::activateAction',
        'methods' => ['POST'],
    ],
    'nst3af_credits_claim' => [
        'path' => '/nst3af/credits/claim',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::claimAction',
        'methods' => ['POST'],
    ],
    'nst3af_credits_request_claim_code' => [
        'path' => '/nst3af/credits/request-claim-code',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::requestClaimCodeAction',
        'methods' => ['POST'],
    ],
    'nst3af_credits_refresh_token' => [
        'path' => '/nst3af/credits/refresh-token',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::refreshTokenAction',
        'methods' => ['POST'],
    ],
    'nst3af_credits_ip_lock' => [
        'path' => '/nst3af/credits/ip-lock',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::ipLockToggleAction',
        'methods' => ['POST'],
    ],
    'nst3af_credits_dashboard' => [
        'path' => '/nst3af/credits/dashboard',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::dashboardAction',
    ],
    'nst3af_credits_balance' => [
        'path' => '/nst3af/credits/balance',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::balanceAction',
    ],
    'nst3af_credits_current_plan' => [
        'path' => '/nst3af/credits/current-plan',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::currentPlanAction',
    ],
    'nst3af_credits_features' => [
        'path' => '/nst3af/credits/features',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::featuresAction',
    ],
    'nst3af_credits_products' => [
        'path' => '/nst3af/credits/products',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::productsAction',
    ],
    'nst3af_credits_estimate' => [
        'path' => '/nst3af/credits/estimate',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => CreditModeController::class . '::estimateAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_status' => [
        'path' => '/nst3af/mcp/status',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::statusAction',
    ],
    'nst3af_mcp_connections' => [
        'path' => '/nst3af/mcp/connections',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::connectionsAction',
    ],
    'nst3af_mcp_token_revoke' => [
        'path' => '/nst3af/mcp/token/revoke',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::revokeTokenAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_token_revoke_all' => [
        'path' => '/nst3af/mcp/token/revoke-all',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::revokeAllAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_mcp_remote_token_issue' => [
        'path' => '/nst3af/mcp/mcp-remote-token/issue',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::issueMcpRemoteTokenAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_client_token_issue' => [
        'path' => '/nst3af/mcp/client-token/issue',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::issueClientTokenAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_advanced_save' => [
        'path' => '/nst3af/mcp/advanced/save',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::saveAdvancedSettingsAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_workspace_create' => [
        'path' => '/nst3af/mcp/workspace/create',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::createWorkspaceAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_workspace_preference' => [
        'path' => '/nst3af/mcp/workspace/preference',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::saveWorkspacePreferenceAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_mode_save' => [
        'path' => '/nst3af/mcp/mode/save',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::saveMcpModeAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_security_scopes_save' => [
        'path' => '/nst3af/mcp/security/scopes/save',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::securityScopesSaveAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_ip_allowlist_add' => [
        'path' => '/nst3af/mcp/security/ip-allowlist/add',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::ipAllowlistAddAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_ip_allowlist_remove' => [
        'path' => '/nst3af/mcp/security/ip-allowlist/remove',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::ipAllowlistRemoveAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_ip_allowlist_toggle' => [
        'path' => '/nst3af/mcp/security/ip-allowlist/toggle',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::ipAllowlistToggleAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_mtls_save' => [
        'path' => '/nst3af/mcp/security/mtls/save',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::mtlsSaveAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_token_list' => [
        'path' => '/nst3af/mcp/token/list',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::tokenListAction',
    ],
    'nst3af_mcp_analytics_export' => [
        'path' => '/nst3af/mcp/analytics/export',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::analyticsExportAction',
    ],
    'nst3af_mcp_health_ping_all' => [
        'path' => '/nst3af/mcp/health/ping-all',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpServerController::class . '::healthPingAllAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_tools_discover' => [
        'path' => '/nst3af/mcp/tools/discover',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpToolsController::class . '::discoverAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_tools_toggle' => [
        'path' => '/nst3af/mcp/tools/toggle',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpToolsController::class . '::toggleTableAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_tools_save' => [
        'path' => '/nst3af/mcp/tools/save',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpToolsController::class . '::saveTableAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_tools_playground_invoke' => [
        'path' => '/nst3af/mcp/tools/playground/invoke',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpToolsController::class . '::playgroundInvokeAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_tools_playground_tool_stats' => [
        'path' => '/nst3af/mcp/tools/playground/tool-stats',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpToolsController::class . '::playgroundToolStatsAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_tools_prompt_create' => [
        'path' => '/nst3af/mcp/tools/prompt/create',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpToolsController::class . '::promptCreateAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_tools_prompt_update' => [
        'path' => '/nst3af/mcp/tools/prompt/update',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpToolsController::class . '::promptUpdateAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_tools_prompt_delete' => [
        'path' => '/nst3af/mcp/tools/prompt/delete',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpToolsController::class . '::promptDeleteAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_tools_custom_create' => [
        'path' => '/nst3af/mcp/tools/custom/create',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpToolsController::class . '::customToolCreateAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_tools_custom_update' => [
        'path' => '/nst3af/mcp/tools/custom/update',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpToolsController::class . '::customToolUpdateAction',
    ],
    'nst3af_mcp_tools_custom_delete' => [
        'path' => '/nst3af/mcp/tools/custom/delete',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpToolsController::class . '::customToolDeleteAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_tools_skill_import' => [
        'path' => '/nst3af/mcp/tools/skill/import',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpToolsController::class . '::skillImportAction',
        'methods' => ['POST'],
    ],
    'nst3af_mcp_tools_skill_remove' => [
        'path' => '/nst3af/mcp/tools/skill/remove',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => McpToolsController::class . '::skillRemoveAction',
        'methods' => ['POST'],
    ],
    'nst3af_feature_settings_get' => [
        'path' => '/nst3af/feature-settings/get',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => FeatureSettingsController::class . '::getAction',
    ],
    'nst3af_feature_settings_save' => [
        'path' => '/nst3af/feature-settings/save',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => FeatureSettingsController::class . '::saveAction',
        'methods' => ['POST'],
    ],
    'nst3af_brand_context_research' => [
        'path' => '/nst3af/brand-context/research',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => BrandContextAjaxController::class . '::researchAction',
        'methods' => ['POST'],
    ],
    'nst3af_brand_context_extract_documents' => [
        'path' => '/nst3af/brand-context/extract-documents',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => BrandContextAjaxController::class . '::extractDocumentsAction',
        'methods' => ['POST'],
    ],
    'nst3af_access_roles_groups' => [
        'path' => '/nst3af/access-roles/groups',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => AccessRolesAjaxController::class . '::groupsAction',
    ],
    'nst3af_access_roles_group' => [
        'path' => '/nst3af/access-roles/group',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => AccessRolesAjaxController::class . '::groupAction',
    ],
    'nst3af_access_roles_apply' => [
        'path' => '/nst3af/access-roles/apply',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => AccessRolesAjaxController::class . '::applyAction',
        'methods' => ['POST'],
    ],
    'nst3af_access_roles_matrix' => [
        'path' => '/nst3af/access-roles/matrix',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => AccessRolesAjaxController::class . '::matrixAction',
    ],
    'nst3af_access_roles_preview' => [
        'path' => '/nst3af/access-roles/preview',
        'inheritAccessFromModule' => 't3af_dashboard',
        'target' => AccessRolesAjaxController::class . '::previewAction',
        'methods' => ['POST'],
    ],
    'nst3af_agent_turn' => [
        'path' => '/nst3af/agent/turn',
        'target' => AgentAjaxController::class . '::turnAction',
        'methods' => ['POST'],
    ],
    'nst3af_agent_turn_stream' => [
        'path' => '/nst3af/agent/turn/stream',
        'target' => AgentAjaxController::class . '::streamAction',
        'methods' => ['POST'],
    ],
    'nst3af_agent_tools' => [
        'path' => '/nst3af/agent/tools',
        'target' => AgentAjaxController::class . '::toolsAction',
    ],
    'nst3af_agent_records' => [
        'path' => '/nst3af/agent/records',
        'target' => AgentAjaxController::class . '::recordsAction',
    ],
    'nst3af_agent_conversation' => [
        'path' => '/nst3af/agent/conversation',
        'target' => AgentAjaxController::class . '::conversationAction',
    ],
    'nst3af_agent_index_warm' => [
        'path' => '/nst3af/agent/index-warm',
        'target' => AgentAjaxController::class . '::indexWarmAction',
    ],
    'nst3af_agent_conversation_save' => [
        'path' => '/nst3af/agent/conversation/save',
        'target' => AgentAjaxController::class . '::conversationSaveAction',
        'methods' => ['POST'],
    ],
    'nst3af_agent_sessions' => [
        'path' => '/nst3af/agent/sessions',
        'target' => AgentAjaxController::class . '::sessionsAction',
    ],
    'nst3af_agent_session_rename' => [
        'path' => '/nst3af/agent/session/rename',
        'target' => AgentAjaxController::class . '::sessionRenameAction',
        'methods' => ['POST'],
    ],
    'nst3af_agent_session_delete' => [
        'path' => '/nst3af/agent/session/delete',
        'target' => AgentAjaxController::class . '::sessionDeleteAction',
        'methods' => ['POST'],
    ],
    'nst3af_agent_settings_link' => [
        'path' => '/nst3af/agent/settings-link',
        'target' => AgentAjaxController::class . '::settingsLinkAction',
    ],
    'nst3af_agent_apply_draft' => [
        'path' => '/nst3af/agent/apply-draft',
        'target' => AgentAjaxController::class . '::applyDraftAction',
        'methods' => ['POST'],
    ],
    'nst3af_agent_discard_draft' => [
        'path' => '/nst3af/agent/discard-draft',
        'target' => AgentAjaxController::class . '::discardDraftAction',
        'methods' => ['POST'],
    ],
    'nst3af_agent_confirm_destructive' => [
        'path' => '/nst3af/agent/confirm-destructive',
        'target' => AgentAjaxController::class . '::confirmDestructiveAction',
        'methods' => ['POST'],
    ],
    'nst3af_agent_summarize' => [
        'path' => '/nst3af/agent/summarize',
        'target' => AgentAjaxController::class . '::summarizeAction',
        'methods' => ['POST'],
    ],
    'nst3af_agent_undo_change' => [
        'path' => '/nst3af/agent/undo-change',
        'target' => AgentAjaxController::class . '::undoChangeAction',
        'methods' => ['POST'],
    ],
    'nst3af_agent_upload' => [
        'path' => '/nst3af/agent/upload',
        'target' => AgentAjaxController::class . '::uploadAction',
        'methods' => ['POST'],
    ],
];
