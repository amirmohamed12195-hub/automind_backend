<?php

namespace Tests\Feature;

use App\Models\VehicleMake;
use App\Models\VehicleModel;
use App\Models\VehicleModelGeneration;
use Illuminate\Support\Facades\Storage;

class VehicleImageAuditTest extends ApiTestCase
{
    public function test_audit_flags_backgrounds_missing_files_and_models_without_images(): void
    {
        $disk = Storage::fake('public');
        $make = VehicleMake::create(['code' => 'demo', 'name_en' => 'Demo', 'name_ar' => 'تجربة', 'active' => true]);
        $clean = VehicleModel::create(['code' => 'clean', 'name_en' => 'Clean', 'name_ar' => 'نظيف', 'active' => true, 'make_id' => $make->id]);
        $boxed = VehicleModel::create(['code' => 'boxed', 'name_en' => 'Boxed', 'name_ar' => 'خلفية', 'active' => true, 'make_id' => $make->id]);
        $lost = VehicleModel::create(['code' => 'lost', 'name_en' => 'Lost', 'name_ar' => 'مفقود', 'active' => true, 'make_id' => $make->id]);
        VehicleModel::create(['code' => 'bare', 'name_en' => 'Bare', 'name_ar' => 'فاضي', 'active' => true, 'make_id' => $make->id]);

        $disk->put('clean.png', $this->png(withBackground: false));
        $disk->put('boxed.png', $this->png(withBackground: true));
        foreach ([[$clean, 'clean.png'], [$boxed, 'boxed.png'], [$lost, 'gone.png']] as [$model, $path]) {
            $model->generations()->create([
                'code' => 'reviewed-png-2020-2021', 'name' => $model->name_en, 'start_year' => 2020, 'end_year' => 2021,
                'data_source' => VehicleModelGeneration::REVIEWED_PNG, 'image_status' => 'downloaded',
                'image_disk' => 'public', 'image_path' => $path,
            ]);
        }
        $output = storage_path('framework/testing/vehicle-image-audit.csv');

        $this->artisan('automind:audit-vehicle-images', ['--output' => $output])->assertSuccessful();

        $rows = array_map('str_getcsv', file($output, FILE_IGNORE_NEW_LINES));
        $header = array_shift($rows);
        $flags = [];
        foreach ($rows as $row) {
            $row = array_combine($header, $row);
            $flags[$row['model'].'/'.$row['path']] = $row['flags'];
        }
        @unlink($output);

        $this->assertSame('', $flags['clean/clean.png']);
        $this->assertStringContainsString('background', $flags['boxed/boxed.png']);
        $this->assertStringContainsString('file_missing', $flags['lost/gone.png']);
        $this->assertSame('no_image', $flags['bare/']);
    }

    private function png(bool $withBackground): string
    {
        $image = imagecreatetruecolor(400, 240);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $fill = $withBackground ? imagecolorallocate($image, 230, 230, 230) : imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefilledrectangle($image, 0, 0, 399, 239, $fill);
        $x = $withBackground ? 160 : 40;
        imagefilledrectangle($image, $x, 80, $x + 200, 200, imagecolorallocate($image, 20, 60, 160));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
