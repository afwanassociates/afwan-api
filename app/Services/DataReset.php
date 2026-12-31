<?php

namespace App\Services;

use App\Console\Commands\ResetBusinessData;
use App\Models\PartyTransaction;
use App\Models\PassportEntry;
use App\Models\User;
use App\Support\PassportLedger;
use App\Support\PassportPricing;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PharData;
use RuntimeException;

/**
 * "Delete all data" for the super admin (Settings → Danger zone).
 *
 * The data is split into groups that can be deleted separately. Users, roles, settings,
 * countries and medical centres are never touched, so everyone can still log in.
 *
 * A reset first writes a backup (a .tar.gz with data.json and the passport scans) to the
 * private disk, then deletes the rows in one transaction (all or nothing), then removes the
 * scan files. `php artisan app:restore-data-backup <file>` puts a backup back.
 */
class DataReset
{
    /**
     * The groups, with their tables in delete order (rows that point at others first).
     *
     * @var array<string, array{label: string, description: string, tables: list<string>, scans?: bool, bills?: bool}>
     */
    public const GROUPS = [
        'passports' => [
            'label' => 'Passports & workflow',
            'description' => 'Passport entries, medical records, every workflow step, passport returns, which passports cash receipts and refunds paid for (the receipts and refunds stay), payment moves and clearances, the passport price lines on the party ledgers, the recruitment agent assignments and their groups, and the uploaded passport scans.',
            'tables' => ['cash_payment_passports', 'payment_move_lines', 'payment_moves', 'clearance_passports', 'cash_receipt_passports', 'cash_receipt_lines', 'passport_agent_assignments', 'agent_groups', 'passport_activities', 'passport_step_records', 'medical_records', 'passport_returns', 'passport_entries', 'clearances'],
            'scans' => true,
        ],
        'companies' => [
            'label' => 'Companies',
            'description' => 'Employer companies and the passport rates and return charges set for them. Passports must be deleted too.',
            'tables' => ['party_company_rates', 'companies'],
        ],
        // Only the money: parties stay, so passports keep their reference. Also part of "accounts".
        'transactions' => [
            'label' => 'Accounts transactions',
            'description' => 'Cash receipts (and which passports they paid for), payments and transfers, payment moves and clearances, owner loans and their bills, ledgers, approvals and the cash opening balance, edit requests, and the bill copies of owner loan bills and expenses. Parties, owners and passports stay.',
            'tables' => ['cash_payment_passports', 'payment_move_lines', 'payment_moves', 'clearance_passports', 'clearances', 'cash_receipt_passports', 'cash_receipt_lines', 'entry_edit_requests', 'party_transactions', 'owner_loan_bills', 'cash_receipts', 'cash_payments', 'cash_transfers'],
            'bills' => true,
        ],
        'accounts' => [
            'label' => 'Accounts',
            'description' => 'Parties (the passports\' references, agencies and persons) and owners, cash receipts, payments and transfers, owner loans, the bill copies of owner loan bills and expenses, ledgers, approvals, the cash opening balance the recruitment agents, the Malaysia agents (with their payments) and our bank accounts.',
            'tables' => ['cash_payment_passports', 'payment_move_lines', 'payment_moves', 'clearance_passports', 'clearances', 'entry_edit_requests', 'party_transactions', 'owner_loan_bills', 'cash_receipts', 'cash_payments', 'cash_transfers', 'party_company_rates', 'step_rates', 'parties', 'recruitment_agents', 'malaysia_agents', 'company_bank_accounts'],
            'bills' => true,
        ],
    ];

    /** Passport scan copies on the private disk (same folder as the server reset command). */
    public const SCAN_FOLDER = ResetBusinessData::SCAN_FOLDER;

    /**
     * Bill copies on the private disk (user, 2026-12-24): owner loan bills' and expense
     * payments' copies. They go with the accounts tables: backed up, deleted, restored.
     */
    public const BILL_FOLDERS = [OwnerLoans::FOLDER, ExpenseBillCopies::FOLDER];

    /** The exact words the super admin types to confirm. */
    public const CONFIRMATION = 'DELETE ALL DATA';

    /** Backups on the private disk (storage/app/private). */
    public const BACKUP_FOLDER = 'data-backups';

    /** Backup file names: data-backup-2026-10-25-143005.tar.gz */
    public const BACKUP_PATTERN = '/^data-backup-\d{4}-\d{2}-\d{2}-\d{6}\.tar\.gz$/';

    /**
     * Every group with its row counts (and scan files), for the page.
     *
     * @return list<array<string, mixed>>
     */
    public function summary(): array
    {
        $groups = [];

        foreach (self::GROUPS as $key => $group) {
            $tables = array_map(fn (string $table) => [
                'name' => $table,
                'rows' => DB::table($table)->count(),
            ], $group['tables']);

            $groups[] = [
                'key' => $key,
                'label' => $group['label'],
                'description' => $group['description'],
                'tables' => $tables,
                'rows' => array_sum(array_column($tables, 'rows')),
                'files' => $this->groupFiles($group),
            ];
        }

        return $groups;
    }

    /**
     * Back up, then delete the chosen groups. Refused (422) if companies or accounts are chosen without
     * passports: passports point at companies and at their reference party. "transactions" needs
     * nothing else: it keeps the parties.
     *
     * @param  list<string>  $groups
     * @return array{deleted: array<string, int>, files: int, backup: string}
     */
    public function reset(array $groups, User $user): array
    {
        $groups = array_values(array_intersect(array_keys(self::GROUPS), $groups));

        if (in_array('companies', $groups, true) && ! in_array('passports', $groups, true)) {
            throw ValidationException::withMessages([
                'groups' => 'Companies can only be deleted together with Passports & workflow, because passports belong to companies.',
            ]);
        }

        if (in_array('accounts', $groups, true) && ! in_array('passports', $groups, true)) {
            throw ValidationException::withMessages([
                'groups' => 'Accounts can only be deleted together with Passports & workflow, because a passport\'s reference is a party.',
            ]);
        }

        // Groups share tables (accounts holds every transactions table): each once, first place kept.
        $tables = array_values(array_unique(array_merge(...array_map(fn (string $key) => self::GROUPS[$key]['tables'], $groups))));
        $withScans = in_array('passports', $groups, true);
        $withCash = in_array('accounts', $groups, true) || in_array('transactions', $groups, true);
        $withBills = collect($groups)->contains(fn (string $key) => self::GROUPS[$key]['bills'] ?? false);

        $backup = $this->backup($tables, $withScans, $withCash, $groups, $user, $withBills);

        $deleted = DB::transaction(function () use ($tables, $withCash) {
            $counts = [];
            foreach ($tables as $table) {
                $counts[$table] = DB::table($table)->delete();
            }
            if ($withCash) {
                // The single settings row stays; its opening balance goes back to none.
                DB::table('cash_settings')->update(['opening_balance' => 0, 'opening_date' => null, 'updated_by' => null]);
            }

            // The ledgers went but the passports stay ("Accounts transactions" alone): put back each
            // priced passport's price line (a system line that mirrors the passport's price, not
            // money anyone entered), so the reference ledgers agree with the Payment Report again.
            if (in_array('party_transactions', $tables, true) && ! in_array('passport_entries', $tables, true)) {
                $counts['passport_price_lines_rebuilt'] = $this->rebuildPassportPriceLines();
            }

            return $counts;
        });

        // Files cannot be part of the transaction: remove them only once the rows are gone.
        $files = ($withScans ? $this->clearScans() : 0) + ($withBills ? $this->clearBills() : 0);

        Log::warning('Data reset by super admin', [
            'user_id' => $user->id,
            'groups' => $groups,
            'deleted' => $deleted,
            'files' => $files,
            'backup' => $backup,
        ]);

        return ['deleted' => $deleted, 'files' => $files, 'backup' => $backup];
    }

    /**
     * The passports' step lines on their references' ledgers (PassportLedger::sync), dated the
     * day each step was done. Returns how many lines there are.
     */
    protected function rebuildPassportPriceLines(): int
    {
        PassportEntry::query()->whereNotNull('price')->whereNull('current_return_id')->with('company')
            ->each(function (PassportEntry $passport) {
                PassportLedger::sync($passport);
            });

        return PartyTransaction::query()->whereNotNull('passport_entry_id')->count();
    }

    /**
     * The saved backups, newest first, with who made them and what they hold.
     *
     * @return list<array<string, mixed>>
     */
    public function backups(): array
    {
        $list = [];

        foreach ($this->disk()->files(self::BACKUP_FOLDER) as $path) {
            $name = basename($path);
            if (! preg_match(self::BACKUP_PATTERN, $name)) {
                continue;
            }

            $meta = $this->readMeta($this->disk()->path($path));
            $list[] = [
                'name' => $name,
                'size' => $this->disk()->size($path),
                'created_at' => $meta['created_at'] ?? null,
                'created_by' => $meta['created_by']['name'] ?? null,
                'groups' => $meta['groups'] ?? [],
                'rows' => $meta['rows'] ?? null,
                'files' => $meta['files'] ?? null,
            ];
        }

        usort($list, fn (array $a, array $b) => strcmp($b['name'], $a['name']));

        return $list;
    }

    /**
     * The full path of a backup, or null if the name is not a backup that exists.
     */
    public function backupPath(string $name): ?string
    {
        if (! preg_match(self::BACKUP_PATTERN, $name) || ! $this->disk()->exists(self::BACKUP_FOLDER.'/'.$name)) {
            return null;
        }

        return $this->disk()->path(self::BACKUP_FOLDER.'/'.$name);
    }

    public function deleteBackup(string $name): bool
    {
        return $this->backupPath($name) !== null && $this->disk()->delete(self::BACKUP_FOLDER.'/'.$name);
    }

    /**
     * Put a backup back: every table in it must be empty (so nothing is overwritten).
     *
     * @return array{restored: array<string, int>, files: int}
     */
    public function restore(string $archivePath): array
    {
        return $this->withArchive($archivePath, fn (PharData $archive, string $path) => $this->restoreFrom($archive, $path));
    }

    /**
     * @return array{restored: array<string, int>, files: int}
     */
    /**
     * Backups made before references were merged into parties (2026-11-05): every old
     * reference becomes a client party with the next ID and PT- number (after the backup's
     * and, with $maxId / $maxSequence, the database's) and its passports point to it. Old
     * clients are agencies. Every parties row gets the same columns, for one bulk insert.
     *
     * @param  array<string, list<array<string, mixed>>>  $tables
     * @return array<string, list<array<string, mixed>>>
     */
    public static function mergeReferences(array $tables, int $maxId = 0, int $maxSequence = 0): array
    {
        if (! isset($tables['references']) && ! isset($tables['parties'])) {
            return $tables;
        }

        $parties = array_map(
            fn (array $row) => $row['type'] === 'client' && ! array_key_exists('kind', $row) ? [...$row, 'kind' => 'agency'] : $row,
            $tables['parties'] ?? [],
        );

        if (isset($tables['references'])) {
            $id = max($maxId, (int) collect($parties)->max('id'));
            $sequence = max($maxSequence, (int) collect($parties)->where('type', 'client')->max('sequence'));
            $partyIds = [];

            foreach (collect($tables['references'])->sortBy('id') as $reference) {
                $partyIds[$reference['id']] = ++$id;
                $sequence++;

                $parties[] = [
                    'id' => $id,
                    'type' => 'client',
                    'kind' => $reference['type'],
                    'sequence' => $sequence,
                    'code' => 'PT-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
                    'name' => $reference['name'],
                    'mobile' => $reference['phone'] ?? null,
                    'notes' => $reference['notes'] ?? null,
                    'opening_balance' => 0,
                    'opening_balance_type' => 'receivable',
                    'is_active' => ($reference['is_active'] ?? true) && ($reference['deleted_at'] ?? null) === null,
                    'created_by' => $reference['created_by'] ?? null,
                    'created_at' => $reference['created_at'] ?? null,
                    'updated_at' => $reference['updated_at'] ?? null,
                ];
            }

            if (isset($tables['passport_entries'])) {
                $tables['passport_entries'] = array_map(
                    fn (array $row) => [...$row, 'reference_id' => $partyIds[$row['reference_id']] ?? $row['reference_id']],
                    $tables['passport_entries'],
                );
            }
            unset($tables['references']);
        }

        $columns = array_fill_keys(array_unique(array_merge(...array_map('array_keys', $parties ?: [[]]))), null);
        $tables['parties'] = array_map(fn (array $row) => [...$columns, ...$row], $parties);

        return $tables;
    }

    /**
     * Backups made before the entry number existed: number those passports by id, after the
     * highest number the backup has. Rows that have a number keep it.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function numberPassports(array $rows): array
    {
        $rows = collect($rows)->sortBy('id')->values();
        $next = (int) $rows->max('entry_no') + 1;

        return $rows->map(function (array $row) use (&$next) {
            return [...$row, 'entry_no' => $row['entry_no'] ?? $next++];
        })->all();
    }

    private function restoreFrom(PharData $archive, string $archivePath): array
    {
        $data = json_decode((string) file_get_contents($archive['data.json']->getPathname()), true, flags: JSON_THROW_ON_ERROR);

        // A backup without accounts but with old references puts them into a parties table
        // that may already have rows: those are kept, the new ones are numbered after them.
        $addedParties = isset($data['tables']['references']) && ! isset($data['tables']['parties']);
        $data['tables'] = self::mergeReferences(
            $data['tables'],
            $addedParties ? (int) DB::table('parties')->max('id') : 0,
            $addedParties ? (int) DB::table('parties')->where('type', 'client')->max('sequence') : 0,
        );

        // Parents first (the reverse of the delete order).
        $tables = array_reverse(array_keys($data['tables']));
        foreach ($tables as $table) {
            // The passport price lines a money-only reset put back (system lines, rebuilt from the
            // prices) do not count: the backup's own lines replace them.
            $rows = DB::table($table)->when($table === 'party_transactions', fn ($query) => $query->whereNull('passport_entry_id'));
            if (! ($addedParties && $table === 'parties') && $rows->exists()) {
                throw new RuntimeException("The table {$table} is not empty; restore only puts data back into empty tables.");
            }
        }

        if (isset($data['tables']['passport_entries'])) {
            $data['tables']['passport_entries'] = self::numberPassports($data['tables']['passport_entries']);
        }

        $restored = DB::transaction(function () use ($tables, $data) {
            $counts = [];
            // passport_entries and medical_records point at each other (current_medical_id), so
            // no insert order satisfies both: check keys only once everything from the (one,
            // consistent) backup is back.
            if (in_array('party_transactions', $tables, true)) {
                DB::table('party_transactions')->whereNotNull('passport_entry_id')->delete();
            }
            Schema::disableForeignKeyConstraints();
            try {
                foreach ($tables as $table) {
                    foreach (array_chunk($data['tables'][$table], 500) as $chunk) {
                        DB::table($table)->insert($chunk);
                    }
                    $counts[$table] = count($data['tables'][$table]);
                }
            } finally {
                Schema::enableForeignKeyConstraints();
            }
            if (isset($data['cash_settings'])) {
                DB::table('cash_settings')->where('id', 1)->update($data['cash_settings']);
            }
            // A backup from before receipt shares were kept: their shares as they showed then.
            if (in_array('cash_receipt_passports', $tables, true)) {
                PassportPricing::fillMissingShares();
            }
            // The passports' step lines, as their steps are now (a backup from before step lines
            // has the whole price instead).
            if (in_array('party_transactions', $tables, true)) {
                PassportLedger::syncAll();
            }

            return $counts;
        });

        $files = 0;
        $prefix = 'phar://'.$archivePath.'/scans/';
        foreach (new \RecursiveIteratorIterator($archive) as $file) {
            if (! str_starts_with($file->getPathname(), $prefix)) {
                continue;
            }
            $relative = Str::after($file->getPathname(), $prefix);
            $this->disk()->put(self::SCAN_FOLDER.'/'.$relative, (string) file_get_contents($file->getPathname()));
            $files++;
        }

        // Bill copies (backups from 2026-12-24): bills/<folder>/<file>, only into a bill folder.
        $prefix = 'phar://'.$archivePath.'/bills/';
        foreach (new \RecursiveIteratorIterator($archive) as $file) {
            if (! str_starts_with($file->getPathname(), $prefix)) {
                continue;
            }
            $relative = Str::after($file->getPathname(), $prefix);
            if (! in_array(Str::before($relative, '/'), self::BILL_FOLDERS, true) || str_contains($relative, '..')) {
                continue;
            }
            $this->disk()->put($relative, (string) file_get_contents($file->getPathname()));
            $files++;
        }

        return ['restored' => $restored, 'files' => $files];
    }

    /**
     * Write the backup and return its file name.
     *
     * @param  list<string>  $tables
     * @param  list<string>  $groups
     */
    private function backup(array $tables, bool $withScans, bool $withCash, array $groups, User $user, bool $withBills = false): string
    {
        $now = Carbon::now();
        $name = 'data-backup-'.$now->format('Y-m-d-His').'.tar.gz';
        $staging = storage_path('app/data-backup-staging-'.Str::random(8));
        // Built under a random name, then moved into place: PHP's Phar caches archives by
        // path, so reusing a path in the same process would read a stale copy.
        $tar = storage_path('app/data-backup-'.Str::random(12).'.tar');

        $this->disk()->makeDirectory(self::BACKUP_FOLDER);
        mkdir($staging, 0700, true);

        try {
            $data = ['tables' => []];
            $rows = 0;
            foreach ($tables as $table) {
                $data['tables'][$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
                $rows += count($data['tables'][$table]);
            }
            if ($withCash) {
                $data['cash_settings'] = (array) DB::table('cash_settings')->where('id', 1)
                    ->first(['opening_balance', 'opening_date', 'updated_by']);
            }

            $files = 0;
            if ($withScans) {
                foreach ($this->disk()->allFiles(self::SCAN_FOLDER) as $path) {
                    $target = $staging.'/scans/'.Str::after($path, self::SCAN_FOLDER.'/');
                    @mkdir(dirname($target), 0700, true);
                    copy($this->disk()->path($path), $target);
                    $files++;
                }
            }
            if ($withBills) {
                foreach ($this->billFiles() as $path) {
                    $target = $staging.'/bills/'.$path;
                    @mkdir(dirname($target), 0700, true);
                    copy($this->disk()->path($path), $target);
                    $files++;
                }
            }

            $data['meta'] = [
                'created_at' => $now->toIso8601String(),
                'created_by' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
                'groups' => $groups,
                'rows' => $rows,
                'files' => $files,
            ];
            file_put_contents($staging.'/data.json', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            file_put_contents($staging.'/meta.json', json_encode($data['meta'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            $archive = new PharData($tar);
            $archive->buildFromDirectory($staging);
            $archive->compress(\Phar::GZ);
            unset($archive);
            rename($tar.'.gz', $this->disk()->path(self::BACKUP_FOLDER.'/'.$name));
        } finally {
            $this->removeDirectory($staging);
            foreach ([$tar, $tar.'.gz'] as $leftover) {
                if (file_exists($leftover)) {
                    \Phar::unlinkArchive($leftover);
                }
            }
        }

        if (! $this->disk()->exists(self::BACKUP_FOLDER.'/'.$name)) {
            throw new RuntimeException('The backup could not be written, so nothing was deleted.');
        }

        return $name;
    }

    /**
     * @return array<string, mixed>
     */
    private function readMeta(string $path): array
    {
        try {
            return $this->withArchive(
                $path,
                fn (PharData $archive) => json_decode((string) file_get_contents($archive['meta.json']->getPathname()), true) ?: [],
            );
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Open a backup through a private temporary copy: PHP's Phar caches archives by path for
     * the whole process, so opening the original twice could read an older file of that name.
     *
     * @template T
     *
     * @param  callable(PharData, string): T  $read  gets the archive and the path it was opened at
     * @return T
     */
    private function withArchive(string $path, callable $read): mixed
    {
        $copy = storage_path('app/data-backup-read-'.Str::random(12).'.tar.gz');
        copy($path, $copy);

        $archive = new PharData($copy);

        try {
            return $read($archive, $copy);
        } finally {
            // Release the archive first: Phar will not drop an archive that is still open.
            unset($archive);
            try {
                \Phar::unlinkArchive($copy);
            } catch (\Throwable) {
                // Already gone from Phar's cache; the plain delete below is enough.
            }
            if (file_exists($copy)) {
                unlink($copy);
            }
        }
    }

    /**
     * Delete every scan file, keeping the (empty) folder. Returns how many were deleted.
     */
    private function clearScans(): int
    {
        $files = $this->disk()->allFiles(self::SCAN_FOLDER);
        $this->disk()->delete($files);
        foreach ($this->disk()->directories(self::SCAN_FOLDER) as $directory) {
            $this->disk()->deleteDirectory($directory);
        }
        $this->disk()->makeDirectory(self::SCAN_FOLDER);

        return count($files);
    }

    /**
     * A group's files for the page: passport scans and/or bill copies; null when it has none.
     *
     * @param  array{scans?: bool, bills?: bool}  $group
     */
    private function groupFiles(array $group): ?int
    {
        $scans = $group['scans'] ?? false;
        $bills = $group['bills'] ?? false;
        if (! $scans && ! $bills) {
            return null;
        }

        return ($scans ? count($this->disk()->allFiles(self::SCAN_FOLDER)) : 0) + ($bills ? count($this->billFiles()) : 0);
    }

    /**
     * Every bill copy on the disk.
     *
     * @return list<string>
     */
    private function billFiles(): array
    {
        return array_values(array_merge(...array_map(fn (string $folder) => $this->disk()->allFiles($folder), self::BILL_FOLDERS)));
    }

    /**
     * Delete every bill copy (the folders stay); returns how many.
     */
    private function clearBills(): int
    {
        $files = $this->billFiles();
        $this->disk()->delete($files);
        foreach (self::BILL_FOLDERS as $folder) {
            foreach ($this->disk()->directories($folder) as $directory) {
                $this->disk()->deleteDirectory($directory);
            }
        }

        return count($files);
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    private function disk(): Filesystem
    {
        return Storage::disk(PassportScanService::DISK);
    }
}
