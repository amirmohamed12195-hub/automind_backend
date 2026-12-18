<?php

namespace App\Console\Commands;

use App\Models\VehicleModel;
use App\Models\VehicleModelGeneration;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class ImportVehiclePng extends Command
{
    protected $signature = 'automind:import-vehicle-png {manifest} {--apply : Publish the verified files} {--public-images : Use the public images directory on shared hosting} {--replace : Allow a new image for an already imported identical year range}';

    protected $description = 'Validate reviewed, licensed vehicle cutouts. Dry run unless --apply is supplied.';

    public function handle(): int
    {
        $manifest = realpath($this->argument('manifest'));
        if (! $manifest || ! is_file($manifest)) {
            $this->error('Manifest missing.');

            return self::FAILURE;
        }
        $line = 0;
        try {
            $rows = json_decode(file_get_contents($manifest), true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($rows) || ! array_is_list($rows) || ! $rows) {
                throw new RuntimeException('Expected a nonempty list.');
            }
            $seen = [];
            $verified = [];
            foreach ($rows as $row) {
                $line++;
                $d = Validator::make($row, [
                    'make' => 'required|string|max:160', 'model' => 'required|string|max:160',
                    'start' => 'required|integer|min:1886|max:'.(date('Y') + 1),
                    'end' => 'required|integer|gte:start|max:'.(date('Y') + 1),
                    'file' => ['required', 'regex:/\A[a-zA-Z0-9_-]+\.png\z/'],
                    'source' => 'required|url:https|max:2048', 'license' => 'required|string|max:120',
                    'license_url' => 'nullable|url:https|max:2048', 'credit' => 'required|string|max:2048', 'approved' => 'accepted',
                ])->validate();
                $model = VehicleModel::where('active', true)->where('code', $d['model'])->whereHas('make', fn ($q) => $q->where('active', true)->where('code', $d['make']))->sole();
                $start = (int) $d['start'];
                $end = (int) $d['end'];
                if ($start < ($model->start_year ?? 1886) || $end > ($model->end_year ?? 9999)) {
                    throw new RuntimeException('Review the model year range first.');
                }
                for ($y = $start; $y <= $end; $y++) {
                    if (isset($seen[$model->id][$y])) {
                        throw new RuntimeException('Overlapping ranges in manifest.');
                    }
                    $seen[$model->id][$y] = true;
                }
                $code = "reviewed-png-$start-$end";
                $file = dirname($manifest).DIRECTORY_SEPARATOR.$d['file'];
                if (! is_file($file) || is_link($file) || filesize($file) > config('automind.vehicle_catalog_images.max_bytes')) {
                    throw new RuntimeException('Missing or oversized PNG.');
                }
                $bytes = file_get_contents($file);
                [$width,$height] = $this->inspectPng($bytes);
                $hash = hash('sha256', $bytes);
                $this->checkRange($model, $start, $end, $code, $hash);
                $verified[] = compact('model', 'start', 'end', 'code', 'file', 'width', 'height', 'hash', 'd');
            }
            if ($this->option('apply')) {
                foreach ($verified as $i => $item) {
                    $line = $i + 1;
                    $this->publish($item);
                }
            }
            $this->info(count($verified).($this->option('apply') ? ' approved PNGs imported.' : ' verified PNGs. Dry run only.'));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error("Entry $line: ".$e->getMessage());

            return self::FAILURE;
        }
    }

    private function checkRange(VehicleModel $model, int $start, int $end, string $code, string $hash): void
    {
        foreach ($model->generations()->where(fn ($q) => $q->where('code', $code)->orWhere(fn ($q) => $q->where('data_source', VehicleModelGeneration::REVIEWED_PNG)->where('start_year', '<=', $end)->where('end_year', '>=', $start)))->get() as $g) {
            $sameRange = $g->data_source === VehicleModelGeneration::REVIEWED_PNG && $g->code === $code;
            if (! $sameRange || ($g->image_sha256 !== $hash && ! $this->option('replace'))) {
                throw new RuntimeException('Conflicts with an existing approved range or image.');
            }
        }
    }

    private function publish(array $item): void
    {
        $model = $item['model'];
        $hash = $item['hash'];
        $disk = $this->option('public-images') ? 'vehicle_cutouts' : config('automind.vehicle_catalog_images.disk');
        $path = "vehicle-models/reviewed/$hash.png";
        $bytes = file_get_contents($item['file']);
        if (hash('sha256', $bytes) !== $hash) {
            throw new RuntimeException('File changed during import.');
        }
        if (! Storage::disk($disk)->exists($path) && ! Storage::disk($disk)->put($path, $bytes, ['visibility' => 'public', 'ContentType' => 'image/png'])) {
            throw new RuntimeException('Upload failed.');
        }
        DB::transaction(function () use ($item, $model, $path, $disk, $hash) {
            VehicleModel::lockForUpdate()->findOrFail($model->id);
            $this->checkRange($model, $item['start'], $item['end'], $item['code'], $hash);
            $d = $item['d'];
            $model->generations()->updateOrCreate(['code' => $item['code']], [
                'name' => $model->name_en, 'start_year' => $item['start'], 'end_year' => $item['end'],
                'data_source' => VehicleModelGeneration::REVIEWED_PNG, 'image_status' => 'downloaded',
                'image_disk' => $disk, 'image_path' => $path, 'image_sha256' => $hash, 'image_width' => $item['width'], 'image_height' => $item['height'],
                'image_license_url' => $d['license_url'] ?? null, 'image_attribution' => $d['credit'], 'image_license' => $d['license'], 'image_source_page_url' => $d['source'], 'image_downloaded_at' => now(),
            ]);
        });
    }

    private function inspectPng(string $bytes): array
    {
        $info = @getimagesizefromstring($bytes);
        if (! $info || $info[2] !== IMAGETYPE_PNG || $info[0] < 320 || $info[0] * $info[1] > 10000000 || ord($bytes[25]) !== 6) {
            throw new RuntimeException('Expected an RGBA PNG, width >= 320, at most 10 megapixels.');
        }
        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            throw new RuntimeException('Unreadable PNG.');
        }
        $empty = $solid = 0;
        for ($y = 0; $y < $info[1]; $y += max(1, intdiv($info[1], 80))) {
            for ($x = 0; $x < $info[0]; $x += max(1, intdiv($info[0], 80))) {
                $alpha = (imagecolorat($image, $x, $y) >> 24) & 127;
                if ($alpha >= 120) {
                    $empty++;
                }
                if ($alpha < 10) {
                    $solid++;
                }
            }
        }
        if ($empty < 20 || $solid < 20) {
            throw new RuntimeException('Expected transparent background and visible subject.');
        }

        return [$info[0], $info[1]];
    }
}
