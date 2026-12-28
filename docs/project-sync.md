> **Language / Язык:** [English](project-sync.md) | [Русский](ru/project-sync.md)

# Sync a project between stations

Open **Projects → Sync projects** over HTTPS. Both stations need a version with project sync. Exchange one project at a time. The receiving operator always reviews and applies a snapshot locally. Sync never activates a project or removes local projects.

## Publish and receive

1. On the source, select the local project. Leave **Equal peers** selected for two-way work. Check scripts and label templates for embedded credentials or site-specific commands.
2. Select a channel and create a sharing code or prepare the file. The images worker builds the publication. Return to **Recent transfers in this session** if you leave the page.
3. On the receiver, use **Receive a project**. Paste the entire private code, including the fragment after `#`, or upload the encrypted file. The receiver finds the project by sync ID. You do not need to select a local project to receive.
4. Compare **Sender** with **Station public key** on the source over a trusted connection. A valid signature verifies the content against that key. Check who owns the key separately, especially for a first import or a change of master.
5. Check the publication time, local and incoming values, proposed actions, dependencies and SHA-256. Scripts, templates and EEPROM settings show a digest instead of their contents. Review their actual contents with the publisher. Resolve conflicts, supply missing credentials locally and choose **Update preview**.
6. Choose **Apply reviewed import**. The project stays inactive. A linked project in use cannot be replaced. Wait for the run to finish and switch to another project first. If the local configuration changes during review, refresh the preview.
7. For the reverse direction, publish from the receiving station and repeat the same steps on the first station.

The first exchange can reuse an identical local project, create a copy or explicitly replace an unused project. Applying an identical first import saves its link. Future exchanges follow the link even after a rename. Local names assigned to resolve collisions stay local. **Projects and dependencies already match** means there is no further change to apply. There is no automatic conflict merge. Compare both sets of edits before accepting a replacement.

## One publisher per project

Expand **Equal peers** under the project and choose **This station is master**. Save the policy, publish, and have each receiver verify and accept this version. Alternatively choose **Last sender is master** on a receiver after a reviewed exchange. This pins the sender's signing key locally. A replica can continue to use its project. It cannot publish a sync update or import one from another key while the pin is in force.

A policy is local until the receiving operator accepts it. To change masters, confirm the new key separately and change the policy on each affected station. A new master cannot override a previous pin by sending a file. Choose **Equal peers** to remove a pin locally. **Forget link** is available for peers and leaves the project and files intact. Use it when two independently published projects need to share a single sync ID, then receive the chosen source again. Existing direct shares stop serving the old link.

## Choose a channel

| Channel | How to exchange | What to keep in mind |
| --- | --- | --- |
| Direct HTTPS | Select **Create sharing code**, then **Show private code**. On the receiver paste it and choose **Compare project**. | The receiving station must reach the publisher's HTTPS address. Keep the publisher online. The read-only share expires after 24 hours or when cancelled. |
| Encrypted file | Use a transfer password of 12–1024 characters or the [saved transfer password](configuration-transfer.md), then download the `.cmp` file. Select **Encrypted file** on the receiver. | The file includes the dependencies. Exchange the password separately. Delete copies when no longer needed. |
| S3 | Set up **S3 project storage** on both stations. Publish, then send the code privately. Only the receiver needs to be online during download. | Each publication has a private manifest. Several manifests can share encrypted files. Cancelling a local transfer leaves the objects in S3. |

The sharing code contains a decryption key. Keep it out of tickets, logs, screenshots and browser address bars. A code identifies a single snapshot. Create another one for each update. Review the date even for a signed snapshot, since older files can still be imported manually.

## Storage and trust

- The snapshot includes the project, ordered scripts, label, packages, EEPROM firmware and image. Network settings, station accounts and saved password fields are excluded. Scripts and templates are transferred as written. Use [selective configuration transfer](configuration-transfer.md) for other settings.
- For direct HTTPS with a private CA or self-signed certificate, supply a verified public PEM under **Private CA or self-signed HTTPS certificate** on the receiver. This applies to one operation. For permanent trust, install the CA on the station or use an administrator-managed CA bundle at `/etc/cmprovision/project-sync-ca.pem`. This bundle also applies to project S3. Hostname checks remain enabled. Browser trust on the operator's PC is separate.
- Use a private S3 bucket, an HTTPS origin and the correct signing region, for example `garage`. Give each station a separate key with read, write, list and delete access limited to `project-sync/`. The client uses path-style requests with SigV4. Backup and image catalog credentials are separate.
- Direct and S3 downloads reuse matching files locally. The receiver checks hashes and verifies the unpacked image. **Resume download** reuses complete 4 MiB parts within the same operation. Local workspaces last 24 hours. An encrypted file requires room for the archive, its decoded copy and staged files. A direct publisher needs temporary space for its encrypted snapshot.
- The station's Ed25519 signing identity and S3 credentials are encrypted with the application key. A full database restore with the original application key also restores this identity. Keep independent stations on separate identities. Protect backups accordingly.

## Publishing another version to S3

Update both stations before publishing. Changing master policy revokes existing direct HTTPS codes. It does not recall downloaded files or copies already shared through S3.

**Uploaded** and **Reused** count project file bytes for the latest attempt, excluding the manifest and encryption overhead. The station checks each local file by SHA-256, then compares remote part sizes and ETags. **Retry publication** can reuse complete parts. After a reviewed import, the receiver can reuse files it downloaded and verified when publishing back to the same bucket. A station without the file keys uploads a separate encrypted copy.

If a reviewed project uses a file already available locally, the receiver can reference the stored copy without downloading it. The station only reuses those parts when all sizes and ETags match. Otherwise, it publishes a separate copy with a new key.

### Retention and recovery

S3 keeps **the latest publication of each project from each publisher**. The project ID and signing identity determine its slot. Publish only to a private, strongly consistent bucket with atomic object replacement and immediate list visibility. Use a single logical endpoint. Disable age-based expiry for the entire project prefix. Bucket versioning can retain older object versions and delete markers outside this policy.

A successful publication replaces the encrypted manifest under `project-sync/v2/slots/` last. Send the **new** private code. The old code cannot open the new manifest. A failure before replacement leaves the old code usable. Cancelling or expiring a local transfer does not remove a published copy. Legacy v1 data stays separate and readable.

Opaque references in `project-sync/v2/refs/` protect shared parts under `project-sync/blobs/v2/`. If a transfer is active, a listing is incomplete or deletion fails, cleanup can wait until the next publication of that project by the same sender. A pending cleanup notice does not invalidate the new code.

Retry a failed operation from its transfer page first. When a manifest response is lost, the station compares the stored ciphertext against its receipt. A match restores the code without publishing again. Otherwise the write guard remains until the request is resolved. A deletion timeout keeps the cleanup guard in place because a delayed delete can still arrive.

After an unexpected shutdown, a guard under `project-sync/v2/busy/` or `project-sync/v2/sweep/` may remain. Pause transfers on **all** stations using this bucket. Confirm their workers have stopped and the store and proxy have finished outstanding requests. A storage administrator can then remove a confirmed abandoned guard. Never delete the reference index or shared parts by hand.
