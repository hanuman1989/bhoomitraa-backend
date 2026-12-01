# Soil Test report reading: providers

An uploaded soil test report (one PDF of up to 2 pages, or up to 2 photos) is read by **one** provider. The values it finds are only suggestions (`candidates`). The farmer checks them and saves them with Verify & Save. The frontend never sees which provider or model was used.

The code lives in `app/Services/SoilTest/Extraction/`. Settings are in `config/soil_test_extraction.php`.

## Switching the provider

1. In `.env`, set `OCR_PROVIDER` to `gemini`, `mistral`, `openai` or `claude`. Set its model and key too, for example `GEMINI_OCR_MODEL` and `GEMINI_API_KEY`.
2. Run `php artisan config:cache`.
3. Run `php artisan queue:restart`.

New readings use the new provider. A reading that already started keeps the provider and model it was started with. There is never an automatic fallback to another provider.

Reading stays off until `SOIL_TEST_OCR_ENABLED=true`. Before turning it on, the project needs a real API account with billing, and the provider's terms must be approved.

- A consumer plan such as Gemini Pro (including the Jio offer) does not give API access.
- Never use a free API tier that trains on submitted data with real farmer reports.

The `mock` provider has no network and works only when `APP_ENV` is `local` or `testing`. `OCR_MOCK_FIXTURE` picks its answer: `success`, `partial`, `unreadable`, `conflict`, `transient` or `permanent`.

## Running it

Readings run on the queue named `soil-extraction`:

```bash
php artisan queue:work database --queue=soil-extraction --timeout=130
```

In production, keep the worker running under a process supervisor (for example Supervisor or systemd).

- **Timeouts:** the job's timeout is 120 s, so set the queue's `DB_QUEUE_RETRY_AFTER` higher than that (180).
- **Retries:** a temporary provider error is tried again after 30 s and then 120 s (3 tries in all). A permanent error fails the reading at once.
- **Farmer retries:** after a failure the farmer can try again at most `OCR_MAX_MANUAL_RETRIES` times.
- **Recovery:** the scheduler runs `soil-test:recover-extractions` every 5 minutes. It dispatches readings left waiting and puts readings whose worker stopped back in the queue. Keep `php artisan schedule:work` running, or add a cron entry for `php artisan schedule:run`.

## Adding a provider

1. **Create** `app/Services/SoilTest/Extraction/Providers/{Name}Provider.php`, extending `BaseHttpProvider`.
2. **Implement** `key()` and `extract(ExtractionInput $input): ExtractionOutput`:
   - **Build** the request from the input: `instructions`, the `files` (base64, or `$this->dataUri($file)`) and the strict `jsonSchema`.
   - **Call** the API with `$this->post($path, $body, $headers)`. It already maps connection errors, 408, 429 and 5xx to `ProviderTransientException`, and other failures to `ProviderPermanentException`.
   - **Return** `new ExtractionOutput(provider, model, document, usage)`. `document` is `$this->decodeJson($text)`: the decoded JSON in the common schema, unchanged.
   - **Throw** `ProviderPermanentException` for a refusal, a safety block or an answer cut short. Use `ProviderTransientException` only when trying again can help.
3. **Add** one entry to `providers` in `config/soil_test_extraction.php`:
   - `class`, `model`, `api_key` and `base_url`
   - `source`: `ocr` for an OCR service, `ai` for a language model
   - `multi_file`: `false` if it reads one document per call. The job then calls it once per file, and the normalizer merges the answers.

   Add the `.env` keys to `.env.example`.
4. **Add** fixtures in `tests/Fixtures/soil-test-extraction/{name}/`: at least `success.json`, a recorded answer with `"__DOCUMENT__"` where the JSON text goes, plus one refusal or error answer. Add the provider to the datasets in `tests/Feature/SoilTest/Extraction/ExtractionProvidersTest.php`.
5. **Don't touch** controllers, routes, Resources, migrations, the normalizer, the service, the job or the frontend.

A provider class only builds its request, calls its API, converts the answer and maps its errors. It never uses Eloquent, storage, the parameter registry, units or statuses.
