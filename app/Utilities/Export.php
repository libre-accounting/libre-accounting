<?php

namespace App\Utilities;

use App\Jobs\Common\CreateMediableForExport;
use App\Jobs\Common\ExportExcel;
use Illuminate\Support\Str;
use Throwable;

class Export
{
    /**
     * Export the excel file or catch errors
     *
     * @param $class
     * @param $translation
     * @param $extension
     *
     * @return mixed
     */
    public static function toExcel($class, $translation, $extension = 'xlsx')
    {
        // The model cache keeps the result of every query in memory, which is too much for thousands of lines
        config(['laravel-model-caching.enabled' => false]);

        try {
            // On a queue, the next export of the same second would replace the file before its user gets it
            $file_name = Str::filename($translation) . '-' . (should_queue() ? uniqid() : time()) . '.' . $extension;

            if (should_queue()) {
                $disk = 'temp';

                if (config('excel.temporary_files.remote_disk') !== null) {
                    $disk = config('excel.temporary_files.remote_disk');
                    $file_name = config('excel.temporary_files.remote_prefix') . $file_name;
                }

                dispatch(new ExportExcel($class, $file_name, $disk, user(), request()->input()))->chain([
                    new CreateMediableForExport(user(), $file_name, $translation),
                ]);

                $message = trans('messages.success.export_queued', ['type' => $translation]);

                flash($message)->success();

                return back();
            } else {
                return $class->download($file_name);
            }
        } catch (Throwable $e) {
            flash($e->getMessage())->error()->important();

            return back();
        }
    }
}
