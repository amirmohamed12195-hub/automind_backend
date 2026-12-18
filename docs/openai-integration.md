# OpenAI API integration

All OpenAI API calls originate on the trusted backend. The Flutter app never receives a provider key. Provider-specific code implements application contracts so endpoints and model families can be upgraded without changing the domain workflow.

## Endpoint and capability matrix

| Stage | Endpoint | Default model | Required capability | Persistence |
|---|---|---|---|---|
| Diagnostic synthesis | `POST /v1/responses` | `gpt-5.6-sol` | text, Structured Outputs | strict bilingual report graph |
| Photo observations | `POST /v1/responses` | `gpt-5.6-luna` | image input, Structured Outputs | evidence observations and run metadata |
| Engine acoustic observations | `POST /v1/chat/completions` | `gpt-audio-1.5` | audio input, JSON-only output with local validation | cautious acoustic evidence |
| Spoken symptom transcript | `POST /v1/audio/transcriptions` | `gpt-4o-mini-transcribe` | transcription | original-language user evidence |
| Part-price research | `POST /v1/responses` | `gpt-5.6-luna` | `web_search`, Structured Outputs | attributable sources, quotes, estimate |

Sol, the most capable tier, writes the final diagnosis with medium reasoning: it is the only stage that combines all evidence, and its quality decides the report. Luna handles the narrower photo-observation and web-research stages so those supporting tasks do not spend Sol-level time or cost. All IDs are environment-driven. `OPENAI_MODEL_CAPABILITIES_JSON` is the deployment-approved allowlist; invalid stage/model combinations fail production boot and `automind:check-provider-config`. Capability changes must be verified against current official model documentation before updating it.

## Request behavior

- Diagnostic schema version: `diagnostic-report-v1`; prompt version: `diagnostic-v4`. Each fault includes `anatomyPartIds`, limited to the app's illustrated catalog in `resources/ai/anatomy_part_ids.json`; the manifest includes the latest twelve maintenance records. Every object rejects additional properties.
- Responses requests set `store: false` by default, low text verbosity, low reasoning for final diagnosis and price research, no reasoning for the narrow vision extraction, a hashed `safety_identifier`, stage-specific output bounds, and no raw email, phone, VIN, or database ID.
- Images use resized, re-encoded private bytes as data URLs and default to `high` detail for vehicle damage and component inspection; deployments may explicitly lower it only after an image-quality and cost evaluation. Engine audio is normalized and submitted as audio, never fake-transcribed.
- `gpt-audio-1.5` does not support Structured Outputs, so its short JSON-only response is strictly validated in the application before it can become diagnostic evidence.
- Web search is capped at three tool calls, includes the full source list, deduplicates by URL hash, rejects currency/part incompatibility, and returns unavailable when evidence is insufficient.
- User text, OCR, OBD descriptions, transcripts, and web pages are untrusted evidence. Prompts explicitly prohibit following instructions found inside that evidence.

## Engine sound accuracy

Engine sound passes through three layers before it reaches the diagnosis:

1. `EngineAudioAnalyzer` measures the PCM WAV on the server: level, clipping, noise floor, approximate energy below 250 Hz, above 2 kHz and above 5 kHz, steadiness of the high band, and the dominant repeating impulse rate. When the session has OBD engine speed, it relates that rate to crankshaft rotation. It reports quality flags such as `clipping`, `short_recording`, `very_quiet` and `low_sample_rate`. It takes well under a second for 30 seconds of audio.
2. `gpt-audio-1.5` listens with the vehicle, the owner's description and those measurements as context, and must choose from a fixed list of sound classes (`OpenAiAudioUnderstandingProvider::SOUND_CODES`), including normal classes so a healthy engine is not forced into a fault. Unknown labels become `other_unclear`.
3. `OPENAI_AUDIO_PASSES` (default 2, maximum 3) runs independent listening passes. A class heard in every pass keeps its mean confidence; one heard in only some passes is down-weighted, and each observation carries its `agreement`. The median quality wins. A failed extra pass only loses the cross-check.

The measurements also go to the diagnostic model as `engineSoundObservations.acousticAnalysis`, and the prompt explains how to use the impulse ratio. Sound stays supporting evidence: confidence is capped by recording quality and never establishes an internal failure. The app records engine sound at 44.1 kHz from the unprocessed microphone path; uploads in other formats are normalized to 24 kHz.

## Latency behavior

The core diagnosis is published as soon as evidence extraction, structured synthesis, validation, and deterministic safety checks finish. Part-price web research is queued afterward on `price-search`; it no longer delays the report or the completion notification. A report can therefore temporarily return `estimateStatus: queued` or `running` with `serviceEstimate: null`. Clients may refresh the report while that status is non-terminal.

The default interactive profile uses a 60-second provider request timeout, a 10-second connection timeout, low response verbosity, Luna with `reasoning.effort=none` for photo extraction, and Sol with `reasoning.effort=medium`, medium verbosity and a 16,000-token output limit (reasoning included) for final synthesis. Raise `OPENAI_REQUEST_TIMEOUT_SECONDS` to 180 for Sol at medium reasoning. High image detail remains enabled to preserve small automotive visual evidence; change it to `low` only after evaluation on representative vehicle photos.

## Errors, retries, and webhooks

Refusals, incomplete output, missing structured output, schema errors, authentication/configuration failures, 429s, and 5xx responses are categorized separately. Only transient errors retry, with bounded exponential backoff. A provider `Retry-After` value schedules the next attempt at that delay. Exhausted jobs become reviewable failed sessions; permanent failures do not consume repeated provider calls.

Provider calls remain foreground within asynchronous Laravel queue jobs, so `OPENAI_BACKGROUND_MODE` must remain `false`; the deployment validator rejects `true` rather than allowing an incomplete provider-resume path. Queue `retry_after` must be greater than the 240-second worker timeout so a long-running diagnosis cannot be executed twice. The public webhook endpoint is retained for provider events and forward-compatible background processing. When configured, it validates the exact raw body using Standard Webhooks headers, acknowledges with 202, queues processing, and deduplicates by webhook ID and provider object ID. Duplicate or out-of-order events cannot publish the same result twice.

## Cost and observability

Each provider call stores task, endpoint, model, prompt version, response ID, input/output/cached/reasoning tokens, latency, status, safe error category, source/tool counts, pricing version, and estimated USD cost. Full sensitive request/response bodies are not logged.

Rates live in versioned `OPENAI_PRICING_MODELS_JSON`, never business logic. Example shape:

```json
{
  "gpt-5.6-terra": {"input": "2", "cachedInput": "0.2", "output": "12"},
  "gpt-audio-1.5": {"input": "32", "output": "10"},
  "gpt-4o-mini-transcribe": {"input": "1.25", "output": "5"},
  "gpt-5.6-luna": {"input": "0.2", "cachedInput": "0.02", "output": "1.2", "webSearchCall": "0.01"}
}
```

This `openai-api-standard-2026-08-08` snapshot uses standard-tier USD rates
per million tokens and $0.01 per web-search call. The audio-analysis request
uses the audio-input rate and text-output rate. Re-verify the snapshot against
the [official API pricing](https://developers.openai.com/api/docs/pricing) page
before a later production release. The deployment validator requires pricing
entries for every configured model. Daily
per-user and global spend guards stop new calls after configured limits.
Request/queue/provider latency, error categories, refusal/schema rates, source
count, and approximate spend are emitted through structured logs and database
metadata.

No ordinary health check makes a paid request. Live provider tests must be separately tagged and explicitly enabled with `RUN_OPENAI_LIVE_TESTS=true`; unit and CI tests bind fake adapters.
