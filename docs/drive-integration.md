# AutoMind Drive rollout

Deploy Laravel before distributing the matching Flutter build. Use the existing [deployment procedure](deployment.md) for an upgrade. Preserve APP_KEY and back up MySQL. Apply migration 2026_12_14_000001_add_drive_services, rebuild route and config caches and restart the workers. The shared AI budget check reads drive_usage, so migrate before switching traffic. A rollback of the migration drops the new data. Prefer rolling back the code while retaining the tables.

Verify the existing OpenAI key and configuration with `php artisan automind:check-provider-config`. Both diagnosis and price search model IDs need pricing, including the search call rate. Chat uses the diagnosis model. Comparable listings require web search and source URLs. The cost guard checks accumulated daily estimates for completed diagnostics and Drive usage. Clearing chat preserves the cost record. Concurrent calls can overlap. Missing model rates leave a null estimate. No referral credits are granted automatically.

Set reverse proxy and PHP request limits above 8 MiB plus multipart overhead. Allow for encrypted receipt storage and database packet sizes. Receipts require an explicit upload and a matching maintenance record. Protect database backups. Conversation and receipt payloads use application encryption. Other synchronized entries and group posts are stored in the application database.

## Checks after deployment

1. Sign in with two test accounts. Create a vehicle and log a trip offline. Enable sync, reconnect, retry and confirm it appears on a second device signed into the same account. Delete the trip and check that stale retries do not restore it. Drafts remain local. Turning off sync stops transfers and retains existing server copies.
2. From the other account, verify that the vehicle, receipts and private group are inaccessible. Join using the invite. Check the shared monthly totals, opt into score sharing, then turn it off. Remove the member and verify the original invite no longer works. Score sharing covers all synced vehicles for the consenting account in that group.
3. Submit a test request, reply in the admin users section and refresh Support. Redeem a referral once. Verify counts and reject duplicate redemption.
4. With an authorized provider test, check Arabic and English chat and listing sources. A search with no verified sources should return an empty list. Saved medians represent search snapshots and can reflect different filters.
5. Test registration OCR on real documents with consent. Check document dates, VIN and catalogue match before saving. Exercise camera and photo permission denial. Test GPS in foreground and the optional OBD recorder with a real adapter. Verify no duplicate trip on disconnect. Smoothness, fuel and emissions are estimates. The GPS drawing contains a relative trace without raw GPS coordinates.

See [OpenAPI](openapi.yaml) and [Postman](postman/AutoMind.postman_collection.json) for the authenticated routes. Run the feature tests against isolated SQLite with `DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL='' APP_ENV=testing vendor/bin/phpunit --filter DriveApiTest`.
