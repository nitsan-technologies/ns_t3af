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

namespace NITSAN\NsT3AF\Tests\Unit\Service;

use NITSAN\NsT3AF\Service\BrandContextWebsiteFetcher;
use NITSAN\NsT3AF\Service\PublicUrlValidator;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use TYPO3\CMS\Core\Http\RequestFactory;

final class BrandContextWebsiteFetcherTest extends TestCase
{
    public function testStripPageContentRemovesScriptsAndTags(): void
    {
        $fetcher = new BrandContextWebsiteFetcher(
            $this->createMock(RequestFactory::class),
        );

        $html = <<<'HTML'
<html><head><title>Test</title></head>
<body><nav>Menu</nav><script>alert(1)</script><p>Hello <strong>World</strong></p><footer>Foot</footer></body>
</html>
HTML;

        $text = $fetcher->stripPageContent($html);

        self::assertStringContainsString('Hello World', preg_replace('/\s+/', ' ', $text) ?? $text);
        self::assertStringNotContainsString('alert', $text);
        self::assertStringNotContainsString('Menu', $text);
        self::assertStringNotContainsString('Foot', $text);
    }

    public function testFetchTextReturnsNoticeForInvalidUrl(): void
    {
        $fetcher = new BrandContextWebsiteFetcher(
            $this->createMock(RequestFactory::class),
        );

        $result = $fetcher->fetchText('not a valid url %%');

        self::assertFalse($result['fetched']);
        self::assertSame('', $result['content']);
        self::assertNotNull($result['notice']);
    }

    public function testFetchTextStripsSuccessfulHtmlResponse(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getContents')->willReturn('<html><body><p>Acme brand site</p></body></html>');

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn($stream);

        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->method('request')->willReturn($response);

        $fetcher = new BrandContextWebsiteFetcher($requestFactory, $this->makeValidator(true));
        $result = $fetcher->fetchText('https://example.com');

        self::assertTrue($result['fetched']);
        self::assertStringContainsString('Acme brand site', $result['content']);
        self::assertNull($result['notice']);
    }

    /**
     * S-01 regression: URLs resolving to private/reserved IPs are rejected
     * before any outbound request is made.
     */
    public function testFetchTextRejectsNonPublicUrlWithoutSendingRequest(): void
    {
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->expects(self::never())->method('request');

        $fetcher = new BrandContextWebsiteFetcher($requestFactory, $this->makeValidator(false));
        $result = $fetcher->fetchText('http://169.254.169.254/latest/meta-data/');

        self::assertFalse($result['fetched']);
        self::assertSame('', $result['content']);
        self::assertNotNull($result['notice']);
    }

    public function testFetchTextRevalidatesRedirectTarget(): void
    {
        $redirect = $this->createMock(ResponseInterface::class);
        $redirect->method('getStatusCode')->willReturn(302);
        $redirect->method('getHeaderLine')->with('Location')->willReturn('http://169.254.169.254/');

        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->expects(self::once())->method('request')->willReturn($redirect);

        $validator = new class extends PublicUrlValidator {
            public function isPublicUrl(string $url): bool
            {
                return !str_contains($url, '169.254.169.254');
            }
        };

        $fetcher = new BrandContextWebsiteFetcher($requestFactory, $validator);
        $result = $fetcher->fetchText('https://example.com/start');

        self::assertFalse($result['fetched']);
        self::assertSame('', $result['content']);
        self::assertNotNull($result['notice']);
    }

    private function makeValidator(bool $verdict): PublicUrlValidator
    {
        return new class ($verdict) extends PublicUrlValidator {
            public function __construct(private readonly bool $verdict) {}

            public function isPublicUrl(string $url): bool
            {
                return $this->verdict;
            }
        };
    }
}
