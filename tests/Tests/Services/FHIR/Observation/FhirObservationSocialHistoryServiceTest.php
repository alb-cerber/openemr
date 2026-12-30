<?php

/**
 * A history_data row names the user who saved it (created_by). The smoking status Observation names that user as its
 * performer, by the user's uuid as text, so the resource encodes as JSON. Seeds a synthetic user, patient and history
 * row, and removes them afterwards.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    anun333 <anun333@posteo.net>
 * @copyright Copyright (c) 2026 anun333 <anun333@posteo.net>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\FHIR\Observation;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Common\Uuid\UuidMapping;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\FHIR\Observation\FhirObservationSocialHistoryService;
use OpenEMR\Services\Search\TokenSearchField;
use OpenEMR\Services\SocialHistoryService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FhirObservationSocialHistoryServiceTest extends TestCase
{
    private const PID = 993921;

    private const USERNAME = 'fhir-social-history-test';

    private string $patientUuid = '';

    private string $userUuid = '';

    protected function setUp(): void
    {
        $this->clean();
        $userUuid = UuidRegistry::getRegistryForTable('users')->createUuid();
        $this->userUuid = UuidRegistry::uuidToString($userUuid);
        $userId = QueryUtils::sqlInsert(
            "INSERT INTO users (uuid, username, fname, lname, npi, authorized, active) VALUES (?, ?, 'Social', 'Recorder', '1234567893', 1, 1)",
            [$userUuid, self::USERNAME]
        );
        $patientUuid = UuidRegistry::getRegistryForTable('patient_data')->createUuid();
        $this->patientUuid = UuidRegistry::uuidToString($patientUuid);
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO patient_data (uuid, pid, pubpid, fname, lname, DOB, sex) VALUES (?, ?, 'SH1', 'Social', 'History', '1980-01-01', 'Female')",
            [$patientUuid, self::PID]
        );
        $historyUuid = UuidRegistry::getRegistryForTable('history_data')->createUuid();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO history_data (uuid, pid, date, tobacco, created_by) VALUES (?, ?, NOW(), 'never smoked|nevertobacco|20251003|4|0', ?)",
            [$historyUuid, self::PID, $userId]
        );
        $fhir = new FhirObservationSocialHistoryService();
        $paths = array_map($fhir->getResourcePathForCode(...), array_column(FhirObservationSocialHistoryService::COLUMN_MAPPINGS, 'code'));
        UuidMapping::createMappingRecordForResourcePaths($historyUuid, 'Observation', 'history_data', $paths);
    }

    protected function tearDown(): void
    {
        $this->clean();
    }

    private function clean(): void
    {
        $history = 'SELECT uuid FROM history_data WHERE pid = ?';
        QueryUtils::sqlStatementThrowException("DELETE FROM uuid_registry WHERE uuid IN (SELECT uuid FROM uuid_mapping WHERE target_uuid IN ($history))", [self::PID]);
        QueryUtils::sqlStatementThrowException("DELETE FROM uuid_mapping WHERE target_uuid IN ($history)", [self::PID]);
        QueryUtils::sqlStatementThrowException("DELETE FROM uuid_registry WHERE uuid IN ($history)", [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM history_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM uuid_registry WHERE uuid IN (SELECT uuid FROM patient_data WHERE pid = ?)', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM uuid_registry WHERE uuid IN (SELECT uuid FROM users WHERE username = ?)', [self::USERNAME]);
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE username = ?', [self::USERNAME]);
    }

    public function testTheSearchGivesTheSavingUsersUuidAsText(): void
    {
        $rows = (new SocialHistoryService())->search(['puuid' => new TokenSearchField('puuid', [$this->patientUuid], true)])->getData();
        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $row = $rows[0] ?? null;
        $this->assertIsArray($row);
        $this->assertSame($this->userUuid, $row['provider_uuid'] ?? null);
    }

    public function testTheSmokingStatusPerformerIsTheUserAndTheResourceEncodes(): void
    {
        $observations = (new FhirObservationSocialHistoryService())->getAll(['patient' => $this->patientUuid])->getData();
        $this->assertIsArray($observations);
        $this->assertNotEmpty($observations);
        foreach ($observations as $observation) {
            $json = Json::encode($observation);
            $decoded = Json::decode($json);
            $this->assertIsArray($decoded);
            $performers = $decoded['performer'] ?? null;
            $this->assertIsArray($performers);
            $performer = $performers[0] ?? null;
            $this->assertIsArray($performer);
            $this->assertSame('Practitioner/' . $this->userUuid, $performer['reference'] ?? null);
        }
    }

    /** @return iterable<string, array{string, ?float}> */
    public static function packYears(): iterable
    {
        yield 'legacy' => ['', null];
        yield 'blank' => ['|', null];
        yield 'explicit zero' => ['|0', 0.0];
        yield 'decimal zero' => ['|0.00', 0.0];
        yield 'fraction' => ['|0.375', 0.375];
        yield 'mixed decimal' => ['|12.5', 12.5];
        yield 'whole number' => ['|12', 12.0];
        yield 'malformed' => ['|unknown', null];
        yield 'negative' => ['|-1', null];
        yield 'overflow' => ['|1e999', null];
    }

    #[DataProvider('packYears')]
    public function testPackYearsAreReportedOnlyWhenDocumented(string $suffix, ?float $expected): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE history_data SET tobacco = ? WHERE pid = ?',
            ['history|currenttobacco||1' . $suffix, self::PID]
        );
        $service = new FhirObservationSocialHistoryService();
        $all = $service->getAll(['patient' => $this->patientUuid])->getData();
        $this->assertIsArray($all);
        $this->assertCount($expected === null ? 1 : 2, $all);
        $filtered = $service->getAll([
            'patient' => $this->patientUuid,
            'code' => FhirObservationSocialHistoryService::SMOKING_PACKS_PER_DAY,
        ])->getData();
        $this->assertIsArray($filtered);
        if ($expected === null) {
            $this->assertSame([], $filtered);
            return;
        }
        $this->assertCount(1, $filtered);
        $resource = Json::decode(Json::encode($filtered[0]));
        $this->assertIsArray($resource);
        $this->assertIsArray($resource['subject']);
        $this->assertIsArray($resource['valueQuantity']);
        $this->assertSame('Patient/' . $this->patientUuid, $resource['subject']['reference']);
        $this->assertArrayNotHasKey('valueString', $resource);
        $quantity = $resource['valueQuantity']['value'];
        $this->assertTrue(is_int($quantity) || is_float($quantity));
        $this->assertSame($expected, (float) $quantity);
    }
}
