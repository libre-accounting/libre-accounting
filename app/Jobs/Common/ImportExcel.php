<?php

namespace App\Jobs\Common;

use App\Abstracts\JobShouldQueue;
use App\Jobs\Middleware\ActAsUser;
use App\Notifications\Common\ImportCompleted;
use App\Notifications\Common\ImportFailed;
use App\Utilities\Import;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Traits\Localizable;
use Throwable;

/**
 * Imports a file in one go. The jobs of the library would save it in parts and leave those before an error behind.
 */
class ImportExcel extends JobShouldQueue
{
    use Localizable;

    public $timeout = 0;

    // Another worker must not begin again while this one is still at it
    public $tries = 1;

    protected $import;

    protected $path;

    protected $disk;

    protected $user;

    protected $translation;

    protected $total_rows;

    /**
     * Create a new job instance.
     *
     * @param  $import
     * @param  $path
     * @param  $disk
     * @param  $user
     * @param  $translation
     * @param  $total_rows
     */
    public function __construct($import, $path, $disk, $user, $translation, $total_rows)
    {
        $this->import = $import;
        $this->path = $path;
        $this->disk = $disk;
        $this->user = $user;
        $this->translation = $translation;
        $this->total_rows = $total_rows;

        $this->onQueue('jobs');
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
        Import::importFile($this->import, $this->path, $this->disk);

        Storage::disk($this->disk)->delete($this->path);

        $this->user->notify(new ImportCompleted($this->translation, $this->total_rows));
    }

    public function failed(Throwable $exception): void
    {
        Storage::disk($this->disk)->delete($this->path);

        $errors = $this->withLocale($this->user->locale, fn () => Import::getErrors($exception));

        $this->user->notify(new ImportFailed($errors));
    }
}
