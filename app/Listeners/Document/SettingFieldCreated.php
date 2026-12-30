<?php

namespace App\Listeners\Document;

use App\Events\Document\DocumentCreated;
use App\Events\Document\DocumentUpdated;
use App\Models\Common\Company;
use App\Traits\Uploads;
use Illuminate\Support\Arr;

class SettingFieldCreated
{
    use Uploads;

    /**
     * Save the company logo of the invoice form.
     *
     * @param  $event
     * @return void
     */
    public function handle(DocumentCreated|DocumentUpdated $event)
    {
        $request = $event->request;

        // Nothing from the address, since links come here too, such as the one that duplicates
        $posted = $request->post();

        if ($file = $request->file('setting.company_logo')) {
            $media = $this->getMedia($file, 'settings');

            Company::find($event->document->company_id)->attachMedia($media, 'company.logo');

            setting(['company.logo' => $media->id])->save();
        } elseif (Arr::has($posted, 'setting.company_logo') && ! Arr::get($posted, 'setting.company_logo')) {
            // Removed on the form. A logo that stays comes with its details
            setting()->forget('company.logo');
            setting()->save();
        }
    }
}
