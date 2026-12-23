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

namespace NITSAN\NsT3AF\Mcp\Service;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

/**
 * Hides and refuses MCP tools the current backend user must not see (modules / tables).
 *
 * @internal
 */
final class McpToolAccessGate
{
    /**
     * tool name prefix => [module identifiers to try, table for tables_select]
     *
     * @var array<string, array{modules: list<string>, table: string}>
     */
    private const GATED = [
        'scheduler_' => [
            'modules' => ['scheduler', 'system_txschedulerM1'],
            'table' => 'tx_scheduler_task',
        ],
        'redirect_' => [
            'modules' => ['redirects', 'site_redirects', 'web_RedirectsRedirects'],
            'table' => 'sys_redirect',
        ],
    ];

    public function mayUseTool(string $toolName): bool
    {
        $gate = $this->gateFor($toolName);
        if ($gate === null) {
            return true;
        }
        $user = $GLOBALS['BE_USER'] ?? null;
        if (!$user instanceof BackendUserAuthentication) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        if (!$this->hasAnyModule($user, $gate['modules'])) {
            return false;
        }

        return $user->check('tables_select', $gate['table'])
            || $user->check('tables_modify', $gate['table']);
    }

    /**
     * @throws \InvalidArgumentException code 1790800001
     */
    public function assertMayUseTool(string $toolName): void
    {
        if ($this->mayUseTool($toolName)) {
            return;
        }

        throw new \InvalidArgumentException(
            sprintf('You are not allowed to use tool "%s" with your backend account.', $toolName),
            1790800001,
        );
    }

    /**
     * @return array{modules: list<string>, table: string}|null
     */
    private function gateFor(string $toolName): ?array
    {
        foreach (self::GATED as $prefix => $gate) {
            if (str_starts_with($toolName, $prefix)) {
                return $gate;
            }
        }

        return null;
    }

    /**
     * @param list<string> $modules
     */
    private function hasAnyModule(BackendUserAuthentication $user, array $modules): bool
    {
        foreach ($modules as $module) {
            if ($module !== '' && $user->check('modules', $module)) {
                return true;
            }
        }

        return false;
    }
}
