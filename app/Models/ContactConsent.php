<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use Illuminate\Database\Eloquent\Model;

class ContactConsent extends Model
{
    use InWorkspace;

    protected $table = 'contact_consents';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = ['consent' => 'boolean'];

    public function contact()
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }
}
