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

namespace NITSAN\NsT3AF\Tests\Unit\Provider;

use NITSAN\NsT3AF\Provider\ModelSamplingCapability;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModelSamplingCapabilityTest extends TestCase
{
    #[DataProvider('reasoningModelIdsProvider')]
    public function testReasoningModelsRejectTemperature(string $modelId): void
    {
        self::assertFalse(ModelSamplingCapability::supportsTemperature($modelId));
        $filtered = ModelSamplingCapability::filterInvokeOptions($modelId, [
            'temperature' => 0.7,
            'top_p' => 0.9,
            'messages' => [],
        ]);
        self::assertArrayNotHasKey('temperature', $filtered);
        self::assertArrayNotHasKey('top_p', $filtered);
        self::assertArrayHasKey('messages', $filtered);
    }

    #[DataProvider('chatModelIdsProvider')]
    public function testChatModelsKeepTemperature(string $modelId): void
    {
        self::assertTrue(ModelSamplingCapability::supportsTemperature($modelId));
        $options = ModelSamplingCapability::filterInvokeOptions($modelId, ['temperature' => 0.3]);
        self::assertSame(0.3, $options['temperature']);
    }

    public function testStripSamplingOptionsDoesNotDependOnTheModel(): void
    {
        self::assertSame(
            ['stream' => true],
            ModelSamplingCapability::stripSamplingOptions(['temperature' => 0.0, 'top_p' => 1, 'stream' => true]),
        );
    }

    public function testRejectedTemperatureValueIsDetectedAndOtherErrorsAreNot(): void
    {
        self::assertTrue(ModelSamplingCapability::isUnsupportedSamplingParameterError(
            new \RuntimeException("Unsupported value: 'temperature' does not support 0.2 with this model."),
        ));
        self::assertFalse(ModelSamplingCapability::isUnsupportedSamplingParameterError(
            new \RuntimeException('This model does not support tools.'),
        ));
    }

    public function testUnsupportedSamplingErrorDetection(): void
    {
        $error = new \RuntimeException("Unsupported parameter: 'temperature' is not supported with this model.");
        self::assertTrue(ModelSamplingCapability::isUnsupportedSamplingParameterError($error));
        self::assertTrue(ModelSamplingCapability::shouldRetryWithoutSampling($error, ['temperature' => 0.7]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reasoningModelIdsProvider(): iterable
    {
        yield 'gpt-5' => ['gpt-5'];
        yield 'gpt-5-mini' => ['gpt-5-mini'];
        yield 'o3-mini' => ['o3-mini'];
        yield 'o1' => ['o1'];
        yield 'o4-mini' => ['o4-mini'];
        yield 'gpt-5.6' => ['gpt-5.6'];
        yield 'gpt-6-astra' => ['gpt-6-astra'];
        yield 'gpt-10' => ['gpt-10'];
        yield 'vendor prefix' => ['openai/gpt-6-astra'];
        yield 'vendor prefix, o-series' => ['openai/o3-mini'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function chatModelIdsProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'gpt-4.1-mini' => ['gpt-4.1-mini'];
        yield 'gpt-4o' => ['gpt-4o'];
        yield 'gpt-4-1106-preview' => ['gpt-4-1106-preview'];
        yield 'Azure name of GPT-3.5' => ['gpt-35-turbo'];
        yield 'gpt-oss' => ['openai/gpt-oss-120b'];
        yield 'mistral' => ['mistral-large-2512'];
        yield 'claude' => ['claude-opus-5-6'];
        yield 'gemini' => ['gemini-3.8-flash'];
    }
}
