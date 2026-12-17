<?php

namespace Tests\Feature;

use App\Models\Vehicle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

class DriveApiTest extends ApiTestCase
{
    private function car(): Vehicle
    {
        $this->actingAsUser();
        $id = $this->postJson('/api/v1/vehicles', ['brand' => 'Toyota', 'model' => 'Corolla', 'year' => 2020])->assertCreated()->json('data.id');

        return Vehicle::findOrFail($id);
    }

    private function item(): array
    {
        return ['id' => (string) Str::uuid(), 'label' => 'Cairo', 'type' => 'trip', 'value' => 11.5, 'minutes' => 24, 'date' => now()->toISOString(), 'path' => [0, 50, 100, 50]];
    }

    public function test_log_sync_retries_deletions_and_ownership(): void
    {
        $car = $this->car();
        $url = "/api/v1/vehicles/$car->id/drive/sync";
        $item = $this->item();
        $payload = ['add' => [$item], 'delete' => []];
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($url, $payload)->assertOk()->assertJsonCount(1, 'data.entries');
        }
        $this->postJson($url, ['add' => [], 'delete' => [$item['id']]])->assertOk()->assertJsonCount(0, 'data.entries');
        $this->postJson($url, $payload)->assertJsonCount(0, 'data.entries');
        $this->actingAsUser();
        $this->postJson($url, $payload)->assertForbidden();
    }

    public function test_private_family_invites_revoke_access_and_do_not_leak_paths(): void
    {
        $car = $this->car();
        $owner = $car->user;
        $this->postJson("/api/v1/vehicles/$car->id/drive/sync", ['add' => [$this->item() + ['score' => 85]], 'delete' => []])->assertOk();
        $base = '/api/v1/drive/groups';
        $id = $this->postJson($base, ['name' => 'F', 'private' => false, 'vehicle' => $car->id])->assertCreated()->json('data.id');
        $code = $this->getJson("$base/$id")->assertOk()->json('data.code');
        $other = $this->actingAsUser();
        $this->getJson($base)->assertJsonCount(0, 'data.groups');
        $this->postJson("$base/join", ['id' => $id])->assertNotFound();
        $this->getJson("$base/$id")->assertNotFound();
        $this->postJson("$base/join", ['code' => $code])->assertOk();
        $this->postJson("$base/$id", ['action' => 'post', 'body' => 'hello'])->assertOk();
        $this->getJson("$base/$id")->assertOk()->assertJsonPath('data.family.distance', 11.5)->assertJsonPath('data.code', null)->assertDontSee('Cairo')->assertDontSee('path');
        $this->postJson("$base/$id", ['action' => 'close'])->assertForbidden();
        Sanctum::actingAs($owner);
        $this->getJson("$base/$id")->assertJsonMissing(['score' => 85]);
        $this->postJson("$base/$id", ['action' => 'scores', 'share' => true])->assertOk();
        Sanctum::actingAs($other);
        $this->getJson("$base/$id?days=7")->assertJsonPath('data.shareScores', false)->assertJsonPath('data.members.0.score', 85)->assertDontSee('Cairo');
        Sanctum::actingAs($owner);
        $this->postJson("$base/$id", ['action' => 'scores', 'share' => false])->assertOk();
        $this->getJson("$base/$id")->assertJsonMissing(['score' => 85]);
        $this->postJson("$base/$id", ['action' => 'remove', 'member' => $other->id])->assertOk();
        Sanctum::actingAs($other);
        $this->getJson("$base/$id")->assertNotFound();
        $this->postJson("$base/join", ['code' => $code])->assertNotFound();
    }

    public function test_receipts_private_and_record_bound(): void
    {
        $car = $this->car();
        $record = $car->maintenanceRecords()->create(['custom_service' => 'oil', 'odometer_km' => 12, 'service_date' => now()]);
        $url = "/api/v1/vehicles/$car->id/drive/receipts/$record->id";
        $bytes = "%PDF-1.4\n%test invoice";
        $this->postJson($url, ['file' => UploadedFile::fake()->createWithContent('invoice.pdf', $bytes)])->assertOk();
        $this->getJson($url)->assertJsonPath('data.content', base64_encode($bytes));
        $this->actingAsUser();
        $this->getJson($url)->assertForbidden();
    }

    public function test_assistant_and_attributable_comparisons(): void
    {
        $car = $this->car();
        $url = "/api/v1/vehicles/$car->id/drive/insights";
        config(['openai.api_key' => 'test-only', 'openai.base_url' => 'https://example.test/v1']);
        config(['openai.pricing.models' => [config('openai.price_search_model') => ['webSearchCall' => '0.01']]]);
        $source = 'https://eg.instadriv.com/en/used-cars/toyota/corolla/123456';
        $reply = fn ($data) => ['output' => [['type' => 'web_search_call', 'action' => ['sources' => [['url' => $source]]]], ['content' => [['type' => 'output_text', 'text' => json_encode($data)]]]]];
        $listing = ['title' => 'Toyota', 'price' => 900000, 'year' => 2020, 'url' => $source, 'km' => 60000];
        Http::fake([$source => Http::response('<title>Toyota Corolla 2020</title>900,000 EGP'), 'https://example.test/*' => Http::sequence()->push($reply(['answer' => 'Hello']))->push($reply(['listings' => [$listing, array_merge($listing, ['url' => 'https://invented.example.com/car'])]]))]);
        $this->postJson($url, ['kind' => 'chat', 'locale' => 'en', 'question' => 'Mileage?', 'consent' => true])->assertOk()->assertJsonPath('data.answer', 'Hello');
        $this->postJson($url, ['kind' => 'market', 'locale' => 'ar', 'consent' => true])->assertOk()->assertJsonCount(1, 'data.listings')->assertJsonPath('data.median', 900000);
        $this->getJson($url)->assertJsonCount(1, 'data.chat');
        $this->deleteJson($url)->assertOk();
        $this->getJson($url)->assertJsonCount(0, 'data.chat');
        config(['openai.daily_user_budget_usd' => '0.009']);
        $this->postJson($url, ['kind' => 'chat', 'locale' => 'en', 'question' => 'Retry?', 'consent' => true])->assertStatus(503);
        Http::assertSentCount(3);
    }

    public function test_support_and_referrals(): void
    {
        $a = $this->actingAsUser();
        $ref = '/api/v1/drive/referrals';
        $support = '/api/v1/drive/support';
        $code = $this->getJson($ref)->assertOk()->json('data.code');
        $id = $this->postJson($support, ['topic' => 'App', 'body' => 'test'])->assertJsonCount(1, 'data.tickets')->json('data.tickets.0.id');
        $reply = route('admin.support.reply', ['ticket' => $id]);
        $this->patch($reply, ['reply' => 'blocked'])->assertRedirect(route('admin.login'));
        $this->getJson($support)->assertJsonPath('data.tickets.0.reply', null);
        $this->withSession([config('admin.session_key') => true])->patch($reply, ['reply' => 'Resolved'])->assertRedirect();
        $this->getJson($support)->assertJsonPath('data.tickets.0.reply', 'Resolved');
        $this->actingAsUser();
        $this->getJson($support)->assertJsonCount(0, 'data.tickets');
        $this->postJson($ref, ['code' => $code])->assertOk();
        $this->postJson($ref, ['code' => $code])->assertStatus(409);
        Sanctum::actingAs($a);
        $this->getJson($ref)->assertJsonPath('data.count', 1);
    }
}
