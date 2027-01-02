<?php

/**
 * Regression coverage for paging FHIR searches in their original filtered order.
 *
 * @package openemr
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR;

use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCondition;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRProvenance;
use OpenEMR\FHIR\R4\FHIRElement\FHIRId;
use OpenEMR\FHIR\R4\FHIRResource\FHIRDomainResource;
use OpenEMR\Services\FHIR\FhirConditionService;
use OpenEMR\Services\FHIR\FhirServiceBase;
use OpenEMR\Services\FHIR\IPatientCompartmentResourceService;
use OpenEMR\Services\Search\FhirSearchParameterDefinition;
use OpenEMR\Services\Search\ISearchField;
use OpenEMR\Services\Search\ReferenceSearchValue;
use OpenEMR\Services\Search\SearchFieldType;
use OpenEMR\Services\Search\SearchQueryConfig;
use OpenEMR\Services\Search\ServiceField;
use OpenEMR\Validators\ProcessingResult;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class FhirSearchPaginationTest extends TestCase
{
    private const string PATIENT = 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';
    private const string OTHER = 'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb';

    /** @return list<int> */
    private static function ids(ProcessingResult $result): array
    {
        $data = $result->getData();
        self::assertIsArray($data);
        $ids = [];
        foreach ($data as $item) {
            self::assertInstanceOf(FHIRCondition::class, $item);
            $ids[] = (int) (string) $item->getId();
        }
        return $ids;
    }

    public function testDirectPagesAreSlicesOfTheFilteredSearch(): void
    {
        $service = new PaginationTestSource([9, 3, 6, 1, 4]);
        $service->otherPatient = self::OTHER;
        $filter = ['patient' => self::PATIENT];
        self::assertSame([9, 3, 6, 1, 4], self::ids($service->getAll($filter)));
        foreach ([0, 1, 2, 4, 5, 8] as $offset) {
            $result = $service->getAll($filter + ['_offset' => (string) $offset, '_count' => '2']);
            self::assertSame(array_slice([9, 3, 6, 1, 4], $offset, 2), self::ids($result));
            self::assertSame($offset, $result->getPagination()->getCurrentOffsetId());
            self::assertSame($offset + 2 < 5, $result->getPagination()->hasMoreData());
        }
        self::assertSame([6, 1, 4], self::ids($service->getAll($filter + ['_offset' => 2])));
        self::assertSame([4], self::ids($service->getAll($filter + ['_count' => '0', '_offset' => '4'])));
        self::assertSame([99], self::ids($service->getAll(['patient' => self::OTHER])));
    }

    public function testSearchAlreadyPagedByItsStorageIsNotOffsetTwice(): void
    {
        $source = new class ([7, 3]) extends PaginationTestSource {
            /** @param array<mixed> $openEMRSearchParameters */
            protected function searchForOpenEMRRecordsWithConfig(array $openEMRSearchParameters, SearchQueryConfig $searchConfig): ProcessingResult
            {
                $searchConfig->getPagination()->setHasMoreData(true);
                return $this->searchForOpenEMRRecords($openEMRSearchParameters);
            }
        };
        $result = $source->getAll(['_offset' => 20, '_count' => 2]);
        self::assertSame([7, 3], self::ids($result));
        self::assertTrue($result->getPagination()->hasMoreData());
    }

    public function testMappedPagesFollowServiceOrderWithoutRepeatingOrSkippingRecords(): void
    {
        $router = new PaginationTestRouter();
        $sources = [new PaginationTestSource([8, 2, 5]), new PaginationTestSource([]), new PaginationTestSource([6, 3])];
        $router->setMappedServices($sources);
        foreach ($sources as $source) {
            $source->otherPatient = self::OTHER;
        }
        $expected = [8, 2, 5, 6, 3];
        foreach ([true, false] as $supportedOnly) {
            $seen = [];
            for ($offset = 0; $offset <= 6; $offset += 2) {
                $params = ['patient' => self::OTHER, '_count' => '2', '_offset' => (string) $offset];
                $result = $supportedOnly
                    ? $router->searchAllServicesWithSupportedFields($params, self::PATIENT)
                    : $router->searchAllServices($params, self::PATIENT);
                self::assertSame(array_slice($expected, $offset, 2), self::ids($result));
                self::assertSame($offset + 2 < count($expected), $result->getPagination()->hasMoreData());
                $seen = array_merge($seen, self::ids($result));
            }
            self::assertSame($expected, $seen);
        }
        self::assertSame([6, 3], self::ids($router->searchServices($sources, ['_offset' => 3], self::PATIENT)));
        self::assertSame([3], self::ids($router->searchServices([$sources[2]], ['_offset' => 1], self::PATIENT)));
        self::assertSame($expected, self::ids($router->searchAllServices([], self::PATIENT)));
        $sources[2]->fail = true;
        $error = $router->searchAllServices(['_count' => 1], self::PATIENT);
        self::assertTrue($error->hasErrors());
        self::assertFalse($error->hasData());
    }

    public function testInvalidPatientBindingIsNeverDropped(): void
    {
        $router = new PaginationTestRouter();
        $this->expectException(\InvalidArgumentException::class);
        $router->searchAllServices([], [self::PATIENT]);
    }

    public function testInvalidSourceIsRejected(): void
    {
        $router = new PaginationTestRouter();
        $this->expectException(\InvalidArgumentException::class);
        $router->searchServices([new \stdClass()], [], self::PATIENT);
    }

    public function testIncludedProvenanceTravelsWithItsTarget(): void
    {
        $router = new PaginationTestRouter();
        $router->setMappedServices([new PaginationTestSource([7, 8]), new PaginationTestSource([5, 6])]);
        $result = $router->searchAllServices(['_revinclude' => 'Provenance:target', '_count' => 2, '_offset' => 1], self::PATIENT);
        $data = $result->getData();
        self::assertIsArray($data);
        self::assertCount(4, $data);
        self::assertInstanceOf(FHIRCondition::class, $data[0]);
        self::assertSame('8', (string) $data[0]->getId());
        self::assertInstanceOf(FHIRProvenance::class, $data[1]);
        self::assertInstanceOf(FHIRCondition::class, $data[2]);
        self::assertSame('5', (string) $data[2]->getId());
        self::assertInstanceOf(FHIRProvenance::class, $data[3]);
        self::assertTrue($result->getPagination()->hasMoreData());
    }
}

/** A filtered source with an intentionally nonnumeric ordering of record IDs. */
class PaginationTestSource extends FhirServiceBase implements IPatientCompartmentResourceService
{
    public ?string $otherPatient = null;
    public bool $fail = false;

    /** @param list<int> $ids */
    public function __construct(private readonly array $ids)
    {
        parent::__construct();
        $this->setLogger(new NullLogger());
    }

    /** @return array<string, FhirSearchParameterDefinition> */
    protected function loadSearchParameters(): array
    {
        return ['patient' => $this->getPatientContextSearchField()];
    }

    public function getPatientContextSearchField(): FhirSearchParameterDefinition
    {
        return new FhirSearchParameterDefinition('patient', SearchFieldType::REFERENCE, [new ServiceField('puuid', ServiceField::TYPE_UUID)]);
    }

    /** @param array<mixed> $openEMRSearchParameters */
    protected function searchForOpenEMRRecords($openEMRSearchParameters): ProcessingResult
    {
        $result = new ProcessingResult();
        if ($this->fail) {
            $result->setValidationMessages(['patient' => 'invalid']);
            return $result;
        }
        $patient = $openEMRSearchParameters['patient'] ?? $openEMRSearchParameters['puuid'] ?? null;
        $values = $patient instanceof ISearchField ? $patient->getValues() : [];
        $value = $values[0] ?? null;
        $ids = $value instanceof ReferenceSearchValue && (string) $value === $this->otherPatient ? [99] : $this->ids;
        foreach ($ids as $id) {
            $result->addData(['id' => $id]);
        }
        return $result;
    }

    public function parseFhirResource(FHIRDomainResource $fhirResource): never
    {
        throw new \LogicException('Read only');
    }

    protected function insertOpenEMRRecord(mixed $openEmrRecord): never
    {
        throw new \LogicException('Read only');
    }

    /** @param array<mixed> $updatedOpenEMRRecord */
    protected function updateOpenEMRRecord(mixed $fhirResourceId, mixed $updatedOpenEMRRecord): never
    {
        throw new \LogicException('Read only');
    }

    /** @param array<mixed> $dataRecord */
    public function parseOpenEMRRecord(mixed $dataRecord = [], mixed $encode = false): FHIRCondition
    {
        $resource = new FHIRCondition();
        $id = $dataRecord['id'] ?? null;
        if (!is_int($id)) {
            throw new \LogicException('Missing test record ID');
        }
        $resource->setId(new FHIRId((string) $id));
        return $resource;
    }

    public function createProvenanceResource(mixed $dataRecord = [], mixed $encode = false): FHIRProvenance
    {
        return new FHIRProvenance();
    }
}

/** Exercise the real Condition router with test sources in place of its database services. */
final class PaginationTestRouter extends FhirConditionService
{
    public function __construct()
    {
        $this->setMappedServices([]);
    }
}
