# Shared image catalog on S3

Open **Images → Add from the internet → S3 catalog**. Select **Download** next to a version. The station checks the signed list again before queuing the download. Expand **SHA-256** to compare the archive digest. **Refresh** reloads the list.

**On station** matches a ready local file against the published archive by recorded SHA-256 and size, including files added from other sources. The station retains the original archive identity when converting ZIP files. Use **Check & retry** to verify a local match. If the file is damaged, the station downloads a new copy. Existing projects keep their current image until you select the new one. [Storage](updates.md#storage-and-rollback-space) can identify extra copies already in the library.

The Images queue resumes interrupted transfers, verifies the compressed file against the signed digest and computes the unpacked checksum. ZIP archives must contain exactly one disk image. Once verification succeeds, select the image in **Projects**. Downloads leave active projects and connected boards untouched.

## Set up the publisher once

1. Use a separate bucket for images and a dedicated publisher account. Grant it read and write access including multipart uploads. Give each station read access only. Keep the backup credentials separate.
2. On the publishing PC install Python 3.10+ and the libraries below. Run the commands from a checkout. Keep private files in a protected directory outside the checkout. The key generator refuses to replace an existing key.

```sh
python -m pip install "boto3>=1.36" "cryptography>=40"
python tools/image_catalog.py keygen /private/catalog.key
```

3. Copy the printed **public** key to `/private/publisher.json`. Replace the example settings with the final HTTPS origin, region, bucket and prefix. The station must trust the TLS certificate. The client uses path-style requests. Choose a prefix of one or more slash-separated segments using letters, digits, underscores or hyphens.

```json
{
  "endpoint": "https://objects.example.org",
  "region": "garage",
  "bucket": "example-images",
  "prefix": "lab/os",
  "public_key": "<base64 public key>"
}
```

4. On each station add `access_key` and `secret_key` for its reader to a copy of that JSON. Install this copy from a protected temporary location. Keep the signing key on the publishing PC.

```sh
sudo install -D -o root -g www-data -m 0640 /private/reader.json /etc/cmprovision/image-catalog.json
```

Reopen the image dialog. The S3 tab appears only when the file exists. Workers read the profile on each request. The application stores the version and digest in its database. Treat the reader profile as a local secret and install it separately on replacement stations.

## Publish a version

Supply `S3_ACCESS_KEY` and `S3_SECRET_KEY` through the publisher's process environment. The command uploads the image, reads the stored bytes back and checks the length and SHA-256 before signing and updating `catalog.json`. Large transfers use the SDK's multipart support.

```sh
python tools/image_catalog.py publish --profile /private/publisher.json --key /private/catalog.key --version 1.2 example-arm64.img.gz
```

Use `.gz`, `.xz`, `.bz2` or `.zip`. Use an alphanumeric first character and only ASCII letters, digits, `.`, `_`, `+` and `-` in names and versions. Change the version when changing file contents. A repeated publication checks the existing object. Keep the bucket private and use one publisher at a time. Conditional writes protect a concurrent index update on compatible stores. A conflict requires another publication attempt.

## What to check

- **No list** — check the reader permissions, origin and region. Publish a first version to create the index. S3 redirects are refused. User-entered URLs still require public addresses.
- **Signature failure** — verify the public key with the publisher through a trusted channel. There is no unsigned fallback. An older valid signed list can be replayed, so verify the selected version before assigning it.
- **Interrupted publication** — retry the same file and version. An unlisted object under `objects/<sha256>` may remain. A mismatched object must be investigated before another publication.
- **Limits** — up to 200 versions and 128 KiB for the signed catalog, subject to the station's usual image size and free space limits.
