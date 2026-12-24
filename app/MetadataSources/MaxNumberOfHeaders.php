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

namespace Export\MetadataSources;

use Atro\Core\Metadata\Sources\AbstractCachedMetadataSource;
use Doctrine\DBAL\ParameterType;
use Export\Repositories\ExportFeed;

class MaxNumberOfHeaders extends AbstractCachedMetadataSource
{
    public function getName(): string
    {
        return ExportFeed::MAX_NUMBER_OF_HEADERS_CACHE_KEY;
    }

    public function load(): array
    {
        try {
            $max = (int)$this->dbal->createQueryBuilder()
                ->select('MAX(number_of_headers)')
                ->from('export_feed')
                ->where('deleted = :false')
                ->setParameter('false', false, ParameterType::BOOLEAN)
                ->fetchOne();
        } catch (\Throwable $e) {
            $max = 1;
        }

        return ['max' => max(1, $max)];
    }
}
