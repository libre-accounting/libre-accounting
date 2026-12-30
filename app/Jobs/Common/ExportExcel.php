<?php

namespace App\Jobs\Common;

use App\Abstracts\JobShouldQueue;
use App\Jobs\Middleware\ActAsUser;
use App\Notifications\Common\ExportFailed;
use GeneaLabs\LaravelModelCaching\Facades\ModelCache;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Helpers\FileTypeDetector;
use Throwable;

/**
 * Writes an export in one go. The jobs of the library would carry every row, and those carry their documents.
 */
class ExportExcel extends JobShouldQueue
{
    public $timeout = 0;

    protected $export;

    protected $file_name;

    protected $disk;

    protected $user;

    protected $input;

    /**
     * Create a new job instance.
     *
     * @param  $export
     * @param  $file_name
     * @param  $disk
     * @param  $user
     * @param  $input  of the page, whose search, order and number choose the rows of an export without ids
     */
    public function __construct($export, $file_name, $disk, $user, $input)
    {
        $this->export = $export;
        $this->file_name = $file_name;
        $this->disk = $disk;
        $this->user = $user;
        $this->input = $input;

        $this->onQueue('exports');
    }

    public function middleware(): array
    {
        return [new ActAsUser($this->user)];
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        request()->replace($this->input);

        try {
            $content = ModelCache::runDisabled(
                fn () => $this->export->raw(FileTypeDetector::detectStrict($this->file_name))
            );
        } finally {
            request()->replace([]);
        }

        Storage::disk($this->disk)->put($this->file_name, $content);
    }

    public function failed(Throwable $exception): void
    {
        $this->user->notify(new ExportFailed($exception->getMessage()));
    }
}
