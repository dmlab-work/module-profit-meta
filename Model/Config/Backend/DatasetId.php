<?php
/**
 * Copyright © DMLab. All rights reserved.
 * Licensed under the Open Software License version 3.0 (OSL-3.0). See LICENSE.
 */
declare(strict_types=1);

namespace DmLab\ProfitMeta\Model\Config\Backend;

use DmLab\ProfitMeta\Model\Config;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

/**
 * Dataset ID; empty is allowed.
 */
class DatasetId extends Value
{
    /**
     * Remove spaces and check the number.
     *
     * @return $this
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        // Null: the text is not UTF-8.
        $id = preg_replace('/[\s\p{Z}]+/u', '', (string)$this->getValue());
        if ($id === null || $id !== '' && preg_match(Config::DATASET_ID_PATTERN, $id) !== 1) {
            throw new LocalizedException(__('A dataset ID has 5 to 20 digits. Copy it from Events Manager.'));
        }
        $this->setValue($id);

        return parent::beforeSave();
    }
}
