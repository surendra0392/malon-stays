<?php

declare(strict_types=1);

namespace App\Services\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Validates full schema equivalence, historical migration eligibility,
 * canonical reference data, and financial invariants against the committed
 * MalonStays canonical baseline manifest.
 */
final class SchemaBaselineVerifier
{
    private const MANIFEST_RELATIVE_PATH = 'schema/baseline-v1.manifest.json';

    /**
     * @return array<string, mixed>
     */
    public function loadManifest(): array
    {
        $path = database_path(self::MANIFEST_RELATIVE_PATH);

        if (! is_file($path)) {
            throw new RuntimeException("Canonical baseline manifest not found at [{$path}].");
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * Execute full 11-point preflight verification without mutating the database.
     *
     * @return array{
     *     status: 'ready'|'already_adopted'|'interrupted_adoption'|'rejected',
     *     baseline_version: string,
     *     schema_fingerprint_sha256: string,
     *     connection_name: string,
     *     driver: string,
     *     database_name: string,
     *     errors: list<string>,
     *     warnings: list<string>,
     *     checks: array<string, mixed>,
     *     historical_migrations_found: list<string>,
     * }
     */
    public function preflight(string $connectionName): array
    {
        $manifest = $this->loadManifest();
        $baselineVersion = (string) $manifest['baseline_version'];
        $fingerprint = (string) $manifest['schema_fingerprint_sha256'];

        $errors = [];
        $warnings = [];
        $checks = [];
        $historicalFound = [];

        if (! array_key_exists($connectionName, (array) config('database.connections', []))) {
            return [
                'status' => 'rejected',
                'baseline_version' => $baselineVersion,
                'schema_fingerprint_sha256' => $fingerprint,
                'connection_name' => $connectionName,
                'driver' => 'unknown',
                'database_name' => '',
                'errors' => ["Database connection [{$connectionName}] is not configured."],
                'warnings' => [],
                'checks' => ['connection_valid' => false],
                'historical_migrations_found' => [],
            ];
        }

        $connection = DB::connection($connectionName);
        $driver = $connection->getDriverName();
        $databaseName = (string) $connection->getDatabaseName();
        $schema = Schema::connection($connectionName);

        $checks['connection_valid'] = true;
        $checks['driver'] = $driver;
        $checks['database_name'] = $databaseName;

        if (strtolower($databaseName) === 'malon_stays') {
            $errors[] = 'Refusing to target protected empty database [malon_stays].';
        }

        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            $errors[] = "Unsupported database driver [{$driver}] for baseline adoption (supported: mysql, sqlite).";
        }

        if ($errors !== []) {
            return $this->result('rejected', $baselineVersion, $fingerprint, $connectionName, $driver, $databaseName, $errors, $warnings, $checks, []);
        }

        // Check if migrations repository exists
        if (! $schema->hasTable('migrations')) {
            $errors[] = 'Database has no [migrations] table (empty/fresh database). Run `php artisan migrate` instead of baseline adoption.';

            return $this->result('rejected', $baselineVersion, $fingerprint, $connectionName, $driver, $databaseName, $errors, $warnings, $checks, []);
        }

        $recordedMigrations = array_values(
            $connection->table('migrations')
                ->orderBy('id')
                ->pluck('migration')
                ->map(static fn ($m): string => (string) $m)
                ->all()
        );
        $historicalFound = $recordedMigrations;
        $checks['recorded_migrations_count'] = count($recordedMigrations);

        $baselineNames = array_map(
            static fn (array $m): string => (string) $m['migration'],
            (array) $manifest['baseline_migrations'],
        );
        $supportedHistorical = (array) $manifest['supported_historical_migrations'];

        // Check existing adoption record
        $adoptionRow = null;
        if ($schema->hasTable('schema_baseline_adoptions')) {
            $adoptionRow = $connection->table('schema_baseline_adoptions')
                ->where('baseline_version', $baselineVersion)
                ->first();
        }

        $hasAllBaseline = array_diff($baselineNames, $recordedMigrations) === [];
        $hasNoHistorical = array_intersect($supportedHistorical, $recordedMigrations) === [];
        $hasDuplicates = count($recordedMigrations) !== count(array_unique($recordedMigrations));

        if ($hasDuplicates) {
            $errors[] = 'Duplicate entries detected in [migrations] bookkeeping table.';
        }

        $isInterrupted = $adoptionRow !== null && ((string) $adoptionRow->status) === 'in_progress';
        $isAlreadyAdopted = $hasAllBaseline && $hasNoHistorical && ! $hasDuplicates && ! $isInterrupted;

        // Schema equivalence verification (always executed, even for already-adopted or interrupted recovery)
        $schemaDiffs = $driver === 'mysql'
            ? $this->verifyMysqlSchema($connection, $databaseName, $manifest)
            : $this->verifySqliteSchema($connection, $manifest);

        $checks['schema_diffs_count'] = count($schemaDiffs);
        $checks['schema_diffs_sample'] = array_slice($schemaDiffs, 0, 20);

        if ($schemaDiffs !== []) {
            $errors[] = sprintf(
                'Schema equivalence check failed with %d discrepancy(ies): %s',
                count($schemaDiffs),
                implode('; ', array_slice($schemaDiffs, 0, 5)),
            );
        }

        // Canonical reference data verification
        $refErrors = $this->verifyReferenceData($connection, $schema, (array) ($manifest['required_reference_data'] ?? []));
        $checks['reference_data_ok'] = $refErrors === [];
        foreach ($refErrors as $re) {
            $errors[] = $re;
        }

        // Critical financial invariants
        $finErrors = $this->verifyFinancialInvariants($connection, $schema);
        $checks['financial_invariants_ok'] = $finErrors === [];
        foreach ($finErrors as $fe) {
            $errors[] = $fe;
        }

        if ($isAlreadyAdopted) {
            $checks['adoption_state'] = 'already_adopted';
            if ($errors !== []) {
                return $this->result('rejected', $baselineVersion, $fingerprint, $connectionName, $driver, $databaseName, $errors, $warnings, $checks, $historicalFound);
            }

            return $this->result('already_adopted', $baselineVersion, $fingerprint, $connectionName, $driver, $databaseName, [], $warnings, $checks, $historicalFound);
        }

        if ($isInterrupted) {
            $checks['adoption_state'] = 'interrupted_adoption';
            if ($errors !== []) {
                return $this->result('rejected', $baselineVersion, $fingerprint, $connectionName, $driver, $databaseName, $errors, $warnings, $checks, $historicalFound);
            }

            $warnings[] = 'Detected an interrupted baseline adoption record; rerun with --recover-interrupted to finalize.';

            return $this->result('interrupted_adoption', $baselineVersion, $fingerprint, $connectionName, $driver, $databaseName, [], $warnings, $checks, $historicalFound);
        }

        // Historical migration set exact match verification
        $sortedRecorded = $recordedMigrations;
        sort($sortedRecorded, SORT_STRING);
        $sortedSupported = $supportedHistorical;
        sort($sortedSupported, SORT_STRING);

        $missingHistorical = array_values(array_diff($sortedSupported, $sortedRecorded));
        $unexpectedHistorical = array_values(array_diff($sortedRecorded, $sortedSupported));

        $checks['missing_historical_count'] = count($missingHistorical);
        $checks['unexpected_historical_count'] = count($unexpectedHistorical);

        if ($missingHistorical !== []) {
            $errors[] = sprintf(
                'Database is missing %d required historical migration(s) (upgrade through archived sequence before adopting): %s',
                count($missingHistorical),
                implode(', ', array_slice($missingHistorical, 0, 5)),
            );
        }

        if ($unexpectedHistorical !== []) {
            $errors[] = sprintf(
                'Database contains %d unexpected migration record(s) not in the supported baseline lineage: %s',
                count($unexpectedHistorical),
                implode(', ', array_slice($unexpectedHistorical, 0, 5)),
            );
        }

        $checks['adoption_state'] = $errors === [] ? 'ready' : 'rejected';

        return $this->result(
            $errors === [] ? 'ready' : 'rejected',
            $baselineVersion,
            $fingerprint,
            $connectionName,
            $driver,
            $databaseName,
            $errors,
            $warnings,
            $checks,
            $historicalFound,
        );
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return list<string>
     */
    private function verifyMysqlSchema(Connection $connection, string $databaseName, array $manifest): array
    {
        $diffs = [];
        /** @var array<string, array<string, mixed>> $expectedTables */
        $expectedTables = (array) $manifest['tables'];

        $actualTables = array_map(
            static fn ($r): string => (string) $r->TABLE_NAME,
            $connection->select(
                'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = "BASE TABLE"',
                [$databaseName],
            ),
        );
        $actualTableSet = array_flip($actualTables);

        $allCols = $connection->select(
            'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ?',
            [$databaseName],
        );
        $colsByTable = [];
        foreach ($allCols as $c) {
            $colsByTable[(string) $c->TABLE_NAME][(string) $c->COLUMN_NAME] = [
                'type' => strtolower((string) $c->COLUMN_TYPE),
                'nullable' => ((string) $c->IS_NULLABLE) === 'YES',
                'default' => $c->COLUMN_DEFAULT,
                'extra' => (string) ($c->EXTRA ?? ''),
            ];
        }

        $allIdx = $connection->select(
            'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX',
            [$databaseName],
        );
        $idxByTable = [];
        foreach ($allIdx as $i) {
            $t = (string) $i->TABLE_NAME;
            $n = (string) $i->INDEX_NAME;
            if (! isset($idxByTable[$t][$n])) {
                $idxByTable[$t][$n] = ['unique' => ((int) $i->NON_UNIQUE) === 0, 'columns' => []];
            }
            $idxByTable[$t][$n]['columns'][] = $i->SUB_PART ? $i->COLUMN_NAME.'('.$i->SUB_PART.')' : (string) $i->COLUMN_NAME;
        }

        $allFks = $connection->select(
            'SELECT kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.ORDINAL_POSITION, kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME, rc.UPDATE_RULE, rc.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE kcu
             JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
               ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
              AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
              AND rc.TABLE_NAME = kcu.TABLE_NAME
             WHERE kcu.TABLE_SCHEMA = ? AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY kcu.TABLE_NAME, kcu.CONSTRAINT_NAME, kcu.ORDINAL_POSITION',
            [$databaseName],
        );
        $fksByTable = [];
        foreach ($allFks as $f) {
            $t = (string) $f->TABLE_NAME;
            $c = (string) $f->CONSTRAINT_NAME;
            if (! isset($fksByTable[$t][$c])) {
                $fksByTable[$t][$c] = [
                    'columns' => [],
                    'referenced_table' => (string) $f->REFERENCED_TABLE_NAME,
                    'referenced_columns' => [],
                    'on_delete' => strtoupper((string) $f->DELETE_RULE),
                    'on_update' => strtoupper((string) $f->UPDATE_RULE),
                ];
            }
            $fksByTable[$t][$c]['columns'][] = (string) $f->COLUMN_NAME;
            $fksByTable[$t][$c]['referenced_columns'][] = (string) $f->REFERENCED_COLUMN_NAME;
        }

        foreach ($expectedTables as $tName => $expected) {
            if (! isset($actualTableSet[$tName])) {
                $diffs[] = "Missing table [{$tName}]";

                continue;
            }

            $actualCols = $colsByTable[$tName] ?? [];
            foreach ($expected['columns'] as $cName => $expCol) {
                if (! isset($actualCols[$cName])) {
                    $diffs[] = "Missing column [{$tName}.{$cName}]";

                    continue;
                }
                $actCol = $actualCols[$cName];
                if ($actCol['type'] !== strtolower((string) $expCol['type'])) {
                    $diffs[] = "Column type mismatch [{$tName}.{$cName}]: expected {$expCol['type']}, got {$actCol['type']}";
                }
                if ($actCol['nullable'] !== (bool) $expCol['nullable']) {
                    $diffs[] = "Column nullability mismatch [{$tName}.{$cName}]";
                }
            }
            foreach (array_diff(array_keys($actualCols), array_keys($expected['columns'])) as $extraCol) {
                $diffs[] = "Unexpected extra column [{$tName}.{$extraCol}]";
            }

            $actualIdxs = $idxByTable[$tName] ?? [];
            foreach ($expected['indexes'] as $ixName => $expIx) {
                if (! isset($actualIdxs[$ixName])) {
                    $diffs[] = "Missing index [{$tName}.{$ixName}]";

                    continue;
                }
                if ($actualIdxs[$ixName]['unique'] !== (bool) $expIx['unique'] || $actualIdxs[$ixName]['columns'] !== $expIx['columns']) {
                    $diffs[] = "Index definition mismatch [{$tName}.{$ixName}]";
                }
            }

            $actualFks = $fksByTable[$tName] ?? [];
            foreach ($expected['foreign_keys'] as $fkName => $expFk) {
                if (! isset($actualFks[$fkName])) {
                    $diffs[] = "Missing foreign key [{$tName}.{$fkName}]";

                    continue;
                }
                $actFk = $actualFks[$fkName];
                if (
                    $actFk['columns'] !== $expFk['columns']
                    || $actFk['referenced_table'] !== $expFk['referenced_table']
                    || $actFk['referenced_columns'] !== $expFk['referenced_columns']
                    || $actFk['on_delete'] !== strtoupper((string) $expFk['on_delete'])
                    || $actFk['on_update'] !== strtoupper((string) $expFk['on_update'])
                ) {
                    $diffs[] = "Foreign key mismatch [{$tName}.{$fkName}]";
                }
            }
        }

        return $diffs;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return list<string>
     */
    private function verifySqliteSchema(Connection $connection, array $manifest): array
    {
        $diffs = [];
        /** @var array<string, array<string, mixed>> $expectedTables */
        $expectedTables = (array) $manifest['tables'];

        $actualTables = array_map(
            static fn ($r): string => (string) $r->name,
            $connection->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"),
        );
        $actualTableSet = array_flip($actualTables);

        foreach ($expectedTables as $tName => $expected) {
            if (! isset($actualTableSet[$tName])) {
                $diffs[] = "Missing table [{$tName}]";

                continue;
            }

            $colRows = $connection->select("PRAGMA table_xinfo(\"{$tName}\")");
            $actualCols = [];
            foreach ($colRows as $c) {
                $actualCols[(string) $c->name] = [
                    'type' => strtolower((string) $c->type),
                    'notnull' => ((int) $c->notnull) === 1,
                    'pk' => ((int) $c->pk) > 0,
                ];
            }

            foreach ($expected['columns'] as $cName => $expCol) {
                if (! isset($actualCols[$cName])) {
                    $diffs[] = "Missing column [{$tName}.{$cName}]";

                    continue;
                }
                $expectedSqliteAffinity = $this->mysqlTypeToSqliteFamily((string) $expCol['type']);
                $actualSqliteAffinity = $this->sqliteTypeFamily($actualCols[$cName]['type']);
                if ($expectedSqliteAffinity !== $actualSqliteAffinity) {
                    $diffs[] = "Column type mismatch [{$tName}.{$cName}]: expected {$expectedSqliteAffinity} ({$expCol['type']}), got {$actualCols[$cName]['type']}";
                }
                if (! $actualCols[$cName]['pk'] && $actualCols[$cName]['notnull'] === (bool) $expCol['nullable']) {
                    $diffs[] = "Column nullability mismatch [{$tName}.{$cName}]";
                }
            }

            // Semantic index check (unique flag + exact ordered column list)
            $actualIdxSigs = [];
            foreach ($connection->select("PRAGMA index_list(\"{$tName}\")") as $ix) {
                $ixName = (string) $ix->name;
                $ixCols = array_map(static fn ($r): string => (string) $r->name, $connection->select("PRAGMA index_info(\"{$ixName}\")"));
                $actualIdxSigs[(((int) $ix->unique) === 1 ? 'U:' : 'I:').implode(',', $ixCols)] = true;
            }
            foreach ($expected['indexes'] as $ixName => $expIx) {
                if ($ixName === 'PRIMARY') {
                    continue;
                }
                // Skip MySQL-only implicit FK backing indexes on SQLite
                if (! $expIx['unique'] && isset($expected['foreign_keys'][$ixName]) && $expected['foreign_keys'][$ixName]['columns'] === $expIx['columns']) {
                    continue;
                }
                $sig = ($expIx['unique'] ? 'U:' : 'I:').implode(',', (array) $expIx['columns']);
                if (! isset($actualIdxSigs[$sig])) {
                    $diffs[] = "Missing index [{$tName}.{$ixName}] ({$sig})";
                }
            }

            // Semantic FK check (target table + from/to columns + referential actions)
            $actualFkGroups = [];
            foreach ($connection->select("PRAGMA foreign_key_list(\"{$tName}\")") as $fk) {
                $id = (int) $fk->id;
                $actualFkGroups[$id]['table'] = (string) $fk->table;
                $actualFkGroups[$id]['from'][] = (string) $fk->from;
                $actualFkGroups[$id]['to'][] = (string) $fk->to;
                $actualFkGroups[$id]['on_delete'] = strtoupper((string) $fk->on_delete);
                $actualFkGroups[$id]['on_update'] = strtoupper((string) $fk->on_update);
            }
            $actualFkSigs = [];
            foreach ($actualFkGroups as $g) {
                $sig = $g['table'].':'.implode(',', $g['from']).'->'.implode(',', $g['to']).'|'.$g['on_delete'].'|'.$g['on_update'];
                $actualFkSigs[$sig] = true;
            }
            foreach ($expected['foreign_keys'] as $fkName => $expFk) {
                $sig = $expFk['referenced_table'].':'.implode(',', (array) $expFk['columns']).'->'.implode(',', (array) $expFk['referenced_columns'])
                    .'|'.strtoupper((string) $expFk['on_delete']).'|'.strtoupper((string) $expFk['on_update']);
                if (! isset($actualFkSigs[$sig])) {
                    $diffs[] = "Missing or mismatched foreign key [{$tName}.{$fkName}] ({$sig})";
                }
            }
        }

        return $diffs;
    }

    /**
     * @param  array<string, list<string>>  $requiredRefData
     * @return list<string>
     */
    private function verifyReferenceData(Connection $connection, Builder $schema, array $requiredRefData): array
    {
        $errors = [];

        if (isset($requiredRefData['cities']) && $schema->hasTable('cities')) {
            $present = $connection->table('cities')->pluck('slug')->map(static fn ($s): string => (string) $s)->all();
            $missing = array_values(array_diff($requiredRefData['cities'], $present));
            if ($missing !== []) {
                $errors[] = 'Missing canonical cities reference data: '.implode(', ', $missing);
            }
        }

        if (isset($requiredRefData['property_categories']) && $schema->hasTable('property_categories')) {
            $present = $connection->table('property_categories')->pluck('slug')->map(static fn ($s): string => (string) $s)->all();
            $missing = array_values(array_diff($requiredRefData['property_categories'], $present));
            if ($missing !== []) {
                $errors[] = 'Missing canonical property_categories reference data: '.implode(', ', $missing);
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function verifyFinancialInvariants(Connection $connection, Builder $schema): array
    {
        $errors = [];

        $nonNegativeChecks = [
            ['reservations', 'total_amount_minor'],
            ['reservation_payments', 'amount_minor'],
            ['reservation_refunds', 'amount_minor'],
            ['provider_transfers', 'amount_minor'],
        ];

        foreach ($nonNegativeChecks as [$table, $column]) {
            if ($schema->hasTable($table) && $schema->hasColumn($table, $column)) {
                $bad = $connection->table($table)->where($column, '<', 0)->count();
                if ($bad > 0) {
                    $errors[] = "Financial invariant violated: {$bad} negative [{$table}.{$column}] row(s).";
                }
            }
        }

        if ($schema->hasTable('financial_ledger_entries')) {
            $unbalanced = $connection->select(
                'SELECT journal_reference, SUM(debit_minor) AS total_debit, SUM(credit_minor) AS total_credit
                 FROM financial_ledger_entries
                 GROUP BY journal_reference
                 HAVING SUM(debit_minor) != SUM(credit_minor)'
            );
            if ($unbalanced !== []) {
                $errors[] = sprintf(
                    'Financial invariant violated: %d unbalanced ledger journal group(s).',
                    count($unbalanced),
                );
            }
        }

        return $errors;
    }

    private function mysqlTypeToSqliteFamily(string $mysqlType): string
    {
        $t = strtolower($mysqlType);
        if (str_contains($t, 'int') || $t === 'tinyint(1)') {
            return 'int';
        }
        if (str_starts_with($t, 'decimal') || str_starts_with($t, 'numeric') || str_starts_with($t, 'float') || str_starts_with($t, 'double')) {
            return 'numeric';
        }

        return 'text';
    }

    private function sqliteTypeFamily(string $sqliteType): string
    {
        $t = strtolower($sqliteType);
        if (str_contains($t, 'int') || str_contains($t, 'bool')) {
            return 'int';
        }
        if (str_contains($t, 'num') || str_contains($t, 'dec') || str_contains($t, 'real') || str_contains($t, 'floa') || str_contains($t, 'doub')) {
            return 'numeric';
        }

        return 'text';
    }

    /**
     * @param  'ready'|'already_adopted'|'interrupted_adoption'|'rejected'  $status
     * @param  list<string>  $errors
     * @param  list<string>  $warnings
     * @param  array<string, mixed>  $checks
     * @param  list<string>  $historicalFound
     * @return array{
     *     status: 'ready'|'already_adopted'|'interrupted_adoption'|'rejected',
     *     baseline_version: string,
     *     schema_fingerprint_sha256: string,
     *     connection_name: string,
     *     driver: string,
     *     database_name: string,
     *     errors: list<string>,
     *     warnings: list<string>,
     *     checks: array<string, mixed>,
     *     historical_migrations_found: list<string>,
     * }
     */
    private function result(
        string $status,
        string $baselineVersion,
        string $fingerprint,
        string $connectionName,
        string $driver,
        string $databaseName,
        array $errors,
        array $warnings,
        array $checks,
        array $historicalFound,
    ): array {
        return [
            'status' => $status,
            'baseline_version' => $baselineVersion,
            'schema_fingerprint_sha256' => $fingerprint,
            'connection_name' => $connectionName,
            'driver' => $driver,
            'database_name' => $databaseName,
            'errors' => $errors,
            'warnings' => $warnings,
            'checks' => $checks,
            'historical_migrations_found' => $historicalFound,
        ];
    }
}
