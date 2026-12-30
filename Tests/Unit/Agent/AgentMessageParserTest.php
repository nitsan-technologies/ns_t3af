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

use NITSAN\NsT3AF\Agent\Service\AgentMessageParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class AgentMessageParserTest extends TestCase
{
    private AgentMessageParser $parser;

    protected function setUp(): void
    {
        $this->parser = new AgentMessageParser();
    }

    #[Test]
    public function extractSlashCommandRequiresLeadingSlash(): void
    {
        self::assertSame(
            ['name' => 'pages_get', 'arguments' => [], 'remainder' => '49'],
            $this->parser->extractSlashCommand('/pages_get 49'),
        );
        self::assertSame(
            ['name' => '', 'arguments' => [], 'remainder' => ''],
            $this->parser->extractSlashCommand('please run /pages_get 49'),
        );
    }

    #[Test]
    public function extractSlashCommandKeepsFreeTextAsRemainder(): void
    {
        self::assertSame(
            [
                'name' => 'ask_clarification',
                'arguments' => [],
                'remainder' => 'What can you do here?',
            ],
            $this->parser->extractSlashCommand('/ask_clarification What can you do here?'),
        );
    }

    #[Test]
    public function extractSlashCommandParsesNamedArguments(): void
    {
        self::assertSame(
            [
                'name' => 't3cs_training_summary',
                'arguments' => ['rootPageId' => 48],
                'remainder' => '',
            ],
            $this->parser->extractSlashCommand('/t3cs_training_summary rootPageId=48'),
        );
    }

    #[Test]
    public function extractSlashCommandParsesJsonArguments(): void
    {
        self::assertSame(
            [
                'name' => 'ask_clarification',
                'arguments' => ['question' => 'Which?', 'options' => ['A', 'B']],
                'remainder' => '',
            ],
            $this->parser->extractSlashCommand('/ask_clarification {"question":"Which?","options":["A","B"]}'),
        );
    }

    #[Test]
    public function extractSlashCommandIgnoresSlashesInFilePaths(): void
    {
        self::assertSame(
            ['name' => '', 'arguments' => [], 'remainder' => ''],
            $this->parser->extractSlashCommand('@file:1:user_upload/image.png explain this'),
        );
    }

    #[Test]
    public function describeComposerTokensKeepsRecordReferencesReadable(): void
    {
        self::assertSame(
            'Compare page #224 with page #225 in one sentence.',
            $this->parser->describeComposerTokens('Compare @pages:224 with @pages:225 in one sentence.'),
        );
        self::assertSame('explain this', $this->parser->describeComposerTokens('@file:1:user_upload/image.png explain this'));
    }

    #[Test]
    public function stripComposerTokensRemovesAttachments(): void
    {
        self::assertSame(
            'explain this',
            $this->parser->stripComposerTokens('@file:1:user_upload/image.png explain this'),
        );
    }

    /**
     * @param array{name: string, arguments: array<string, int|string>, remainder: string} $expected
     */
    #[Test]
    #[DataProvider('namedArgumentProvider')]
    public function namedArgumentsKeepQuotedValuesTogether(string $message, array $expected): void
    {
        self::assertSame($expected, $this->parser->extractSlashCommand($message));
    }

    /**
     * @return iterable<string, array{0: string, 1: array{name: string, arguments: array<string, int|string>, remainder: string}}>
     */
    public static function namedArgumentProvider(): iterable
    {
        yield 'quoted value with spaces' => [
            '/t3ac_chatbot_settings_get chatbotUid="1 OR 1=1"',
            ['name' => 't3ac_chatbot_settings_get', 'arguments' => ['chatbotUid' => '1 OR 1=1'], 'remainder' => ''],
        ];
        yield 'single quoted value' => [
            "/t3ac_chatbot_settings_get chatbotUid='abc'",
            ['name' => 't3ac_chatbot_settings_get', 'arguments' => ['chatbotUid' => 'abc'], 'remainder' => ''],
        ];
        yield 'unquoted word' => [
            '/t3ac_chatbot_settings_get chatbotUid=abc',
            ['name' => 't3ac_chatbot_settings_get', 'arguments' => ['chatbotUid' => 'abc'], 'remainder' => ''],
        ];
        yield 'quoted integer stays int' => [
            '/t3cs_training_summary rootPageId="48"',
            ['name' => 't3cs_training_summary', 'arguments' => ['rootPageId' => 48], 'remainder' => ''],
        ];
        yield 'quoted key is free text' => [
            '/x "a=b"',
            ['name' => 'x', 'arguments' => [], 'remainder' => '"a=b"'],
        ];
    }

}
