<?php

/**
 * AllergyIntolerance issue authors and non-login Address Book contacts.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use Carecoordination\Model\EncounterccdadispatchTable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\AllergyIntoleranceService;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class AllergyIntoleranceIssueAuthorTest extends TestCase
{
    public function testOnlyAnUnambiguousAuthorCanBeJoined(): void
    {
        QueryUtils::inTransaction(static function (): void {
            $patient = Uuid::uuid4();
            $pid = random_int(900_000_000, 999_999_999);
            $prefix = 'author_' . bin2hex(random_bytes(8));
            $unique = $prefix . '_unique';
            $shared = $prefix . '_shared';
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO patient_data (pid, uuid, DOB) VALUES (?, ?, ?)',
                [$pid, $patient->getBytes(), '1980-01-01']
            );
            $accounts = [];
            foreach (['', '', " \t ", null, $shared, $shared, $unique] as $name) {
                $account = Uuid::uuid4();
                $accounts[] = $account;
                QueryUtils::sqlStatementThrowException(
                    'INSERT INTO users (uuid, username, abook_type, npi, active) VALUES (?, ?, ?, ?, ?)',
                    [$account->getBytes(), $name, $name === '' ? 'external_provider' : '', '1234567890', $name === $unique ? 0 : 1]
                );
            }
            // Preserve attribution to a unique historical author even if now inactive.
            $author = $accounts[array_key_last($accounts)];
            $issues = [];
            $service = new AllergyIntoleranceService();
            foreach (['', null, " \t ", $shared, $prefix . '_missing', $unique] as $name) {
                $issue = Uuid::uuid4();
                $issues[] = $issue;
                QueryUtils::sqlStatementThrowException(
                    'INSERT INTO lists (uuid, pid, type, title, user, activity, outcome, diagnosis, begdate) VALUES (?, ?, ?, ?, ?, 1, 0, ?, ?)',
                    [$issue->getBytes(), $pid, 'allergy', 'Test issue', $name, 'SNOMED:123456', '2020-01-01']
                );
                $rows = $service->getOne($issue->toString(), $patient->toString())->getData();
                self::assertIsArray($rows);
                self::assertCount(1, $rows);
                self::assertIsArray($rows[0]);
                self::assertSame($name === $unique ? $author->toString() : null, $rows[0]['practitioner']);
                self::assertSame([], $service->getOne($issue->toString(), Uuid::uuid4()->toString())->getData());
            }

            // Inspect issue provenance before the document-author fallback.
            $table = new class extends EncounterccdadispatchTable {
                /** @var list<int> */
                public array $authorIds = [];

                public function getAuthorXmlForRecord(mixed $recordAuthor, mixed $pid, mixed $encounter): string
                {
                    TestCase::assertIsArray($recordAuthor);
                    if (isset($recordAuthor['author_id'])) {
                        TestCase::assertIsNumeric($recordAuthor['author_id']);
                        $this->authorIds[] = (int) $recordAuthor['author_id'];
                    }
                    return '';
                }
            };
            self::assertSame(count($issues), substr_count($table->getAllergies($pid), '<allergy>'));
            $user = QueryUtils::querySingleRow('SELECT id FROM users WHERE uuid = ?', [$author->getBytes()]);
            self::assertIsArray($user);
            self::assertIsNumeric($user['id']);
            self::assertSame([(int) $user['id']], $table->authorIds);

            foreach ($issues as $issue) {
                QueryUtils::sqlStatementThrowException('DELETE FROM lists WHERE uuid = ?', [$issue->getBytes()]);
            }
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE uuid = ?', [$patient->getBytes()]);
            foreach ($accounts as $account) {
                QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE uuid = ?', [$account->getBytes()]);
            }
        });
    }
}
