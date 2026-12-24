<?php
/**
 * AtroCore Software
 *
 * This source file is available under GNU General Public License version 3 (GPLv3).
 * Full copyright and license information is available in LICENSE.txt, located in the root directory.
 *
 * @copyright  Copyright (c) AtroCore GmbH (https://www.atrocore.com)
 * @license    GPLv3 (https://www.gnu.org/licenses/)
 */

declare(strict_types=1);

namespace Export\TwigFunction;

use Atro\ConnectionType\ConnectionHttp;
use Atro\ConnectionType\ConnectionInterface;
use Atro\ConnectionType\HttpConnectionInterface;
use Atro\Core\Exceptions\Error;

abstract class AbstractTwigFunction extends \Atro\Core\Twig\AbstractTwigFunction
{
    public function getFeedData(): array
    {
        return $this->getTemplateData('feedData') ?? [];
    }

    protected function getHeaders(): array
    {
        $feed = $this->getFeedData();

        $headers = [];
        if (!empty($feed['httpHeaders'])) {
            foreach ($feed['httpHeaders'] as $v) {
                $headers[] = "{$v['key']}: {$v['value']}";
            }
        }

        return $headers;
    }

    protected function createConnection(?string $connectionId = null): ConnectionInterface|HttpConnectionInterface
    {
        if (empty($connectionId)) {
            if (($this->getFeedData()['type'] ?? null) === 'http') {
                return $this->container->get(ConnectionHttp::class);
            }

            throw new Error('The export feed has no connection.');
        }

        return $this->container->get('connectionFactory')->createById($connectionId);
    }
}
