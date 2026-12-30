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

namespace NITSAN\NsT3AF\Mcp\OAuth;

use const ENT_QUOTES;

use NITSAN\NsT3AF\Mcp\Service\McpPathProvider;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Renders the MCP OAuth authorization login page (backend user credentials).
 *
 * Visual design follows TYPO3 backend login (Rise background, orange highlight).
 * Respects instance-level backend login customization when configured.
 */
final readonly class OAuthAuthorizePageRenderer
{
    public function __construct(
        private McpPathProvider $pathProvider,
        private OAuthAuthorizeAssetProvider $assetProvider,
    ) {}

    /** @param array<string, mixed> $params */
    public function render(
        string $clientName,
        array $params,
        string $csrfToken,
        string $errorMessage = '',
        string $scopes = '',
        bool $mfaStep = false,
    ): string {
        $clientNameEscaped = htmlspecialchars($clientName, ENT_QUOTES, 'UTF-8');
        $redirectUri = is_string($params['redirect_uri'] ?? null) ? (string) $params['redirect_uri'] : '';
        $redirectHostEscaped = htmlspecialchars(
            $redirectUri !== '' ? OAuthRedirectUriPolicy::redirectHost($redirectUri) : '',
            ENT_QUOTES,
            'UTF-8',
        );
        $scopesEscaped = htmlspecialchars(trim($scopes), ENT_QUOTES, 'UTF-8');
        $redirectInfoHtml = $redirectHostEscaped !== ''
            ? '<p class="aiu-oauth-authorize__meta">Redirects to: <strong>' . $redirectHostEscaped . '</strong></p>'
            : '';
        $scopesHtml = $scopesEscaped !== ''
            ? '<p class="aiu-oauth-authorize__meta">Scopes: <code>' . $scopesEscaped . '</code></p>'
            : '';
        $formAction = htmlspecialchars($this->pathProvider->getAuthorizePath(), ENT_QUOTES, 'UTF-8');
        $csrfTokenEscaped = htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8');
        $stylesheetUri = htmlspecialchars($this->assetProvider->stylesheetUri(), ENT_QUOTES, 'UTF-8');
        $logoUri = htmlspecialchars($this->assetProvider->logoUri(), ENT_QUOTES, 'UTF-8');
        $themeStyles = $this->buildThemeStyles();
        $errorHtml = $this->buildErrorHtml($errorMessage);
        $hiddenFields = $this->buildHiddenFields($params);
        $credentialFields = $mfaStep ? $this->buildMfaFields() : $this->buildPasswordFields();
        $mfaStepField = $mfaStep ? '<input type="hidden" name="mfa_step" value="1">' : '';
        $footnote = $this->assetProvider->footnote();
        $footnoteHtml = $footnote !== ''
            ? '<p class="aiu-oauth-authorize__footnote">' . htmlspecialchars($footnote, ENT_QUOTES, 'UTF-8') . '</p>'
            : '';

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <meta name="robots" content="noindex, nofollow">
                <title>AI Foundation MCP — Authorization</title>
                <link rel="icon" href="{$logoUri}" type="image/svg+xml">
                <link rel="apple-touch-icon" href="{$logoUri}">
                <link rel="stylesheet" href="{$stylesheetUri}">
                <style>{$themeStyles}</style>
            </head>
            <body class="aiu-oauth-authorize">
                <div class="aiu-oauth-authorize__inner">
                    <div class="aiu-oauth-authorize__container">
                        <div class="aiu-oauth-authorize__wrap">
                            <div class="aiu-oauth-authorize__card">
                                <header class="aiu-oauth-authorize__header">
                                    <img class="aiu-oauth-authorize__logo" src="{$logoUri}" width="64" height="64" alt="AI Foundation">
                                    <h1 class="aiu-oauth-authorize__title">Authorize Application</h1>
                                </header>
                                <main class="aiu-oauth-authorize__body">
                                    <p class="aiu-oauth-authorize__lead">
                                        Application
                                        <span class="aiu-oauth-authorize__client">{$clientNameEscaped}</span>
                                        (name supplied by the client) is requesting access to your TYPO3 backend account.
                                    </p>
                                    {$redirectInfoHtml}
                                    {$scopesHtml}
                                    {$errorHtml}
                                    <form method="post" action="{$formAction}" autocomplete="off">
                                        {$hiddenFields}
                                        {$mfaStepField}
                                        <input type="hidden" name="csrf_token" value="{$csrfTokenEscaped}">
                                        {$credentialFields}
                                        <div class="aiu-oauth-authorize__actions">
                                            <button class="aiu-oauth-authorize__submit" type="submit" name="authorize" value="1">Authorize</button>
                                            <button class="aiu-oauth-authorize__deny" type="submit" name="deny" value="1" formnovalidate>Deny</button>
                                        </div>
                                    </form>
                                </main>
                                <footer class="aiu-oauth-authorize__footer">
                                    AI Foundation MCP Server
                                </footer>
                            </div>
                        </div>
                    </div>
                    {$footnoteHtml}
                </div>
            </body>
            </html>
            HTML;
    }

    private function buildThemeStyles(): string
    {
        $backgroundUri = $this->assetProvider->backgroundUri();
        $highlight = $this->assetProvider->highlightColor();

        $css = '';
        if ($backgroundUri !== '') {
            $css .= '--aiu-oauth-bg-image: url("' . GeneralUtility::sanitizeCssVariableValue($backgroundUri) . '");';
        }

        if ($highlight !== '') {
            $safeHighlight = GeneralUtility::sanitizeCssVariableValue($highlight);
            $css .= '--aiu-oauth-highlight: ' . $safeHighlight . ';';
            $css .= '--aiu-oauth-highlight-hover: hsl(from ' . $safeHighlight . ' h s calc(l - 5));';
            $css .= '--aiu-oauth-highlight-focus: hsl(from ' . $safeHighlight . ' h s calc(l - 10));';
        }

        return $css !== '' ? '.aiu-oauth-authorize {' . $css . '}' : '';
    }

    private function buildPasswordFields(): string
    {
        return <<<'HTML'
                                        <div class="aiu-oauth-authorize__field">
                                            <label class="aiu-oauth-authorize__label" for="username">Username</label>
                                            <input class="aiu-oauth-authorize__input" type="text" id="username" name="username" required autofocus autocomplete="off">
                                        </div>
                                        <div class="aiu-oauth-authorize__field">
                                            <label class="aiu-oauth-authorize__label" for="password">Password</label>
                                            <input class="aiu-oauth-authorize__input" type="password" id="password" name="password" required autocomplete="off">
                                        </div>
            HTML;
    }

    private function buildMfaFields(): string
    {
        return <<<'HTML'
                                        <p class="aiu-oauth-authorize__lead">Enter the authentication code from your MFA provider.</p>
                                        <div class="aiu-oauth-authorize__field">
                                            <label class="aiu-oauth-authorize__label" for="totp">Authentication code</label>
                                            <input class="aiu-oauth-authorize__input" type="text" id="totp" name="totp" inputmode="numeric" autofocus autocomplete="one-time-code">
                                        </div>
                                        <div class="aiu-oauth-authorize__field">
                                            <label class="aiu-oauth-authorize__label" for="rc">Recovery code</label>
                                            <input class="aiu-oauth-authorize__input" type="text" id="rc" name="rc" autocomplete="off">
                                        </div>
            HTML;
    }

    /** @param array<string, mixed> $params */
    private function buildHiddenFields(array $params): string
    {
        $html = '';
        foreach (['client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state'] as $field) {
            $rawValue = $params[$field] ?? '';
            $value = htmlspecialchars(is_string($rawValue) ? $rawValue : '', ENT_QUOTES, 'UTF-8');
            $html .= sprintf('<input type="hidden" name="%s" value="%s">', $field, $value);
        }

        return $html;
    }

    private function buildErrorHtml(string $errorMessage): string
    {
        if ($errorMessage === '') {
            return '';
        }

        $escaped = htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8');

        return <<<HTML
            <div class="aiu-oauth-authorize__alert" role="alert">
                <p class="aiu-oauth-authorize__alert-title">Authentication failed</p>
                <p class="aiu-oauth-authorize__alert-message">{$escaped}</p>
            </div>
            HTML;
    }
}
