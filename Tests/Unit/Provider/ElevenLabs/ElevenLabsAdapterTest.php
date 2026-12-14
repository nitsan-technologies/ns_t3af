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

namespace NITSAN\NsT3AF\Tests\Unit\Provider\ElevenLabs;

use NITSAN\NsT3AF\Provider\Capability;
use NITSAN\NsT3AF\Provider\ElevenLabs\ElevenLabsAdapter;
use NITSAN\NsT3AF\Service\CredentialCipher;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\RequestFactory;

final class ElevenLabsAdapterTest extends TestCase
{
    public function testTypeAndDefaults(): void
    {
        $adapter = new ElevenLabsAdapter(
            new CredentialCipher(),
            $this->createMock(RequestFactory::class),
        );

        self::assertSame('ns_t3af.elevenlabs', $adapter->getType());
        self::assertSame('ElevenLabs', $adapter->getDisplayName());
        self::assertSame('https://api.elevenlabs.io/v1', $adapter->getDefaultEndpoint());
        self::assertSame([Capability::TTS], $adapter->getDefaultCapabilities());
    }

    public function testIsElevenLabsAdapterTypeAcceptsCurrentAndLegacy(): void
    {
        self::assertTrue(ElevenLabsAdapter::isElevenLabsAdapterType(ElevenLabsAdapter::TYPE));
        self::assertTrue(ElevenLabsAdapter::isElevenLabsAdapterType(ElevenLabsAdapter::LEGACY_TYPE));
        self::assertFalse(ElevenLabsAdapter::isElevenLabsAdapterType('symfony.openai'));
    }
}
