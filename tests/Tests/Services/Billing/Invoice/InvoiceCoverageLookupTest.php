<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing\Invoice;

use OpenEMR\Billing\Invoice\InvoiceCategory;
use OpenEMR\Billing\Invoice\InvoiceList;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class InvoiceCoverageLookupTest extends TestCase
{
    public function testPayersFollowTheServiceDateAndThePatientEvenWhenTheSearchDropsRows(): void
    {
        $pid = random_int(80000000, 89999999);
        $other = $pid + 1;
        $rollback = new \RuntimeException('Roll back the fixture');
        try {
            QueryUtils::inTransaction(static function () use ($pid, $other, $rollback): never {
                QueryUtils::sqlStatementThrowException(
                    "INSERT INTO patient_data (pid, pubpid, lname, fname) VALUES (?, ?, 'Sample', 'A'), (?, ?, 'Sample', 'B')",
                    [$pid, $pid, $other, $other]
                );
                QueryUtils::sqlStatementThrowException(
                    "INSERT INTO insurance_data (pid, type, provider, date) VALUES
                        (?, 'primary', '1', '2024-01-01'), (?, 'secondary', '2', '2025-01-01')",
                    [$pid, $pid]
                );
                foreach ([$pid, $pid, $pid, $other] as $index => $patient) {
                    $date = $index === 1 ? '2024-12-31' : '2025-01-01';
                    $encounter = $pid + $index;
                    QueryUtils::sqlStatementThrowException(
                        'INSERT INTO form_encounter (pid, encounter, date, last_level_closed, stmt_count) VALUES (?, ?, ?, 0, 0)',
                        [$patient, $encounter, $date]
                    );
                    if ($index !== 2) {
                        QueryUtils::sqlStatementThrowException(
                            "INSERT INTO billing (pid, encounter, date, code_type, code, fee, activity) VALUES (?, ?, ?, 'CPT4', '99213', 25, 1)",
                            [$patient, $encounter, $date]
                        );
                    }
                }

                $condition = 'f.pid IN (?, ?)';
                $binds = [(string) $pid, (string) $other];
                [$count, $open] = InvoiceList::find($condition, $binds, InvoiceCategory::Open);
                self::assertSame(4, $count);
                self::assertSame([-2, -1, 0], array_column($open, 'dunCount'));
                [$count, $era] = InvoiceList::find($condition, $binds, InvoiceCategory::Open, fromEra: true);
                self::assertSame(4, $count);
                self::assertSame([-2, -1, -2, 0], array_column($era, 'dunCount'));
                throw $rollback;
            });
        } catch (\RuntimeException $exception) {
            if ($exception !== $rollback) {
                throw $exception;
            }
        }
    }
}
