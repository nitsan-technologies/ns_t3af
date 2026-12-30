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

namespace NITSAN\NsT3AF\Mcp\Authentication;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Authentication\Mfa\MfaProviderPropertyManager;
use TYPO3\CMS\Core\Authentication\Mfa\MfaProviderRegistry;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * MFA checks and pending-login cookie for MCP OAuth authorization.
 */
readonly class OAuthMfaService
{
    public const COOKIE_NAME = 'mcp_mfa';

    private const PENDING_TTL = 300;

    private const HMAC_CONTEXT = 'nst3af-mcp-oauth-mfa';

    public function __construct(
        private ConnectionPool $connectionPool,
        private MfaProviderRegistry $mfaProviderRegistry,
    ) {}

    public function loadUser(int $beUserUid): ?BackendUserAuthentication
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('be_users');
        $row = $queryBuilder
            ->select('*')
            ->from('be_users')
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($beUserUid, \Doctrine\DBAL\ParameterType::INTEGER)))
            ->executeQuery()
            ->fetchAssociative();

        if ($row === false) {
            return null;
        }

        $backendUser = new BackendUserAuthentication();
        $backendUser->user = $row;
        $backendUser->uc = $this->decodeUc($row['uc'] ?? null);
        $backendUser->fetchGroupData();

        return $backendUser;
    }

    public function hasActiveProviders(BackendUserAuthentication $user): bool
    {
        return $this->mfaProviderRegistry->hasActiveProviders($user);
    }

    public function setupRequired(BackendUserAuthentication $user): bool
    {
        return $user->isMfaSetupRequired() && !$this->hasActiveProviders($user);
    }

    public function verify(ServerRequestInterface $request, BackendUserAuthentication $user): bool
    {
        foreach ($this->mfaProviderRegistry->getActiveProviders($user) as $provider) {
            if (!$provider->canProcess($request)) {
                continue;
            }
            $propertyManager = MfaProviderPropertyManager::create($provider, $user);
            if ($provider->verify($request, $propertyManager)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $binding
     */
    public function createPendingCookieValue(int $beUserUid, array $binding): string
    {
        $payload = json_encode([
            'uid' => $beUserUid,
            'exp' => time() + self::PENDING_TTL,
            'client_id' => $binding['client_id'] ?? '',
            'redirect_uri' => $binding['redirect_uri'] ?? '',
            'code_challenge' => $binding['code_challenge'] ?? '',
            'code_challenge_method' => $binding['code_challenge_method'] ?? '',
            'state' => $binding['state'] ?? '',
        ], JSON_THROW_ON_ERROR);
        $encoded = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');

        return $encoded . '.' . $this->hmac($encoded);
    }

    /**
     * @param array<string, string> $binding
     */
    public function readPendingUserUid(ServerRequestInterface $request, array $binding): ?int
    {
        $cookie = $request->getCookieParams()[self::COOKIE_NAME] ?? '';
        if (!is_string($cookie) || !str_contains($cookie, '.')) {
            return null;
        }

        [$encoded, $signature] = explode('.', $cookie, 2);
        $expected = $this->hmac($encoded);
        if (!hash_equals($expected, $signature)) {
            return null;
        }

        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($decoded === false) {
            return null;
        }

        try {
            $payload = json_decode($decoded, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($payload) || (int) ($payload['exp'] ?? 0) < time()) {
            return null;
        }

        foreach (['client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state'] as $field) {
            if (!hash_equals((string) ($payload[$field] ?? ''), $binding[$field] ?? '')) {
                return null;
            }
        }

        $uid = (int) ($payload['uid'] ?? 0);

        return $uid > 0 ? $uid : null;
    }

    private function hmac(string $encoded): string
    {
        $secret = (string) ($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '') . self::HMAC_CONTEXT;

        return hash_hmac('sha256', $encoded, $secret);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeUc(mixed $uc): array
    {
        if (!is_string($uc) || $uc === '') {
            return [];
        }
        $decoded = @unserialize($uc, ['allowed_classes' => false]);

        return is_array($decoded) ? $decoded : [];
    }
}
