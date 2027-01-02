<?php

/**
 * Single-record prescription and medication issue lookups.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\PrescriptionService;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class PrescriptionServiceLookupTest extends TestCase
{
    public function testReadbackPreservesBothSourcesAndMedicationLinks(): void
    {
        QueryUtils::inTransaction(static function (): void {
            $pid = random_int(900_000_000, 999_999_999);
            $patient = Uuid::uuid4();
            $order = Uuid::uuid4();
            $issue = Uuid::uuid4();
            $linked = Uuid::uuid4();
            $first = Uuid::uuid4();
            $second = Uuid::uuid4();
            $encounter = random_int(900_000_000, 999_999_998);
            $service = new PrescriptionService();

            QueryUtils::sqlStatementThrowException(
                'INSERT INTO patient_data (pid, uuid) VALUES (?, ?)',
                [$pid, $patient->getBytes()]
            );
            $orderId = QueryUtils::sqlInsert(
                'INSERT INTO prescriptions (patient_id, uuid, drug, quantity, txDate, usage_category_title, request_intent_title)
                 VALUES (?, ?, ?, ?, CURRENT_DATE, ?, ?)',
                [$pid, $order->getBytes(), 'Test order', '12', 'Community', 'Order']
            );
            $result = $service->getOne($order->toString());
            $data = $result->getData();
            self::assertIsArray($data);
            self::assertCount(1, $data);
            self::assertIsArray($data[0]);
            self::assertSame('prescriptions', $data[0]['source_table']);
            self::assertSame($patient->toString(), $data[0]['puuid']);
            self::assertSame('12', $data[0]['quantity']);
            self::assertNull($data[0]['euuid']);

            $linkedId = QueryUtils::sqlInsert(
                'INSERT INTO lists (pid, uuid, type, title) VALUES (?, ?, ?, ?)',
                [$pid, $linked->getBytes(), 'medication', 'Linked medication']
            );
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO lists_medication (list_id, prescription_id, medication_adherence, usage_category_title, request_intent_title)
                 VALUES (?, ?, ?, ?, ?)',
                [$linkedId, $orderId, '1', 'Community', 'Order']
            );
            self::assertNotEmpty($service->getOne($linked->toString())->getValidationMessages());
            $data = $service->getOne($order->toString())->getData();
            self::assertIsArray($data);
            self::assertCount(1, $data);
            self::assertIsArray($data[0]);
            self::assertSame('1', $data[0]['medication_adherence']);

            $issueId = QueryUtils::sqlInsert(
                'INSERT INTO lists (pid, uuid, type, title) VALUES (?, ?, ?, ?)',
                [$pid, $issue->getBytes(), 'medication', 'Standalone medication']
            );
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO form_encounter (pid, encounter, uuid) VALUES (?, ?, ?), (?, ?, ?)',
                [$pid, $encounter + 1, $second->getBytes(), $pid, $encounter, $first->getBytes()]
            );
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO issue_encounter (pid, list_id, encounter, resolved) VALUES (?, ?, ?, 0), (?, ?, ?, 0)',
                [$pid, $issueId, $encounter + 1, $pid, $issueId, $encounter]
            );
            $data = $service->getOne($issue->toString())->getData();
            self::assertIsArray($data);
            self::assertCount(1, $data);
            self::assertIsArray($data[0]);
            self::assertSame('lists', $data[0]['source_table']);
            self::assertSame($first->toString(), $data[0]['euuid']);
            $all = $service->getAll(['patient.uuid' => $patient->toString()])->getData();
            self::assertIsArray($all);
            self::assertCount(2, $all);
            foreach ($all as $row) {
                self::assertIsArray($row);
                self::assertIsString($row['uuid']);
                self::assertSame([$row], $service->getOne($row['uuid'])->getData());
            }

            QueryUtils::sqlStatementThrowException('DELETE FROM issue_encounter WHERE list_id = ? AND pid = ?', [$issueId, $pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE uuid IN (?, ?)', [$first->getBytes(), $second->getBytes()]);
            QueryUtils::sqlStatementThrowException('DELETE FROM lists_medication WHERE list_id = ? AND prescription_id = ?', [$linkedId, $orderId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM lists WHERE id IN (?, ?)', [$linkedId, $issueId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM prescriptions WHERE uuid = ?', [$order->getBytes()]);
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE uuid = ?', [$patient->getBytes()]);
        });
    }
}
