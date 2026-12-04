<?php
/*
 * Copyright (c) AtroCore GmbH. All rights reserved. Proprietary software,
 * not free of charge, not open source.
 *
 * CONFIDENTIAL trade secret (GeschGehG, Directive (EU) 2016/943). Do not
 * disclose, publish or upload to third-party services.
 *
 * Use requires a valid license and is governed exclusively by the applicable
 * version of the AtroCore EULA: https://www.atrocore.com/en/eula
 * No modification, no redistribution. Retain this notice in all copies.
 */

declare(strict_types=1);

namespace Export\Listeners;

use Atro\Core\EventManager\Event;
use Atro\Listeners\AbstractLayoutListener;

class ExportFeedTypeHttpLayout extends AbstractLayoutListener
{
    public function detail(Event $event): void
    {
        $result = $event->getArgument('result');

        // the response can be processed by an import feed when the Import module is installed
        if ($this->getMetadata()->get(['entityDefs', 'ExportFeedTypeHttp', 'fields', 'processResponse'])) {
            $result[0]['rows'][] = [['name' => 'processResponse'], ['name' => 'processResponseFormatter']];
        }

        $event->setArgument('result', $result);
    }
}
