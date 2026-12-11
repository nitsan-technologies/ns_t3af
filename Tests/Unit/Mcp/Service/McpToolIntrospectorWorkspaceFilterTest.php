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

namespace NITSAN\NsT3AF\Tests\Unit\Mcp\Service;

use Mcp\Capability\Attribute\McpTool;
use NITSAN\NsT3AF\Mcp\Contract\McpNonAiToolInterface;
use NITSAN\NsT3AF\Mcp\Service\McpConnectedProviderEnumResolver;
use NITSAN\NsT3AF\Mcp\Service\McpModeOverride;
use NITSAN\NsT3AF\Mcp\Service\McpModeResolver;
use NITSAN\NsT3AF\Mcp\Service\McpToolDescriptionResolver;
use NITSAN\NsT3AF\Mcp\Service\McpToolIntrospectorService;
use NITSAN\NsT3AF\Mcp\Service\McpToolSchemaAugmenter;
use NITSAN\NsT3AF\Mcp\Service\McpToolSeverityResolver;
use NITSAN\NsT3AF\Mcp\Service\McpWorkspaceEnumResolver;
use NITSAN\NsT3AF\Mcp\Service\WorkspaceListService;
use NITSAN\NsT3AF\Settings\ExtensionSettingsService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class McpToolIntrospectorWorkspaceFilterTest extends TestCase
{
    #[Test]
    public function listToolsHidesWorkspaceToolsWhenExtensionMissing(): void
    {
        $coreTool = new class implements McpNonAiToolInterface {
            #[McpTool(name: 'pages_tree', description: 'List pages.')]
            public function execute(): string
            {
                return '{}';
            }
        };

        $workspaceTool = new class implements McpNonAiToolInterface {
            #[McpTool(name: 'workspace_list', description: 'List workspaces.')]
            public function execute(): string
            {
                return '{}';
            }
        };

        $workspaceList = $this->createMock(WorkspaceListService::class);
        $workspaceList->method('isWorkspacesExtensionLoaded')->willReturn(false);
        $workspaceList->method('isWorkspaceMcpToolClass')->willReturnCallback(
            static fn(object|string $toolOrClass): bool => $toolOrClass === $workspaceTool,
        );
        $workspaceList->method('list')->willReturn([['uid' => 0, 'title' => 'LIVE']]);

        $providerResolver = $this->createMock(McpConnectedProviderEnumResolver::class);
        $providerResolver->method('resolveEnum')->willReturn([]);
        $providerResolver->method('buildDescription')->willReturn('');

        $settings = $this->createMock(ExtensionSettingsService::class);
        $settings->method('getAllIgnorePid')->willReturn(['mcpMode' => McpModeResolver::MODE_CONTEXT]);

        $augmenter = new McpToolSchemaAugmenter(
            new McpWorkspaceEnumResolver($workspaceList),
            $providerResolver,
            new McpModeResolver($settings, new McpModeOverride()),
            $workspaceList,
        );

        $modeResolver = new McpModeResolver($settings, new McpModeOverride());
        $introspector = new McpToolIntrospectorService(
            [$coreTool, $workspaceTool],
            $augmenter,
            $modeResolver,
            new McpToolDescriptionResolver($modeResolver),
            new McpToolSeverityResolver(),
            $workspaceList,
        );

        $names = array_column($introspector->listTools(), 'name');

        self::assertSame(['pages_tree'], $names);
    }
}
