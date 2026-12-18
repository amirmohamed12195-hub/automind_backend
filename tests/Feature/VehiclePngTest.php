<?php

namespace Tests\Feature;

use App\Models\VehicleMake;
use App\Models\VehicleModel;
use App\Models\VehicleModelGeneration;
use Illuminate\Support\Facades\Storage;

class VehiclePngTest extends ApiTestCase
{
    public function test_reviewed_png_only_appears_in_the_approved_year_range(): void
    {
        Storage::fake('public');
        $input = Storage::fake('input');
        config(['automind.vehicle_catalog_images.disk' => 'public']);
        $make = VehicleMake::create(['code' => 'demo', 'name_en' => 'Demo', 'name_ar' => 'تجربة', 'active' => true]);
        $model = VehicleModel::create(['code' => 'sample', 'name_en' => 'Sample', 'name_ar' => 'نموذج', 'active' => true, 'make_id' => $make->id]);
        $model->generations()->update(['image_disk' => 'public', 'image_path' => 'previous.jpg', 'image_status' => 'downloaded']);
        $entry = ['make' => 'demo', 'model' => 'sample', 'start' => 2019, 'end' => 2021, 'file' => 'car.png', 'source' => 'https://example.org/vehicle', 'license' => 'test', 'license_url' => 'https://example.org/license', 'credit' => 'Studio', 'approved' => true];
        $input->put('manifest.json', json_encode([$entry]));
        $args = ['manifest' => $input->path('manifest.json')];
        $command = 'automind:import-vehicle-png';
        $im = imagecreatetruecolor(400, 240);
        imagesavealpha($im, true);
        imagepng($im, $input->path('car.png'));
        $this->artisan($command, $args + ['--apply' => true])->assertFailed();
        imagealphablending($im, false);
        imagefilledrectangle($im, 0, 0, 399, 70, imagecolorallocatealpha($im, 0, 0, 0, 127));
        imagepng($im, $input->path('car.png'));
        $this->artisan($command, $args)->assertSuccessful();
        $this->assertCount(0, Storage::disk('public')->allFiles());
        $this->assertSame(1, $model->generations()->count());
        foreach ([1, 2] as $attempt) {
            $this->artisan($command, $args + ['--apply' => true])->assertSuccessful();
        }
        $this->assertSame(2, $model->generations()->count());
        $path = 'vehicle-models/reviewed/'.hash_file('sha256', $input->path('car.png')).'.png';
        Storage::disk('public')->assertExists($path);
        $base = '/api/v1/vehicle-catalog/makes/demo/models';
        foreach ([2019, 2020, 2021] as $year) {
            $this->getJson($base.'?year='.$year)->assertOk()->assertJsonPath('data.0.imageUrl', Storage::disk('public')->url($path))->assertJsonPath('data.0.imageAttribution.text', 'Studio')->assertJsonPath('data.0.imageAttribution.licenseUrl', 'https://example.org/license');
        }
        // A transparent cutout beats the old catalog photo, also without a year and up to three years away.
        foreach (['', '?year=2018', '?year=2023'] as $query) {
            $this->getJson($base.$query)->assertOk()->assertJsonPath('data.0.imageUrl', Storage::disk('public')->url($path));
        }
        foreach (['?year=2015', '?year=2025'] as $query) {
            $this->getJson($base.$query)->assertOk()->assertJsonPath('data.0.imageUrl', Storage::disk('public')->url('previous.jpg'));
        }
        Storage::fake('vehicle_cutouts', ['url' => 'https://example.org/images']);
        $this->artisan($command, $args + ['--apply' => true, '--public-images' => true])->assertSuccessful();
        Storage::disk('vehicle_cutouts')->assertExists($path);
        $this->getJson($base.'?year=2020')->assertOk()->assertJsonPath('data.0.imageUrl', 'https://example.org/images/'.$path);
        $entry['start'] = 2021;
        $input->put('manifest.json', json_encode([$entry]));
        $this->artisan($command, $args + ['--apply' => true])->assertFailed();
        $this->artisan($command, $args + ['--apply' => true, '--replace' => true])->assertFailed();

        // A cleaner cutout for the same range needs --replace, and only replaces that range.
        $entry['start'] = 2019;
        $input->put('manifest.json', json_encode([$entry]));
        imagefilledrectangle($im, 0, 200, 399, 239, imagecolorallocatealpha($im, 0, 0, 0, 127));
        imagepng($im, $input->path('car.png'));
        $this->artisan($command, $args + ['--apply' => true])->assertFailed();
        $this->artisan($command, $args + ['--apply' => true, '--replace' => true])->assertSuccessful();
        $replaced = 'vehicle-models/reviewed/'.hash_file('sha256', $input->path('car.png')).'.png';
        $this->assertSame(2, $model->generations()->count());
        $this->getJson($base.'?year=2020')->assertOk()->assertJsonPath('data.0.imageUrl', Storage::disk('public')->url($replaced));
    }

    public function test_models_without_year_show_newest_reviewed_png_when_catalog_has_no_photo(): void
    {
        Storage::fake('public');
        $make = VehicleMake::create(['code' => 'demo', 'name_en' => 'Demo', 'name_ar' => 'تجربة', 'active' => true]);
        $model = VehicleModel::create(['code' => 'sample', 'name_en' => 'Sample', 'name_ar' => 'نموذج', 'active' => true, 'make_id' => $make->id, 'start_year' => 2010]);
        $default = $model->generations()->firstOrFail();
        foreach ([[2012, 2015, 'old.png', 'Old studio'], [2019, 2021, 'new.png', 'New studio']] as [$start, $end, $path, $credit]) {
            $model->generations()->create([
                'code' => "reviewed-$start", 'name' => 'Sample', 'start_year' => $start, 'end_year' => $end,
                'data_source' => VehicleModelGeneration::REVIEWED_PNG, 'image_status' => 'downloaded',
                'image_disk' => 'public', 'image_path' => $path, 'image_attribution' => $credit,
            ]);
        }
        $base = '/api/v1/vehicle-catalog/makes/demo/models';

        $this->getJson($base)->assertOk()
            ->assertJsonPath('data.0.imageType', 'model_photo')
            ->assertJsonPath('data.0.imageUrl', Storage::disk('public')->url('new.png'))
            ->assertJsonPath('data.0.imageAttribution.text', 'New studio')
            ->assertJsonPath('data.0.generationCode', $default->code);
        $this->getJson($base.'?year=2013')->assertOk()->assertJsonPath('data.0.imageUrl', Storage::disk('public')->url('old.png'));
        $this->getJson($base.'?year=2025')->assertOk()->assertJsonPath('data.0.imageType', null);
    }

    public function test_cutout_from_the_same_body_generation_beats_a_closer_year(): void
    {
        Storage::fake('public');
        $make = VehicleMake::create(['code' => 'demo', 'name_en' => 'Demo', 'name_ar' => 'تجربة', 'active' => true]);
        $model = VehicleModel::create(['code' => 'sample', 'name_en' => 'Sample', 'name_ar' => 'نموذج', 'active' => true, 'make_id' => $make->id, 'start_year' => 2010]);
        foreach ([[2010, 2016], [2017, 2022]] as [$start, $end]) {
            $model->generations()->create(['code' => "sample-$start", 'name' => "Sample ($start)", 'start_year' => $start, 'end_year' => $end, 'data_source' => VehicleModelGeneration::CATALOG_GENERATIONS]);
        }
        foreach ([2016 => 'first-body.png', 2021 => 'second-body.png'] as $year => $path) {
            $model->generations()->create([
                'code' => "reviewed-png-$year-$year", 'name' => 'Sample', 'start_year' => $year, 'end_year' => $year,
                'data_source' => VehicleModelGeneration::REVIEWED_PNG, 'image_status' => 'downloaded', 'image_disk' => 'public', 'image_path' => $path,
            ]);
        }
        $base = '/api/v1/vehicle-catalog/makes/demo/models';

        // 2017 is one year from the 2016 photo but belongs to the second body, so it gets the 2021 photo.
        $this->getJson($base.'?year=2017')->assertOk()->assertJsonPath('data.0.imageUrl', Storage::disk('public')->url('second-body.png'));
        $this->getJson($base.'?year=2011')->assertOk()->assertJsonPath('data.0.imageUrl', Storage::disk('public')->url('first-body.png'));
        // No catalog generation covers 2024, so no guess is made.
        $this->getJson($base.'?year=2024')->assertOk()->assertJsonPath('data.0.imageType', null);
    }
}
