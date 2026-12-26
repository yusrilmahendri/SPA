<?php

namespace App\Http\Controllers;

use App\Services\PlatformMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class PlatformController
{
    private function resources(): ?array
    {
        $url = rtrim(config('sapa.gateway_url'), '/');
        $token = config('sapa.gateway_token');
        if (strlen((string) $token) < 32 || ! preg_match('~^http://127\.0\.0\.1:\d{1,5}$~D', $url)) {
            return null;
        }
        try {
            $data = Http::withoutRedirecting()->withToken($token)->timeout(2)->get($url.'/api/resources')->throw()->json();
            if (!is_array($data) || !is_int($data['rss']??null) || !is_int($data['uptime']??null) || !is_int($data['cpuMicros']??null) || min($data['rss'],$data['uptime'],$data['cpuMicros'])<0) {
                return null;
            }

            return ['RAM (MiB)' => round($data['rss'] / 1048576, 1), 'Uptime (detik)' => $data['uptime'], 'CPU pengguna (detik)' => round($data['cpuMicros'] / 1e6, 2)];
        } catch (\Throwable) {
            return null;
        }
    }

    public function index(Request $r,PlatformMetrics $metrics)
    {
        $r->validate(['period' => 'sometimes|string|in:day,week,month,custom', 'from' => 'required_if:period,custom|date_format:Y-m-d', 'to' => 'required_if:period,custom|date_format:Y-m-d|after_or_equal:from']);
        $period = $r->input('period', 'month');
        $today = CarbonImmutable::today();
        $from = match ($period) {
            'day' => $today,'week' => $today->startOfWeek(),'month' => $today->startOfMonth(),'custom' => CarbonImmutable::parse($r->from)
        };
        $to = $period === 'custom' ? CarbonImmutable::parse($r->to) : $today;
        if ($from->diffInDays($to) > 366) {
            throw ValidationException::withMessages(['to' => 'Rentang maksimal 367 hari.']);
        }
        $dates = [$from->toDateString(), $to->toDateString()];
        $range = [$from, $to->endOfDay()];
        $ads = DB::table('advertisements as a')->join('advertisers as s', 's.id', '=', 'a.advertiser_id')->join('ad_placements as p', 'p.id', '=', 'a.ad_placement_id')->select('a.id','a.active','a.destination','a.starts','a.ends','a.advertiser_id','a.ad_placement_id','s.name','s.active as sponsor_active','p.slot');
        foreach (['impression', 'click'] as $kind) {
            $ads->selectSub(DB::table('ad_events')->selectRaw('count(*)')->whereColumn('advertisement_id', 'a.id')->whereKind($kind)->whereBetween('created_at', $range), $kind);
        }

        return inertia('Platform', $metrics->summary($dates,$range)+[
            'resources' => $this->resources(), 'period' => $period, 'dates' => $dates,
            'plan' => DB::table('plans')->whereName('Free')->first(),
            'advertising' => SponsorController::enabled(), 'slots' => DB::table('ad_placements')->get(), 'sponsors' => DB::table('advertisers')->get(), 'ads' => $ads->orderByDesc('a.id')->get(),
            'tenants'=>$metrics->workspaces(),
            'people'=>$metrics->people(),
        ]);
    }

    public function update(Request $r, string $section)
    {
        $status = ['enabled' => 'required|boolean'];
        switch ($section) {
            case 'plan':
                $data = $r->validate(['workspaces' => 'required|integer|min:1|max:100'] + array_fill_keys(['contacts', 'messages', 'accounts'], 'required|integer|min:0|max:10000000'));
                DB::table('plans')->whereName('Free')->update($data);
                break;
            case 'feature':
                DB::table('feature_flags')->whereName('advertisements')->update($r->validate($status));
                break;
            case 'sponsor':
                DB::table('advertisers')->insert($r->validate(['name' => 'required|string|max:120|unique:advertisers']));
                break;
            case 'placement':
                $data=$r->validate(['id'=>'required|integer','advertiser_id'=>'required|integer|exists:advertisers,id','ad_placement_id'=>'required|integer|exists:ad_placements,id','starts'=>'required|date_format:Y-m-d','ends'=>'required|date_format:Y-m-d|after_or_equal:starts']);
                $ad=DB::table('advertisements')->whereId($data['id'])->firstOrFail();
                abort_if($ad->active,409);
                if($ad->advertiser_id!==(int)$data['advertiser_id'] && (DB::table('ad_events')->whereAdvertisementId($ad->id)->exists() || DB::table('platform_entries')->whereAdvertisementId($ad->id)->exists())){
                    throw ValidationException::withMessages(['advertiser_id'=>'Buat banner baru agar riwayat sponsor tetap sesuai.']);
                }
                unset($data['id']);
                DB::table('advertisements')->whereId($ad->id)->whereActive(false)->update($data);
                break;
            case 'campaign':
                $d = $r->validate(['advertiser_id' => 'required|integer|exists:advertisers,id', 'ad_placement_id' => 'required|integer|exists:ad_placements,id', 'destination' => 'required|string|max:1500|url:https', 'starts' => 'required|date_format:Y-m-d', 'ends' => 'required|date_format:Y-m-d|after_or_equal:starts', 'banner' => 'required|file|image|mimes:png,jpg,jpeg,webp|max:1500|dimensions:max_width=2400,max_height=1200']);
                $d['banner'] = $r->file('banner')->store('sponsors', 'local');
                abort_unless($d['banner'], 500);
                DB::table('advertisements')->insert($d);
                break;
            case 'entry':
                DB::table('platform_entries')->insert($r->validate(['advertisement_id' => 'nullable|integer|exists:advertisements,id', 'recorded_on' => 'required|date_format:Y-m-d|before_or_equal:today', 'rupiah' => 'required|integer|min:1|max:999999999999', 'reference' => 'required|string|max:100|unique:platform_entries']));
                break;
            default:
                $column = match ($section) {
                    'advertisers','advertisements' => 'active','users','workspaces' => 'enabled',default => abort(404)
                };
                $d = $r->validate(['id' => 'required|integer', 'enabled' => 'required|boolean']);
                $q = DB::table($section)->whereId($d['id']);
                if ($section === 'users') {
                    $q->where('super_admin', false)->where('id', '!=', $r->user()->id);
                }
                abort_unless($q->exists(), 403);
                $q->update($section === 'users' ? ['platform_blocked' => ! $d['enabled']] : [$column => $d['enabled']]);
        }

        return back();
    }
}
