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

use NITSAN\NsT3AF\Agent\Service\AgentToolTurnProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * While the AI Chatbot tools are locked (licence), a question about the chatbots or a change to the chatbot
 * is the licence message, never training data sources, AI Search settings or a made-up menu path.
 */
final class AgentLockedChatbotReplyTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function chatbotRequests(): iterable
    {
        yield 'settings of chatbot 1' => ['Show the AI Chatbot settings for chatbot 1.'];
        yield 'short settings question' => ['chatbot settings?'];
        yield 'which chatbots are configured' => ['Which AI chatbots are configured on this site?'];
        yield 'which chatbots on the website' => ['which chatbots do we have on the website?'];
        yield 'what bots' => ['what bots do I have'];
        yield 'list the chatbots' => ['List the chatbots'];
        yield 'german list' => ['Welche Chatbots gibt es?'];
        yield 'rename the chatbot' => ["Rename the AI Chatbot (uid 1) to 'QA editor bot'."];
        yield 'instructions' => ["Change the chatbot instructions to 'Always answer in German'."];
        yield 'hide on mobile' => ['Hide the AI chatbot on mobile devices.'];
        yield 'colour' => ['Change the chatbot colour to blue'];
        yield 'greeting' => ["Set the chatbot welcome message to 'Hello'"];
        yield 'source links' => ['the AI chatbot on our website should show a maximum of 3 source links under its answers'];
        yield 'german instructions' => ['Ändere die Anweisung des Chatbots auf Deutsch'];
    }

    #[Test]
    #[DataProvider('chatbotRequests')]
    public function aChatbotRequestIsTheLicenceMessageWhileLocked(string $message): void
    {
        self::assertTrue(AgentToolTurnProcessor::chatbotSettingsNeedLicenceMessage($message, true), $message);
    }

    #[Test]
    #[DataProvider('chatbotRequests')]
    public function aLicensedChatbotIsNeverAnsweredWithTheLicenceMessage(string $message): void
    {
        self::assertFalse(AgentToolTurnProcessor::chatbotSettingsNeedLicenceMessage($message, false), $message);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherRequests(): iterable
    {
        yield 'data sources' => ['List my training data sources'];
        yield 'which data sources the chatbot uses' => ['Which data sources does the chatbot use?'];
        yield 'sync' => ["Sync the data source 'Asus'"];
        yield 'deactivate source' => ['Deactivate the data source with uid 3.'];
        yield 'ai search off' => ['Turn off AI search'];
        yield 'ai search widget on mobile' => ['Hide the AI search widget on mobile devices.'];
        yield 'search instructions' => ['Change the search instructions to always be friendly'];
        yield 'usage numbers' => ['How many questions did the chatbot answer last week?'];
        yield 'usage analytics' => ['Show the chatbot usage analytics'];
        yield 'pages' => ['List the pages of this site'];
        yield 'a bot word elsewhere' => ['What can you do?'];
        yield 'colour of a page element' => ['Change the colour of the header'];
    }

    #[Test]
    #[DataProvider('otherRequests')]
    public function otherRequestsAreNotTheLicenceMessage(string $message): void
    {
        self::assertFalse(AgentToolTurnProcessor::chatbotSettingsNeedLicenceMessage($message, true), $message);
    }
}
