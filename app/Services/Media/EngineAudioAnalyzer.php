<?php

namespace App\Services\Media;

use InvalidArgumentException;

/**
 * Deterministic measurements of a consumer engine recording.
 *
 * The values give the audio and diagnostic models objective context: how
 * clean the recording is, where its energy sits, and whether impulses repeat
 * at a rate that can be related to engine speed. They are not a diagnosis.
 */
class EngineAudioAnalyzer
{
    private const FRAME_SECONDS = 0.02;

    private const ENVELOPE_RATE = 1000;

    private const MAX_ANALYSIS_SECONDS = 30;

    private const PERIODICITY_SECONDS = 20;

    private const MIN_LAG_MS = 8;   // 125 Hz

    private const MAX_LAG_MS = 500; // 2 Hz

    private const CLIP_LEVEL = 32700;

    /**
     * @param  float|null  $engineRpm  Mean engine speed from OBD for the same session, if known.
     * @return array<string, mixed>
     */
    public function analyze(string $wavBytes, ?float $engineRpm = null): array
    {
        [$sampleRate, $channels, $data] = $this->pcm($wavBytes);
        $blockAlign = $channels * 2;
        $totalFrames = intdiv(strlen($data), $blockAlign);
        $frames = min($totalFrames, (int) ($sampleRate * self::MAX_ANALYSIS_SECONDS));
        if ($frames < $sampleRate / 2) {
            throw new InvalidArgumentException('The recording is too short to analyze.');
        }

        $frameSize = max(1, (int) round($sampleRate * self::FRAME_SECONDS));
        $envelopeSize = max(1, intdiv($sampleRate, self::ENVELOPE_RATE));
        // One-pole filters split the signal into low (<250 Hz), high (>2 kHz)
        // and, where the sample rate allows, very high (>5 kHz) energy. Their
        // gentle slopes make the shares approximate, which suits a coarse profile.
        $lowAlpha = $this->lowPassAlpha(250, $sampleRate);
        $highAlpha = $this->highPassAlpha(2000, $sampleRate);
        $veryHighAlpha = $sampleRate >= 16000 ? $this->highPassAlpha(5000, $sampleRate) : null;

        $low = 0.0;
        $highPrevIn = 0.0;
        $highOut = 0.0;
        $veryPrevIn = 0.0;
        $veryOut = 0.0;
        $energy = ['total' => 0.0, 'low' => 0.0, 'high' => 0.0, 'veryHigh' => 0.0];
        $peak = 0;
        $clipped = 0;
        $frameEnergies = [];
        $frameHigh = [];
        $frameSum = 0.0;
        $frameHighSum = 0.0;
        $frameCount = 0;
        $envelope = [];
        $envelopeSum = 0.0;
        $envelopeCount = 0;
        $chunkFrames = 8192;

        for ($start = 0; $start < $frames; $start += $chunkFrames) {
            $count = min($chunkFrames, $frames - $start);
            $values = unpack('v*', substr($data, $start * $blockAlign, $count * $blockAlign));
            if ($values === false) {
                break;
            }
            $values = array_values($values);
            for ($i = 0; $i < $count; $i++) {
                $sample = 0.0;
                for ($c = 0; $c < $channels; $c++) {
                    $raw = $values[$i * $channels + $c];
                    $raw = $raw >= 32768 ? $raw - 65536 : $raw;
                    $abs = $raw < 0 ? -$raw : $raw;
                    if ($abs > $peak) {
                        $peak = $abs;
                    }
                    if ($abs >= self::CLIP_LEVEL) {
                        $clipped++;
                    }
                    $sample += $raw;
                }
                $x = $sample / $channels / 32768.0;

                $low += $lowAlpha * ($x - $low);
                $highOut = $highAlpha * ($highOut + $x - $highPrevIn);
                $highPrevIn = $x;
                if ($veryHighAlpha !== null) {
                    $veryOut = $veryHighAlpha * ($veryOut + $x - $veryPrevIn);
                    $veryPrevIn = $x;
                }

                $x2 = $x * $x;
                $energy['total'] += $x2;
                $energy['low'] += $low * $low;
                $energy['high'] += $highOut * $highOut;
                $energy['veryHigh'] += $veryOut * $veryOut;

                $frameSum += $x2;
                $frameHighSum += $highOut * $highOut;
                if (++$frameCount === $frameSize) {
                    $frameEnergies[] = $frameSum / $frameSize;
                    $frameHigh[] = $frameHighSum / $frameSize;
                    $frameSum = $frameHighSum = 0.0;
                    $frameCount = 0;
                }

                // Impulse envelope from the band above 2 kHz, where ticks and
                // knocks stand out from the low-frequency engine rumble.
                $envelopeSum += $highOut < 0 ? -$highOut : $highOut;
                if (++$envelopeCount === $envelopeSize) {
                    $envelope[] = $envelopeSum / $envelopeSize;
                    $envelopeSum = 0.0;
                    $envelopeCount = 0;
                }
            }
        }

        $frameDb = array_map(fn (float $e) => $this->db(sqrt($e)), $frameEnergies);
        sort($frameDb);
        $noiseFloor = $this->percentile($frameDb, 0.10);
        $loud = $this->percentile($frameDb, 0.90);
        $silent = count(array_filter($frameDb, fn (float $db) => $db < -60)) / max(1, count($frameDb));
        $total = max($energy['total'], 1e-12);
        $periodicity = $this->periodicity(array_slice($envelope, 0, self::ENVELOPE_RATE * self::PERIODICITY_SECONDS));
        $crankHz = $engineRpm !== null && $engineRpm > 200 ? $engineRpm / 60 : null;

        return [
            'durationSeconds' => round($totalFrames / $sampleRate, 2),
            'analyzedSeconds' => round($frames / $sampleRate, 2),
            'sampleRateHz' => $sampleRate,
            'peakDbfs' => round($this->db($peak / 32768), 1),
            'rmsDbfs' => round($this->db(sqrt($energy['total'] / $frames)), 1),
            'clippingPercent' => round(100 * $clipped / ($frames * $channels), 3),
            'noiseFloorDbfs' => round($noiseFloor, 1),
            'loudLevelDbfs' => round($loud, 1),
            'dynamicRangeDb' => round($loud - $noiseFloor, 1),
            'silentPercent' => round(100 * $silent, 1),
            'bandEnergyShare' => [
                'below250Hz' => round($energy['low'] / $total, 3),
                'above2kHz' => round($energy['high'] / $total, 3),
                'above5kHz' => $veryHighAlpha === null ? null : round($energy['veryHigh'] / $total, 3),
            ],
            // Low variation with a large high-band share suggests a steady tone, such as a squeal or whine.
            'highBandVariation' => round($this->coefficientOfVariation($frameHigh), 3),
            'impulsePeriodicity' => $periodicity === null ? null : [
                'frequencyHz' => $periodicity['frequencyHz'],
                'strength' => $periodicity['strength'],
                'ratioToCrankshaft' => $crankHz === null ? null : round($periodicity['frequencyHz'] / $crankHz, 2),
            ],
            'engineRpmFromObd' => $engineRpm === null ? null : round($engineRpm),
            'qualityFlags' => array_values(array_filter([
                $frames / $sampleRate < 8 ? 'short_recording' : null,
                $clipped / ($frames * $channels) > 0.001 ? 'clipping' : null,
                $loud < -45 ? 'very_quiet' : null,
                $sampleRate < 16000 ? 'low_sample_rate' : null,
            ])),
        ];
    }

    /** @return array{0: int, 1: int, 2: string} */
    private function pcm(string $bytes): array
    {
        if (strlen($bytes) < 44 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WAVE') {
            throw new InvalidArgumentException('The recording is not a RIFF/WAVE file.');
        }
        $length = strlen($bytes);
        $offset = 12;
        $format = null;
        while ($offset + 8 <= $length) {
            $id = substr($bytes, $offset, 4);
            $size = unpack('V', substr($bytes, $offset + 4, 4))[1];
            $body = $offset + 8;
            if ($id === 'fmt ' && $size >= 16) {
                $format = unpack('vformat/vchannels/VsampleRate/VbyteRate/vblockAlign/vbits', substr($bytes, $body, 16));
            } elseif ($id === 'data') {
                if ($format === null || $format['format'] !== 1 || $format['bits'] !== 16 || ! in_array($format['channels'], [1, 2], true) || $format['sampleRate'] < 8000) {
                    throw new InvalidArgumentException('Only 16-bit PCM WAV recordings can be analyzed.');
                }

                return [(int) $format['sampleRate'], (int) $format['channels'], substr($bytes, $body, min($size, $length - $body))];
            }
            $offset = $body + $size + ($size % 2);
        }

        throw new InvalidArgumentException('The recording has no audio data.');
    }

    /** @return array{frequencyHz: float, strength: float}|null */
    private function periodicity(array $envelope): ?array
    {
        $n = count($envelope);
        $maxLag = (int) (self::MAX_LAG_MS * self::ENVELOPE_RATE / 1000);
        $minLag = (int) (self::MIN_LAG_MS * self::ENVELOPE_RATE / 1000);
        if ($n < $maxLag * 3) {
            return null;
        }
        $mean = array_sum($envelope) / $n;
        $centered = array_map(fn (float $v) => $v - $mean, $envelope);
        $zero = 0.0;
        foreach ($centered as $v) {
            $zero += $v * $v;
        }
        if ($zero <= 1e-12) {
            return null;
        }
        $scores = [];
        for ($lag = $minLag; $lag <= $maxLag; $lag++) {
            $sum = 0.0;
            for ($i = 0, $limit = $n - $lag; $i < $limit; $i++) {
                $sum += $centered[$i] * $centered[$i + $lag];
            }
            $scores[$lag] = $sum / $zero * $n / ($n - $lag);
        }
        // Prefer the shortest lag whose peak is close to the best one, so a
        // repeating impulse is not reported at a multiple of its true period.
        $best = max($scores);
        if ($best < 0.1) {
            return null;
        }
        foreach ($scores as $lag => $score) {
            $isPeak = $score >= ($scores[$lag - 1] ?? -INF) && $score >= ($scores[$lag + 1] ?? -INF);
            if ($isPeak && $score >= 0.8 * $best) {
                return ['frequencyHz' => round(self::ENVELOPE_RATE / $lag, 2), 'strength' => round(min(1.0, $score), 3)];
            }
        }

        return null;
    }

    private function lowPassAlpha(float $cutoff, int $rate): float
    {
        $dt = 1 / $rate;
        $rc = 1 / (2 * M_PI * $cutoff);

        return $dt / ($rc + $dt);
    }

    private function highPassAlpha(float $cutoff, int $rate): float
    {
        $dt = 1 / $rate;
        $rc = 1 / (2 * M_PI * $cutoff);

        return $rc / ($rc + $dt);
    }

    private function db(float $amplitude): float
    {
        return $amplitude <= 1e-9 ? -180.0 : 20 * log10($amplitude);
    }

    private function percentile(array $sorted, float $p): float
    {
        if ($sorted === []) {
            return -180.0;
        }

        return $sorted[(int) floor($p * (count($sorted) - 1))];
    }

    private function coefficientOfVariation(array $values): float
    {
        $n = count($values);
        if ($n < 2) {
            return 0.0;
        }
        $mean = array_sum($values) / $n;
        if ($mean <= 1e-12) {
            return 0.0;
        }
        $variance = 0.0;
        foreach ($values as $v) {
            $variance += ($v - $mean) ** 2;
        }

        return sqrt($variance / $n) / $mean;
    }
}
