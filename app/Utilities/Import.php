<?php

namespace App\Utilities;

use App\Abstracts\Import as AbstractsImport;
use App\Abstracts\ImportMultipleSheets;
use App\Jobs\Auth\NotifyUser;
use App\Notifications\Common\ImportCompleted;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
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

            self::checkRows($class, $file);

            if ($should_queue) {
                self::importQueue($class, $file, $translation);
            } else {
                $class->import($file);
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
    protected static function importQueue($class, $file, string $translation): void
    {
        $rows = $class->toArray($file);

        $total_rows = 0;

        if (! empty($rows[0])) {
            $total_rows = count($rows[0]);
        } else if (! empty($sheets = $class->sheets())) {
            $total_rows = count($rows[array_keys($sheets)[0]]);
        }

        $class->queue($file)->allOnQueue('jobs')->chain([
            new NotifyUser(user(), new ImportCompleted($translation, $total_rows))
        ]);
    }

    /**
     * Refuse a file with more rows than the library reads, as it leaves out the rest without a word.
     *
     * @param AbstractsImport|ImportMultipleSheets $class
     */
    protected static function checkRows($class, UploadedFile $file): void
    {
        $sheets = $class instanceof WithMultipleSheets ? $class->sheets() : null;

        $reader = IOFactory::createReader(FileTypeDetector::detect($file));

        foreach ($reader->listWorksheetInfo($file->getRealPath()) as $index => $info) {
            $import = $sheets ? ($sheets[$info['worksheetName']] ?? $sheets[$index] ?? null) : $class;

            if (! $import instanceof WithLimit || $info['totalRows'] <= $import->limit()) {
                continue;
            }

            $last_row = self::getLastRow($reader, $file, $info['worksheetName'], $info['totalRows']);

            if ($last_row > $import->limit()) {
                throw new Exception(trans('messages.error.import_rows', [
                    'sheet' => e($info['worksheetName']),
                    'rows'  => $last_row - 1,
                    'limit' => $import->limit() - 1,
                ]));
            }
        }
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

        foreach ($e->failures() as $failure) {
            $message = trans('messages.error.import_column', [
                'message'   => collect($failure->errors())->first(),
                'column'    => $failure->attribute(),
                'line'      => $failure->row(),
            ]);

            flash($message)->error()->important();
        }

        return '';
    }
}
