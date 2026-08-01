<?php

/**
 * Build a scoped PDPA patient data export package (CSV + README zip).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Singapore\Pdpa\Export;

use InvalidArgumentException;
use JsonException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Singapore\Pdpa\Access\RequestRepository;
use OpenEMR\Singapore\Support\DbRow;
use RuntimeException;
use ZipArchive;

final readonly class ExportBuilder
{
    private RequestRepository $requestRepository;

    public function __construct(?RequestRepository $requestRepository = null)
    {
        $this->requestRepository = $requestRepository ?? new RequestRepository();
    }

    /**
     * Build an export package for a patient.
     *
     * When $requestId is set, the request must exist, match pid when set on the
     * request, and have identity_verified = 1; otherwise InvalidArgumentException.
     *
     * @return array{
     *   export_id: int,
     *   path: string,
     *   sha256: string,
     *   manifest: array{
     *     sections: list<string>,
     *     included: list<string>,
     *     excluded: list<string>,
     *     skipped: list<string>,
     *     row_counts: array<string, int>,
     *     generated_at: string,
     *     pid: int,
     *     request_id: int|null
     *   }
     * }
     */
    public function build(int $pid, ?int $requestId, int $userId): array
    {
        if ($pid < 1) {
            throw new InvalidArgumentException('pid must be a positive integer');
        }
        if ($userId < 0) {
            throw new InvalidArgumentException('userId must be a non-negative integer');
        }
        if ($requestId !== null && $requestId < 1) {
            throw new InvalidArgumentException('requestId must be a positive integer when provided');
        }

        if ($requestId !== null) {
            $this->assertRequestAllowsExport($requestId, $pid);
        }

        $baseDir = $this->ensureStorageDir();
        $workDir = $baseDir . DIRECTORY_SEPARATOR . 'work_' . bin2hex(random_bytes(8));
        if (!mkdir($workDir, 0700, true) && !is_dir($workDir)) {
            throw new RuntimeException('Could not create export work directory');
        }

        $pendingZip = $baseDir . DIRECTORY_SEPARATOR . 'pending_' . bin2hex(random_bytes(8)) . '.zip';
        $exportId = 0;

        try {
            $rowCounts = [];
            $included = [];
            $skipped = [];
            $sections = ExportManifest::defaultSections();

            foreach ($sections as $section) {
                $result = $this->writeSectionCsv($workDir, $section, $pid);
                if ($result['written']) {
                    $included[] = $section;
                    $rowCounts[$section] = $result['rows'];
                } else {
                    $skipped[] = $section;
                    $rowCounts[$section] = 0;
                }
            }

            $excluded = ExportManifest::defaultExclusions();
            $generatedAt = date('Y-m-d H:i:s');
            $this->writeReadme($workDir, $pid, $requestId, $included, $excluded, $skipped, $rowCounts, $generatedAt);

            $this->zipDirectory($workDir, $pendingZip);
            $sha256 = hash_file('sha256', $pendingZip);
            if ($sha256 === false) {
                throw new RuntimeException('Could not compute package sha256');
            }

            $manifest = [
                'sections' => $sections,
                'included' => $included,
                'excluded' => $excluded,
                'skipped' => $skipped,
                'row_counts' => $rowCounts,
                'generated_at' => $generatedAt,
                'pid' => $pid,
                'request_id' => $requestId,
            ];
            $manifestJson = json_encode($manifest, JSON_THROW_ON_ERROR);

            $exportId = (int) QueryUtils::sqlInsert(
                'INSERT INTO `sg_pdpa_export` ('
                . '`pid`, `request_id`, `created_by`, `created_at`, `manifest_json`, `storage_path`, `sha256`'
                . ') VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    $pid,
                    $requestId,
                    $userId,
                    $generatedAt,
                    $manifestJson,
                    '',
                    $sha256,
                ]
            );

            if ($exportId < 1) {
                throw new RuntimeException('Failed to insert sg_pdpa_export row');
            }

            $finalName = 'export_' . $exportId . '.zip';
            $finalPath = $baseDir . DIRECTORY_SEPARATOR . $finalName;
            if (!rename($pendingZip, $finalPath)) {
                throw new RuntimeException('Could not finalize export package path');
            }
            $pendingZip = '';

            $relativePath = 'documents/sg_pdpa/' . $finalName;
            QueryUtils::sqlStatementThrowException(
                'UPDATE `sg_pdpa_export` SET `storage_path` = ? WHERE `id` = ?',
                [$relativePath, $exportId]
            );

            if ($requestId !== null) {
                QueryUtils::sqlStatementThrowException(
                    'UPDATE `sg_pdpa_request` SET `export_id` = ? WHERE `id` = ?',
                    [$exportId, $requestId]
                );
            }

            return [
                'export_id' => $exportId,
                'path' => $finalPath,
                'sha256' => $sha256,
                'manifest' => $manifest,
            ];
        } catch (SqlQueryException | RuntimeException | InvalidArgumentException | JsonException $e) {
            if (is_file($pendingZip)) {
                @unlink($pendingZip);
            }
            if ($exportId > 0) {
                $orphan = $baseDir . DIRECTORY_SEPARATOR . 'export_' . $exportId . '.zip';
                if (is_file($orphan)) {
                    @unlink($orphan);
                }
            }
            throw $e;
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $exportId): ?array
    {
        if ($exportId < 1) {
            throw new InvalidArgumentException('export_id must be a positive integer');
        }

        return DbRow::one(QueryUtils::querySingleRow(
            'SELECT `id`, `pid`, `request_id`, `created_by`, `created_at`,'
            . ' `manifest_json`, `storage_path`, `sha256`'
            . ' FROM `sg_pdpa_export` WHERE `id` = ?',
            [$exportId]
        ));
    }

    /**
     * Resolve absolute filesystem path for a stored export row.
     *
     * @param array<string, mixed> $exportRow
     */
    public function resolveAbsolutePath(array $exportRow): string
    {
        $storagePath = trim(DbRow::str($exportRow['storage_path'] ?? null));
        if ($storagePath === '') {
            throw new RuntimeException('Export has no storage path');
        }

        if ($this->isAbsolutePath($storagePath)) {
            return $storagePath;
        }

        $siteDir = rtrim(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'), "/\\");
        if ($siteDir === '') {
            throw new RuntimeException('OE_SITE_DIR is not configured');
        }

        return $siteDir . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $storagePath);
    }

    /**
     * Recent exports for a patient (newest first).
     *
     * @return list<array<string, mixed>>
     */
    public function listForPatient(int $pid, int $limit = 20): array
    {
        if ($pid < 1) {
            throw new InvalidArgumentException('pid must be a positive integer');
        }
        $limit = max(1, min(100, $limit));

        return DbRow::many(QueryUtils::fetchRecords(
            'SELECT `id`, `pid`, `request_id`, `created_by`, `created_at`, `storage_path`, `sha256`'
            . ' FROM `sg_pdpa_export`'
            . ' WHERE `pid` = ?'
            . ' ORDER BY `id` DESC'
            . ' LIMIT ' . $limit,
            [$pid]
        ));
    }

    private function assertRequestAllowsExport(int $requestId, int $pid): void
    {
        $request = $this->requestRepository->find($requestId);
        if ($request === null) {
            throw new InvalidArgumentException('Request not found');
        }

        $requestPid = $request['pid'] ?? null;
        if ($requestPid !== null && $requestPid !== '' && DbRow::int($requestPid) !== $pid) {
            throw new InvalidArgumentException('Request patient does not match export pid');
        }

        if (DbRow::int($request['identity_verified'] ?? null) !== 1) {
            throw new InvalidArgumentException(
                'Identity must be verified on the access request before generating an export'
            );
        }
    }

    private function ensureStorageDir(): string
    {
        $siteDir = rtrim(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'), "/\\");
        if ($siteDir === '') {
            throw new RuntimeException('OE_SITE_DIR is not configured');
        }

        $dir = $siteDir . DIRECTORY_SEPARATOR . 'documents' . DIRECTORY_SEPARATOR . 'sg_pdpa';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create documents/sg_pdpa storage directory');
        }

        $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents(
                $htaccess,
                "# Deny direct web access to PDPA export packages\n"
                . "Require all denied\n"
                . "<IfModule !mod_authz_core.c>\n"
                . "  Order deny,allow\n"
                . "  Deny from all\n"
                . "</IfModule>\n"
            );
        }

        return $dir;
    }

    /**
     * @return array{written: bool, rows: int}
     */
    private function writeSectionCsv(string $workDir, string $section, int $pid): array
    {
        return match ($section) {
            'demographics' => $this->writeDemographics($workDir, $pid),
            'consent_events' => $this->writeConsentEvents($workDir, $pid),
            'encounters' => $this->writeEncounters($workDir, $pid),
            'sg_receipts' => $this->writeReceipts($workDir, $pid),
            'allergies' => $this->writeListsSection($workDir, $pid, 'allergy', 'allergies.csv'),
            'medications' => $this->writeListsSection($workDir, $pid, 'medication', 'medications.csv'),
            'problems' => $this->writeListsSection($workDir, $pid, 'medical_problem', 'problems.csv'),
            default => ['written' => false, 'rows' => 0],
        };
    }

    /**
     * @return array{written: bool, rows: int}
     */
    private function writeDemographics(string $workDir, int $pid): array
    {
        $preferred = [
            'pid', 'fname', 'mname', 'lname', 'DOB', 'sex', 'status',
            'phone_home', 'phone_cell', 'phone_biz', 'email',
            'street', 'city', 'state', 'postal_code', 'country_code',
            'ss', 'drivers_license', 'pubpid', 'date',
            'sg_id_type', 'sg_id_number', 'sg_id_validated',
        ];

        try {
            $available = QueryUtils::listTableFields('patient_data');
        } catch (SqlQueryException) {
            return ['written' => false, 'rows' => 0];
        }

        $columns = [];
        foreach ($preferred as $col) {
            if (in_array($col, $available, true)) {
                $columns[] = $col;
            }
        }
        if ($columns === []) {
            return ['written' => false, 'rows' => 0];
        }

        $select = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $columns));
        $rows = QueryUtils::fetchRecords(
            'SELECT ' . $select . ' FROM `patient_data` WHERE `pid` = ?',
            [$pid]
        );

        return $this->writeCsvFile($workDir . DIRECTORY_SEPARATOR . 'demographics.csv', $columns, $rows);
    }

    /**
     * @return array{written: bool, rows: int}
     */
    private function writeConsentEvents(string $workDir, int $pid): array
    {
        if (!$this->tableExists('sg_pdpa_consent_event')) {
            return ['written' => false, 'rows' => 0];
        }

        $columns = [
            'id', 'pid', 'purpose_code', 'action', 'policy_id', 'policy_version',
            'channel', 'captured_by', 'captured_at', 'notes', 'source',
        ];
        $rows = QueryUtils::fetchRecords(
            'SELECT `id`, `pid`, `purpose_code`, `action`, `policy_id`, `policy_version`,'
            . ' `channel`, `captured_by`, `captured_at`, `notes`, `source`'
            . ' FROM `sg_pdpa_consent_event`'
            . ' WHERE `pid` = ?'
            . ' ORDER BY `captured_at` ASC, `id` ASC',
            [$pid]
        );

        return $this->writeCsvFile($workDir . DIRECTORY_SEPARATOR . 'consent_events.csv', $columns, $rows);
    }

    /**
     * @return array{written: bool, rows: int}
     */
    private function writeEncounters(string $workDir, int $pid): array
    {
        if (!$this->tableExists('form_encounter')) {
            return ['written' => false, 'rows' => 0];
        }

        $columns = [
            'encounter', 'date', 'reason', 'provider_id', 'provider_name', 'facility_id', 'pc_catid',
        ];
        $rows = QueryUtils::fetchRecords(
            'SELECT fe.`encounter`, fe.`date`, fe.`reason`, fe.`provider_id`,'
            . ' TRIM(CONCAT(COALESCE(u.`fname`, \'\'), \' \', COALESCE(u.`lname`, \'\'))) AS `provider_name`,'
            . ' fe.`facility_id`, fe.`pc_catid`'
            . ' FROM `form_encounter` fe'
            . ' LEFT JOIN `users` u ON u.`id` = fe.`provider_id`'
            . ' WHERE fe.`pid` = ?'
            . ' ORDER BY fe.`date` DESC, fe.`encounter` DESC',
            [$pid]
        );

        return $this->writeCsvFile($workDir . DIRECTORY_SEPARATOR . 'encounters.csv', $columns, $rows);
    }

    /**
     * @return array{written: bool, rows: int}
     */
    private function writeReceipts(string $workDir, int $pid): array
    {
        if (!$this->tableExists('sg_receipt')) {
            return ['written' => false, 'rows' => 0];
        }

        $columns = [
            'id', 'receipt_no', 'encounter', 'payment_id', 'issued_at',
            'gst_rate', 'gst_amount', 'subtotal', 'total', 'payment_method',
        ];
        $rows = QueryUtils::fetchRecords(
            'SELECT `id`, `receipt_no`, `encounter`, `payment_id`, `issued_at`,'
            . ' `gst_rate`, `gst_amount`, `subtotal`, `total`, `payment_method`'
            . ' FROM `sg_receipt`'
            . ' WHERE `pid` = ?'
            . ' ORDER BY `issued_at` DESC, `id` DESC',
            [$pid]
        );

        return $this->writeCsvFile($workDir . DIRECTORY_SEPARATOR . 'sg_receipts.csv', $columns, $rows);
    }

    /**
     * @return array{written: bool, rows: int}
     */
    private function writeListsSection(string $workDir, int $pid, string $listType, string $filename): array
    {
        if (!$this->tableExists('lists')) {
            return ['written' => false, 'rows' => 0];
        }

        $columns = [
            'id', 'type', 'title', 'begdate', 'enddate', 'diagnosis', 'reaction', 'comments', 'activity',
        ];
        $rows = QueryUtils::fetchRecords(
            'SELECT `id`, `type`, `title`, `begdate`, `enddate`, `diagnosis`, `reaction`, `comments`, `activity`'
            . ' FROM `lists`'
            . ' WHERE `pid` = ? AND `type` = ?'
            . ' ORDER BY `begdate` DESC, `id` DESC',
            [$pid, $listType]
        );

        return $this->writeCsvFile($workDir . DIRECTORY_SEPARATOR . $filename, $columns, $rows);
    }

    /**
     * @param list<string> $columns
     * @param list<array<string, mixed>>|list<array<mixed>>|array<mixed> $rows
     * @return array{written: bool, rows: int}
     */
    private function writeCsvFile(string $path, array $columns, array $rows): array
    {
        $typedRows = DbRow::many($rows);
        $fh = fopen($path, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Could not write CSV: ' . basename($path));
        }

        try {
            // UTF-8 BOM for spreadsheet compatibility
            fwrite($fh, "\xEF\xBB\xBF");
            fputcsv($fh, $columns);
            foreach ($typedRows as $row) {
                $line = [];
                foreach ($columns as $col) {
                    $value = $row[$col] ?? null;
                    if ($value === null) {
                        $line[] = '';
                    } elseif (is_bool($value)) {
                        $line[] = $value ? '1' : '0';
                    } elseif (is_scalar($value)) {
                        $line[] = DbRow::str($value);
                    } else {
                        $line[] = json_encode($value, JSON_THROW_ON_ERROR);
                    }
                }
                fputcsv($fh, $line);
            }
        } finally {
            fclose($fh);
        }

        return ['written' => true, 'rows' => count($typedRows)];
    }

    /**
     * @param list<string> $included
     * @param list<string> $excluded
     * @param list<string> $skipped
     * @param array<string, int> $rowCounts
     */
    private function writeReadme(
        string $workDir,
        int $pid,
        ?int $requestId,
        array $included,
        array $excluded,
        array $skipped,
        array $rowCounts,
        string $generatedAt
    ): void {
        $labels = ExportManifest::sectionLabels();
        $lines = [
            'OpenEMR-SG PDPA patient data export package',
            '==========================================',
            '',
            'Generated at: ' . $generatedAt,
            'Patient ID (pid): ' . $pid,
            'Access request ID: ' . ($requestId !== null ? (string) $requestId : '(none — ad-hoc export)'),
            '',
            'INCLUDED SECTIONS',
            '-----------------',
        ];

        if ($included === []) {
            $lines[] = '(none)';
        } else {
            foreach ($included as $section) {
                $label = $labels[$section] ?? $section;
                $count = $rowCounts[$section] ?? 0;
                $lines[] = '- ' . $section . ' (' . $count . ' row(s)): ' . $label;
            }
        }

        $lines[] = '';
        $lines[] = 'SKIPPED SECTIONS (missing table or unavailable)';
        $lines[] = '-----------------------------------------------';
        if ($skipped === []) {
            $lines[] = '(none)';
        } else {
            foreach ($skipped as $section) {
                $lines[] = '- ' . $section;
            }
        }

        $lines[] = '';
        $lines[] = 'NOT INCLUDED (Phase 2 scope exclusions)';
        $lines[] = '--------------------------------------';
        foreach ($excluded as $item) {
            $lines[] = '- ' . $item;
        }

        $lines[] = '';
        $lines[] = 'Notes';
        $lines[] = '-----';
        $lines[] = '- Package format: ZIP of CSV files (UTF-8 with BOM) plus this README.';
        $lines[] = '- Integrity: sha256 of the zip is stored in sg_pdpa_export.sha256.';
        $lines[] = '- This package supports your PDPA access process; it is not a legal compliance certificate.';
        $lines[] = '- Download only via authenticated OpenEMR export UI (not public web URLs).';
        $lines[] = '';

        $path = $workDir . DIRECTORY_SEPARATOR . 'README.txt';
        if (file_put_contents($path, implode("\n", $lines)) === false) {
            throw new RuntimeException('Could not write README.txt');
        }
    }

    private function zipDirectory(string $workDir, string $zipPath): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ZipArchive extension is required for PDPA export packages');
        }

        $zip = new ZipArchive();
        $opened = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($opened !== true) {
            throw new RuntimeException('Could not create export zip archive');
        }

        try {
            $entries = scandir($workDir);
            if ($entries === false) {
                throw new RuntimeException('Could not read export work directory');
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $full = $workDir . DIRECTORY_SEPARATOR . $entry;
                if (!is_file($full)) {
                    continue;
                }
                if (!$zip->addFile($full, $entry)) {
                    throw new RuntimeException('Could not add file to export zip: ' . $entry);
                }
            }
        } finally {
            $zip->close();
        }

        if (!is_file($zipPath) || filesize($zipPath) === 0) {
            throw new RuntimeException('Export zip was not created or is empty');
        }
    }

    private function tableExists(string $table): bool
    {
        if ($table === '' || str_contains($table, '`') || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return false;
        }

        try {
            $rows = QueryUtils::fetchRecordsNoLog(
                'SELECT 1 AS `ok` FROM `information_schema`.`tables`'
                . ' WHERE `table_schema` = DATABASE() AND `table_name` = ? LIMIT 1',
                [$table]
            );
            return $rows !== [];
        } catch (SqlQueryException) {
            return false;
        }
    }

    private function isAbsolutePath(string $path): bool
    {
        if ($path === '') {
            return false;
        }
        // Windows drive letter or UNC, or Unix root
        if ($path[0] === '/' || $path[0] === '\\') {
            return true;
        }
        return (bool) preg_match('/^[A-Za-z]:[\\\\\\/]/', $path);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($full)) {
                $this->removeDirectory($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($dir);
    }
}
