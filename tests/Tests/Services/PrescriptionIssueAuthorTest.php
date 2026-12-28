<?php

/**
 * Medication issues with missing or ambiguous author information.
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

final class PrescriptionIssueAuthorTest extends TestCase
{
    public function testOnlyUniqueNonblankNamesIdentifyAnIssueAuthor(): void
    {
        QueryUtils::inTransaction(static function (): void {
            $patient = Uuid::uuid4();
            $pid = random_int(900_000_000, 999_999_999);
            $prefix = 'author_' . bin2hex(random_bytes(8));
            $unique = $prefix . '_unique';
            $shared = $prefix . '_shared';
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO patient_data (pid, uuid) VALUES (?, ?)',
                [$pid, $patient->getBytes()]
            );
            $accounts = [];
            foreach (['', '', " \t ", null, $shared, $shared, $unique] as $name) {
                $account = Uuid::uuid4();
                $accounts[] = $account;
                QueryUtils::sqlStatementThrowException(
                    'INSERT INTO users (uuid, username, npi, active) VALUES (?, ?, ?, ?)',
                    [$account->getBytes(), $name, '1234567890', $name === $unique ? 0 : 1]
                );
            }
            // Inactive users can still be the recorded author of a historical issue.
            $historicalAuthor = $accounts[array_key_last($accounts)]->toString();
            $expected = [];
            foreach (['', null, " \t ", $shared, $prefix . '_missing', $unique] as $name) {
                $issue = Uuid::uuid4();
                $expected[$issue->toString()] = $name === $unique ? $historicalAuthor : null;
                QueryUtils::sqlStatementThrowException(
                    'INSERT INTO lists (uuid, pid, type, title, user, activity, enddate) VALUES (?, ?, ?, ?, ?, 0, ?)',
                    [$issue->getBytes(), $pid, 'medication', 'Historical medication', $name, '2020-01-01']
                );
            }

            $service = new PrescriptionService();
            $results = $service->getAll(['patient.uuid' => $patient->toString()])->getData();
            self::assertIsArray($results);
            self::assertCount(count($expected), $results);
            $actual = [];
            foreach ($results as $record) {
                self::assertIsArray($record);
                self::assertIsString($record['uuid']);
                self::assertSame($patient->toString(), $record['puuid']);
                self::assertSame('lists', $record['source_table']);
                $actual[$record['uuid']] = $record['pruuid'];
                self::assertSame([$record], $service->getOne($record['uuid'])->getData());
            }
            ksort($actual);
            ksort($expected);
            self::assertSame($expected, $actual);

            foreach (array_keys($expected) as $uuid) {
                QueryUtils::sqlStatementThrowException('DELETE FROM lists WHERE uuid = ?', [Uuid::fromString($uuid)->getBytes()]);
            }
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE uuid = ?', [$patient->getBytes()]);
            foreach ($accounts as $account) {
                QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE uuid = ?', [$account->getBytes()]);
            }
        });
    }
}
