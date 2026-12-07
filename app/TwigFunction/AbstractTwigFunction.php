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
use Atro\Core\Exceptions\Error;

abstract class AbstractTwigFunction extends \Atro\Core\Twig\AbstractTwigFunction
{
    public function getFeedData(): array
    {
        return $this->getTemplateData('feedData') ?? [];
    }

    /**
     * The headers of the HTTP request of the export feed, as "Name: value" lines.
     */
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

    /**
     * Returns the connection of the given ID, whatever its type is. Without an ID, the plain HTTP connection is
     * returned for an export feed of the type "http".
     */
    protected function createConnection(?string $connectionId = null): ConnectionInterface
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
