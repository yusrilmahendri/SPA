<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;

trait InWorkspace
{
    public static function bootInWorkspace(): void
    {
        static::addGlobalScope('workspace', fn ($q) => $q->where($q->qualifyColumn('workspace_id'), Tenant::id()));
        static::saving(function ($model) {
            if ($model->exists) {
                abort_unless((int) $model->getRawOriginal('workspace_id') === Tenant::id(), 403);
            }
            $model->workspace_id = Tenant::id();
        });
        static::deleting(fn ($model) => abort_unless((int) $model->workspace_id === Tenant::id(), 403));
    }

    public function save(array $options = [])
    {
        $key = match ($this->getTable()) {
            'contacts' => 'contacts','whatsapp_accounts' => 'accounts',default => null
        };
        if ($key && (! $this->exists || ($this->getRawOriginal('deleted_at') && ! $this->deleted_at))) {
            return DB::transaction(function () use ($options, $key) {
                Quota::lock();
                Quota::check($key);

                return parent::save($options);
            });
        }

        return parent::save($options);
    }
}
