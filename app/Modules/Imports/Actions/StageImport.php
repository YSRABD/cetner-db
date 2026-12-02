<?php

namespace App\Modules\Imports\Actions;

use App\Modules\Audit\Support\AuditTrail;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Support\DataAccess;
use App\Modules\Imports\Enums\Duplicates;
use App\Modules\Imports\Enums\ImportSheet;
use App\Modules\Imports\Enums\ImportStatus;
use App\Modules\Imports\Models\Import;
use App\Modules\Imports\Support\ImportColumns;
use App\Modules\Imports\Support\ImportStager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;
use ZipArchive;

/**
 * An uploaded workbook, checked and staged (D-053): refused whole when it is not an .xlsx, holds macros, was
 * imported already, or lacks a required column with no unrecognised title that could be it; otherwise every row is
 * staged with what is wrong with it, for a reviewer to approve. Nothing of the files and registers changes here.
 *
 * Read as the uploader may (D-058): not their hidden columns and registers, a branch uploader's own branch, and no
 * new file from one who adds none. The workbook is kept while the import waits, so the uploader can say what the
 * titles it did not recognise are; it is then read again as a new import that replaces this one.
 */
final class StageImport
{
    /** Where the workbook waits (config/filesystems.php): `{import id}.xlsx`. */
    public const DISK = 'imports';

    public function handle(UploadedFile $file, Duplicates $duplicates, StaffUser $actor): Import
    {
        $path = $file->getRealPath();
        $this->ensureWorkbook($path);

        $hash = hash_file('sha256', $path);
        $previous = Import::query()->where('sha256', $hash)->whereIn('status', [ImportStatus::Pending, ImportStatus::Applying, ImportStatus::Approved])
            ->orderByDesc('uploaded_at')->first();

        if ($previous !== null) {
            throw ValidationException::withMessages(['file' => $previous->status === ImportStatus::Pending
                ? __('imports.already_pending')
                : __('imports.already_imported', ['date' => $previous->uploaded_at->setTimezone(config('hr.timezone'))->format('Y-m-d')])]);
        }

        $staged = $this->stage($path, $duplicates, $actor, []);
        $name = mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255);

        return DB::transaction(function () use ($file, $name, $duplicates, $actor, $hash, $staged) {
            $import = $this->persist($name, (int) $file->getSize(), $hash, $duplicates, $actor, $staged, [], null);
            Storage::disk(self::DISK)->putFileAs('', $file, $import->id.'.xlsx');

            AuditTrail::record('imports.uploaded', $actor, [
                'import_id' => $import->id,
                'file_name' => $import->file_name,
                'size_bytes' => $import->size_bytes,
                'sha256' => $hash,
                'duplicates' => $duplicates->value,
                'counts' => $staged['counts']['total'],
            ]);

            return $import;
        });
    }

    /**
     * Read the import again, as its uploader says its unrecognised columns are (D-058): `sheet => letter => target`,
     * a null target taking a column back. The new import replaces this one, which is cancelled.
     *
     * @param  array<string, array<string, ?string>>  $mapping
     */
    public function remap(Import $import, array $mapping, StaffUser $actor): Import
    {
        if ($import->uploaded_by !== $actor->getKey()) {
            throw new AuthorizationException(__('imports.remap_uploader_only'));
        }

        if ($import->status !== ImportStatus::Pending) {
            throw ValidationException::withMessages(['import' => __('imports.remap_only_pending')]);
        }

        $map = $this->mergeMap($import, $mapping);
        $disk = Storage::disk(self::DISK);

        if (! $disk->exists($import->id.'.xlsx')) {
            throw ValidationException::withMessages(['import' => __('imports.remap_file_gone')]);
        }

        $staged = $this->stage($disk->path($import->id.'.xlsx'), $import->duplicates, $actor, $map);

        return DB::transaction(function () use ($import, $actor, $staged, $map, $disk) {
            $old = Import::query()->lockForUpdate()->findOrFail($import->getKey());

            if ($old->status !== ImportStatus::Pending) {
                throw ValidationException::withMessages(['import' => __('imports.remap_only_pending')]);
            }

            $old->forceFill(['status' => ImportStatus::Cancelled, 'decided_by' => $actor->getKey(), 'decided_at' => now(),
                'decision_note' => __('imports.remapped_note')])->save();
            $new = $this->persist($old->file_name, $old->size_bytes, $old->sha256, $old->duplicates, $actor, $staged, $map, $old->id);
            $disk->move($old->id.'.xlsx', $new->id.'.xlsx');

            AuditTrail::record('imports.remapped', $actor, ['import_id' => $new->id, 'replaces_id' => $old->id, 'column_map' => $map,
                'counts' => $staged['counts']['total']]);

            return $new;
        });
    }

    /** The workbook kept for an import, once it is decided: not kept any longer. */
    public static function forget(Import $import): void
    {
        Storage::disk(self::DISK)->delete($import->id.'.xlsx');
    }

    /**
     * The import's map with the uploader's new readings: each column of a sheet read, each target once, none a
     * column already read by its title.
     *
     * @param  array<string, array<string, ?string>>  $mapping
     * @return array<string, array<string, string>>
     */
    private function mergeMap(Import $import, array $mapping): array
    {
        $map = $import->column_map ?? [];

        foreach ($mapping as $sheetKey => $columns) {
            $sheet = ImportSheet::from($sheetKey);
            $entry = collect($import->sheets)->firstWhere('sheet', $sheet->value);
            $label = $sheet->label();
            $letters = collect($entry['columns'] ?? [])->keyBy('letter');

            foreach ($columns as $letter => $target) {
                $column = $letters[$letter] ?? null;

                if ($target !== null && ! isset(ImportColumns::targets($sheet)[$target])) {
                    throw ValidationException::withMessages(["columns.{$sheetKey}.{$letter}" => __('validation.in', ['attribute' => $letter])]);
                }

                if ($column === null || in_array($column['status'], ['hidden', 'computed'], true)) {
                    throw ValidationException::withMessages(["columns.{$sheetKey}.{$letter}" => __('imports.remap_column_unknown', ['letter' => $letter, 'sheet' => $label])]);
                }

                if ($target === null) {
                    unset($map[$sheet->value][$letter]);

                    continue;
                }

                $map[$sheet->value][$letter] = $target;
            }

            $chosen = $map[$sheet->value] ?? [];
            $byTitle = $letters->filter(fn ($c) => $c['status'] !== 'mapped' && $c['target'] !== null && ! isset($chosen[$c['letter']]))->pluck('target')->all();

            foreach (array_count_values($chosen) as $target => $times) {
                $targetLabel = ImportColumns::targets($sheet)[$target] ?? $target;

                if ($times > 1) {
                    throw ValidationException::withMessages(["columns.{$sheetKey}" => __('imports.remap_target_twice', ['target' => $targetLabel, 'sheet' => $label])]);
                }

                if (in_array($target, $byTitle, true)) {
                    throw ValidationException::withMessages(["columns.{$sheetKey}" => __('imports.remap_target_taken', ['target' => $targetLabel, 'sheet' => $label])]);
                }
            }

            if (($map[$sheet->value] ?? []) === []) {
                unset($map[$sheet->value]);
            }
        }

        return $map;
    }

    /**
     * @param  array<string, array<string, string>>  $map
     * @return array<string, mixed> what ImportStager::stage returns
     */
    private function stage(string $path, Duplicates $duplicates, StaffUser $uploader, array $map): array
    {
        @set_time_limit(0);
        @ini_set('memory_limit', (string) config('hr.import_memory'));

        try {
            return (new ImportStager($duplicates, DataAccess::of($uploader), $uploader->hasPermission('employees.create'), $map))->stage($path);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages(['file' => __('imports.unreadable', ['reason' => class_basename($e)])]);
        }
    }

    /** @param array<string, array<string, string>> $map */
    private function persist(string $name, int $size, string $hash, Duplicates $duplicates, StaffUser $uploader, array $staged, array $map, ?string $replaces): Import
    {
        $import = new Import;
        $import->forceFill([
            'file_name' => $name,
            'size_bytes' => $size,
            'sha256' => $hash,
            'duplicates' => $duplicates,
            'status' => ImportStatus::Pending,
            'sheets' => $staged['sheets'],
            'counts' => $staged['counts'],
            'column_map' => (object) $map,
            'replaces_id' => $replaces,
            'uploaded_by' => $uploader->getKey(),
            'uploaded_at' => now(),
        ])->save();

        foreach (array_chunk($staged['rows'], 500) as $chunk) {
            DB::table('import_rows')->insert(array_map(fn (array $row) => [
                'import_id' => $import->id,
                'sheet' => $row['sheet'],
                'line' => $row['line'],
                'status' => $row['status'],
                'action' => $row['action'],
                'personal_number' => $row['personal_number'],
                'full_name' => $row['full_name'] === null ? null : mb_substr($row['full_name'], 0, 300),
                'employee_id' => $row['employee_id'],
                'record_id' => $row['record_id'],
                'cells' => json_encode($row['cells'], JSON_UNESCAPED_UNICODE),
                'values' => json_encode((object) $row['values'], JSON_UNESCAPED_UNICODE),
                'changes' => $row['changes'] === null ? null : json_encode($row['changes'], JSON_UNESCAPED_UNICODE),
                'issues' => json_encode($row['issues'], JSON_UNESCAPED_UNICODE),
            ], $chunk));
        }

        return $import;
    }

    /** An .xlsx (a zip with a workbook), without macros. */
    private function ensureWorkbook(string $path): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw ValidationException::withMessages(['file' => __('imports.not_xlsx')]);
        }

        $types = (string) $zip->getFromName('[Content_Types].xml');
        $isWorkbook = $zip->locateName('xl/workbook.xml') !== false;
        $macros = $zip->locateName('xl/vbaProject.bin') !== false || str_contains($types, 'macroEnabled') || str_contains($types, 'vbaProject');
        $zip->close();

        if (! $isWorkbook) {
            throw ValidationException::withMessages(['file' => __('imports.not_xlsx')]);
        }

        if ($macros) {
            throw ValidationException::withMessages(['file' => __('imports.has_macros')]);
        }
    }
}
