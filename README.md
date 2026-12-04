# ProvConnect for GLPI

1. Save a Manager administrator's API credentials and a reachable HTTPS callback in **Connection & synchronization**. Save registers the webhook.
2. In **Inventory synchronization**, select the destination GLPI entity. Use **Create a computer when no match exists** to let GLPI create an asset with its initial technical inventory. Existing assets receive a link to the Manager device.
3. In **Monitoring tickets**, edit the shared actions that create and resolve tickets. The same values appear in the ProvConnect rule editor.
4. Use **Device matching** to review results, match existing computers, or change individual associations.

Both sides need working HTTPS with trusted certificates. See [the webhook and connection storage documentation](docs/provconnect-webhooks.md) for the request format, delivery timing, and database fields.

Run the plugin checks with PHP and Docker using the test scripts under [tests](tests).
