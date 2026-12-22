<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Test\Unit;

use Magento\Framework\Config\Dom\UrnResolver;
use PHPUnit\Framework\TestCase;

/**
 * Validates every file under etc/ against the XSD it names.
 */
class XmlSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        libxml_set_external_entity_loader([new UrnResolver(), 'registerEntityLoader']);
    }

    protected function tearDown(): void
    {
        libxml_set_external_entity_loader(null);
    }

    public function testConfigFilesMatchTheirSchemas(): void
    {
        $etc = dirname(__DIR__, 2) . '/etc';
        $files = array_merge(glob($etc . '/*.xml') ?: [], glob($etc . '/*/*.xml') ?: []);
        self::assertGreaterThanOrEqual(3, count($files));

        $resolver = new UrnResolver();
        $previous = libxml_use_internal_errors(true);
        $errors = [];
        foreach ($files as $file) {
            $dom = new \DOMDocument();
            self::assertTrue($dom->load($file), $file);
            $urn = $dom->documentElement->getAttributeNS(
                'http://www.w3.org/2001/XMLSchema-instance',
                'noNamespaceSchemaLocation'
            );
            self::assertStringStartsWith('urn:magento:', $urn, $file);
            if (!$dom->schemaValidate($resolver->getRealPath($urn))) {
                foreach (libxml_get_errors() as $error) {
                    $errors[] = basename($file) . ':' . $error->line . ' ' . trim($error->message);
                }
            }
            libxml_clear_errors();
        }
        libxml_use_internal_errors($previous);

        self::assertSame([], $errors);
    }
}
