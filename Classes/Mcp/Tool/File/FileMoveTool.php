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

namespace NITSAN\NsT3AF\Mcp\Tool\File;

use const JSON_THROW_ON_ERROR;

use Mcp\Server\Capability\Attribute\McpTool;
use NITSAN\NsT3AF\Mcp\Attribute\McpToolSeverity;
use NITSAN\NsT3AF\Mcp\Contract\McpFalStorageToolInterface;
use NITSAN\NsT3AF\Mcp\Contract\McpPlannableToolInterface;
use NITSAN\NsT3AF\Mcp\Enum\ToolSeverity;
use NITSAN\NsT3AF\Mcp\Service\FileService;
use NITSAN\NsT3AF\Mcp\Service\McpFalPlanBuilder;
use NITSAN\NsT3AF\Mcp\Tool\Result\ToolPlan;

#[McpToolSeverity(ToolSeverity::Write)]
readonly class FileMoveTool implements McpFalStorageToolInterface, McpPlannableToolInterface
{
    public function __construct(
        private FileService $fileService,
        private McpFalPlanBuilder $falPlanBuilder,
    ) {}

    /**
     * @param array<string, mixed> $arguments
     */
    public function plan(array $arguments): ToolPlan
    {
        $storageUid = (int) ($arguments['storageUid'] ?? 1);
        $fileIdentifier = (string) ($arguments['fileIdentifier'] ?? '');
        $targetDirectory = (string) ($arguments['targetDirectory'] ?? '');

        return $this->falPlanBuilder->filePathChange(
            'move',
            'file_move',
            '_move',
            $storageUid,
            $fileIdentifier,
            'move to ' . $targetDirectory,
            ['targetDirectory' => $targetDirectory],
        );
    }

    #[McpTool(
        name: 'file_move',
        description: 'Move a file to a different directory within the same storage.'
            . ' Provide the file identifier and the target directory path. Requires mcpAllowDestructiveFileOps.',
    )]
    public function execute(string $fileIdentifier, string $targetDirectory, int $storageUid = 1): string
    {
        try {
            $this->fileService->moveFile($storageUid, $fileIdentifier, $targetDirectory);

            return json_encode(['fileIdentifier' => $fileIdentifier, 'targetDirectory' => $targetDirectory, 'moved' => true], JSON_THROW_ON_ERROR);
        } catch (\Throwable $exception) {
            return json_encode(['error' => $exception->getMessage()], JSON_THROW_ON_ERROR);
        }
    }
}
