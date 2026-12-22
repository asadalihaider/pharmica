<?php

namespace App\Modules\Catalog;

use App\Modules\Catalog\Data\ClassificationResult;
use App\Modules\Catalog\Exceptions\WorksheetRefused;
use App\Modules\Stock\CsvLines;
use App\Modules\Tenancy\StoreProvisioning;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * The contracted pharmacist's classification of medicine concepts, per rule version (CAT-2, RX-2;
 * Q-228 to Q-232; core-tables.md section 3). Netrex exports a worksheet, the pharmacist fills it
 * in and signs it, and Netrex imports it. Runs as the owner role: the application role can only
 * read classifications. Products take their concept's classification through their link.
 *
 * Nothing is guessed: the worksheet's answers start blank, and a row left blank stays
 * unclassified. A file is imported whole or not at all.
 */
final class Classification
{
    public const DEFAULT_RULE_VERSION = 'PB_DR_2007';

    private const HEADER = [
        'rule_version', 'concept_id', 'ingredients', 'strength', 'form', 'brands',
        'medicinal', 'capture_level', 'controlled', 'licence_restriction', 'qp_supervision',
    ];

    private const ANSWERS = ['medicinal', 'capture_level', 'controlled', 'licence_restriction', 'qp_supervision'];

    private const CAPTURE_LEVELS = ['none', 'acknowledgement', 'prescription_reference', 'full_record'];

    private const LICENCE_RESTRICTIONS = ['none', 'form_9_only'];

    public function __construct(private readonly DatabaseManager $db) {}

    /**
     * The worksheet CSV: the concepts with no classification under the rule version, or every
     * concept with its current answers, each with its linked brands for the pharmacist to check.
     *
     * @return array{csv: string, concepts: int}
     *
     * @throws InvalidArgumentException an unknown rule version
     */
    public function worksheet(string $ruleVersion, bool $all): array
    {
        $db = $this->owner();
        $version = $db->selectOne('select id from rule_versions where code = ?', [$ruleVersion]);
        if ($version === null) {
            throw new InvalidArgumentException("No rule version {$ruleVersion}.");
        }

        $rows = $db->select(
            "select k.id as concept_id, k.ingredients, k.strength, k.form,
                    (select string_agg(p.brand_name || ' (' || p.manufacturer || ')', '; ' order by p.brand_name, p.id)
                       from products p where p.concept_id = k.id) as brands,
                    c.concept_id is not null as classified,
                    c.medicinal, c.capture_level, c.controlled, c.licence_restriction, c.qp_supervision
             from concepts k
             left join concept_classifications c on c.concept_id = k.id and c.rule_version_id = ?
             where ? or c.concept_id is null
             order by lower(k.ingredients), lower(k.strength), lower(k.form), k.id",
            [$version->id, $all],
        );

        $out = fopen('php://temp', 'r+');
        fputcsv($out, self::HEADER, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, [
                $ruleVersion, $row->concept_id,
                self::cell($row->ingredients), self::cell($row->strength), self::cell($row->form), self::cell((string) $row->brands),
                ...($row->classified ? array_values(self::answersOf($row)) : ['', '', '', '', '']),
            ], ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return ['csv' => $csv, 'concepts' => count($rows)];
    }

    /**
     * Imports a filled worksheet as verified by the pharmacist on that day. A row equal to the
     * current answers changes nothing; a changed one replaces them, and the history keeps both.
     *
     * @throws InvalidArgumentException no pharmacist, a bad or future date, or another header
     * @throws WorksheetRefused bad rows; nothing is imported
     */
    public function import(string $csv, string $verifiedBy, string $verifiedOn, int $staffUserId): ClassificationResult
    {
        $verifiedBy = trim($verifiedBy);
        if ($verifiedBy === '') {
            throw new InvalidArgumentException('--verified-by must name the pharmacist who signed the worksheet, with their registration number.');
        }
        $verifiedAt = self::signedOn($verifiedOn);

        $lines = CsvLines::split($csv);
        if (self::fields($lines[1] ?? '') !== self::HEADER) {
            throw new InvalidArgumentException('The first line must be exactly: '.implode(',', self::HEADER));
        }
        unset($lines[1]);

        $db = $this->owner();

        return $db->transaction(function () use ($db, $lines, $verifiedBy, $verifiedAt, $staffUserId): ClassificationResult {
            // One import at a time decides what is unchanged.
            $db->statement('lock table concept_classifications in share row exclusive mode');

            $versions = array_column($db->select('select id, code from rule_versions'), 'id', 'code');
            $bad = $changes = $seen = [];
            $unchanged = $blank = 0;

            foreach ($lines as $number => $line) {
                if (trim($line, ", \t") === '') {
                    continue;
                }
                $row = $this->parse($db, $line, $versions);
                if (is_string($row)) {
                    $bad[$number] = $row;

                    continue;
                }

                $key = "{$row['rule_version_id']}:{$row['concept_id']}";
                if (isset($seen[$key])) {
                    $bad[$number] = "concept {$row['concept_id']} is already on line {$seen[$key]}";

                    continue;
                }
                $seen[$key] = $number;

                if ($row['answers'] === null) {
                    $blank++;

                    continue;
                }

                $current = $db->selectOne(
                    'select * from concept_classifications where concept_id = ? and rule_version_id = ?',
                    [$row['concept_id'], $row['rule_version_id']],
                );
                if ($current !== null && self::answersOf($current) === $row['answers']) {
                    $unchanged++;
                } else {
                    $changes[] = $row;
                }
            }

            if ($bad !== []) {
                throw new WorksheetRefused($bad);
            }

            foreach ($changes as $row) {
                $values = [$row['concept_id'], $row['rule_version_id'], ...array_values($row['answers']), $verifiedBy, $verifiedAt];
                $db->insert(
                    'insert into concept_classifications
                        (concept_id, rule_version_id, medicinal, capture_level, controlled, licence_restriction, qp_supervision, verified_by, verified_at)
                     values (?, ?, ?, ?, ?, ?, ?, ?, ?)
                     on conflict (concept_id, rule_version_id) do update set
                        medicinal = excluded.medicinal, capture_level = excluded.capture_level, controlled = excluded.controlled,
                        licence_restriction = excluded.licence_restriction, qp_supervision = excluded.qp_supervision,
                        verified_by = excluded.verified_by, verified_at = excluded.verified_at',
                    $values,
                );
                $db->insert(
                    'insert into concept_classification_history
                        (concept_id, rule_version_id, medicinal, capture_level, controlled, licence_restriction, qp_supervision, verified_by, verified_at, recorded_at, recorded_by_staff_user_id)
                     values (?, ?, ?, ?, ?, ?, ?, ?, ?, now(), ?)',
                    [...$values, $staffUserId],
                );
            }

            return new ClassificationResult(classified: count($changes), unchanged: $unchanged, blank: $blank);
        });
    }

    /**
     * The row, or why it is refused. `answers` is null for a row left blank.
     *
     * @param  array<string, int>  $versions  rule version IDs by code
     * @return array{concept_id: int, rule_version_id: int, answers: ?array<string, string>}|string
     */
    private function parse(Connection $db, string $line, array $versions): array|string
    {
        $fields = self::fields($line);
        if (count($fields) !== count(self::HEADER)) {
            return 'expected '.count(self::HEADER).' fields, found '.count($fields);
        }
        $row = array_combine(self::HEADER, $fields);

        if (! isset($versions[$row['rule_version']])) {
            return "no rule version {$row['rule_version']}";
        }
        $concept = preg_match('/\A[0-9]{1,18}\z/', $row['concept_id']) === 1
            ? $db->selectOne('select id, ingredients, strength, form from concepts where id = ?', [(int) $row['concept_id']])
            : null;
        if ($concept === null) {
            return "no concept {$row['concept_id']}";
        }
        // The row must still be about the concept it was exported for: a sorted or shifted column
        // would otherwise classify the wrong medicine.
        foreach (['ingredients', 'strength', 'form'] as $column) {
            if ($row[$column] !== trim(self::cell($concept->{$column}))) {
                return "concept {$concept->id} has {$column} \"{$concept->{$column}}\", not \"{$row[$column]}\"";
            }
        }

        // Spreadsheets may capitalise "yes" and "no".
        $answers = array_map('strtolower', array_intersect_key($row, array_flip(self::ANSWERS)));
        $result = ['concept_id' => (int) $concept->id, 'rule_version_id' => (int) $versions[$row['rule_version']], 'answers' => null];
        if (implode('', $answers) === '') {
            return $result;
        }

        foreach (['medicinal', 'controlled', 'qp_supervision'] as $column) {
            if (! in_array($answers[$column], ['yes', 'no'], true)) {
                return "{$column} must be yes or no";
            }
        }
        if (! in_array($answers['capture_level'], self::CAPTURE_LEVELS, true)) {
            return 'capture_level must be one of '.implode(', ', self::CAPTURE_LEVELS);
        }
        if (! in_array($answers['licence_restriction'], self::LICENCE_RESTRICTIONS, true)) {
            return 'licence_restriction must be one of '.implode(', ', self::LICENCE_RESTRICTIONS);
        }
        if (($answers['controlled'] === 'yes') !== ($answers['capture_level'] === 'full_record')) {
            return 'a controlled medicine needs full_record, and only a controlled one takes it';
        }
        if ($answers['medicinal'] === 'no' && $answers !== ['medicinal' => 'no', 'capture_level' => 'none', 'controlled' => 'no', 'licence_restriction' => 'none', 'qp_supervision' => 'no']) {
            return 'a non-medicine takes none, no, none, no';
        }

        return ['answers' => $answers] + $result;
    }

    /** @return array<string, string> the five answers as the worksheet writes them */
    private static function answersOf(object $classification): array
    {
        $yesNo = fn (bool $value): string => $value ? 'yes' : 'no';

        return [
            'medicinal' => $yesNo($classification->medicinal),
            'capture_level' => $classification->capture_level,
            'controlled' => $yesNo($classification->controlled),
            'licence_restriction' => $classification->licence_restriction,
            'qp_supervision' => $yesNo($classification->qp_supervision),
        ];
    }

    /** The start, in Asia/Karachi, of the day the pharmacist signed. */
    private static function signedOn(string $date): string
    {
        $valid = preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        if (! $valid || $date > CarbonImmutable::now('Asia/Karachi')->toDateString()) {
            throw new InvalidArgumentException('--verified-on must be the day the pharmacist signed, as YYYY-MM-DD, and not in the future.');
        }

        return "{$date} 00:00:00+05";
    }

    /** @return list<string> */
    private static function fields(string $line): array
    {
        return array_map(fn (?string $field) => trim((string) $field), str_getcsv($line, ',', '"', ''));
    }

    /** One line, and never read by a spreadsheet as a formula: brand names come from stores too. */
    private static function cell(string $value): string
    {
        $value = (string) preg_replace('/\s+/u', ' ', $value);

        return preg_match('/^[=+\-@]/', $value) === 1 ? "'".$value : $value;
    }

    private function owner(): Connection
    {
        return $this->db->connection(StoreProvisioning::CONNECTION);
    }
}
