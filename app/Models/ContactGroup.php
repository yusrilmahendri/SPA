<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use Illuminate\Database\Eloquent\Model;

class ContactGroup extends Model
{
    use InWorkspace;

    protected $table = 'contact_groups';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = [];

    public function contacts()
    {
        return $this->belongsToMany(Contact::class, 'contact_group_members');
    }
}
