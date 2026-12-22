<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Test\Unit\Model\Config;

use DmLab\ProfitMeta\Model\Config\Backend\DatasetId;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use PHPUnit\Framework\TestCase;

class DatasetIdTest extends TestCase
{
    private function save(?string $value): string
    {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));
        $model = new DatasetId(
            $context,
            $this->createStub(Registry::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(TypeListInterface::class)
        );
        $model->setValue($value);
        $model->beforeSave();

        return $model->getValue();
    }

    public function testDigitsAreSaved(): void
    {
        self::assertSame('123456789012345', $this->save(" 123456789012345\u{00A0}"));
        self::assertSame(['', ''], [$this->save(''), $this->save(null)]);
        self::assertSame('12345', $this->save('12345'));
        self::assertSame(str_repeat('1', 20), $this->save(str_repeat('1', 20)));
    }

    public function testAnythingElseIsRefused(): void
    {
        foreach (['1234', str_repeat('1', 21), 'My pixel', '123456-789', "\xff12345"] as $value) {
            try {
                $this->save($value);
            } catch (LocalizedException $e) {
                self::assertSame(
                    'A dataset ID has 5 to 20 digits. Copy it from Events Manager.',
                    $e->getMessage()
                );
                continue;
            }
            self::fail('Not refused: ' . bin2hex($value));
        }
    }
}
