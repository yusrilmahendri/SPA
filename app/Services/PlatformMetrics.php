<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

final class PlatformMetrics
{
    public function queue(array $range): array
    {
        $connection=config('queue.connections.'.config('queue.default'));
        $metrics=[];
        if (($connection['driver']??null)==='database') {
            $jobs=DB::connection($connection['connection']??null)->table($connection['table']);
            $timestamp=now()->timestamp;
            $ready=(clone $jobs)->whereNull('reserved_at')->where('available_at','<=',$timestamp);
            $oldest=(clone $ready)->min('available_at');
            $metrics=[
                'Siap diproses'=>$ready->count(),
                'Terjadwal / tertunda'=>(clone $jobs)->whereNull('reserved_at')->where('available_at','>',$timestamp)->count(),
                'Direservasi worker'=>(clone $jobs)->whereNotNull('reserved_at')->count(),
                'Tunggu terlama (detik)'=>$oldest===null?null:$timestamp-$oldest,
            ];
        }else{
            $metrics['Antrean database']=null;
        }
        $failed=config('queue.failed');
        if(in_array($failed['driver'],['database','database-uuids'],true)){
            $failures=DB::connection($failed['database'])->table($failed['table']);
            $metrics['Gagal tersimpan']=(clone $failures)->count();
            $metrics['Gagal dalam periode']=$failures->whereBetween('failed_at',$range)->count();
        }else{
            $metrics['Gagal tersimpan']=null;
        }
        return $metrics;
    }

    public function workspaces()
    {
        $query = DB::table('workspaces as w')->select('w.id','w.name','w.enabled','w.internal');
        foreach(['accounts'=>'whatsapp_accounts','contacts'=>'contacts'] as $key=>$table){
            $query->selectSub(DB::table($table)->selectRaw('count(*)')->whereColumn('workspace_id','w.id')->whereNull('deleted_at'),$key);
        }
        $query->selectSub(DB::table('workspace_users')->selectRaw('count(*)')->whereColumn('workspace_id','w.id'),'members')
            ->selectSub(DB::table('usage_records')->select('messages')->whereColumn('workspace_id','w.id')->where('period',now()->startOfMonth()->toDateString()),'messages');
        return $query->orderByDesc('w.id')->paginate(20,['*'],'spacesPage')->withQueryString();
    }

    public function people()
    {
        return DB::table('users as u')->select('u.id','u.email','u.super_admin','u.platform_blocked','u.enabled','u.email_verified_at','u.last_active_at')
            ->selectSub(DB::table('workspace_users')->selectRaw('count(*)')->whereColumn('user_id','u.id')->whereRole('owner'),'owned')
            ->orderByDesc('u.id')->paginate(20,['*'],'usersPage')->withQueryString();
    }

    public function summary(array $dates,array $range):array
    {
        $users=DB::table('users')->where('super_admin',false);
        $new=(clone $users)->whereBetween('created_at',$range);
        $active=DB::table('user_days')->join('users','user_id','=','users.id')->where('users.super_admin',false)
            ->whereBetween('day',$dates)->distinct()->count('user_id');
        $growth=(clone $new)->selectRaw('date(created_at) as day, count(*) as total')->groupByRaw('date(created_at)')->orderBy('day')->pluck('total','day');
        $delivery=DB::table('broadcast_recipients')->whereBetween('created_at',$range)->selectRaw('status,count(*) as total')->groupBy('status')->pluck('total','status');
        $ledger=DB::table('platform_entries')->whereBetween('recorded_on',$dates);
        $total=fn($q)=>$q->selectRaw('sum(rupiah) as amount')->first()->amount;
        $stats=[
            'Pengguna baru'=>$new->count(),
            'Pengguna aktif'=>$active,
            'Workspace baru'=>DB::table('workspaces')->whereBetween('created_at',$range)->count(),
            'Pesan dibuat'=>$delivery->sum(),
            'Pendapatan sponsor (Rp)'=>$total((clone $ledger)->whereNotNull('advertisement_id')),
            'Biaya operasional (Rp)'=>$total((clone $ledger)->whereNull('advertisement_id')),
        ];
        $accounts=DB::table('whatsapp_accounts')->whereNull('deleted_at');
        $snapshot=[
            'Total pengguna'=>$users->count(),
            'Pengguna diblokir platform'=>(clone $users)->wherePlatformBlocked(true)->count(),
            'Workspace'=>DB::table('workspaces')->count(),
            'Workspace aktif'=>DB::table('workspaces')->whereEnabled(true)->count(),
            'WhatsApp terhubung'=>(clone $accounts)->whereConnected(true)->whereNull('disconnected_at')->count(),
            'Total pesan'=>DB::table('broadcast_recipients')->count(),
            'Akun dalam kuota'=>$accounts->count(),
            'Kontak dalam kuota'=>DB::table('contacts')->whereNull('deleted_at')->count(),
            'Pesan terpakai bulan ini'=>(int)DB::table('usage_records')->where('period',now()->startOfMonth()->toDateString())->sum('messages'),
        ];
        return compact('stats','snapshot','growth','delivery')+['queue'=>$this->queue($range)];
    }
}
