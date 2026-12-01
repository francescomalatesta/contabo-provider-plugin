# Server lifecycle

1. **Form.** Vito calls `regions()` (cached 10 min by Vito) and `plans()`; both come from the catalog, no API call.
2. **Validation.** `CreateServer` merges `Contabo::createRules()`; with `existing_instance_id` it checks that no Vito server is bound to it and that `GET /v1/compute/instances/{id}` finds it.
3. **Save.** `data()` stores `plan`, `region`, `period` (default 1), or `existing_instance_id`, in `provider_data`; the server is saved with an empty IP and `ssh_user = root`.
4. **Create.** `create()` generates the key pair, uploads the public key as a secret (`ssh_secret_id`), resolves the image, then either orders (`POST /v1/compute/instances`, once) or reinstalls (`PUT`), both with the cloud-init user data of `Support/CloudInit.php`. The instance ID becomes `contabo_id`. On any exception Vito deletes the server, which runs `delete()`: only the secret goes, because no `contabo_id` was stored.
5. **Wait.** `InstallJob` on the `ssh` queue calls `isRunning()` every 10 s for up to 1,800 s. The IP is saved when Contabo assigns it; `running` with an IP makes the plugin check over SSH (`CloudInit::readinessCheck()`) that cloud-init has finished, including Contabo's first-boot dist-upgrade, and that apt is free, and only then lets Vito go on; a failed status fails the job at once with a recovery hint in the server log.
6. **Install.** Vito creates its `vito` user and installs the chosen services, within the job's 3,630 s.
7. **Delete.** With "delete from provider", `delete()` stops the VPS, cancels its contract at the end of the term, and deletes the secret; it never blocks the deletion in Vito. Without it, no Contabo call is made and the VPS can be reused with `existing_instance_id`.

Typical breaks: apt locked by the first-boot apt jobs at the upgrade step (prevented by the cloud-init user data; Vito's own lock wait is the second line), a product unavailable in a region (Contabo's message in the form), an image name that no longer matches (`Contabo does not offer …`), an account needing verification (failed status in the server log).
