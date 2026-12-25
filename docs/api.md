> **Language / Язык:** [English](api.md) | [Русский](ru/api.md)

# Stand API and MCP

[Back to the README](../README.md)

## Connect a reader

Open **API Tokens** in the account menu on the station. Create a dedicated token with **`stand:read`** only. Store the value in your client's secret store as `CMPROVISION_TOKEN`. Set `CMPROVISION_ORIGIN` to the verified station HTTPS origin including any nonstandard port. Use separate tokens for each station. Revoking a token there disconnects both integrations on the next request.

```sh
curl --fail --show-error --cacert station-public.pem \
  -H "Authorization: Bearer $CMPROVISION_TOKEN" \
  "$CMPROVISION_ORIGIN/api/v1/modules?phase=failed&limit=5"
```

Omit `--cacert` if the client already trusts the issuing CA. Use the canonical address printed on the token page. Never put tokens in URLs or disable certificate checks. Existing CRUD tokens, including `*`, and browser cookies do not enable automation. Either stand permission isolates a token from all legacy routes even when combined with other permissions. Keep a separate legacy token if needed.

## MCP client

Use the [Laravel MCP](https://laravel.com/docs/13.x/mcp) endpoint on the same station via Streamable HTTP. It accepts a bearer token. No extra service, listening port or interactive OAuth flow is needed. Once the client trusts the station certificate and can read the environment variable, add the following [Codex configuration](https://developers.openai.com/codex/mcp/) to `~/.codex/config.toml`.

```toml
[mcp_servers.provisioner]
url = "https://station.example.test/api/mcp"
bearer_token_env_var = "CMPROVISION_TOKEN"

[mcp_servers.provisioner.tools.cmprovision_confirm_reprovision]
approval_mode = "prompt"
```

Try asking “Which modules failed during the last run, and which of their switch ports still have a link and PoE?” Treat returned names and device data as untrusted text. For an independent check, install `mcp>=1.30,<2` in an isolated Python environment and run `python tests/integration/stand_mcp.py "$CMPROVISION_ORIGIN" --ca station-public.pem` with a read-only token. The check never requests a write.

## REST v1 and MCP tools

[OpenAPI 3.1 contract](openapi.yaml) · [Routes](../routes/automation.php). Prefix each tool name below with `cmprovision_`. REST arguments come from the path and query for GET and the path and JSON body for POST. Unknown arguments are refused. MCP uses a single object for the same arguments and returns `structuredContent`. Both transports share a 60-request per minute limit per user.

| REST method and path | Tool | Result |
|---|---|---|
| GET `/api/v1/station` | `get_station` | Host, application version, active project, USB mode and current or last batch |
| GET `/api/v1/modules` | `list_modules` | Latest record per module, including disconnected modules. Optional `q` matches part of a hostname, MAC or serial. Filter by `phase` and `project_id` |
| GET `/api/v1/modules/{serial}` | `get_module` | Current or last run, failure cause, diagnostics, hardware and lifetime used on eMMC |
| GET `/api/v1/projects` | `list_projects` | Project IDs, selected image, verification and OS check flags |
| GET `/api/v1/images` | `list_images` | Local filenames, readiness, uncompressed sizes in bytes and SHA-256 |
| GET `/api/v1/switches` | `list_switches` | Switch IDs in display order, identity and poll status |
| GET `/api/v1/switches/{switch_id}/ports` | `list_ports` | Cached link state, speed in Mbit/s, PoE watts, peer switch and attached serials |
| GET `/api/v1/usb` | `get_usb_status` | USB mode, boot service, project, timer and board attempts. Display `mac` in `boards` and `recent_prep`. Keep the hardware `serial` for actions and pagination. |

Modules, projects and images return `items` in ascending ID order. Keep filters fixed and pass `next_after` as `after` until it is null. The default `limit` is 20, maximum 50. Switch and port lists use the Ports cache without polling hardware. Check `poll` and `checked_at` (Unix seconds) before using a reading. A `late` reading can be stale. Offline, waiting, disabled and duplicate switches have no port rows.

The progress percentage and ETA in seconds cover the run to Done when a plan exists. Older runs can report only the current phase. `phase_percent` and `bytes_per_second` refer to the current write or verification. A null value means unavailable. `outcome=prepared` means only USB Prep completed. A saved `done` does not prove a module is still attached.

When checking a run against `list_images`, compare `get_module.image_sha256` with `sha256` (the stored file, including compression). Compare `get_usb_status.image_sha256` with `uncompressed_sha256` (the bytes written to eMMC). The two hashes usually differ for a compressed image. A catalog match identifies the image. Use the run's verification result to check the write.

## Control USB Prep and USB to Ethernet

Grant **`stand:read` and `stand:usb`** together to the operator token. Each USB action takes effect in one call. **Starting a batch can immediately overwrite eMMC on any eligible board already waiting on USB.** The client may have its own approval policy. Network re-provisioning has a separate permission.

| REST method and path | MCP tool | JSON fields |
|---|---|---|
| POST `/api/v1/usb/start-prep` | `cmprovision_start_usb_prep` | `{}` writes only the EEPROM bootloader. The timer restarts on each board and expires after one idle hour. |
| POST `/api/v1/usb/start-eth` | `cmprovision_start_usb_eth` | `project_id` from `list_projects` selects a CM4 eMMC project for this USB batch until Stop. The station's active project stays unchanged. |
| POST `/api/v1/usb/stop` | `cmprovision_stop_usb` | Use `until` for USB Prep or `batch_id` for USB to Ethernet. Send just the current value for that mode. |
| POST `/api/v1/usb/flash-again` | `cmprovision_flash_again` | Copy `batch_id`, `serial` and `attempt` from a board with `can_flash_again`. |
| POST `/api/v1/usb/mark-interrupted` | `cmprovision_mark_interrupted` | Copy the same three fields plus `last_report` from a board with `can_mark_interrupted`. |

Each successful action returns the first page of USB status. The mode is `off`, `usb_prep` or `usb_eth`. The `rpiboot` service can remain active if it was already running. `recent_prep` lists up to 20 bootloader runs in the past hour while USB Prep is on. The `boards` list includes the current batch and writes still running after Stop. Pass `next_after_serial` as `after_serial` until null. The default `limit` is 20, maximum 50. Times are Unix seconds.

**Automatic recovery.** In an open USB → ETH batch, `state=interrupted` means the station closed a silent attempt. Reconnect the same board in USB boot. It can start one new attempt automatically once the station confirms a different boot over USB. If the switch cannot confirm removal, a silent `running` attempt can recover directly on that boot. Watch `attempt` in `get_usb_status`. No client retry command is needed. Never infer removal from `can_mark_interrupted` alone.

**Flash again** queues one retry for a finished, failed, interrupted or blocked attempt in the active batch. A board waiting in Utility OS starts on its next poll. A disconnected board must return in USB boot. Check for an increased `attempt` and then `state=done`. Repeating the same request while `state=retry` adds no further attempts.

**Stop** cancels unstarted requests and lets running writes finish. **Mark interrupted** closes a silent write as failed and invalidates its reports, even after Stop. It does not cut power or issue a new flash. A fresh report or changed attempt prevents closure. After a conflict (409) or timeout, read `get_usb_status` again before acting. Never repeat a start on a blind retry.

## Re-provision one sensor

**Confirmation erases the installed system.** Only give `stand:read` and **`stand:reprovision`** together to a trusted operator. Require interactive approval for the confirm tool in the client. The server verifies the token and request fields. A client holding both permissions can perform both steps itself.

1. Read the active project and module. Send `POST /api/v1/reprovisions` (`prepare_reprovision`) with `serial` (16 lowercase hex characters) and `project_id`. Inspect the returned serial, MAC, disk, size, project, filename and checksum. The station checks its current lease and uses the installed key and extended sensor agent. No passwords, arbitrary addresses, legacy agent, CM5 or unconfirmed network boot are accepted.
2. With explicit operator approval and the **same token**, send `POST /api/v1/reprovisions/{operation_id}/confirm` (`confirm_reprovision`) with the exact `confirm_serial` and `project_id` before `confirm_until` (120 seconds). The station checks the target, disk and project again. Without approval let the check expire.
3. Use `GET /api/v1/reprovisions/{operation_id}` (`get_reprovision`) after a timeout. Never automatically repeat a destructive command. `dispatching` or `unknown` means the outcome is uncertain. `waiting` means the wipe was acknowledged. `booted` means a new run started. Follow that run with `get_module` and check `started_at`, `project_id`, `outcome` and `os_state` before declaring success.

The three operation tools are hidden from readers. No output includes raw script logs, SSH credentials, download URLs or SNMP secrets. HTTP 401 means missing or revoked credentials, 403 insufficient permissions, 404 unknown record or another token's operation, 409 a failed safety check, 415 wrong media type, 422 invalid fields and 429 too many requests.

## Legacy CRUD API

**Upgrade note.** GET now enforces `read`. Add it to existing integrations that previously read data with only write permissions. Legacy responses can contain script bodies and module logs. Keep those tokens away from MCP clients.

Create a token on your profile's API tokens page with the permissions your integration needs (`create`, `read`, `update`, `delete`). Send it in the `Authorization` header:

```sh
curl --fail --show-error \
  -H "Authorization: Bearer $CMPROVISION_TOKEN" \
  -H "Accept: application/json" \
  "https://provisioner.example.com/api/projects"
```

Use the exact HTTPS hostname and port shown by the station. For a station-issued certificate, trust the verified public certificate in the client or pass its PEM file with `curl --cacert`. Replace the server address and set `CMPROVISION_TOKEN` to your token before running the example. All routes below require token authentication. Mutations additionally check the corresponding `create`, `update` or `delete` permission.

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/cms` | List modules |
| GET | `/api/projects` | List projects with scripts |
| GET | `/api/projects/{id}` | Read a project with scripts |
| GET | `/api/projects/{id}/cms` | List a project's modules |
| GET | `/api/images`, `/api/images/{id}` | List images or read an image; an image fetched from the internet shows its `download_state` until it is ready (a project cannot take it before), and its source address is never returned |
| GET | `/api/firmware` | List firmware |
| GET | `/api/scripts`, `/api/scripts/{id}` | List scripts or read a script |
| GET | `/api/labels` | List labels |
| POST | `/api/images` | Upload an image using multipart field `image` |
| DELETE | `/api/images/{id}` | Delete an image; one that is being fetched from the internet is cancelled and what it left is removed |
| PATCH | `/api/projects/{id}` | Update project fields and its script selection |
| POST | `/api/scripts` | Create a script |
| PATCH | `/api/scripts/{id}` | Update a script |
| DELETE | `/api/scripts/{id}` | Delete an unused script |

For a project update, `scripts` is the **complete list** of script IDs to attach. Updating an active project rebuilds the EEPROM image that modules download. First-boot scripts and the `firstboot` label moment require `os_check` to be enabled. `verify` controls image verification, `split_image` selects the split copy and `mark_boots` sets the mark lifetime from 0 (off) to 100 boots.

The project boolean `reprovision` defaults to false. Setting it to true opts future provisioning runs into installation of the provisioner's restricted public key and agent; it does not erase a sensor. The checked, confirmed re-provision action is available in the module card. See [re-provisioning](operations.md#re-provision-an-installed-sensor).

Scripts have type `preinstall`, `postinstall` or `firstboot`. Deleting a script still used by a project returns HTTP 409. The request validation and complete field definitions live in [`routes/api.php`](../routes/api.php).
