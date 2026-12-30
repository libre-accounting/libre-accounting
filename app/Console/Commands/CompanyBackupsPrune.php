<?php

namespace App\Console\Commands;

use App\Models\Common\CompanyBackup;
use App\Models\Common\Media;
use App\Utilities\Date;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class CompanyBackupsPrune extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'company-backups:prune';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete old company backups and exports, except the newest backup of each company';

    /**
     * Execute the console command.
     *
     * @return void
     */
    public function handle()
    {
        $days = (int) config('company_backups.retention_days');

        if ($days < 1) {
            $this->info('Backups and exports are kept for good.');

            return;
        }

        $newest = CompanyBackup::exports()
            ->where('status', CompanyBackup::STATUS_COMPLETED)
            ->whereNotNull('media_id')
            ->groupBy('company_id')
            ->selectRaw('MAX(media_id) as media_id')
            ->pluck('media_id');

        // Only backups and exports are saved in a folder with this name
        $old = Media::withoutGlobalScopes()
            ->where('directory', 'like', '%/exports')
            ->where('created_at', '<', Date::now()->subDays($days))
            ->whereNotIn('id', $newest)
            ->lazyById();

        foreach ($old as $media) {
            try {
                DB::transaction(function () use ($media) {
                    CompanyBackup::exports()->where('media_id', $media->id)->delete();

                    // Together with the file
                    $media->forceDelete();
                });
            } catch (Throwable $e) {
                // The others can still be deleted
                report($e);
            }
        }

        $this->info('Old backups and exports deleted!');
    }
}
