<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\ClinicalDecisionRules;

use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class PatientAlertSelectionTest extends TestCase
{
    public function testOnlyAConfiguredRuleCanBeEnabledByItsPatientOverride(): void
    {
        require_once dirname(__DIR__, 4) . '/library/clinical_rules.php';
        $rule = 'test_' . bin2hex(random_bytes(8));
        $orphan = $rule . '_orphan';
        $pid = 99998931;
        $rollback = new \RuntimeException('Roll back the fixture');
        try {
            QueryUtils::inTransaction(static function () use ($rule, $orphan, $pid, $rollback): never {
                QueryUtils::sqlStatementThrowException(
                    'INSERT INTO clinical_rules (id, pid, passive_alert_flag, active_alert_flag) VALUES '
                    . '(?, 0, 0, 1), (?, ?, 1, NULL), (?, ?, 1, 1)',
                    [$rule, $rule, $pid, $orphan, $pid]
                );
                $ids = static fn (string $type, int $patient): array => array_column(\resolve_rules_sql($type, $patient), 'id');
                self::assertContains($rule, $ids('passive_alert', $pid));
                self::assertContains($rule, $ids('active_alert', $pid));
                self::assertNotContains($orphan, $ids('passive_alert', $pid));
                self::assertNotContains($rule, $ids('passive_alert', $pid + 1));
                self::assertNotContains($rule, $ids('passive_alert', 0));

                // Plan membership and the configurable-only restriction still apply.
                $plan = 'plan_' . bin2hex(random_bytes(8));
                self::assertNotContains($rule, array_column(\resolve_rules_sql('passive_alert', $pid, false, $plan), 'id'));
                QueryUtils::sqlStatementThrowException(
                    'INSERT INTO clinical_plans_rules (plan_id, rule_id) VALUES (?, ?)',
                    [$plan, $rule]
                );
                self::assertContains($rule, array_column(\resolve_rules_sql('passive_alert', $pid, false, $plan), 'id'));
                QueryUtils::sqlStatementThrowException('UPDATE clinical_rules SET cqm_flag = 1 WHERE id = ? AND pid = 0', [$rule]);
                self::assertNotContains($rule, array_column(\resolve_rules_sql('passive_alert', $pid, true), 'id'));
                self::assertContains($rule, $ids('active_alert', $pid));

                QueryUtils::sqlStatementThrowException('UPDATE clinical_rules SET passive_alert_flag = 0 WHERE id = ? AND pid = ?', [$rule, $pid]);
                self::assertNotContains($rule, $ids('passive_alert', $pid));
                throw $rollback;
            });
        } catch (\RuntimeException $exception) {
            if ($exception !== $rollback) {
                throw $exception;
            }
        }
    }
}
