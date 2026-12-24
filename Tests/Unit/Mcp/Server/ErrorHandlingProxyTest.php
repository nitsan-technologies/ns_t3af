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

namespace NITSAN\NsT3AF\Tests\Unit\Mcp\Server;

use Mcp\Exception\ToolCallException;
use NITSAN\NsT3AF\Mcp\Logging\AuditLogger;
use NITSAN\NsT3AF\Mcp\Server\ErrorHandlingProxy;
use NITSAN\NsT3AF\Mcp\Service\Backend\McpToolLogService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * @internal
 */
final class ErrorHandlingProxyTest extends TestCase
{
    #[Test]
    public function aToolAnswerWithAnErrorIsLoggedAsFailureAndThrown(): void
    {
        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('logFailure');
        $audit->expects(self::never())->method('logSuccess');
        $toolLog = $this->createMock(McpToolLogService::class);
        $toolLog->expects(self::once())->method('logFailure');
        $toolLog->expects(self::never())->method('logSuccess');

        $inner = new class {
            public function execute(): string
            {
                return '{"error":"Only administrators may clear all caches."}';
            }
        };

        $proxy = new ErrorHandlingProxy($inner, new NullLogger(), $audit, $toolLog, 'tool');

        try {
            $proxy->__call('execute', []);
            self::fail('Soft error payloads must throw so MCP sets isError.');
        } catch (ToolCallException $exception) {
            self::assertSame(1790700001, $exception->getCode());
            $payload = json_decode($exception->getMessage(), true);
            self::assertIsArray($payload);
            self::assertSame('Only administrators may clear all caches.', $payload['error'] ?? null);
            self::assertSame(1790700001, $payload['code'] ?? null);
        }
    }

    #[Test]
    public function aNormalAnswerIsLoggedAsSuccess(): void
    {
        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('logSuccess');
        $audit->expects(self::never())->method('logFailure');
        $toolLog = $this->createMock(McpToolLogService::class);
        $toolLog->expects(self::once())->method('logSuccess');
        $toolLog->expects(self::never())->method('logFailure');

        $inner = new class {
            public function execute(): string
            {
                return '{"success":true,"cleared":"pages"}';
            }
        };

        (new ErrorHandlingProxy($inner, new NullLogger(), $audit, $toolLog, 'tool'))->__call('execute', []);
    }

    #[Test]
    public function invalidArgumentExceptionsExposeTheirMessage(): void
    {
        $audit = $this->createMock(AuditLogger::class);
        $toolLog = $this->createMock(McpToolLogService::class);
        $inner = new class {
            public function execute(): void
            {
                throw new \InvalidArgumentException('Move requires exactly one of beforeUid, afterUid, or targetPid.', 1790400099);
            }
        };

        $proxy = new ErrorHandlingProxy($inner, new NullLogger(), $audit, $toolLog, 'tool');

        try {
            $proxy->__call('execute', []);
            self::fail('Expected ToolCallException');
        } catch (ToolCallException $exception) {
            $payload = json_decode($exception->getMessage(), true);
            self::assertIsArray($payload);
            self::assertStringContainsString('exactly one', (string) ($payload['error'] ?? ''));
            self::assertSame(1790400099, $exception->getCode());
        }
    }

    #[Test]
    public function unexpectedThrowablesReturnGenericMessage(): void
    {
        $audit = $this->createMock(AuditLogger::class);
        $toolLog = $this->createMock(McpToolLogService::class);
        $inner = new class {
            public function execute(): void
            {
                throw new \RuntimeException('Sensitive /var/www/html/tmp/detail', 0);
            }
        };

        $proxy = new ErrorHandlingProxy($inner, new NullLogger(), $audit, $toolLog, 'tool');

        try {
            $proxy->__call('execute', []);
            self::fail('Expected ToolCallException');
        } catch (ToolCallException $exception) {
            $payload = json_decode($exception->getMessage(), true);
            self::assertIsArray($payload);
            self::assertStringNotContainsString('/var/www', (string) ($payload['error'] ?? ''));
            self::assertStringContainsString('unexpected server error', (string) ($payload['error'] ?? ''));
        }
    }

    #[Test]
    public function aSafeFalMessageIsReturnedToTheClient(): void
    {
        $audit = $this->createMock(AuditLogger::class);
        $toolLog = $this->createMock(McpToolLogService::class);
        $inner = new class {
            public function execute(): void
            {
                throw new \RuntimeException('Folder "mcpqa_ev" already exists.', 1320288991);
            }
        };

        try {
            (new ErrorHandlingProxy($inner, new NullLogger(), $audit, $toolLog, 'tool'))->__call('execute', []);
            self::fail('Expected ToolCallException');
        } catch (ToolCallException $exception) {
            $payload = json_decode($exception->getMessage(), true);
            self::assertIsArray($payload);
            self::assertSame('Folder "mcpqa_ev" already exists.', $payload['error'] ?? null);
        }
    }

    #[Test]
    public function aStorageAccessDenialIsShownAsIs(): void
    {
        self::assertSame(
            'Access denied to storage: 1',
            ErrorHandlingProxy::safeClientMessage(new \RuntimeException('Access denied to storage: 1', 1712002018)),
        );
    }

    #[Test]
    public function aMissingTargetWarningWithAPathSaysNotFoundWithoutThePath(): void
    {
        $message = ErrorHandlingProxy::safeClientMessage(new \RuntimeException(
            'PHP Warning: Undefined array key "uid" in /var/www/html/vendor/typo3/cms-core/Classes/DataHandling/DataHandler.php line 4521',
            1476107295,
        ));

        self::assertSame('The target page or record was not found.', $message);
    }

    #[Test]
    public function otherMessagesWithAPathStayHidden(): void
    {
        self::assertNull(ErrorHandlingProxy::safeClientMessage(new \RuntimeException('File not found in /var/www/html/x')));
    }
}
