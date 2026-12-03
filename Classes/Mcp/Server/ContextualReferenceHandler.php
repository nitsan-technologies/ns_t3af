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

namespace NITSAN\NsT3AF\Mcp\Server;

use Mcp\Server\Capability\Registry\ElementReference;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use NITSAN\NsT3AF\Mcp\Service\McpInvocationContext;
use NITSAN\NsT3AF\Mcp\Tool\Workspace\WorkspaceSwitchTool;

/**
 * Applies global MCP tool context (workspace, AI provider) before delegating to the SDK handler.
 */
final readonly class ContextualReferenceHandler implements ReferenceHandlerInterface
{
    public function __construct(
        private McpInvocationContext $invocationContext,
        private ReferenceHandlerInterface $inner,
    ) {}

    /**
     * @param array<string, mixed> $arguments
     */
    public function handle(ElementReference $reference, array $arguments): mixed
    {
        try {
            $this->invocationContext->applyFromArguments(
                $arguments,
                !$this->isPersistedWorkspacePreferenceTool($reference),
            );

            return $this->inner->handle($reference, $arguments);
        } finally {
            $this->invocationContext->clear();
        }
    }

    private function isPersistedWorkspacePreferenceTool(ElementReference $reference): bool
    {
        $handler = $reference->handler;
        if (!is_array($handler) || !isset($handler[0])) {
            return false;
        }

        $class = is_object($handler[0]) ? $handler[0]::class : $handler[0];

        return is_string($class) && is_a($class, WorkspaceSwitchTool::class, true);
    }
}
