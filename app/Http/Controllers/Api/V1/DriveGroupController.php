<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Vehicle;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class DriveGroupController
{
    private function membership(string $group, string $user)
    {
        return DB::table('drive_members')->where('group_id', $group)->where('user_id', $user);
    }

    private function enroll(string $group, string $user): void
    {
        DB::table('drive_members')->insertOrIgnore(['group_id' => $group, 'user_id' => $user, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function groups()
    {
        return DB::table('drive_groups')->where(function ($q) {
            $q->whereNull('vehicle_id')->orWhereIn('vehicle_id', Vehicle::select('id'));
        });
    }

    public function index(Request $request)
    {
        $user = $request->user()->id;
        $mine = DB::table('drive_members')->where('user_id', $user)->pluck('group_id');
        $groups = $this->groups()->where(fn ($q) => $q->whereIn('id', $mine)->orWhere('private', false))->orderByDesc('id')->get();

        return ApiResponse::success(['groups' => $groups->map(fn ($g) => ['id' => $g->id, 'name' => $g->name, 'joined' => $mine->contains($g->id), 'family' => $g->vehicle_id !== null, 'private' => (bool) $g->private])]);
    }

    public function create(Request $request)
    {
        $d = $request->validate(['name' => 'required|string|max:80', 'private' => 'required|boolean', 'vehicle' => 'nullable|ulid']);
        $car = $d['vehicle'] ?? null;
        if ($car) {
            Gate::authorize('update', Vehicle::findOrFail($car));
        }
        $user = $request->user()->id;
        $id = (string) Str::ulid();
        DB::transaction(function () use ($id, $d, $car, $user) {
            DB::table('drive_groups')->insert(['id' => $id, 'name' => $d['name'], 'owner_id' => $user, 'private' => $car !== null || $d['private'], 'vehicle_id' => $car, 'invite' => Str::upper(Str::random(16)), 'created_at' => now(), 'updated_at' => now()]);
            $this->enroll($id, $user);
        });

        return ApiResponse::success(['id' => $id], 201);
    }

    public function join(Request $request)
    {
        $d = $request->validate(['code' => 'required_without:id|nullable|string|size:16', 'id' => 'required_without:code|nullable|ulid']);

        return DB::transaction(function () use ($d, $request) {
            $group = $this->groups()->when(isset($d['code']), fn ($q) => $q->where('invite', Str::upper($d['code'])), fn ($q) => $q->where('id', $d['id'])->where('private', false))->lockForUpdate()->first();
            abort_unless($group, 404);
            $this->enroll($group->id, $request->user()->id);

            return ApiResponse::success(['id' => $group->id]);
        });
    }

    public function show(Request $request, string $group)
    {
        $user = $request->user()->id;
        $g = $this->groups()->where('id', $group)->first();
        abort_unless($g && $this->membership($group, $user)->exists(), 404);
        $owner = $g->owner_id === $user;
        $posts = DB::table('drive_posts as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('p.group_id', $group)->whereNull('u.deleted_at');
        $members = DB::table('drive_members as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.group_id', $group)->whereNull('u.deleted_at')->get(['u.name', 'u.id', 'm.scores']);
        $days = (int) $request->input('days', 30);
        abort_unless(in_array($days, [1, 7, 30]), 422);
        $counts = (clone $posts)->where('p.created_at', '>=', now()->subDays($days))->groupBy('p.user_id')->selectRaw('p.user_id, count(*) as total')->pluck('total', 'p.user_id');
        $scores = [];
        $shared = $members->where('scores', true)->pluck('id');
        if ($shared->isNotEmpty()) {
            $trips = DB::table('drive_entries as e')->join('vehicles as v', 'v.id', '=', 'e.vehicle_id')
                ->whereNull('v.deleted_at')->whereIn('v.user_id', $shared)->where('e.kind', 'trip')
                ->whereBetween('e.occurred_at', [now()->utc()->subDays($days)->format('Y-m-d H:i:s.u'), now()->utc()->format('Y-m-d H:i:s.u')])
                ->select(['v.user_id', 'e.payload'])->cursor();
            $totals = [];
            $samples = [];
            foreach ($trips as $trip) {
                $score = json_decode($trip->payload)->score ?? null;
                if (! is_int($score)) {
                    continue;
                }
                $uid = $trip->user_id;
                $totals[$uid] = ($totals[$uid] ?? 0) + $score;
                $samples[$uid] = ($samples[$uid] ?? 0) + 1;
            }
            foreach ($totals as $uid => $total) {
                $scores[$uid] = (int) round($total / $samples[$uid]);
            }
        }
        $family = null;
        if ($g->vehicle_id) {
            $car = Vehicle::findOrFail($g->vehicle_id);
            $entries = DB::table('drive_entries')->where('vehicle_id', $car->id)->whereIn('kind', ['expense', 'trip'])->where('occurred_at', '>=', now()->startOfMonth())->get();
            $sum = fn ($kind) => $entries->where('kind', $kind)->sum(fn ($e) => json_decode($e->payload)->value);
            $family = ['name' => "$car->brand $car->model $car->year", 'distance' => $sum('trip'), 'expenses' => $sum('expense') + $car->maintenanceRecords()->where('currency', 'EGP')->where('service_date', '>=', now()->startOfMonth())->sum('amount')];
        }

        return ApiResponse::success(['name' => $g->name, 'family' => $family, 'owner' => $owner, 'code' => $owner ? $g->invite : null,
            'shareScores' => $shared->contains($user), 'members' => $members->map(fn ($m) => ['score' => $scores[$m->id] ?? null, 'name' => $m->name, 'id' => $owner && $user !== $m->id ? $m->id : null, 'count' => $counts[$m->id] ?? 0])->sortByDesc('count')->sortByDesc(fn ($m) => $m['score'] ?? -1)->values(),
            'posts' => $posts->orderByDesc('p.id')->limit(100)->get(['p.id', 'p.body', 'p.created_at', 'u.name', 'p.user_id'])->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'body' => $p->body, 'date' => $p->created_at, 'canDelete' => $owner || $p->user_id === $user])]);
    }

    public function action(Request $request, string $group)
    {
        $d = $request->validate(['action' => 'required|in:post,remove,leave,rotate,delete,close,scores', 'share' => 'required_if:action,scores|boolean', 'body' => 'required_if:action,post|string|max:1200', 'post' => 'required_if:action,delete|integer', 'member' => 'required_if:action,remove|ulid']);
        $user = $request->user()->id;

        return DB::transaction(function () use ($group, $d, $user) {
            $g = $this->groups()->where('id', $group)->lockForUpdate()->first();
            abort_unless($g && $this->membership($group, $user)->exists(), 404);
            $owner = $user === $g->owner_id;
            switch ($d['action']) {
                case 'scores': $this->membership($group, $user)->update(['scores' => $d['share']]);
                    break;
                case 'post':DB::table('drive_posts')->insert(['body' => $d['body'], 'user_id' => $user, 'group_id' => $group, 'created_at' => now(), 'updated_at' => now()]);
                    break;
                case 'delete':abort_unless(DB::table('drive_posts')->where('group_id', $group)->where('id', $d['post'])->when(! $owner, fn ($q) => $q->where('user_id', $user))->delete() === 1, 404);
                    break;
                case 'leave':abort_if($owner, 409);
                    $this->membership($group, $user)->delete();
                    break;
                case 'close':abort_unless($owner, 403);
                    DB::table('drive_groups')->where('id', $group)->delete();
                    break;
                case 'remove':abort_unless($owner && $d['member'] !== $user, 403);
                    $this->membership($group, $d['member'])->delete();
                    // Revoke the old invitation too.
                case 'rotate':abort_unless($owner, 403);
                    DB::table('drive_groups')->where('id', $group)->update(['invite' => Str::upper(Str::random(16))]);
                    break;
            }

            return ApiResponse::success(['ok' => true]);
        });
    }
}
