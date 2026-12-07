> **Language / Язык:** [English](api.md) | [Русский](ru/api.md)

# HTTPS API

[Back to the README](../README.md)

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

For a project update, `scripts` is the **complete list** of script IDs to attach. Updating an active project rebuilds the EEPROM image that modules download. First-boot scripts and the `firstboot` label moment require `os_check` to be enabled.

The project boolean `reprovision` defaults to false. Setting it to true opts future provisioning runs into installation of the provisioner's restricted public key and agent; it does not erase a sensor. The checked, confirmed re-provision action is available in the module card. See [re-provisioning](operations.md#re-provision-an-installed-sensor).

Scripts have type `preinstall`, `postinstall` or `firstboot`. Deleting a script still used by a project returns HTTP 409. The request validation and complete field definitions live in [`routes/api.php`](../routes/api.php).
