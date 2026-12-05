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

use NITSAN\NsT3AF\Agent\Service\AgentPromptBuilder;
use NITSAN\NsT3AF\Agent\Service\AgentRunner;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * "help" while a create card is still open: a capability answer, not "I am not finished yet", and
 * Cancel on that card still means the element is not wanted.
 */
final class AgentHelpWithOpenCardTest extends TestCase
{
    private const PLAN = [['title' => 'Create Text element', 'status' => 'in_progress']];

    /**
     * @return list<array<string, mixed>>
     */
    private static function historyWithOpenCard(): array
    {
        return [
            ['role' => 'user', 'content' => "Add a text element with the header 'QA Help Test' and one sentence of text to this page.", 'meta' => []],
            ['role' => 'assistant', 'content' => 'Review the card.', 'meta' => [
                'type' => 'inline_draft',
                'plan' => self::PLAN,
                'draft' => ['draftId' => 'd1', 'applied' => false],
            ]],
        ];
    }

    /**
     * @param list<array<string, mixed>> $history
     * @return list<array{title: string, status: string}>
     */
    private static function carriedPlan(string $message, array $history): array
    {
        $method = new ReflectionMethod(AgentRunner::class, 'planCarriedIntoTurn');

        return $method->invoke(null, $message, $history);
    }

    #[Test]
    public function helpCarriesNoOpenPlanSoTheAnswerIsNotBlanked(): void
    {
        $history = self::historyWithOpenCard();

        foreach (['help', 'Help', 'hilfe', 'menu', 'what can you do', "hi, I'm new here. what can you do?"] as $message) {
            $plan = self::carriedPlan($message, $history);

            self::assertSame([], $plan, $message);
            self::assertTrue(AgentRunner::isHelpRequest($message), $message);
            self::assertFalse(AgentPromptBuilder::hasBlockingRemainingWork($history, $plan, $message), $message);
            self::assertFalse(AgentRunner::shouldPromptToContinue($history, $plan, $message, ['explain_capabilities']), $message);
        }
        self::assertFalse(AgentRunner::isHelpRequest('help me create a page'));
    }

    #[Test]
    public function aShortReplyAndAContinuationStillCarryTheOpenPlan(): void
    {
        $history = self::historyWithOpenCard();

        self::assertSame(self::PLAN, self::carriedPlan('yes', $history));
        self::assertSame(self::PLAN, self::carriedPlan('go on', $history));
        self::assertSame(self::PLAN, self::carriedPlan('help me create a page', $history));
        self::assertSame(self::PLAN, self::carriedPlan('[The editor confirmed the change]', $history));
    }

    #[Test]
    public function helpIsUnchangedWhenNothingIsOpen(): void
    {
        $history = [
            ['role' => 'user', 'content' => 'what can you do?', 'meta' => []],
            ['role' => 'assistant', 'content' => 'List', 'meta' => ['type' => 'nl_reply', 'tool' => 'explain_capabilities']],
        ];

        self::assertSame([], self::carriedPlan('help', $history));
    }

    /**
     * @return array{role: string, content: string, meta: array<string, mixed>}
     */
    private static function createCard(string $text, bool $discarded): array
    {
        return ['role' => 'assistant', 'content' => 'Create', 'meta' => ['type' => 'inline_draft', 'draft' => [
            'tool' => 'write_table',
            'action' => 'create',
            'kind' => 'content',
            'discarded' => $discarded,
            'fields' => [
                ['table' => 'tt_content', 'uid' => 0, 'field' => 'CType', 'proposed' => 'text'],
                ['table' => 'tt_content', 'uid' => 0, 'field' => 'bodytext', 'proposed' => $text],
            ],
        ]]];
    }

    #[Test]
    public function aDeclinedCreateStaysDeclinedAfterHelpInBetween(): void
    {
        $create = ['role' => 'user', 'content' => "Add a text element with the header 'QA Help Test'.", 'meta' => []];
        $help = ['role' => 'user', 'content' => 'help', 'meta' => []];
        $reply = ['role' => 'assistant', 'content' => 'List of things I can do', 'meta' => ['type' => 'nl_reply']];
        $newCard = self::createCard('Another sentence', false);

        foreach ([
            'without help' => [$create, self::createCard('First sentence', true)],
            'with help' => [$create, self::createCard('First sentence', true), $help, $reply],
        ] as $label => $history) {
            $dropped = 0;
            $failed = 0;
            $kept = AgentRunner::withoutRepeatedDeclinedDrafts([$newCard], $history, true, $dropped, $failed);

            self::assertSame([], $kept, $label);
            self::assertSame(1, $dropped, $label);
        }
    }

    #[Test]
    public function aNewRequestStillForgetsAnEarlierDecline(): void
    {
        $history = [
            ['role' => 'user', 'content' => "Add a text element with the header 'A'.", 'meta' => []],
            self::createCard('First sentence', true),
            ['role' => 'user', 'content' => 'Now add a different text element about cats please.', 'meta' => []],
            ['role' => 'assistant', 'content' => 'Done', 'meta' => ['type' => 'nl_reply']],
        ];
        $dropped = 0;
        $failed = 0;

        $kept = AgentRunner::withoutRepeatedDeclinedDrafts([self::createCard('Cats', false)], $history, true, $dropped, $failed);

        self::assertCount(1, $kept);
        self::assertSame(0, $dropped);
    }
}
