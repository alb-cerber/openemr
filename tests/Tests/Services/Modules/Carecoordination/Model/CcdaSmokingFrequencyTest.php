<?php

/**
 * Check smoking frequency in the social history sent to C-CDA generation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\Carecoordination\Model;

use Carecoordination\Model\EncounterccdadispatchTable;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CcdaSmokingFrequencyTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, string}> */
    public static function frequencies(): iterable
    {
        yield 'some days' => ['currenttobacco', '428041000124106', 'Current some day smoker', '428041000124106'];
        yield 'daily' => ['currenttobacco', '449868002', 'Current every day smoker', '449868002'];
        yield 'legacy uncoded' => ['currenttobacco', '', 'Current every day smoker', '449868002'];
        yield 'former' => ['quittobacco', '8517006', 'Former smoker', '8517006'];
        yield 'inconsistent former' => ['quittobacco', '428041000124106', 'Former smoker', '8517006'];
        yield 'never' => ['nevertobacco', '266919005', 'Never smoker', '266919005'];
    }

    #[DataProvider('frequencies')]
    public function testSmokingDescriptionAndCode(string $use, string $classification, string $description, string $code): void
    {
        $option = 'test-smoking-' . bin2hex(random_bytes(5));
        $pid = 990094;
        $id = null;
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO list_options (list_id, option_id, title, codes) VALUES ('smoking_status', ?, 'Test option', ?)",
            [$option, $classification === '' ? '' : 'SNOMED-CT:' . $classification]
        );
        try {
            $id = QueryUtils::sqlInsert(
                'INSERT INTO history_data (pid, date, tobacco) VALUES (?, NOW(), ?)',
                [$pid, '|' . $use . '||' . $option]
            );
            $xml = (new EncounterccdadispatchTable())->getSocialHistory($pid);
            $history = simplexml_load_string($xml);
            self::assertNotFalse($history);
            $smoking = $history->xpath('/social_history/history_element[element="Smoking"]');
            self::assertIsArray($smoking);
            self::assertCount(1, $smoking);
            self::assertSame($description, (string) $smoking[0]->description);
            self::assertSame($code, (string) $smoking[0]->code);
            self::assertSame($classification, (string) $smoking[0]->status_code);
        } finally {
            if ($id !== null) {
                QueryUtils::sqlStatementThrowException('DELETE FROM history_data WHERE id = ? AND pid = ?', [$id, $pid]);
            }
            QueryUtils::sqlStatementThrowException("DELETE FROM list_options WHERE list_id = 'smoking_status' AND option_id = ?", [$option]);
        }
    }
}
