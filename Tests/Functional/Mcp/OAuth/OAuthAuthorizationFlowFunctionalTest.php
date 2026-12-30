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

namespace NITSAN\NsT3AF\Tests\Functional\Mcp\OAuth;

use NITSAN\NsT3AF\Mcp\Authentication\OAuthMfaService;
use NITSAN\NsT3AF\Mcp\Domain\Repository\ClientRepository;
use NITSAN\NsT3AF\Mcp\Domain\Repository\TokenRepository;
use NITSAN\NsT3AF\Mcp\Middleware\OAuthMiddleware;
use NITSAN\NsT3AF\Mcp\OAuth\AuthorizationService;
use NITSAN\NsT3AF\Mcp\Service\McpPathProvider;
use NITSAN\NsT3AF\Updates\RevokeMcpOauthTokensForMfaUsersUpdate;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Authentication\Mfa\Provider\Totp;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Crypto\PasswordHashing\PasswordHashFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * TC-01: end-to-end OAuth lifecycle against the real SQLite schema.
 *
 * Covers register → authorize code → PKCE exchange → refresh → revoke, and
 * asserts tokens/codes are stored as SHA-256 hashes (never plaintext).
 */
final class OAuthAuthorizationFlowFunctionalTest extends FunctionalTestCase
{
    private const SITE_ROOT_PAGE_ID = 1;

    private const BE_USER_UID = 1;

    private const REDIRECT_URI = 'http://127.0.0.1:9876/callback';

    private const AUTHORIZE_REDIRECT_URI = 'https://claude.ai/api/mcp/auth_callback';

    private const LOGIN_PASSWORD = 'oauth-login-password';

    protected array $coreExtensionsToLoad = [
        'frontend',
        'workspaces',
        'scheduler',
        'extensionmanager',
    ];

    protected array $testExtensionsToLoad = [
        'nitsan/ns-license',
        'ns_t3af',
    ];

    /**
     * @var array<string, non-empty-string>
     */
    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/ns_t3af/Tests/Functional/Fixtures/Sites' => 'typo3conf/sites',
    ];

    private AuthorizationService $authorizationService;

    private ClientRepository $clientRepository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTestSite();
        $this->authorizationService = $this->get(AuthorizationService::class);
        $this->clientRepository = $this->get(ClientRepository::class);
    }

    private function setUpTestSite(): void
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('pages');
        $page = $connection->select(['uid'], 'pages', ['uid' => self::SITE_ROOT_PAGE_ID])->fetchAssociative();
        if ($page === false) {
            $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
            $this->importCSVDataSet(__DIR__ . '/../../Fixtures/be_users.csv');
        }

        $this->setUpBackendUser(self::BE_USER_UID);
        GeneralUtility::makeInstance(Context::class)->setAspect(
            'workspace',
            new WorkspaceAspect(0),
        );

        $this->setUpFrontendRootPage(self::SITE_ROOT_PAGE_ID);

        $cacheFile = $this->instancePath . '/typo3temp/var/cache/code/core/sites-configuration.php';
        if (is_file($cacheFile)) {
            unlink($cacheFile);
        }

        $cacheManager = GeneralUtility::makeInstance(CacheManager::class);
        $runtimeCache = $cacheManager->getCache('runtime');
        $runtimeCache->remove('sites-configuration');
        $runtimeCache->remove('sites-root-id-to-identifier');
        $cacheManager->getCache('core')->remove('sites-configuration');
    }

    #[Test]
    public function fullAuthorizationCodeFlowIssuesHashedTokensAndSupportsRefreshAndRevoke(): void
    {
        $client = $this->clientRepository->registerClient('Functional MCP Client', [self::REDIRECT_URI]);
        $clientId = $client['client_id'];

        self::assertNotSame('', $clientId);
        self::assertNotNull($this->clientRepository->findByClientId($clientId));

        [$codeVerifier, $codeChallenge] = $this->createPkcePair();

        $plainCode = $this->authorizationService->createAuthorizationCode(
            $clientId,
            self::BE_USER_UID,
            $codeChallenge,
            'S256',
            self::REDIRECT_URI,
            0,
        );

        $codeRow = $this->fetchCodeByPlain($plainCode);
        self::assertNotNull($codeRow);
        self::assertSame(hash('sha256', $plainCode), $codeRow['authorization_code_hash']);
        self::assertNotSame($plainCode, $codeRow['authorization_code_hash']);
        self::assertSame(0, (int) $codeRow['revoked']);
        self::assertSame(self::BE_USER_UID, (int) $codeRow['be_user']);
        self::assertGreaterThan(time(), (int) $codeRow['code_expires']);

        $pair = $this->authorizationService->exchangeCode(
            $plainCode,
            $codeVerifier,
            $clientId,
            self::REDIRECT_URI,
        );

        self::assertNotSame('', $pair->accessToken);
        self::assertNotSame('', $pair->refreshToken);
        self::assertGreaterThan(0, $pair->expiresIn);

        $codeRowAfter = $this->fetchCodeByPlain($plainCode);
        self::assertNotNull($codeRowAfter);
        self::assertSame(1, (int) $codeRowAfter['revoked'], 'Authorization code must be single-use');

        $accessRow = $this->fetchTokenByAccessPlain($pair->accessToken);
        self::assertNotNull($accessRow);
        self::assertSame(hash('sha256', $pair->accessToken), $accessRow['access_token_hash']);
        self::assertSame(hash('sha256', $pair->refreshToken), $accessRow['refresh_token_hash']);
        self::assertSame(0, (int) $accessRow['revoked']);
        self::assertSame(self::BE_USER_UID, (int) $accessRow['be_user']);
        self::assertSame($clientId, $accessRow['client_id']);

        $validated = $this->authorizationService->validateAccessToken($pair->accessToken);
        self::assertSame(self::BE_USER_UID, $validated['beUser']);
        self::assertSame((int) $accessRow['uid'], $validated['tokenUid']);

        $refreshed = $this->authorizationService->refreshToken($pair->refreshToken, $clientId);
        self::assertNotSame($pair->accessToken, $refreshed->accessToken);
        self::assertNotSame($pair->refreshToken, $refreshed->refreshToken);

        $oldAccessRow = $this->fetchTokenByAccessPlain($pair->accessToken);
        self::assertNotNull($oldAccessRow);
        self::assertSame(1, (int) $oldAccessRow['revoked'], 'Rotated refresh must revoke the previous pair');

        $newAccessRow = $this->fetchTokenByAccessPlain($refreshed->accessToken);
        self::assertNotNull($newAccessRow);
        self::assertSame(0, (int) $newAccessRow['revoked']);

        // Reuse of the already-rotated refresh token must fail and revoke the family (S-05).
        try {
            $this->authorizationService->refreshToken($pair->refreshToken, $clientId);
            self::fail('Expected revoked refresh token reuse to throw');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('revoked', strtolower($exception->getMessage()));
        }

        $familyActive = $this->countActiveTokensForClientUser($clientId, self::BE_USER_UID);
        self::assertSame(0, $familyActive, 'Refresh reuse must revoke the whole client+user family');

        // Fresh pair after family revoke for revoke-path coverage.
        [$codeVerifier2, $codeChallenge2] = $this->createPkcePair();
        $plainCode2 = $this->authorizationService->createAuthorizationCode(
            $clientId,
            self::BE_USER_UID,
            $codeChallenge2,
            'S256',
            self::REDIRECT_URI,
        );
        $pair2 = $this->authorizationService->exchangeCode(
            $plainCode2,
            $codeVerifier2,
            $clientId,
            self::REDIRECT_URI,
        );

        $this->authorizationService->revokeToken($pair2->accessToken);
        $revokedRow = $this->fetchTokenByAccessPlain($pair2->accessToken);
        self::assertNotNull($revokedRow);
        self::assertSame(1, (int) $revokedRow['revoked']);

        $this->expectException(\RuntimeException::class);
        $this->authorizationService->validateAccessToken($pair2->accessToken);
    }

    #[Test]
    public function concurrentRefreshOnlyOneSucceedsAtomically(): void
    {
        $client = $this->clientRepository->registerClient('Race MCP Client', [self::REDIRECT_URI]);
        $clientId = $client['client_id'];
        [$codeVerifier, $codeChallenge] = $this->createPkcePair();
        $plainCode = $this->authorizationService->createAuthorizationCode(
            $clientId,
            self::BE_USER_UID,
            $codeChallenge,
            'S256',
            self::REDIRECT_URI,
        );
        $pair = $this->authorizationService->exchangeCode(
            $plainCode,
            $codeVerifier,
            $clientId,
            self::REDIRECT_URI,
        );

        $first = $this->authorizationService->refreshToken($pair->refreshToken, $clientId);
        self::assertNotSame('', $first->accessToken);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Refresh token has been revoked');
        $this->authorizationService->refreshToken($pair->refreshToken, $clientId);
    }

    #[Test]
    public function exchangeRejectsInvalidPkceVerifier(): void
    {
        $client = $this->clientRepository->registerClient('PKCE Fail Client', [self::REDIRECT_URI]);
        $clientId = $client['client_id'];
        [, $codeChallenge] = $this->createPkcePair();
        $plainCode = $this->authorizationService->createAuthorizationCode(
            $clientId,
            self::BE_USER_UID,
            $codeChallenge,
            'S256',
            self::REDIRECT_URI,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('PKCE verification failed');
        $this->authorizationService->exchangeCode(
            $plainCode,
            str_repeat('a', 43),
            $clientId,
            self::REDIRECT_URI,
        );
    }

    #[Test]
    public function tokenEndpointReturnsGenericInvalidGrantWithoutInternalDetail(): void
    {
        $client = $this->clientRepository->registerClient('OAuth error test client', [self::REDIRECT_URI]);
        $middleware = $this->get(\NITSAN\NsT3AF\Mcp\Middleware\OAuthMiddleware::class);
        $tokenPath = $this->get(\NITSAN\NsT3AF\Mcp\Service\McpPathProvider::class)->getTokenPath();

        $request = (new \TYPO3\CMS\Core\Http\ServerRequest($tokenPath, 'POST'))
            ->withParsedBody([
                'grant_type' => 'authorization_code',
                'code' => 'totally-invalid-code',
                'code_verifier' => str_repeat('a', 43),
                'client_id' => $client['client_id'],
                'redirect_uri' => self::REDIRECT_URI,
            ]);

        $response = $middleware->process($request, $this->createStub(\Psr\Http\Server\RequestHandlerInterface::class));
        $payload = json_decode((string) $response->getBody(), true);

        self::assertIsArray($payload);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('invalid_grant', $payload['error'] ?? null);
        self::assertSame(
            'The provided authorization grant or refresh token is invalid, expired, or revoked.',
            $payload['error_description'] ?? null,
        );
        self::assertStringNotContainsString('authorization code', strtolower((string) ($payload['error_description'] ?? '')));
    }

    #[Test]
    public function authorizeIssuesCodeForUserWithoutMfa(): void
    {
        $this->setLoginPassword();
        [$clientId, $challenge] = $this->registerAuthorizeClient();

        $response = $this->postAuthorize($clientId, $challenge, [
            'username' => 'admin',
            'password' => self::LOGIN_PASSWORD,
        ]);

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('code=', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function authorizeRejectsWrongPassword(): void
    {
        $this->setLoginPassword();
        [$clientId, $challenge] = $this->registerAuthorizeClient();

        $response = $this->postAuthorize($clientId, $challenge, [
            'username' => 'admin',
            'password' => 'wrong-password',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Invalid username or password.', (string) $response->getBody());
        self::assertSame('', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function authorizePasswordAloneDoesNotIssueCodeWhenTotpIsActive(): void
    {
        $this->setLoginPassword();
        $this->activateTotp();
        [$clientId, $challenge] = $this->registerAuthorizeClient();

        $response = $this->postAuthorize($clientId, $challenge, [
            'username' => 'admin',
            'password' => self::LOGIN_PASSWORD,
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Location'));
        self::assertStringContainsString('name="totp"', (string) $response->getBody());
        self::assertStringNotContainsString('name="password"', (string) $response->getBody());
    }

    #[Test]
    public function authorizeIssuesCodeAfterValidTotp(): void
    {
        $this->setLoginPassword();
        $secret = $this->activateTotp();
        [$clientId, $challenge] = $this->registerAuthorizeClient();

        $passwordResponse = $this->postAuthorize($clientId, $challenge, [
            'username' => 'admin',
            'password' => self::LOGIN_PASSWORD,
        ]);
        $csrf = $this->cookieFromResponse($passwordResponse, 'mcp_csrf');
        $pending = $this->cookieFromResponse($passwordResponse, 'mcp_mfa');
        self::assertNotSame('', $pending);

        $totp = (new Totp($secret))->generateTotp((int) floor(time() / 30));
        $response = $this->postAuthorize($clientId, $challenge, [
            'mfa_step' => '1',
            'totp' => $totp,
            'csrf_token' => $csrf,
        ], [
            'mcp_csrf' => $csrf,
            'mcp_mfa' => $pending,
        ]);

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('code=', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function authorizeRefusesUserWhenMfaSetupIsRequired(): void
    {
        $this->setLoginPassword();
        $GLOBALS['TYPO3_CONF_VARS']['BE']['requireMfa'] = 1;
        [$clientId, $challenge] = $this->registerAuthorizeClient();

        $response = $this->postAuthorize($clientId, $challenge, [
            'username' => 'admin',
            'password' => self::LOGIN_PASSWORD,
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Location'));
        self::assertStringContainsString('Complete MFA setup in the TYPO3 backend', (string) $response->getBody());
        $GLOBALS['TYPO3_CONF_VARS']['BE']['requireMfa'] = 0;
    }

    #[Test]
    public function upgradeRevokesOauthTokensForMfaUsersAndKeepsPersonalTokens(): void
    {
        $this->activateTotp();
        $client = $this->clientRepository->registerClient('Revoke MCP Client', [self::REDIRECT_URI]);
        $tokenRepository = $this->get(TokenRepository::class);
        $oauthPair = $tokenRepository->issueBearerPair(
            $client['client_id'],
            self::BE_USER_UID,
            0,
            'OAuth client',
            3600,
            86400,
        );
        $personal = $tokenRepository->issuePersonalBearerToken(self::BE_USER_UID, 'admin', 3600, 86400, 10);

        $update = new RevokeMcpOauthTokensForMfaUsersUpdate(
            $tokenRepository,
            $this->get(OAuthMfaService::class),
        );
        self::assertTrue($update->updateNecessary());
        self::assertTrue($update->executeUpdate());

        $oauthRow = $this->fetchTokenByAccessPlain($oauthPair->accessToken);
        $personalRow = $this->fetchTokenByAccessPlain($personal);
        self::assertNotNull($oauthRow);
        self::assertNotNull($personalRow);
        self::assertSame(1, (int) $oauthRow['revoked']);
        self::assertSame(0, (int) $personalRow['revoked']);
        self::assertFalse($update->updateNecessary());
    }

    /**
     * @return array{0: string, 1: string} [clientId, challenge]
     */
    private function registerAuthorizeClient(): array
    {
        $client = $this->clientRepository->registerClient('Authorize MCP Client', [self::AUTHORIZE_REDIRECT_URI]);
        [, $challenge] = $this->createPkcePair();

        return [$client['client_id'], $challenge];
    }

    private function setLoginPassword(): void
    {
        $hash = $this->get(PasswordHashFactory::class)->getDefaultHashInstance('BE')->getHashedPassword(self::LOGIN_PASSWORD);
        $this->getConnectionPool()->getConnectionForTable('be_users')->update(
            'be_users',
            ['password' => $hash],
            ['uid' => self::BE_USER_UID],
        );
    }

    private function activateTotp(): string
    {
        $secret = Totp::generateEncodedSecret(['admin']);
        $mfa = json_encode([
            'totp' => [
                'active' => true,
                'secret' => $secret,
                'attempts' => 0,
            ],
        ], JSON_THROW_ON_ERROR);
        $this->getConnectionPool()->getConnectionForTable('be_users')->update(
            'be_users',
            ['mfa' => $mfa],
            ['uid' => self::BE_USER_UID],
        );

        return $secret;
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $cookies
     */
    private function postAuthorize(string $clientId, string $challenge, array $fields, array $cookies = []): ResponseInterface
    {
        $csrf = $cookies['mcp_csrf'] ?? 'csrf-authorize-test';
        $body = array_merge([
            'csrf_token' => $csrf,
            'client_id' => $clientId,
            'redirect_uri' => self::AUTHORIZE_REDIRECT_URI,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'state-1',
        ], $fields);
        $cookies['mcp_csrf'] = $csrf;

        $path = $this->get(McpPathProvider::class)->getAuthorizePath();
        $request = (new ServerRequest($path, 'POST'))
            ->withParsedBody($body)
            ->withCookieParams($cookies);

        return $this->get(OAuthMiddleware::class)->process(
            $request,
            $this->createStub(\Psr\Http\Server\RequestHandlerInterface::class),
        );
    }

    private function cookieFromResponse(ResponseInterface $response, string $name): string
    {
        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (str_starts_with($header, $name . '=')) {
                $value = explode(';', substr($header, strlen($name) + 1), 2)[0];

                return $value;
            }
        }

        return '';
    }

    /**
     * @return array{0: string, 1: string} [verifier, challenge]
     */
    private function createPkcePair(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return [$verifier, $challenge];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchCodeByPlain(string $plainCode): ?array
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_nst3af_oauth_code');
        $row = $connection->select(
            ['*'],
            'tx_nst3af_oauth_code',
            ['authorization_code_hash' => hash('sha256', $plainCode)],
        )->fetchAssociative();

        return $row === false ? null : $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchTokenByAccessPlain(string $plainAccessToken): ?array
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('tx_nst3af_oauth_token');
        $row = $connection->select(
            ['*'],
            'tx_nst3af_oauth_token',
            ['access_token_hash' => hash('sha256', $plainAccessToken)],
        )->fetchAssociative();

        return $row === false ? null : $row;
    }

    private function countActiveTokensForClientUser(string $clientId, int $beUserUid): int
    {
        $queryBuilder = $this->getConnectionPool()->getQueryBuilderForTable('tx_nst3af_oauth_token');
        $queryBuilder->getRestrictions()->removeAll();

        return (int) $queryBuilder
            ->count('uid')
            ->from('tx_nst3af_oauth_token')
            ->where(
                $queryBuilder->expr()->eq('client_id', $queryBuilder->createNamedParameter($clientId)),
                $queryBuilder->expr()->eq('be_user', $queryBuilder->createNamedParameter($beUserUid, \Doctrine\DBAL\ParameterType::INTEGER)),
                $queryBuilder->expr()->eq('revoked', $queryBuilder->createNamedParameter(0, \Doctrine\DBAL\ParameterType::INTEGER)),
            )
            ->executeQuery()
            ->fetchOne();
    }
}
