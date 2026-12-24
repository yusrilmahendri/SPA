<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContactConsent extends Model
{
    protected $table = 'contact_consents';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = ['consent' => 'boolean'];

    public function contact()
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }
}
