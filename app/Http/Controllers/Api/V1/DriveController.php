<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DriveController
{
    public function sync(Request $request, Vehicle $vehicle)
    {
        Gate::authorize('update', $vehicle);
        $d = $request->validate([
            'add' => 'present|array|max:100', 'delete' => 'present|array|max:100', 'delete.*' => 'required|uuid',
            'add.*' => 'array:id,label,type,date,minutes,value,path,driver,peak,score',
            'add.*.id' => 'required|uuid|distinct', 'add.*.label' => 'required|string|max:500',
            'add.*.type' => 'required|in:expense,budget,driver,price,trip',
            'add.*.value' => 'required|numeric|min:0|max:999999999.99',
            'add.*.peak' => 'nullable|numeric|between:0,300', 'add.*.score' => 'nullable|integer|between:0,100', 'add.*.driver' => 'nullable|string|max:80',
            'add.*.minutes' => 'required|integer|min:0|max:10080',
            'add.*.date' => 'required|date|before:tomorrow',
            'add.*.path' => 'present|array|max:184', 'add.*.path.*' => 'integer|between:0,100',
        ]);

        return DB::transaction(function () use ($vehicle, $d) {
            Vehicle::lockForUpdate()->findOrFail($vehicle->id);
            $rows = DB::table('drive_entries')->where('vehicle_id', $vehicle->id);
            foreach (array_unique($d['delete']) as $id) {
                DB::table('drive_entries')->updateOrInsert(['vehicle_id' => $vehicle->id, 'entry_id' => $id], ['kind' => null, 'payload' => null, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach ($d['add'] as $e) {
                if ((clone $rows)->where('entry_id', $e['id'])->exists()) {
                    continue;
                }
                if (($e['type'] !== 'driver' && $e['value'] <= 0) || ! array_is_list($e['path']) || count($e['path']) % 2 !== 0 || ($e['type'] === 'trip' && $e['minutes'] < 1)) {
                    throw ValidationException::withMessages(['add' => 'Invalid drive entry']);
                }
                $e['value'] = (float) $e['value'];
                $e['minutes'] = (int) $e['minutes'];
                if (isset($e['score'])) {
                    $e['score'] = (int) $e['score'];
                }
                if (isset($e['peak'])) {
                    $e['peak'] = (float) $e['peak'];
                }
                $e['path'] = array_map('intval', $e['path']);
                $date = Carbon::parse($e['date'])->utc();
                DB::table('drive_entries')->insert(['entry_id' => $e['id'], 'kind' => $e['type'], 'vehicle_id' => $vehicle->id, 'occurred_at' => $date->format('Y-m-d H:i:s.u'), 'payload' => json_encode($e, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
            }
            $active = (clone $rows)->whereNotNull('kind')->orderByDesc('occurred_at')->orderByDesc('entry_id')->get();
            $budgets = $active->where('kind', 'budget')->skip(1)->pluck('entry_id');
            if ($budgets->isNotEmpty()) {
                (clone $rows)->whereIn('entry_id', $budgets)->update(['kind' => null, 'payload' => null, 'updated_at' => now()]);
            }

            return ApiResponse::success(['entries' => $active->whereNotIn('entry_id', $budgets)->map(fn ($r) => json_decode($r->payload, true))->values()]);
        });
    }

    public function receipt(Request $request, Vehicle $vehicle, VehicleMaintenanceRecord $record)
    {
        Gate::authorize('update', $vehicle);
        abort_unless($record->vehicle_id === $vehicle->id, 404);
        $row = DB::table('drive_receipts')->where('record_id', $record->id);
        if ($request->isMethod('get')) {
            $data = $row->value('encrypted');

            return ApiResponse::success(['content' => $data ? Crypt::decryptString($data) : null]);
        }
        $request->validate(['file' => 'required|file|mimetypes:application/pdf,image/png,image/jpeg|max:8192']);
        $file = $request->file('file');
        $row->updateOrInsert(['record_id' => $record->id], ['encrypted' => Crypt::encryptString(base64_encode($file->get())), 'created_at' => now(), 'updated_at' => now()]);

        return ApiResponse::success(['saved' => true]);
    }

    public function support(Request $request)
    {
        $user = $request->user()->id;
        if ($request->isMethod('post')) {
            $data = $request->validate(['topic' => 'required|string|max:80', 'body' => 'required|string|max:2000']);
            DB::table('drive_support')->insert($data + ['id' => (string) Str::ulid(), 'user_id' => $user, 'created_at' => now(), 'updated_at' => now()]);
        }

        return ApiResponse::success(['tickets' => DB::table('drive_support')->where('user_id', $user)->orderByDesc('id')->limit(50)->get(['id', 'topic', 'body', 'reply', 'created_at'])]);
    }

    public function referrals(Request $request)
    {
        $user = $request->user()->id;
        DB::table('drive_invites')->insertOrIgnore(['user_id' => $user, 'code' => Str::upper(Str::random(12)), 'created_at' => now(), 'updated_at' => now()]);
        $mine = DB::table('drive_invites')->where('user_id', $user);
        if ($request->isMethod('post')) {
            $code = $request->validate(['code' => 'required|string|size:12'])['code'];
            $from = DB::table('drive_invites')->where('code', Str::upper($code))->value('user_id');
            abort_unless($from && $from !== $user, 422);
            abort_unless((clone $mine)->whereNull('referred_by')->update(['referred_by' => $from, 'updated_at' => now()]) === 1, 409);
        }

        return ApiResponse::success(['code' => $mine->value('code'), 'used' => $mine->value('referred_by') !== null, 'count' => DB::table('drive_invites')->where('referred_by', $user)->count()]);
    }
}
