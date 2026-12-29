<?php

/**
 * MappedServiceTrait.php
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\FHIR\Traits;

use OpenEMR\Services\FHIR\FhirServiceBase;
use OpenEMR\Services\FHIR\MappedFhirSearch;
use OpenEMR\Validators\ProcessingResult;

trait MappedServiceTrait
{
    /**
     * @var FhirServiceBase[]
     */
    private $services = [];

    public function addMappedService(FhirServiceBase $service)
    {
        $this->services[] = $service;
    }

    /** @return FhirServiceBase[] */
    public function getMappedServices()
    {
        return $this->services;
    }

    public function setMappedServices(array $services)
    {
        $validServices = [];
        foreach ($services as $service) {
            if ($service instanceof FhirServiceBase) {
                $validServices[] = $service;
            } else {
                throw new \InvalidArgumentException("Expected service of type " . FhirServiceBase::class . " and instead received class of type " . $service::class);
            }
        }
        $this->services = $validServices;
    }

    /**
     * @param array<mixed> $fhirSearchParams
     * @param string|null $puuidBind
     */
    public function searchAllServices($fhirSearchParams, $puuidBind): ProcessingResult
    {
        return MappedFhirSearch::search($this->getMappedServices(), $fhirSearchParams, $puuidBind);
    }

    /**
     * @param FhirServiceBase[] $services
     * @param array<mixed> $fhirSearchParams
     * @param string|null $puuidBind
     */
    public function searchServices(array $services, $fhirSearchParams, $puuidBind): ProcessingResult
    {
        return MappedFhirSearch::search($services, $fhirSearchParams, $puuidBind);
    }

    /**
     * @param array<mixed> $fhirSearchParams
     * @param string|null $puuidBind
     */
    public function searchAllServicesWithSupportedFields($fhirSearchParams, $puuidBind): ProcessingResult
    {
        return MappedFhirSearch::search($this->getMappedServices(), $fhirSearchParams, $puuidBind, supportedFieldsOnly: true);
    }

    public function getMappedServiceForResourceUuid($resourceUuid)
    {
        $search = ['_id' => $resourceUuid];
        foreach ($this->getMappedServices() as $service) {
            $innerResult = $service->getAll($search);
            if ($innerResult->hasData()) {
                return $service;
            }
        }
    }
}
