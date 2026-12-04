# ProvConnect V1 webhooks

## Connection

In GLPI, open **ProvConnect → Connection & synchronization**. Enter the Manager's HTTPS URL, a Manager administrator username and its user API key, and the HTTPS callback URL reachable from the Manager. **Save** registers the callback automatically. **Test connection** checks the submitted credentials.

The GLPI plugin sends `POST /api/v1/glpi/webhook` to the Manager with HTTP Basic authentication over HTTPS. The username and user API key are the Basic credentials. The JSON body contains `InstanceId`, `CallbackUrl`, `Secret`, and `Enabled`. GLPI generates the subscription UUID and the 32-byte signing secret. Saving the same callback for the same Manager account refreshes the subscription.

When the callback or Manager account changes, GLPI registers a replacement before updating its saved connection. A failed replacement leaves the current credentials, callback and checkpoint in place. GLPI removes the previous subscription after the replacement is active and reports any cleanup failure. Disconnecting sends the same request with `Enabled` set to false to delete the subscription.

## When the Manager calls GLPI

- After a device is registered or its inventory or hostname changes, or a monitoring incident opens or closes, the Manager records an event in the same transaction. A successful commit wakes the webhook dispatcher.
- Saving a subscription wakes the dispatcher for its first delivery. Starting the Manager resumes deliveries left pending by an earlier process.
- The dispatcher can combine several events into one notice. A notice identifies the latest available cursor and carries only IDs.

The Manager sends an HTTPS `POST` to the callback shown on the connection page. Its path ends in `/provconnect/front/webhook.php` under the GLPI plugins or marketplace directory.

`Content-Type` is `application/json`. `X-ProvConnect-Timestamp` is a Unix timestamp in seconds. `X-ProvConnect-Signature` is the lowercase hexadecimal HMAC-SHA256 of `timestamp + "." + raw_request_body`, using the shared secret.

Example body

~~~json
{"InstanceId":"5453c70f-282f-427c-b095-7ca55737b964","Cursor":"8d74af2a-0465-4c6e-8253-ed0e65779346:42"}
~~~

## What GLPI does with a notice

GLPI checks the signature, instance, and five-minute timestamp window. For a new cursor it reads the corresponding changes from `POST /api/v1/glpi/changes`, using its saved Manager API key. This read happens in response to a signed webhook. The Manager still applies the API account's device and rule access. GLPI stores a checkpoint and deduplicates tickets and device links when a delivery is retried. A missing or expired checkpoint starts a fresh catch-up from current Manager state.

For device events, GLPI links a uniquely matched computer and preserves its inventory. When **Create a computer when no match exists** is enabled, it imports available technical inventory on creation after the first Manager inventory is ready. Ambiguous matches can be resolved on **Device matching**. For monitoring events, GLPI uses the opening and closing actions stored on the Manager rule. The GLPI and Manager rule editors both save those actions in the Manager. Existing GLPI entity restrictions still apply. The Manager’s legacy flag gives the old integration ownership of ticket creation while enabled.

GLPI returns `202 Accepted` after processing and for a duplicate it has already acknowledged. A temporary failure or unfinished batch returns `503`. The Manager retries unacknowledged delivery with exponential backoff from 15 seconds to one hour. V1 uses webhook delivery and triggered retries for automatic synchronization. The monitoring page also supports a one-time administrator-requested catch-up.

## What the Manager stores

| SQL Server table | Purpose |
| --- | --- |
| `wp_glpi_webhook` | One subscription per Manager user ID and GLPI instance UUID. Holds the HTTPS callback, encrypted signing secret, enabled state, acknowledged cursor, retry time in UTC, and failure count. |
| `wp_glpi_feed_clock` | Event stream identity, latest sequence, and oldest valid cursor. |
| `wp_glpi_feed_event` | Manager-side device and incident event envelopes used to deliver changes. Old events become eligible for cleanup after seven days. |

The GLPI plugin stores the Manager URL, username, encrypted user API key, and its encrypted copy of the signing secret in GLPI's plugin configuration. Device associations, imported computer records, and tickets live in GLPI. The Manager uses its existing user API key mechanism to authenticate calls. V1's Manager integration exposes no GLPI Devices groups, GLPI asset snapshots, or deployment policies.

## Code entry points

| Side | Entry point | Responsibility |
| --- | --- | --- |
| Manager | `GlpiController.Webhook` | Validate and store the subscription. |
| Manager | `GlpiFeedStore.Publish` and `GlpiWebhookDispatcher` | Record a change in the originating transaction and send the signed notice after commit. |
| GLPI plugin | `PluginProvconnectWebhook::receive` | Authenticate the notice and acknowledge the cursor after processing. |
| GLPI plugin | `PluginProvconnectIncremental::run` | Fetch changes, save the checkpoint, and apply them to GLPI. |
