<?php

namespace App\Console\Commands;

use App\Models\VehicleModel;
use App\Models\VehicleModelGeneration;
use GdImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Read-only quality report for vehicle catalog images. It changes no data.
 *
 * One CSV row per stored image, with flags, plus one row per active model that has no image at all.
 */
class AuditVehicleImages extends Command
{
    protected $signature = 'automind:audit-vehicle-images
        {--output= : CSV path (default storage/app/vehicle-image-audit.csv)}
        {--make= : Only this make code}
        {--halo=0.1 : Flag when this share of the visible car is semi-transparent}';

    protected $description = 'Report vehicle images with backgrounds, halos, duplicates or missing files, and models with no image';

    private const GRID = 80;

    private const COLUMNS = [
        'make', 'model', 'generation', 'source', 'start_year', 'end_year', 'body_type', 'disk', 'path',
        'format', 'width', 'height', 'clear_pct', 'subject_pct', 'halo_pct', 'opaque_corners', 'dhash', 'flags',
    ];

    public function handle(): int
    {
        $output = $this->option('output') ?: storage_path('app/vehicle-image-audit.csv');
        $haloLimit = (float) $this->option('halo');
        $handle = @fopen($output, 'w');
        if (! $handle) {
            $this->error("Cannot write $output.");

            return self::FAILURE;
        }
        fputcsv($handle, self::COLUMNS);

        $models = VehicleModel::query()
            ->where('active', true)
            ->with(['make', 'generations'])
            ->when($this->option('make'), fn ($q, $make) => $q->whereHas('make', fn ($m) => $m->where('code', $make)))
            ->orderBy('id')
            ->get();

        $rows = [];
        $modelsByHash = [];
        $counts = ['images' => 0, 'models' => $models->count(), 'models_without_image' => 0];
        $flagCounts = [];

        foreach ($models as $model) {
            $withImage = $model->generations->filter(fn (VehicleModelGeneration $g) => (bool) $g->image_path);
            if ($withImage->isEmpty()) {
                $counts['models_without_image']++;
                $rows[] = $this->row($model, null, ['flags' => ['no_image']]);

                continue;
            }
            foreach ($withImage as $generation) {
                $counts['images']++;
                $metrics = $this->inspect($generation);
                if (($metrics['dhash'] ?? '') !== '') {
                    $modelsByHash[$metrics['dhash']][$model->id] = true;
                }
                if (($metrics['halo_pct'] ?? 0) > $haloLimit * 100) {
                    $metrics['flags'][] = 'halo';
                }
                $rows[] = $this->row($model, $generation, $metrics);
            }
        }

        foreach ($rows as $row) {
            if ($row['dhash'] !== '' && count($modelsByHash[$row['dhash']] ?? []) > 1) {
                $row['flags'][] = 'duplicate_across_models';
            }
            foreach ($row['flags'] as $flag) {
                $flagCounts[$flag] = ($flagCounts[$flag] ?? 0) + 1;
            }
            $row['flags'] = implode('|', $row['flags']);
            fputcsv($handle, array_map(fn ($c) => $row[$c] ?? '', self::COLUMNS));
        }
        fclose($handle);

        ksort($flagCounts);
        $this->table(['metric', 'count'], array_merge(
            array_map(fn ($k, $v) => [$k, $v], array_keys($counts), $counts),
            array_map(fn ($k, $v) => ["flag: $k", $v], array_keys($flagCounts), $flagCounts),
        ));
        $this->info("Report written to $output");

        return self::SUCCESS;
    }

    private function row(VehicleModel $model, ?VehicleModelGeneration $generation, array $metrics): array
    {
        return $metrics + [
            'make' => $model->make?->code,
            'model' => $model->code,
            'generation' => $generation?->code,
            'source' => $generation?->data_source,
            'start_year' => $generation->start_year ?? $model->start_year,
            'end_year' => $generation->end_year ?? $model->end_year,
            'body_type' => $generation?->body_type,
            'disk' => $generation?->image_disk,
            'path' => $generation?->image_path,
            'dhash' => '',
            'flags' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function inspect(VehicleModelGeneration $generation): array
    {
        $flags = [];
        if ($generation->data_source !== VehicleModelGeneration::REVIEWED_PNG) {
            $flags[] = 'unreviewed_source';
        }
        try {
            $bytes = Storage::disk($generation->image_disk)->get($generation->image_path);
        } catch (Throwable) {
            $bytes = null;
        }
        if (! $bytes) {
            return ['flags' => [...$flags, 'file_missing']];
        }

        $info = @getimagesizefromstring($bytes);
        $image = $info ? @imagecreatefromstring($bytes) : false;
        if (! $info || ! $image) {
            return ['flags' => [...$flags, 'unreadable']];
        }
        [$width, $height, $type] = $info;
        $format = image_type_to_extension($type, false);
        $metrics = ['format' => $format, 'width' => $width, 'height' => $height];

        if ($width < 320) {
            $flags[] = 'small';
        }
        $hasAlpha = $type === IMAGETYPE_PNG && in_array(ord($bytes[25] ?? "\0"), [4, 6], true)
            || $type === IMAGETYPE_WEBP;
        if (! $hasAlpha) {
            $flags[] = 'no_alpha';
        }

        // Sample a grid. GD alpha: 0 is opaque, 127 is fully transparent.
        $clear = $solid = $semi = $samples = 0;
        $stepX = max(1, intdiv($width, self::GRID));
        $stepY = max(1, intdiv($height, self::GRID));
        for ($y = 0; $y < $height; $y += $stepY) {
            for ($x = 0; $x < $width; $x += $stepX) {
                $alpha = (imagecolorat($image, $x, $y) >> 24) & 127;
                $samples++;
                if ($alpha >= 120) {
                    $clear++;
                } elseif ($alpha < 10) {
                    $solid++;
                } else {
                    $semi++;
                }
            }
        }
        $opaqueCorners = 0;
        foreach ([[0, 0], [$width - 1, 0], [0, $height - 1], [$width - 1, $height - 1]] as [$x, $y]) {
            if (((imagecolorat($image, $x, $y) >> 24) & 127) < 10) {
                $opaqueCorners++;
            }
        }
        $subject = $solid + $semi;
        $metrics += [
            'clear_pct' => round(100 * $clear / $samples, 1),
            'subject_pct' => round(100 * $subject / $samples, 1),
            'halo_pct' => $subject ? round(100 * $semi / $subject, 1) : 0,
            'opaque_corners' => $opaqueCorners,
            'dhash' => $this->dhash($image, $width, $height),
        ];

        if ($hasAlpha && ($opaqueCorners >= 3 || $clear / $samples < 0.05)) {
            $flags[] = 'background';
        }
        if ($subject / $samples < 0.03) {
            $flags[] = 'nearly_empty';
        }
        imagedestroy($image);

        return $metrics + ['flags' => $flags];
    }

    /** 64-bit difference hash on a white backdrop, so the same picture matches across re-encodes. */
    private function dhash(GdImage $image, int $width, int $height): string
    {
        $flat = imagecreatetruecolor(9, 8);
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagealphablending($flat, true);
        imagecopyresampled($flat, $image, 0, 0, 0, 0, 9, 8, $width, $height);
        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $bits .= $this->luma($flat, $x, $y) > $this->luma($flat, $x + 1, $y) ? '1' : '0';
            }
        }
        imagedestroy($flat);

        return implode('', array_map(fn (string $nibble) => dechex(bindec($nibble)), str_split($bits, 4)));
    }

    private function luma(GdImage $image, int $x, int $y): int
    {
        $c = imagecolorat($image, $x, $y);

        return (int) (0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255));
    }
}
