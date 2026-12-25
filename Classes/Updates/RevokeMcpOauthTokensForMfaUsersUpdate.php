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

namespace NITSAN\NsT3AF\Updates;

use NITSAN\NsT3AF\Mcp\Authentication\OAuthMfaService;
use NITSAN\NsT3AF\Mcp\Domain\Repository\TokenRepository;
use TYPO3\CMS\Install\Attribute\UpgradeWizard;
use TYPO3\CMS\Install\Updates\UpgradeWizardInterface;

/**
 * Revokes OAuth client tokens that could have been issued without MFA.
 *
 * @internal
 */
#[UpgradeWizard('nst3afRevokeMcpOauthTokensForMfaUsers')]
final class RevokeMcpOauthTokensForMfaUsersUpdate implements UpgradeWizardInterface
{
    public function __construct(
        private readonly TokenRepository $tokenRepository,
        private readonly OAuthMfaService $oauthMfaService,
    ) {}

    public function getTitle(): string
    {
        return 'AI Foundation: revoke MCP OAuth tokens for users with MFA';
    }

    public function getDescription(): string
    {
        return 'Revokes tokens issued through MCP OAuth clients for backend users who have MFA or must set up MFA. Personal, n8n, Manus, and mcp-remote tokens stay active.';
    }

    public function executeUpdate(): bool
    {
        foreach ($this->affectedUserIds() as $beUserUid) {
            $this->tokenRepository->revokeAuthorizationCodeTokensForUser($beUserUid);
        }

        return true;
    }

    public function updateNecessary(): bool
    {
        return $this->affectedUserIds() !== [];
    }

    /**
     * @return array<int, class-string>
     */
    public function getPrerequisites(): array
    {
        return [];
    }

    /**
     * @return list<int>
     */
    private function affectedUserIds(): array
    {
        $affected = [];
        foreach ($this->tokenRepository->findUserIdsWithActiveAuthorizationCodeTokens() as $beUserUid) {
            $user = $this->oauthMfaService->loadUser($beUserUid);
            if ($user === null) {
                continue;
            }
            if ($this->oauthMfaService->hasActiveProviders($user) || $user->isMfaSetupRequired()) {
                $affected[] = $beUserUid;
            }
        }

        return $affected;
    }
}
