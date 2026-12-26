<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use Illuminate\Database\Eloquent\Model;

class ContactCustomField extends Model
{
    use InWorkspace;

    protected $table = 'contact_custom_fields';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = [];

    public function contact()
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }
}
