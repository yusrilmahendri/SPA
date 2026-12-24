<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContactGroup extends Model
{
    protected $table = 'contact_groups';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = [];

    public function contacts()
    {
        return $this->belongsToMany(Contact::class, 'contact_group_members');
    }
}
