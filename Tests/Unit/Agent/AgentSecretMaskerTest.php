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

use NITSAN\NsT3AF\Agent\Service\AgentSecretMasker;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class AgentSecretMaskerTest extends TestCase
{
    private const SECRET = 'QAGapSecret123';

    #[Test]
    public function aPasswordInJsonIsHiddenAndTheOtherFieldsStay(): void
    {
        $masked = AgentSecretMasker::mask('{"solrUsername": "qa_user", "solrPassword": "' . self::SECRET . '", "primaryColor": "#fff"}');

        self::assertStringNotContainsString(self::SECRET, $masked);
        self::assertStringContainsString('"solrPassword": "••••••"', $masked);
        self::assertStringContainsString('qa_user', $masked);
        self::assertStringContainsString('#fff', $masked);
    }

    #[Test]
    public function aPasswordInJsonThatIsInsideAJsonStringIsHidden(): void
    {
        $inner = '{"operation":"update","settingsJson":"{\"solr_password\": \"' . self::SECRET . '\", \"solr_host\": \"h\"}"}';

        $masked = AgentSecretMasker::mask($inner);

        self::assertStringNotContainsString(self::SECRET, $masked);
        self::assertStringContainsString('••••••', $masked);
        self::assertStringContainsString('solr_host', $masked);
        self::assertIsArray(json_decode($masked, true), 'The text is still valid JSON.');
    }

    #[Test]
    public function aPasswordTheEditorTypedAsASentenceIsHidden(): void
    {
        $masked = AgentSecretMasker::mask('Set the Solr password to ' . self::SECRET . ' please', true);

        self::assertStringNotContainsString(self::SECRET, $masked);
        self::assertStringContainsString('Set the Solr password to ••••••', $masked);
    }

    #[Test]
    public function ordinaryTextAboutPasswordsAndTokensIsNotChanged(): void
    {
        foreach ([
            'The password is hidden.',
            'Change the password to something safer',
            'Solr password: set',
            '{"max_tokens": "100", "totalTokens": 5}',
            'Use a primary color of #1a73e8',
        ] as $text) {
            self::assertSame($text, AgentSecretMasker::mask($text, true), $text);
        }
    }

    #[Test]
    public function aMaskedValueIsLeftAlone(): void
    {
        self::assertSame('{"solrPassword": "***"}', AgentSecretMasker::mask('{"solrPassword": "***"}'));
        self::assertSame('{"solrPassword": "••••••"}', AgentSecretMasker::mask('{"solrPassword": "••••••"}'));
    }

    #[Test]
    public function aCardRowOfASecretFieldShowsAMask(): void
    {
        self::assertSame('••••••', AgentSecretMasker::maskValue('solrPassword', self::SECRET));
        self::assertSame('', AgentSecretMasker::maskValue('solrPassword', ''));
        self::assertSame('qa_user', AgentSecretMasker::maskValue('solrUsername', 'qa_user'));
    }

    #[Test]
    public function aSecretIsHiddenEverywhereInTheConversationIncludingTheAssistantAnswer(): void
    {
        $messages = [
            ['role' => 'user', 'content' => 'Set the Solr password to ' . self::SECRET],
            ['role' => 'assistant', 'content' => 'Done. The password ' . self::SECRET . ' is saved.', 'meta' => [
                'draft' => ['params' => [
                    ['key' => 'settingsJson', 'value' => '{"solrPassword": "' . self::SECRET . '"}'],
                    ['key' => 'solrPassword', 'value' => self::SECRET],
                ]],
            ]],
            ['role' => 'user', 'content' => 'What did I set?'],
        ];

        $masked = AgentSecretMasker::maskMessages($messages);

        self::assertStringNotContainsString(self::SECRET, (string) json_encode($masked, JSON_UNESCAPED_UNICODE));
        self::assertSame('What did I set?', $masked[2]['content']);
        self::assertSame('Done. The password •••••• is saved.', $masked[1]['content']);
        self::assertSame('••••••', $masked[1]['meta']['draft']['params'][1]['value']);
    }

    #[Test]
    public function theAnswerToTheBrowserHidesASecretFromTheQuestion(): void
    {
        $question = [['role' => 'user', 'content' => 'Set the Solr password to ' . self::SECRET]];
        $reply = [['role' => 'assistant', 'content' => 'Your password ' . self::SECRET . ' was set.']];

        $masked = AgentSecretMasker::maskReply($reply, $question);

        self::assertSame('Your password •••••• was set.', $masked[0]['content']);
    }

    #[Test]
    public function aShortValueIsOnlyHiddenWhereItIsASecretField(): void
    {
        $messages = [
            ['role' => 'user', 'content' => '{"solrPassword": "admin"}'],
            ['role' => 'assistant', 'content' => 'The admin user is unchanged.'],
        ];

        $masked = AgentSecretMasker::maskMessages($messages);

        self::assertSame('{"solrPassword": "••••••"}', $masked[0]['content']);
        self::assertSame('The admin user is unchanged.', $masked[1]['content']);
    }
}
