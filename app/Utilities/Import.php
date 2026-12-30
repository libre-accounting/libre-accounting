<?php

namespace App\Utilities;

use App\Abstracts\Import as AbstractsImport;
use App\Abstracts\ImportMultipleSheets;
use App\Jobs\Common\ImportExcel;
use Exception;
use GeneaLabs\LaravelModelCaching\Cache\ModelCacheRepository;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\WithLimit;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Filters\ChunkReadFilter;
use Maatwebsite\Excel\Helpers\FileTypeDetector;
use Maatwebsite\Excel\Validators\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use Throwable;

class Import
{
    /**
     * Import the excel file or catch errors
     *
     * @param AbstractsImport|ImportMultipleSheets $class
     *
     * @return array
     */
    public static function fromExcel($class, Request $request, string $translation): array
    {
        $success = true;

        try {
            $should_queue = should_queue();

            $file = $request->file('import');

            $total_rows = self::countRows($class, $file);

            if ($should_queue) {
                self::importQueue($class, $file, $translation, $total_rows);
            } else {
                self::importFile($class, $file);
            }

            $message = trans(
                'messages.success.' . ($should_queue ? 'import_queued' : 'imported'),
                ['type' => $translation]
            );
        } catch (Throwable $e) {
            report($e);

            $message = self::flashFailures($e);

            $success = false;
        }

        return [
            'success'   => $success,
            'error'     => ! $success,
            'data'      => null,
            'message'   => $message,
        ];
    }

    /**
     * Import the excel file
     *
     * @param AbstractsImport|ImportMultipleSheets $class
     */
    protected static function importQueue($class, UploadedFile $file, string $translation, int $total_rows): void
    {
        $disk = config('excel.temporary_files.remote_disk') ?? 'temp';

        $path = config('excel.temporary_files.remote_prefix') . Str::random(40) . '.' . $file->getClientOriginalExtension();

        $file->storeAs('', $path, $disk);

        dispatch(new ImportExcel($class, $path, $disk, user(), $translation, $total_rows));
    }

    /**
     * Import all of the file or nothing, as the sheets before an error would keep the numbers that the corrected file needs.
     *
     * @param AbstractsImport|ImportMultipleSheets $class
     */
    public static function importFile($class, UploadedFile|string $file, ?string $disk = null): void
    {
        try {
            DB::transaction(fn () => $class->import($file, $disk));
        } catch (Throwable $e) {
            // A cache that outlives the process would still find the rows that were rolled back
            ModelCacheRepository::make()->invalidateAll();

            throw $e;
        }
    }

    /**
     * Get the number of rows in the main sheet, and refuse a file that has a sheet with more rows than the library reads,
     * as it leaves out the rest without a word.
     *
     * @param AbstractsImport|ImportMultipleSheets $class
     */
    protected static function countRows($class, UploadedFile $file): int
    {
        $sheets = $class instanceof WithMultipleSheets ? $class->sheets() : null;

        $reader = IOFactory::createReader(FileTypeDetector::detect($file));

        $rows = [];

        foreach ($reader->listWorksheetInfo($file->getRealPath()) as $index => $info) {
            $key = $sheets && isset($sheets[$info['worksheetName']]) ? $info['worksheetName'] : $index;

            $import = $sheets ? ($sheets[$key] ?? null) : $class;

            if (! $import instanceof WithLimit) {
                continue;
            }

            // The first row has the headings
            $rows[$key] = self::getLastRow($reader, $file, $info['worksheetName'], $info['totalRows']) - 1;

            if ($rows[$key] >= $import->limit()) {
                throw new Exception(trans('messages.error.import_rows', [
                    'sheet' => e($info['worksheetName']),
                    'rows'  => $rows[$key],
                    'limit' => $import->limit() - 1,
                ]));
            }
        }

        return $sheets ? ($rows[array_key_first($sheets)] ?? 0) : array_sum($rows);
    }

    /**
     * Get the last row with a value, as rows that only have a format can follow it.
     */
    protected static function getLastRow(IReader $reader, UploadedFile $file, string $sheet, int $last_row): int
    {
        $reader->setReadDataOnly(true)->setReadEmptyCells(false)->setLoadSheetsOnly($sheet);

        // From the end and in parts, since a list that is much too long wouldn't fit in the memory
        for ($size = 1000; ; $size *= 2) {
            $first_row = max(1, $last_row - $size + 1);

            $reader->setReadFilter(new ChunkReadFilter(0, $first_row, $size, $sheet));

            $found = $reader->load($file->getRealPath())->getSheetByName($sheet)->getHighestDataRow();

            if ($found >= $first_row) {
                return $found;
            }

            $last_row = $first_row - 1;
        }
    }

    protected static function flashFailures(Throwable $e): string
    {
        if (! $e instanceof ValidationException) {
            return $e->getMessage();
        }

        foreach (self::getErrors($e) as $error) {
            flash($error)->error()->important();
        }

        return '';
    }

    /**
     * Get the reasons why an import failed, in the words for the user.
     */
    public static function getErrors(Throwable $e): array
    {
        if (! $e instanceof ValidationException) {
            return [$e->getMessage()];
        }

        return array_map(fn ($failure) => trans('messages.error.import_column', [
            'message'   => collect($failure->errors())->first(),
            'column'    => $failure->attribute(),
            'line'      => $failure->row(),
        ]), $e->failures());
    }
}
