<?php

/**
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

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

namespace NITSAN\NsT3AF\Mcp\Tool\Workspace;

use const JSON_THROW_ON_ERROR;

use Mcp\Server\Capability\Attribute\McpTool;
use NITSAN\NsT3AF\Mcp\Attribute\McpToolSeverity;
use NITSAN\NsT3AF\Mcp\Authentication\BackendUserBootstrap;
use NITSAN\NsT3AF\Mcp\Contract\McpNonAiToolInterface;
use NITSAN\NsT3AF\Mcp\Contract\McpPlannableToolInterface;
use NITSAN\NsT3AF\Mcp\Enum\ToolSeverity;
use NITSAN\NsT3AF\Mcp\Service\McpConfirmationPlanBuilder;
use NITSAN\NsT3AF\Mcp\Service\McpInvocationContext;
use NITSAN\NsT3AF\Mcp\Service\WorkspaceListService;
use NITSAN\NsT3AF\Mcp\Service\WorkspacePreferenceService;
use NITSAN\NsT3AF\Mcp\Tool\Result\ToolPlan;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

#[McpToolSeverity(ToolSeverity::Write)]
readonly class WorkspaceSwitchTool implements McpNonAiToolInterface, McpPlannableToolInterface
{
    public function __construct(
        private McpConfirmationPlanBuilder $confirmationPlanBuilder,
        private WorkspaceListService $workspaceListService,
        private WorkspacePreferenceService $workspacePreferenceService,
        private BackendUserBootstrap $backendUserBootstrap,
        private McpInvocationContext $invocationContext,
    ) {}

    /**
     * @param array<string, mixed> $arguments
     */
    public function plan(array $arguments): ToolPlan
    {
        if (!ExtensionManagementUtility::isLoaded('workspaces')) {
            throw new \RuntimeException('Workspaces are not available (cms-workspaces is not installed).');
        }

        $drafts = array_values(array_filter(
            $this->workspaceListService->list(),
            static fn(array $workspace): bool => (int) ($workspace['uid'] ?? 0) > 0,
        ));
        if ($drafts === []) {
            // No Apply card when there is nothing to switch to — Live alone is not a draft workspace.
            throw new \RuntimeException('There are no workspaces created.');
        }

        $workspaceId = (int) ($arguments['workspaceId'] ?? 0);
        $currentWorkspaceId = 0;
        $backendUser = $GLOBALS['BE_USER'] ?? null;
        if ($backendUser instanceof BackendUserAuthentication) {
            $currentWorkspaceId = (int) $backendUser->workspace;
        }

        return $this->confirmationPlanBuilder->confirmation(
            'update',
            'workspace_switch',
            '_switch',
            (string) $currentWorkspaceId,
            'switch to workspace ' . $workspaceId,
            ['workspaceId' => $workspaceId],
        );
    }

    #[McpTool(
        name: 'workspace_switch',
        description: 'Set the MCP Server workspace preference for this backend user (MCP module dropdown / OAuth token default).'
            . ' Use 0 for Live. Subsequent MCP calls use this workspace unless a per-call workspaceId override is passed.'
            . ' Does not change the editor\'s own backend UI workspace. Requires cms-workspaces extension.',
    )]
    /**
     * @param int $workspaceId Workspace UID to save for MCP (0 = Live). Persists until workspace_switch is called again.
     */
    public function execute(int $workspaceId): string
    {
        if (!ExtensionManagementUtility::isLoaded('workspaces')) {
            return json_encode(['error' => 'cms-workspaces extension is not installed'], JSON_THROW_ON_ERROR);
        }

        $beUser = $this->requireBackendUser();
        $access = $beUser->checkWorkspace($workspaceId);
        if ($access === false) {
            return json_encode(['error' => 'Workspace not accessible to current user', 'workspaceId' => $workspaceId], JSON_THROW_ON_ERROR);
        }

        $saved = $this->workspacePreferenceService->saveForCurrentUser($workspaceId);
        $this->backendUserBootstrap->applyWorkspace($beUser, $saved);
        $this->invocationContext->keepWorkspaceAfterCall();

        return json_encode(['workspaceId' => $saved, 'switched' => true], JSON_THROW_ON_ERROR);
    }

    private function requireBackendUser(): BackendUserAuthentication
    {
        $backendUser = $GLOBALS['BE_USER'] ?? null;
        if (!$backendUser instanceof BackendUserAuthentication) {
            throw new \RuntimeException('No authenticated backend user available', 1714000020);
        }

        return $backendUser;
    }
}
