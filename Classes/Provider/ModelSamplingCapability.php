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

namespace NITSAN\NsT3AF\Provider;

/**
 * OpenAI reasoning models (o-series, GPT-5 and later) reject chat sampling parameters such as temperature.
 * Strip them from invoke options / request bodies when the resolved model does not accept them.
 */
final class ModelSamplingCapability
{
    /** @var list<string> */
    public const SAMPLING_PARAMETER_KEYS = [
        'temperature',
        'top_p',
        'frequency_penalty',
        'presence_penalty',
    ];

    public static function supportsTemperature(string $modelId): bool
    {
        return !self::isReasoningModel($modelId);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function filterInvokeOptions(string $modelId, array $options): array
    {
        return self::supportsTemperature($modelId) ? $options : self::stripSamplingOptions($options);
    }

    /**
     * Removes the sampling parameters whatever the model is: for the retry after the provider rejected them,
     * where the model is by definition one {@see isReasoningModel()} does not know.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function stripSamplingOptions(array $options): array
    {
        return array_diff_key($options, array_flip(self::SAMPLING_PARAMETER_KEYS));
    }

    public static function isUnsupportedSamplingParameterError(\Throwable $throwable): bool
    {
        $current = $throwable;
        for ($depth = 0; $depth < 5 && $current instanceof \Throwable; $depth++) {
            $message = strtolower($current->getMessage());
            if (
                // "… is not supported with this model", "'temperature' does not support 0.2 with this model"
                (str_contains($message, 'not supported') || str_contains($message, 'does not support'))
                && (
                    str_contains($message, 'temperature')
                    || str_contains($message, 'top_p')
                    || str_contains($message, 'frequency_penalty')
                    || str_contains($message, 'presence_penalty')
                )
            ) {
                return true;
            }
            $current = $current->getPrevious();
        }

        return false;
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function shouldRetryWithoutSampling(\Throwable $throwable, array $options): bool
    {
        if (!self::isUnsupportedSamplingParameterError($throwable)) {
            return false;
        }

        foreach (self::SAMPLING_PARAMETER_KEYS as $key) {
            if (array_key_exists($key, $options)) {
                return true;
            }
        }

        return false;
    }

    public static function isReasoningModel(string $model): bool
    {
        $normalized = strtolower(trim($model));

        // o1, o3-mini, openai/o4-mini
        if (preg_match('~(?:^|/)o[1-9]\d*(?![a-z0-9])~', $normalized) === 1) {
            return true;
        }

        // gpt-5, gpt-5.6, openai/gpt-6-astra, gpt-10; not gpt-4o or Azure's gpt-35-turbo (GPT-3.5)
        return preg_match('~gpt-(?:[5-9]|1\d)(?!\d)~', $normalized) === 1;
    }
}
