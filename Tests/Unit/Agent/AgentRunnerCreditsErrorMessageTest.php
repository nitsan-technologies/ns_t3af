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

namespace NITSAN\NsT3AF\Tests\Unit\Agent;

use NITSAN\NsT3AF\Agent\Service\AgentRunner;
use NITSAN\NsT3AF\Credits\Exception\CreditsApiException;
use NITSAN\NsT3AF\Credits\Exception\InsufficientCreditsException;
use NITSAN\NsT3AF\Credits\Service\CreditsApiErrorMessageResolver;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

final class AgentRunnerCreditsErrorMessageTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private ?array $previousLang = null;

    protected function setUp(): void
    {
        $this->previousLang = $GLOBALS['LANG'] ?? null;
        $GLOBALS['LANG'] = new class {
            public function sL(string $label): string
            {
                if (str_contains($label, 'token_ip_mismatch')) {
                    return 'IP lock mismatch friendly text.';
                }
                if (str_ends_with($label, 'insufficient_credits.topup_hint')) {
                    return 'Purchase more credits: %s';
                }
                if (str_ends_with($label, 'insufficient_credits')) {
                    return 'Your credits have been exhausted.';
                }

                return '';
            }
        };
    }

    protected function tearDown(): void
    {
        if ($this->previousLang === null) {
            unset($GLOBALS['LANG']);
        } else {
            $GLOBALS['LANG'] = $this->previousLang;
        }
    }

    public function testCreditsErrorMessageUsesLocallangForTokenIpMismatch(): void
    {
        $wrapped = new \RuntimeException(
            'wrapper',
            0,
            new CreditsApiException('token_ip_mismatch', 403, 'token_ip_mismatch'),
        );

        $message = $this->invokeCreditsErrorMessage($wrapped, new BackendUserAuthentication());

        self::assertSame('IP lock mismatch friendly text.', $message);
    }

    public function testExhaustedCreditsUseTheFriendlyMessageWithTheTopupHint(): void
    {
        $error = new InsufficientCreditsException('Insufficient credits', 'https://example.test/topup');

        $message = $this->invokeCreditsErrorMessage($error, new BackendUserAuthentication());

        self::assertStringContainsString('Your credits have been exhausted.', $message);
        self::assertStringContainsString('Purchase more credits: https://example.test/topup', $message);
        self::assertStringNotContainsString('Insufficient credits', $message);
    }

    public function testExhaustedCreditsNeverShowTheRawCode(): void
    {
        $wrapped = new \RuntimeException('wrapper', 0, new InsufficientCreditsException('insufficient_credits'));

        self::assertSame(
            'Your credits have been exhausted.',
            $this->invokeCreditsErrorMessage($wrapped, new BackendUserAuthentication()),
        );
    }

    private function invokeCreditsErrorMessage(\Throwable $error, BackendUserAuthentication $user): string
    {
        $runner = new \ReflectionClass(AgentRunner::class);
        $method = $runner->getMethod('creditsErrorMessage');
        $method->setAccessible(true);
        $instance = $runner->newInstanceWithoutConstructor();
        $resolverProperty = $runner->getProperty('creditsApiErrorMessages');
        $resolverProperty->setAccessible(true);
        $resolverProperty->setValue($instance, new CreditsApiErrorMessageResolver());

        $message = $method->invoke($instance, $error, $user);

        return is_string($message) ? $message : '';
    }
}
