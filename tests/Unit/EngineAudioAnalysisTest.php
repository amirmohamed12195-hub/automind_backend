<?php

namespace Tests\Unit;

use App\Models\DiagnosticSession;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Ai\OpenAiAudioUnderstandingProvider;
use App\Services\Diagnostics\DiagnosticManifestBuilder;
use App\Services\Media\EngineAudioAnalyzer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class EngineAudioAnalysisTest extends TestCase
{
    use RefreshDatabase;

    private static function wav(int $rate, callable $signal, float $seconds): string
    {
        $frames = (int) ($rate * $seconds);
        $data = '';
        for ($i = 0; $i < $frames; $i++) {
            $data .= pack('v', (int) round(max(-1, min(1, $signal($i / $rate))) * 32767) & 0xFFFF);
        }

        return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16).'data'.pack('V', strlen($data)).$data;
    }

    public function test_analyzer_relates_a_repeating_tick_to_camshaft_speed(): void
    {
        // 800 rpm: crankshaft 13.33 Hz, camshaft 6.67 Hz, four-cylinder firing 26.67 Hz.
        $tickHz = 800 / 120;
        $wav = self::wav(24000, function (float $t) use ($tickHz) {
            $phase = fmod($t, 1 / $tickHz);
            $tick = $phase < 0.002 ? 0.6 * sin(2 * M_PI * 4000 * $phase) * exp(-$phase * 1500) : 0;

            return 0.3 * sin(2 * M_PI * 26.67 * $t) + $tick;
        }, 10);

        $result = app(EngineAudioAnalyzer::class)->analyze($wav, 800);

        $this->assertEqualsWithDelta($tickHz, $result['impulsePeriodicity']['frequencyHz'], 0.2);
        $this->assertEqualsWithDelta(0.5, $result['impulsePeriodicity']['ratioToCrankshaft'], 0.03);
        $this->assertSame(0.0, $result['clippingPercent']);
        $this->assertSame(800.0, $result['engineRpmFromObd']);
        $this->assertGreaterThan(0.5, $result['bandEnergyShare']['below250Hz']);
    }

    public function test_analyzer_flags_clipping_and_short_recordings_and_rejects_other_formats(): void
    {
        $loud = app(EngineAudioAnalyzer::class)->analyze(self::wav(16000, fn (float $t) => 1.5 * sin(2 * M_PI * 50 * $t), 2), null);
        $this->assertContains('clipping', $loud['qualityFlags']);
        $this->assertContains('short_recording', $loud['qualityFlags']);

        $this->expectException(InvalidArgumentException::class);
        app(EngineAudioAnalyzer::class)->analyze('ID3 not a wav file at all, just bytes', null);
    }

    public function test_audio_passes_are_merged_by_agreement_and_unknown_codes_are_normalized(): void
    {
        config(['openai.api_key' => 'test-key', 'openai.base_url' => 'https://api.openai.test/v1', 'openai.audio_passes' => 2]);
        Storage::fake('local');
        Storage::disk('local')->put('evidence/engine.wav', 'audio-bytes');
        $observation = fn (string $code, float $confidence) => ['code' => $code, 'confidence' => $confidence, 'startSeconds' => null, 'endSeconds' => null, 'textEn' => "Heard $code.", 'textAr' => 'سُمع صوت.'];
        Http::fakeSequence('api.openai.test/v1/chat/completions')
            ->push(['id' => 'a1', 'model' => 'gpt-audio-1.5', 'choices' => [['message' => ['content' => json_encode(['quality' => 'moderate', 'recordingIssues' => ['wind'], 'observations' => [$observation('valvetrain_tick', 0.6), $observation('belt_squeal', 0.5)]])]]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50]])
            ->push(['id' => 'a2', 'model' => 'gpt-audio-1.5', 'choices' => [['message' => ['content' => json_encode(['quality' => 'strong', 'observations' => [$observation('valvetrain_tick', 0.7), $observation('made_up_sound', 0.4)]])]]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 40]]);

        $result = app(OpenAiAudioUnderstandingProvider::class)->understand('local', 'evidence/engine.wav', 'audio/wav', 'safe-id', [
            'vehicle' => ['brand' => 'Toyota', 'model' => 'Corolla'],
            'acousticAnalysis' => ['impulsePeriodicity' => ['frequencyHz' => 6.67, 'ratioToCrankshaft' => 0.5]],
        ]);

        $byCode = collect($result->data['observations'])->keyBy('code');
        $this->assertSame('moderate', $result->data['quality']);
        $this->assertSame(['wind'], $result->data['recordingIssues']);
        $this->assertEqualsWithDelta(0.65, $byCode['valvetrain_tick']['confidence'], 0.001);
        $this->assertSame(1.0, (float) $byCode['valvetrain_tick']['agreement']);
        $this->assertEqualsWithDelta(0.375, $byCode['belt_squeal']['confidence'], 0.001);
        $this->assertTrue($byCode->has('other_unclear'));
        $this->assertFalse($byCode->has('made_up_sound'));
        $this->assertSame(200, $result->usage['prompt_tokens']);
        $this->assertSame(2, $result->metadata['passes']);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => str_contains((string) ($request->data()['messages'][0]['content'][0]['text'] ?? ''), '"ratioToCrankshaft":0.5'));
    }

    public function test_manifest_carries_recent_service_history(): void
    {
        $user = User::factory()->create();
        $vehicle = Vehicle::factory()->for($user)->create();
        $vehicle->maintenanceRecords()->create(['custom_service' => 'Spark plugs', 'odometer_km' => 90000, 'service_date' => now()->subMonths(2), 'notes' => 'Replaced all four plugs.']);
        $vehicle->maintenanceRecords()->create(['custom_service' => 'Oil change', 'odometer_km' => 80000, 'service_date' => now()->subYear(), 'next_due_km' => 85000]);
        $session = DiagnosticSession::factory()->create(['user_id' => $user->id, 'vehicle_id' => $vehicle->id]);

        $history = app(DiagnosticManifestBuilder::class)->build($session)['untrustedEvidence']['serviceHistory'];

        $this->assertSame(['Spark plugs', 'Oil change'], array_column($history, 'service'));
        $this->assertSame(90000, $history[0]['odometerKm']);
        $this->assertSame('Replaced all four plugs.', $history[0]['notes']);
        $this->assertSame(85000, $history[1]['nextDueKm']);
    }
}
