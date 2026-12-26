<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SponsorController
{
    public static function enabled(): bool
    {
        return (bool) DB::table('feature_flags')->whereName('advertisements')->value('enabled');
    }

    private function live()
    {
        return DB::table('advertisements as a')->join('advertisers as s', 's.id', '=', 'a.advertiser_id')->join('ad_placements as p', 'p.id', '=', 'a.ad_placement_id')
            ->where('s.active', true)->where('a.active', true)->where('a.starts', '<=', today()->toDateString())->where('a.ends', '>=', today()->toDateString())->whereIn('p.slot', ['articles', 'faq']);
    }

    public function home(Request $r)
    {
        $banners = [];
        if (self::enabled() && ! $r->user()) {
            foreach ($this->live()->latest('a.id')->get(['a.id', 's.name', 'p.slot']) as $banner) {
                if (isset($banners[$banner->slot])) {
                    continue;
                }
                $nonce = Str::random(40);
                Cache::put('sponsor:'.$nonce, [$banner->id, hash('sha256', $r->session()->getId())], now()->addMinutes(30));
                $banners[$banner->slot] = ['name' => $banner->name, 'nonce' => $nonce];
            }
        }

        return inertia('Welcome', ['banners' => $banners, 'contact' => config('sapa.contact'), 'plan' => DB::table('plans')->whereName('Free')->first()]);
    }

    public function banner(Request $r, string $nonce, string $kind)
    {
        abort_unless(self::enabled() && ! $r->user(), 404);
        [$id,$session] = Cache::get('sponsor:'.$nonce, [null, null]);
        abort_unless($session === hash('sha256', $r->session()->getId()), 404);
        $ad = $this->live()->where('a.id', $id)->first(['a.*']);
        abort_unless($ad, 404);
        if ($kind === 'image') {
            return Storage::disk('local')->response($ad->banner, null, ['Cache-Control' => 'private, no-store']);
        }
        abort_unless($r->isMethod('POST'), 405);
        if (Cache::add("sponsor:$nonce:$kind", true, now()->addHour())) {
            DB::table('ad_events')->insert(['advertisement_id' => $id, 'kind' => $kind, 'created_at' => now()]);
        }

        return $kind === 'click' ? response()->json(['destination' => $ad->destination]) : response()->noContent();
    }
}
