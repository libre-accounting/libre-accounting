<?php

namespace App\Listeners\Document;

use App\Events\Document\DocumentCreated as Event;
use App\Models\Common\Company;
use App\Traits\Documents;
use App\Traits\Uploads;
use Illuminate\Support\Arr;

class SettingFieldCreated
{
    use Documents, Uploads;

    /**
     * Handle the event.
     *
     * @param  $event
     * @return void
     */
    public function handle(Event $event)
    {
        $request = $event->request;
        $document = $event->document;

        if (! $request->has('setting')) {
            return;
        }

        $type = $request->get('type');
        $fields = $request->get('setting', []);

        // remove company logo
        if (Arr::exists($fields, 'company_logo') && ! Arr::has($fields['company_logo'], 'dropzone')) {
            setting()->forget('company.logo');
        }

        foreach ($fields as $key => $value) {
            if ($key == 'company_logo') {
                continue;
            }

            $real_key = $this->getDocumentSettingKey($type, $key);

            setting()->set($real_key, $value);
        }

        if ($file = $request->file('setting.company_logo')) {
            $media = $this->getMedia($file, 'settings');

            Company::find($document->company_id)->attachMedia($media, 'company.logo');

            setting()->set('company.logo', $media->id);
        }

        // Save all settings
        setting()->save();
    }
}
