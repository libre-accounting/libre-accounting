<?php

namespace App\Jobs\Common;

use App\Abstracts\Job;
use App\Interfaces\Job\HasOwner;
use App\Interfaces\Job\HasSource;
use App\Interfaces\Job\ShouldCreate;
use App\Jobs\Auth\CreateUser;
use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Common\Contact;
use Illuminate\Support\Str;

class CreateContact extends Job implements HasOwner, HasSource, ShouldCreate
{
    public function handle(): Contact
    {
        \DB::transaction(function () {
            $this->model = new Contact($this->request->all());

            if ($this->request->get('create_user', 'false') === 'true') {
                $this->model->user_id = $this->createUser()->id;
            }

            $this->model->save();

            // Upload logo
            if ($this->request->file('logo')) {
                $media = $this->getMedia($this->request->file('logo'), Str::plural($this->model->type));

                $this->model->attachMedia($media, 'logo');
            }
        });

        return $this->model;
    }

    public function createUser(): User
    {
        // Check if user exist
        if ($user = User::where('email', $this->request['email'])->first()) {
            $message = trans('messages.error.customer', ['name' => $user->name]);

            throw new \Exception($message);
        }

        $customer_role_id = Role::all()->filter(function ($role) {
            return $role->hasPermission('read-client-portal');
        })->pluck('id')->first();

        // Not the whole request, which could set a password or give more rights
        return $this->dispatch(new CreateUser($this->request->only(['name', 'email', 'enabled', 'created_from', 'created_by']) + [
            // The portal login starts in the customer's invoice language, if set
            'locale' => $this->request['language'] ?: setting('default.locale', 'en-GB'),
            'roles' => $customer_role_id,
            'companies' => [$this->request['company_id']],
        ]));
    }
}
