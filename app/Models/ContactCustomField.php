<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContactCustomField extends Model
{
    protected $table = 'contact_custom_fields';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = [];

    public function contact()
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }
}
