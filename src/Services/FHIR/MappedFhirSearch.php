<?php

/**
 * Page a FHIR search across the services contributing to a single resource type.
 *
 * @package openemr
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\FHIR;

use OpenEMR\Common\Database\QueryPagination;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRProvenance;
use OpenEMR\Validators\ProcessingResult;

final class MappedFhirSearch
{
    /**
     * Preserve service order and each service's filtered order. Applying the same offset
     * to each service would skip matches at every boundary.
     */
    public static function search(mixed $services, mixed $searchParameters, mixed $bind, bool $supportedFieldsOnly = false): ProcessingResult
    {
        // MappedServiceTrait has untyped entry points. Never discard a supplied patient binding.
        if (!is_array($services) || !is_array($searchParameters) || ($bind !== null && !is_string($bind))) {
            throw new \InvalidArgumentException('Invalid mapped search arguments');
        }
        $page = new QueryPagination(self::intParameter($searchParameters, '_count'), self::intParameter($searchParameters, '_offset'));
        $limit = $page->getLimit();
        $offset = (int) $page->getCurrentOffsetId();
        $includeProvenance = ($searchParameters['_revinclude'] ?? null) === 'Provenance:target';
        unset($searchParameters['_count'], $searchParameters['_offset']);

        // As in ServiceRequest, request only the prefix needed from each source when it
        // fits under the per-source cap. A larger prefix cannot be expressed with _count.
        $needed = $limit > 0 ? $offset + $limit : 0;
        if ($needed > 0 && $needed <= QueryPagination::MAX_LIMIT) {
            $searchParameters['_count'] = (string) $needed;
        }

        $combined = new ProcessingResult();
        $matches = 0;
        foreach ($services as $service) {
            if (!$service instanceof FhirServiceBase) {
                throw new \InvalidArgumentException('Expected a FHIR service');
            }
            $params = $supportedFieldsOnly ? $service->getSupportedSearchParams($searchParameters) : $searchParameters;
            $result = $service->getAll($params, $bind);
            // Even after filling the page, every source must validate the search.
            if ($result->hasErrors()) {
                $combined->addProcessingResult($result);
                $combined->clearData();
                return $combined;
            }
            if (isset($params['_count']) && $result->getPagination()->hasMoreData()) {
                $page->setHasMoreData(true);
            }
            $keep = false;
            $records = $result->getData();
            foreach (is_array($records) ? $records : [] as $record) {
                if (!$includeProvenance || !($record instanceof FHIRProvenance)) {
                    if ($limit > 0 && $matches >= $needed) {
                        $page->setHasMoreData(true);
                        break;
                    }
                    $keep = $matches++ >= $offset;
                }
                if ($keep) {
                    $combined->addData($record);
                }
            }
        }
        $combined->setPagination($page);
        return $combined;
    }

    /**
     * @param array<mixed> $searchParameters
     */
    private static function intParameter(array $searchParameters, string $name): int
    {
        $value = $searchParameters[$name] ?? null;
        return is_string($value) && ctype_digit($value) ? (int) $value : (is_int($value) && $value >= 0 ? $value : 0);
    }
}
